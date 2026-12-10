<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use InvalidArgumentException;

/**
 * Value added tax on a bill, worked out exactly as the database checks it (billing-pricing-spec §13.1,
 * §13.4.9; the deferred totals guard of migration 2122, billing_checkout_totals_guard): the lines are
 * grouped by tax code and rate, each group's tax is (Σ net × rate_bp + 5000) div 10000 — half up, in whole
 * VND, once per group, never per line — and the bill's tax is the sum over the groups. The amount due is
 * net + tax. A 0 % `vat` group and an `exempt` group are two groups (both taxed 0).
 *
 * Integer VND throughout (D5); a figure too large for a 64-bit integer is refused, never rounded.
 */
final class VatMath
{
    /** The tax, in whole VND, on $netVnd before tax at $vatRateBp (basis points: 1000 = 10 %), half up. */
    public static function vatFor(int $netVnd, int $vatRateBp): int
    {
        Checks::money($netVnd, 'The amount before tax');
        if ($vatRateBp < 0 || $vatRateBp > TaxCode::MAX_RATE_BP) {
            throw new InvalidArgumentException("A tax rate is 0 to 2000 basis points, got {$vatRateBp}.");
        }
        if ($vatRateBp > 0 && $netVnd > intdiv(PHP_INT_MAX - 5000, $vatRateBp)) {
            throw new InvalidArgumentException("The amount {$netVnd} is too large to tax.");
        }

        return intdiv($netVnd * $vatRateBp + 5000, 10000);
    }

    /**
     * The tax of $lines, one line per (tax code, rate), in the order each first appears.
     *
     * @param  list<CheckoutLine>  $lines
     * @return list<VatLine>
     */
    public static function vatLines(array $lines): array
    {
        /** @var array<string, array{0: TaxCode, 1: int, 2: int}> $groups */
        $groups = [];
        foreach ($lines as $line) {
            $key = $line->taxCode->value.'/'.$line->vatRateBp;
            $groups[$key] = [$line->taxCode, $line->vatRateBp, self::add($groups[$key][2] ?? 0, $line->netVnd)];
        }

        $vat = [];
        foreach ($groups as [$taxCode, $rate, $net]) {
            $vat[] = new VatLine($taxCode, $rate, $net, self::vatFor($net, $rate));
        }

        return $vat;
    }

    /**
     * The totals of a bill of $lines: before tax, the tax (once per tax code and rate) and the amount due.
     *
     * @param  list<CheckoutLine>  $lines
     * @return array{net: int, vat: int, amount: int}
     */
    public static function totals(array $lines): array
    {
        $net = 0;
        $vat = 0;
        foreach (self::vatLines($lines) as $line) {
            $net = self::add($net, $line->netVnd);
            $vat = self::add($vat, $line->vatVnd);
        }

        return ['net' => $net, 'vat' => $vat, 'amount' => self::add($net, $vat)];
    }

    /** $a + $b for amounts of money (never below zero), refused when it does not fit a 64-bit integer. */
    private static function add(int $a, int $b): int
    {
        if ($b > PHP_INT_MAX - $a) {
            throw new InvalidArgumentException('The sum of these amounts is too large.');
        }

        return $a + $b;
    }
}
