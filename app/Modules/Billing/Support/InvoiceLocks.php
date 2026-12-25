<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\BillingRolledBack;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\EInvoiceResult;
use App\Modules\Shared\Support\Cast;
use Closure;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The one way an e-invoice row is written (einvoices, migration 2123), on top of BillingLocks: its checkout
 * first (FOR UPDATE), then the invoice (FOR UPDATE), never the other way round. 2123's guard takes the
 * checkout when an invoice is added or a replacement or an adjustment goes live, after the row an UPDATE
 * already holds, so a writer that took the invoice first deadlocks with one that took the checkout first.
 * Several invoices (staff asking a batch again) lock all their checkouts first, in ascending id, then the
 * invoices in ascending id. Each write is one statement for one invoice this transaction locked. BillingLocks
 * runs the transaction at READ COMMITTED (the guard re-reads what another writer committed after its lock
 * wait) and runs it again when PostgreSQL broke a deadlock by failing it (40P01).
 *
 * No subscription is locked: an invoice write changes no subscription, and a payment that holds one waits
 * here at the checkout, never the other way round.
 */
final class InvoiceLocks
{
    /** The columns of a locked invoice. */
    private const string COLUMNS = 'id, ulid, checkout_id, kind, replaces_id, status, series, number, lookup_code, lookup_url, corrected_at, buyer_snapshot, adjust_net_vnd, adjust_vat_vnd';

    /** @var array<int, true> invoice id => locked by this transaction */
    private array $held = [];

    private function __construct(private readonly BillingLocks $locks) {}

    /**
     * Runs $work in one billing transaction (BillingLocks::run). A database refusal staff can act on
     * becomes its InvoiceRefused reason; any other failure of the write is not_written (reported by its kind).
     *
     * @template T
     *
     * @param  Closure(self): T  $work
     * @return T
     *
     * @throws InvoiceRefused
     */
    public static function run(Closure $work): mixed
    {
        try {
            return BillingLocks::run(static fn (BillingLocks $locks): mixed => $work(new self($locks)));
        } catch (BillingRolledBack|QueryException $e) {
            $reason = self::refusal($e);
            if ($reason === null) {
                // PostgreSQL's own words quote the row it refused, the buyer's details with it
                report(new RuntimeException('An invoice could not be written: '.$e::class.' (SQLSTATE '.(BillingRefusal::sqlState($e) ?? 'none').', '.(BillingRefusal::constraint($e) ?? 'no constraint named').').'));
            }

            throw new InvoiceRefused($reason ?? InvoiceRefused::NOT_WRITTEN, $e);
        }
    }

    /** The checkout $ulid, locked FOR UPDATE; null when there is none. */
    public function checkout(string $ulid): ?stdClass
    {
        return $this->locks->checkout($ulid);
    }

    /** The invoice $ulid, its checkout locked first; null when there is none. */
    public function invoice(string $ulid): ?stdClass
    {
        return $this->invoices([$ulid])[$ulid] ?? null;
    }

    /**
     * The invoices $ulids: all their checkouts locked first in ascending id, then the invoices in ascending
     * id. Those that do not exist are left out.
     *
     * @param  list<string>  $ulids
     * @return array<string, stdClass> by ulid
     */
    public function invoices(array $ulids): array
    {
        if ($ulids === []) {
            return [];
        }
        // what an invoice is for never changes (2123's guard): its checkout is known before any lock
        $checkouts = array_map(static fn (mixed $id): int => Cast::int($id),
            DB::table('einvoices')->whereIn('ulid', $ulids)->distinct()->orderBy('checkout_id')->pluck('checkout_id')->all());
        foreach ($checkouts as $checkoutId) {
            $this->locks->checkout($checkoutId);
        }
        $this->locks->invoice();
        $rows = DB::select('select '.self::COLUMNS.' from einvoices where ulid in ('.implode(',', array_fill(0, count($ulids), '?')).') order by id for update', $ulids);
        $found = [];
        foreach ($rows as $row) {
            if ($row instanceof stdClass) {
                $this->held[Cast::int($row->id)] = true;
                $found[Cast::string($row->ulid)] = $row;
            }
        }

        return $found;
    }

    /**
     * Requests the original invoice of the paid checkout $checkoutId (held by this transaction since its
     * checkout stage), made out to $buyer as the account holds them now.
     *
     * @return string the new invoice's ulid
     */
    public function requestOriginal(int $checkoutId, BillingCustomer $buyer, string $provider): string
    {
        $this->locks->invoice();
        $ulid = (string) Str::ulid();
        DB::table('einvoices')->insert([
            'ulid' => $ulid, 'checkout_id' => $checkoutId, 'kind' => 'original', 'provider' => $provider, 'status' => 'requested',
            'buyer_snapshot' => self::snapshot($buyer),
        ]);

        return $ulid;
    }

