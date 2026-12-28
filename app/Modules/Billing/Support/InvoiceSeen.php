<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Shared\Support\Cast;

/**
 * What a person saw of an invoice when they started to type, so that nothing is written over what someone else saved
 * since. The screen takes the print of what it shows (details() or buyer()) and hands it back with what was typed; the
 * Action takes the print of the row it locked and refuses when the two differ (unchanged()). A print is a hash of the
 * values in a fixed order: the order or the spacing of the stored JSON does not count, and it holds no personal data in
 * plain form.
 */
final class InvoiceSeen
{
    /** What staff typed for an issued invoice, and whether it was corrected (which happens once, for good). */
    public static function details(string $series, int $number, ?string $lookupCode, ?string $lookupUrl, bool $corrected): string
    {
        return self::print([$series, $number, $lookupCode, $lookupUrl, $corrected]);
    }

    /** Who an invoice is made out to: its buyer snapshot, decoded. */
    public static function buyer(mixed $buyer): string
    {
        $kept = Cast::arr($buyer);

        return self::print(array_map(static fn (string $field): ?string => Cast::stringOrNull($kept[$field] ?? null), SaveBillingAccount::FIELDS));
    }

    /**
     * $seen: the print the caller's person saw; null: the caller asks for no check.
     *
     * @throws InvoiceRefused changed
     */
    public static function unchanged(?string $seen, string $now): void
    {
        if ($seen !== null && ! hash_equals($now, $seen)) {
            throw new InvoiceRefused(InvoiceRefused::CHANGED);
        }
    }

    /** @param  list<string|int|bool|null>  $values */
    private static function print(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
