<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Gateways\VietQrPayload;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use LogicException;

/**
 * The bank account that receives the transfers of gateway `self` (platform_settings, group `billing`,
 * key `transfer_account`), until a «Cài đặt thanh toán» screen is drawn: set by `billing:transfer-account`.
 * Not a secret: it is printed on every payment request. Every value is kept in one spelling:
 *
 *  - the bank BIN: 6 digits (VietQR's beneficiary bank);
 *  - the account number: capital letters and digits, at most 19, spaces typed between groups dropped;
 *  - the account holder's name as typed (it is shown beside the QR, not carried in it): format characters
 *    (zero-width…) dropped, each run of control characters or spaces one space, none at either end;
 *  - an optional prefix of the transfer content: 1 to 8 capital letters or digits, written before the
 *    order code with one space, so the longest content (8 + 1 + a 16-character code) fits VietQR's 25.
 */
final readonly class TransferAccount
{
    public const string KEY = 'transfer_account';

    /** The advisory lock every writer of the setting takes first (pg_advisory_xact_lock of its hash). */
    public const string LOCK = 'platform_settings:billing:transfer_account';

    public const int PREFIX_MAX = 8;

    /** The longest order code (billing_checkouts.code). */
    private const int CODE_MAX = 16;

    private const int NAME_MAX = 255;

    private function __construct(
        public string $bankBin,
        public string $accountNumber,
        public string $accountName,
        public ?string $contentPrefix,
    ) {}

    /**
     * The account in its one spelling.
     *
     * @throws InvalidArgumentException naming the value that cannot be kept, in plain words
     */
    public static function tidy(string $bankBin, string $accountNumber, string $accountName, ?string $contentPrefix = null): self
    {
        $bin = self::trim($bankBin);
        if (preg_match('/\A[0-9]{6}\z/', $bin) !== 1) {
            throw new InvalidArgumentException('The bank BIN is 6 digits (970436, for example).');
        }

        $number = strtoupper(self::replace('/[\s\p{Z}\p{Cc}\p{Cf}]+/u', '', $accountNumber));
        if (preg_match('/\A[0-9A-Z]{1,19}\z/', $number) !== 1) {
            throw new InvalidArgumentException('The account number is 1 to 19 letters or digits.');
        }

        $name = self::trim(self::replace('/[\p{Cc}\s\p{Z}]+/u', ' ', self::replace('/\p{Cf}+/u', '', $accountName)));
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            throw new InvalidArgumentException('The account name is 1 to 255 characters.');
        }

        $prefix = $contentPrefix === null ? '' : strtoupper(self::trim($contentPrefix));
        if ($prefix !== '' && preg_match('/\A[0-9A-Z]{1,'.self::PREFIX_MAX.'}\z/', $prefix) !== 1) {
            throw new InvalidArgumentException('The transfer content prefix is 1 to 8 capital letters or digits.');
        }

        return new self($bin, $number, $name, $prefix === '' ? null : $prefix);
    }

    /** The account set now, or null when none is set or the stored one cannot be read (logged). */
    public static function current(): ?self
    {
        return self::read(DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', self::KEY)->value('value'));
    }

    /** Whether a value is stored at all: with no current() beside it, one that cannot be read. */
    public static function isStored(): bool
    {
        return DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', self::KEY)->exists();
    }

    /** The account a stored value holds, for a reader that already has the row; null as current(). */
    public static function read(mixed $stored): ?self
    {
        if ($stored === null) {
            return null;
        }

        try {
            $value = Cast::arr(is_string($stored) ? json_decode($stored, true, 4, JSON_THROW_ON_ERROR) : $stored);
            $prefix = $value['content_prefix'] ?? null;

            return self::tidy(
                Cast::string($value['bank_bin'] ?? null),
                Cast::string($value['account_number'] ?? null),
                Cast::string($value['account_name'] ?? null),
                is_string($prefix) ? $prefix : null,
            );
        } catch (InvalidArgumentException|JsonException $e) {
            Log::warning('The stored transfer account cannot be read: checkouts by transfer are refused until it is set again.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Keeps this account as the one set, in one transaction with its line of the Audit log (the old and
     * the new values, and who changed it: $actorLabel names a writer with no signed-in user, `console` from
     * the command). Writers queue on one advisory lock taken before the setting is read, so two writers
     * queue even while no row exists yet (a row lock would lock nothing then) and the second one's Audit
     * line shows the value the first one wrote. Returns false when it was already the one set (nothing written).
     */
    public function save(?string $actorLabel = null): bool
    {
        return DB::transaction(function () use ($actorLabel): bool {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK]);
            // the row lock too, against a writer of platform_settings that does not take the advisory lock
            $stored = DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', self::KEY)->lockForUpdate()->value('value');
            $before = self::decoded($stored);
            $after = $this->toArray();
            ksort($after);
            if ($before === $after) {    // jsonb keeps its keys in its own order: both sorted, compared strictly
                return false;
            }

            DB::table('platform_settings')->upsert(
                [['group_name' => CatalogSettings::GROUP, 'key' => self::KEY, 'value' => json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]],
                ['group_name', 'key'],
                ['value', 'updated_at'],
            );
            Audit::recordOrFail('billing.transfer_account.set', [
                'site_id' => null,
                'actor_label' => $actorLabel,    // null: the signed-in user's own label (AuditService)
                'meta' => ['before' => $before, 'after' => $after],
            ]);

            return true;
        });
    }

    /** The transfer content of the checkout with this order code: the prefix, a space, the code; or the code. */
    public function contentFor(string $orderCode): string
    {
        if (strlen($orderCode) > self::CODE_MAX) {
            throw new LogicException("An order code has at most 16 characters, got {$orderCode}.");
        }
        $content = $this->contentPrefix === null ? $orderCode : $this->contentPrefix.' '.$orderCode;
        if (strlen($content) > VietQrPayload::PURPOSE_MAX) {
            throw new LogicException("The transfer content «{$content}» is longer than VietQR's 25 characters.");
        }

        return $content;
    }

    /** @return array{bank_bin: string, account_number: string, account_name: string, content_prefix: string|null} */
    public function toArray(): array
    {
        return [
            'bank_bin' => $this->bankBin,
            'account_number' => $this->accountNumber,
            'account_name' => $this->accountName,
            'content_prefix' => $this->contentPrefix,
        ];
    }

    /** @return array<string, mixed>|null the stored value, keys sorted, for the Audit log (null when none or unreadable) */
    private static function decoded(mixed $stored): ?array
    {
        $value = is_string($stored) ? json_decode($stored, true) : null;
        if (! is_array($value)) {
            return null;
        }
        $value = Cast::arr($value);
        ksort($value);

        return $value;
    }

    private static function trim(string $value): string
    {
        return self::replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value);
    }

    private static function replace(string $pattern, string $replacement, string $value): string
    {
        $result = preg_replace($pattern, $replacement, $value);
        if ($result === null) {
            throw new InvalidArgumentException('The value is not UTF-8 text.');
        }

        return $result;
    }
}