    /**
     * Requests a replacement, or an adjustment ($net and $vat signed, both 0 for information only), of the
     * invoice $of this transaction locked, made out to $snapshot (JSON, from snapshot() or the buyer $of
     * carries). 2123's guard decides what may be asked: $of issued and no adjustment, a live replacement and a
     * live adjustment of one invoice never at once (one live replacement: the partial UNIQUE), and the order's
     * adjustments never below zero; its refusals become reasons (refusal()).
     *
     * @return string the new invoice's ulid
     */
    public function request(stdClass $of, string $kind, string $snapshot, string $provider, ?int $net = null, ?int $vat = null): string
    {
        if (! isset($this->held[Cast::int($of->id)])) {
            throw new LogicException('An invoice is replaced or adjusted only once its checkout and then the invoice are locked.');
        }
        $this->locks->invoice();
        $ulid = (string) Str::ulid();
        DB::table('einvoices')->insert([
            'ulid' => $ulid, 'checkout_id' => Cast::int($of->checkout_id), 'kind' => $kind, 'replaces_id' => Cast::int($of->id), 'provider' => $provider,
            'status' => 'requested', 'buyer_snapshot' => $snapshot, 'adjust_net_vnd' => $net, 'adjust_vat_vnd' => $vat,
        ]);

        return $ulid;
    }

    /**
     * Marks the locked invoice issued with what the issuer answered or staff typed from Bkav: $by is who
     * typed it (null: an issuer's API). $buyer: the buyer the issuer was told, written with it (staff may
     * have put the buyer right while the issuer was asked; the legal invoice carries the one it was told).
     */
    public function issue(stdClass $invoice, EInvoiceResult $result, ?User $by, ?BillingCustomer $buyer = null): void
    {
        $at = $result->issuedAt ?? throw new LogicException('An issued answer has its issue time.');
        $set = [
            'status' => 'issued', 'series' => $result->series, 'number' => $result->number, 'issued_at' => self::time($at),
            'issued_by' => $by === null ? null : Cast::int($by->getKey()), 'lookup_code' => $result->lookupCode, 'lookup_url' => $result->lookupUrl,
        ];
        if ($result->providerRef !== null) {
            $set['provider_ref'] = $result->providerRef;
        }
        if ($buyer !== null) {
            $set['buyer_snapshot'] = self::snapshot($buyer);
        }
        $this->write($invoice, $set);
    }

    /**
     * Writes $set on the invoice this transaction locked: one statement, one invoice.
     *
     * @param  array<string, mixed>  $set
     */
    public function write(stdClass $invoice, array $set): void
    {
        $id = Cast::int($invoice->id);
        if (! isset($this->held[$id])) {
            throw new LogicException('An invoice is written only once its checkout and then the invoice are locked.');
        }
        if (DB::table('einvoices')->where('id', $id)->update([...$set, 'updated_at' => DB::raw('now()')]) !== 1) {
            throw new LogicException('A locked invoice is written by its update.');
        }
    }

    /** The buyer data an invoice keeps, only from BillingCustomer::toSnapshot(). */
    public static function snapshot(BillingCustomer $buyer): string
    {
        return json_encode($buyer->toSnapshot(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** A time with its offset, so PostgreSQL stores the instant whatever the zone of the value. */
    public static function time(DateTimeInterface $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }

    /** The reason a database refusal of an invoice write stands for, or null for any other failure. */
    public static function refusal(Throwable $e): ?string
    {
        $state = BillingRefusal::sqlState($e);
        if ($state === '23505') {
            return match (BillingRefusal::constraint($e)) {
                'einvoices_number_unique' => InvoiceRefused::NUMBER_TAKEN,
                'einvoices_one_replacement' => InvoiceRefused::ALREADY_REPLACED,
                default => null,
            };
        }
        if ($state !== '23514') {
            return null;
        }
        $line = strtok($e->getPrevious()?->getMessage() ?? $e->getMessage(), "\n") ?: '';

        return match (true) {
            str_contains($line, 'cannot be issued in the future') => InvoiceRefused::ISSUED_IN_FUTURE,
            str_contains($line, 'has been corrected once') => InvoiceRefused::ALREADY_CORRECTED,
            str_contains($line, 'is issued for good') => InvoiceRefused::ALREADY_ISSUED,
            str_contains($line, 'keeps its lookup code and link once given') => InvoiceRefused::LOOKUP_GIVEN,
            str_contains($line, 'only an issued invoice is replaced or adjusted') => InvoiceRefused::NOT_ISSUED,
            str_contains($line, 'adjust the invoice it adjusts') => InvoiceRefused::ADJUSTS_ADJUSTMENT,
            str_contains($line, 'has been replaced, adjust its replacement') => InvoiceRefused::REPLACED,
            str_contains($line, 'has an adjustment, adjust it again instead of replacing it') => InvoiceRefused::ADJUSTED,
            str_contains($line, 'would take its invoiced amount below zero') => InvoiceRefused::BELOW_ZERO,
            default => null,
        };
    }
}
