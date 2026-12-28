<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;

/**
 * The company that sells: printed on every payment request (platform_settings, group `billing`, key `seller`), set
 * by `billing:seller`. While none is set there is no payment request to print. Every value is kept in one spelling:
 *
 *  - the company's name and its address as typed: format characters (zero-width…) dropped, each run of control
 *    characters or spaces one space, none at either end;
 *  - its tax code, of the shape a buyer's has (SaveBillingAccount::TAX_CODE), spaces typed in it dropped.
 */
final readonly class Seller
{
    public const string KEY = 'seller';

    /** The advisory lock every writer of the setting takes first (pg_advisory_xact_lock of its hash). */
    public const string LOCK = 'platform_settings:billing:seller';

    private function __construct(
        public string $name,
        public string $taxCode,
        public string $address,
    ) {}

    /**
     * The seller in its one spelling.
     *
     * @throws InvalidArgumentException naming the value that cannot be kept, in plain words
     */
    public static function tidy(string $name, string $taxCode, string $address): self
    {
        $name = self::text($name);
        if (preg_match('/[\p{L}\p{N}]/u', $name) !== 1 || mb_strlen($name) > SaveBillingAccount::NAME_MAX) {
            throw new InvalidArgumentException('The company name is 1 to '.SaveBillingAccount::NAME_MAX.' characters.');
        }

        $taxCode = self::replace('/[\s\p{Z}\p{Cc}\p{Cf}]+/u', '', $taxCode);
        if (preg_match(SaveBillingAccount::TAX_CODE, $taxCode) !== 1) {
            throw new InvalidArgumentException('The tax code is 10 digits, 10 digits and -3 for a branch, or 12 digits.');
        }

        $address = self::text($address);
        if (preg_match('/[\p{L}\p{N}]/u', $address) !== 1 || mb_strlen($address) > SaveBillingAccount::ADDRESS_MAX) {
            throw new InvalidArgumentException('The address is 1 to '.SaveBillingAccount::ADDRESS_MAX.' characters.');
        }

        return new self($name, $taxCode, $address);
    }

    /** The seller set now, or null when none is set or the stored one cannot be read (logged). */
    public static function current(): ?self
    {
        $stored = DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', self::KEY)->value('value');
        if ($stored === null) {
            return null;
        }

        try {
            $value = Cast::arr(is_string($stored) ? json_decode($stored, true, 4, JSON_THROW_ON_ERROR) : $stored);

            return self::tidy(
                Cast::string($value['name'] ?? null),
                Cast::string($value['tax_code'] ?? null),
                Cast::string($value['address'] ?? null),
            );
        } catch (InvalidArgumentException|JsonException $e) {
            Log::warning('The stored seller cannot be read: no payment request can be printed until it is set again.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** Whether a value is stored at all: with no current() beside it, one that cannot be read. */
    public static function isStored(): bool
    {
        return DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', self::KEY)->exists();
    }

    /**
     * Keeps this seller as the one set, in one transaction with its line of the Audit log (the old and the new
     * values, and who changed it: $actorLabel names a writer with no signed-in user, `console` from the command).
     * Writers queue on one advisory lock taken before the setting is read, so the second one's Audit line shows the
     * value the first one wrote, also while no row exists yet. Returns false when it was already the one set
     * (nothing written).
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
            Audit::recordOrFail('billing.seller.set', [
                'site_id' => null,
                'actor_label' => $actorLabel,    // null: the signed-in user's own label (AuditService)
                'meta' => ['before' => $before, 'after' => $after],
            ]);

            return true;
        });
    }

    /** @return array{name: string, tax_code: string, address: string} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'tax_code' => $this->taxCode, 'address' => $this->address];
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

    private static function text(string $value): string
    {
        return trim(self::replace('/[\p{Cc}\s\p{Z}]+/u', ' ', self::replace('/\p{Cf}+/u', '', $value)));
    }

    private static function replace(string $pattern, string $replacement, string $value): string
    {
        return preg_replace($pattern, $replacement, $value) ?? throw new InvalidArgumentException('The value is not UTF-8 text.');
    }
}
