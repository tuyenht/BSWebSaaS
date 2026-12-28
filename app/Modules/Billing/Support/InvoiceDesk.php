<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Jobs\IssueEInvoiceJob;
use App\Modules\Billing\Notifications\InvoiceIssued;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use stdClass;
use Throwable;

/**
 * What the staff invoice Actions share: what staff type from Bkav, put in the one spelling the table keeps
 * (2123: the series upper case with no space of any kind, the lookup code trimmed and printable ASCII, the
 * link https) and refused with a plain reason otherwise; the Audit line naming the person (or the issuer);
 * and the work that runs only after the commit: the customer's e-mail with the invoice, and asking the
 * issuer. Neither after-commit step is the only record of anything: the row is, and the issuing job's sweep
 * asks again for every invoice still requested.
 *
 * The series is not checked against a format (ND 254/2026 still to be read; owner fact Q4): staff type what
 * Bkav shows.
 */
final class InvoiceDesk
{
    /** How far ahead of now an issue time from Bkav may be (2123's guard: a provider clock that runs fast). */
    public const int AHEAD_MINUTES = 5;

    /** Spaces of any kind, invisible format marks and control characters: never part of a typed code. */
    private const string BLANKS = '/[\s\p{Z}\p{Cf}\p{Cc}]+/u';

    private const string ASCII = '/\A[!-~]+\z/';

    /** @throws InvoiceRefused series_invalid */
    public static function series(string $typed): string
    {
        $series = mb_strtoupper((string) preg_replace(self::BLANKS, '', $typed));
        if (preg_match(self::ASCII, $series) !== 1 || strlen($series) > 12) {
            throw new InvoiceRefused(InvoiceRefused::SERIES_INVALID);
        }

        return $series;
    }

    /** @throws InvoiceRefused number_invalid */
    public static function number(int|string $typed): int
    {
        $digits = is_int($typed) ? (string) $typed : (string) preg_replace(self::BLANKS, '', $typed);
        if (preg_match('/\A[0-9]{1,12}\z/', $digits) !== 1) {
            throw new InvoiceRefused(InvoiceRefused::NUMBER_INVALID);
        }
        $number = (int) ltrim($digits, '0');
        if ($number < 1 || $number > 99_999_999) {
            throw new InvoiceRefused(InvoiceRefused::NUMBER_INVALID);
        }

        return $number;
    }

    /** The order code $typed is, in the table's spelling (8 letters or digits, upper case, blanks dropped); null when it is none. */
    public static function orderCode(string $typed): ?string
    {
        $code = strtoupper((string) preg_replace(self::BLANKS, '', $typed));

        return preg_match('/\A[A-Z0-9]{8}\z/', $code) === 1 ? $code : null;
    }

    /** Whether $typed says nothing: only spaces, invisible format marks and control characters. */
    public static function blank(string $typed): bool
    {
        return preg_replace(self::BLANKS, '', $typed) === '';
    }

    /** null when left out (blank). @throws InvoiceRefused lookup_code_invalid */
    public static function lookupCode(?string $typed): ?string
    {
        $code = self::trim($typed);
        if ($code !== null && (preg_match(self::ASCII, $code) !== 1 || strlen($code) > 40)) {
            throw new InvoiceRefused(InvoiceRefused::LOOKUP_CODE_INVALID);
        }

        return $code;
    }

    /** null when left out (blank). @throws InvoiceRefused lookup_url_invalid */
    public static function lookupUrl(?string $typed): ?string
    {
        $url = self::trim($typed);
        if ($url !== null && (! str_starts_with($url, 'https://') || strlen($url) <= strlen('https://') || strlen($url) > 500
            || preg_match('/[\s\p{Z}\p{Cf}\p{Cc}]/u', $url) === 1)) {
            throw new InvoiceRefused(InvoiceRefused::LOOKUP_URL_INVALID);
        }

        return $url;
    }

    /** @throws InvoiceRefused issued_in_future */
    public static function issuedAt(DateTimeInterface $typed): CarbonImmutable
    {
        $at = CarbonImmutable::instance($typed);
        if ($at->greaterThan(CarbonImmutable::now()->addMinutes(self::AHEAD_MINUTES))) {
            throw new InvoiceRefused(InvoiceRefused::ISSUED_IN_FUTURE);
        }

        return $at;
    }

    /**
     * Refuses issue time $at earlier than the minute checkout $checkoutId (locked by the caller) was paid, or
     * opened when that is later: the issue time is frozen for good (2123), so a time read in the wrong zone or
     * on the wrong day must not get in. The payment is paid_at, the bank's received time staff typed when
     * confirming (ConfirmPayment), not the confirm clock: staff may issue on Bkav once the money is in and
     * confirm later, so a real issue time can come before the confirm, never before the money. The opening
     * when later: a transfer moved from another order may have come in before this one was opened. The
     * minute, not the second: Bkav and the bank statement may show the time to the minute.
     *
     * @throws InvoiceRefused issued_before_order
     */
    public static function notBeforeOrder(int $checkoutId, CarbonImmutable $at): void
    {
        $order = DB::selectOne('select greatest(created_at, paid_at) as since from billing_checkouts where id = ?', [$checkoutId]);
        if (! $order instanceof stdClass || $at->lessThan(CarbonImmutable::parse(Cast::string($order->since))->startOfMinute())) {
            throw new InvoiceRefused(InvoiceRefused::ISSUED_BEFORE_ORDER);
        }
    }

    /**
     * Refuses issue time $at earlier than the minute the invoice $invoiceId (that a replacement or an
     * adjustment is for) was issued: the same slip of zone or day as notBeforeOrder.
     *
     * @throws InvoiceRefused issued_before_invoice
     */
    public static function notBeforeInvoice(int $invoiceId, CarbonImmutable $at): void
    {
        $of = DB::selectOne('select issued_at from einvoices where id = ?', [$invoiceId]);
        if (! $of instanceof stdClass || ($of->issued_at !== null && $at->lessThan(CarbonImmutable::parse(Cast::string($of->issued_at))->startOfMinute()))) {
            throw new InvoiceRefused(InvoiceRefused::ISSUED_BEFORE_INVOICE);
        }
    }

    /**
     * A note or reason staff type (an adjustment's «nội dung cần sửa», a withdrawal's reason), in
     * ConfirmPayment::note's one spelling: blanks run together and trimmed, null when nothing is left.
     *
     * @throws InvoiceRefused note_too_long (over ConfirmPayment::NOTE_MAX characters)
     */
    public static function note(?string $typed): ?string
    {
        try {
            return ConfirmPayment::note($typed);
        } catch (InvalidArgumentException $e) {
            throw new InvoiceRefused(InvoiceRefused::NOTE_TOO_LONG, $e);
        }
    }

    /**
     * The buyer staff typed for a replacement or an adjustment of invoice $invoiceUlid, checked field by field
     * and built as the account form builds it (SaveBillingAccount::buyer), for that invoice's customer.
     *
     * @param  array<string, mixed>  $input  buyer_kind (person|company), buyer_name, tax_code, address, invoice_email
     *
     * @throws InvoiceRefused invoice_not_found
     * @throws ValidationException a field refused, with its reason
     */
    public static function typedBuyer(string $invoiceUlid, array $input): BillingCustomer
    {
        $tenantUlid = DB::table('einvoices as e')->join('billing_checkouts as c', 'c.id', '=', 'e.checkout_id')
            ->join('tenants as t', 't.id', '=', 'c.tenant_id')->where('e.ulid', $invoiceUlid)->value('t.ulid');

        return is_string($tenantUlid) ? SaveBillingAccount::buyer($tenantUlid, $input) : throw new InvoiceRefused(InvoiceRefused::INVOICE_NOT_FOUND);
    }

    /**
     * The buyer a replacement or an adjustment of the locked invoice $of is made out to: $typed when staff put
     * it right, else the one $of carries. With the fields that differ from $of's, for the Audit line (never
     * their values).
     *
     * @return array{string, list<string>} [the snapshot JSON, the fields changed]
     */
    public static function buyerOf(stdClass $of, ?BillingCustomer $typed): array
    {
        $old = Cast::string($of->buyer_snapshot);
        if ($typed === null) {
            return [$old, []];
        }
        $before = json_decode($old, true, flags: JSON_THROW_ON_ERROR);
        $after = $typed->toSnapshot();

        return [InvoiceLocks::snapshot($typed), array_values(array_filter(SaveBillingAccount::FIELDS,
            static fn (string $f): bool => (is_array($before) ? $before[$f] ?? null : null) !== ($after[$f] ?? null)))];
    }

    /**
     * One Audit line in the transaction of the write (a failed line rolls the write back), naming who did
     * it: $actor, or the issuer (`system`) when null.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function audit(?User $actor, string $action, array $meta): void
    {
        Audit::recordOrFail($action, [
            'site_id' => null,
            'actor_id' => $actor === null ? null : Cast::int($actor->getKey()),
            'actor_label' => $actor === null ? 'system' : $actor->email,
            'meta' => $meta,
        ]);
    }

    /** The order code of checkout $checkoutId (locked by the caller), for Audit lines. */
    public static function code(int $checkoutId): string
    {
        return Cast::string(DB::table('billing_checkouts')->where('id', $checkoutId)->value('code'));
    }

    /**
     * After the commit: the customer is e-mailed the issued invoice $ulid (its series, number and lookup
     * details as they are now) at the address on the invoice. Never undoes the write; a failure is reported.
     * $corrected: the details changed after an earlier e-mail.
     *
     * @return bool whether the e-mail was handed to the queue, not that it arrived (false: no usable address on the
     *              invoice, or it could not be queued)
     */
    public static function mail(string $ulid, bool $corrected = false): bool
    {
        try {
            $row = DB::selectOne(<<<'SQL'
                select e.series, e.number, e.lookup_code, e.lookup_url, e.buyer_snapshot ->> 'invoice_email' as email, c.code
                from einvoices e join billing_checkouts c on c.id = e.checkout_id
                where e.ulid = ? and e.status = 'issued'
                SQL, [$ulid]);
            if (! $row instanceof stdClass) {
                return false;
            }
            $email = trim(Cast::string($row->email ?? ''));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return false;
            }
            Notification::route('mail', $email)->notify(new InvoiceIssued(
                Cast::string($row->code), Cast::string($row->series), Cast::int($row->number),
                is_string($row->lookup_code) ? $row->lookup_code : null, is_string($row->lookup_url) ? $row->lookup_url : null, $corrected,
            ));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** After the commit: the issuer is asked for invoice $ulid (queued; the sweep asks again if this is lost). */
    public static function ask(string $ulid): void
    {
        try {
            IssueEInvoiceJob::dispatch($ulid);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function trim(?string $typed): ?string
    {
        if ($typed === null) {
            return null;
        }
        $value = (string) preg_replace('/\A[\s\p{Z}\p{Cf}\p{Cc}]+|[\s\p{Z}\p{Cf}\p{Cc}]+\z/u', '', $typed);

        return $value === '' ? null : $value;
    }
}
