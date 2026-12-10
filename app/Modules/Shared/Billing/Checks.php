<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use InvalidArgumentException;

/**
 * The checks the billing values share, each the same rule the database holds on the column the value is
 * written to (migrations 2121–2123), so a value that passes here is never refused there for its shape.
 * A failed check throws InvalidArgumentException: a caller that builds a wrong value has a bug.
 *
 * @internal for the classes of this namespace
 */
final class Checks
{
    /** A ulid as the app writes it (Str::ulid(): Crockford base 32, upper case, 26 characters). */
    private const string ULID = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/';

    /** A checkout's order code, the one the customer writes in the transfer (billing_checkouts.code). */
    private const string ORDER_CODE = '/\A[A-Z0-9]{6,16}\z/';

    /** Printable ASCII, no space of any kind: one spelling per value (references, lookup codes, series). */
    private const string PRINTABLE_ASCII = '/\A[!-~]+\z/';

    /** Money in whole VND, never below zero (D5). */
    public static function money(int $vnd, string $what): void
    {
        if ($vnd < 0) {
            throw new InvalidArgumentException("{$what} is money and cannot be below zero, got {$vnd}.");
        }
    }

    /** Text with at least one character that is not a space, of at most $max characters. */
    public static function text(string $value, string $what, int $max): void
    {
        if (preg_match('/[^\s\p{Z}]/u', $value) !== 1) {
            throw new InvalidArgumentException("{$what} cannot be blank.");
        }
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException("{$what} is longer than {$max} characters.");
        }
    }

    public static function ulid(string $value, string $what): void
    {
        if (preg_match(self::ULID, $value) !== 1) {
            throw new InvalidArgumentException("{$what} is not a ulid: {$value}.");
        }
    }

    public static function orderCode(string $value, string $what): void
    {
        if (preg_match(self::ORDER_CODE, $value) !== 1) {
            throw new InvalidArgumentException("{$what} must be 6 to 16 capital letters or digits, got {$value}.");
        }
    }

    /** Printable ASCII of at most $max characters; with $upper, in capitals only. */
    public static function ascii(string $value, string $what, int $max, bool $upper = false): void
    {
        if (preg_match(self::PRINTABLE_ASCII, $value) !== 1 || strlen($value) > $max) {
            throw new InvalidArgumentException("{$what} must be 1 to {$max} printable ASCII characters with no space.");
        }
        if ($upper && strtoupper($value) !== $value) {
            throw new InvalidArgumentException("{$what} must be in capitals.");
        }
    }

    /** A link the customer or staff follow: https only, at most $max characters. */
    public static function https(string $value, string $what, int $max): void
    {
        if (! str_starts_with($value, 'https://') || strlen($value) > $max) {
            throw new InvalidArgumentException("{$what} must be an https link of at most {$max} characters.");
        }
    }

    /** The series of an e-invoice (ký hiệu): upper-case printable ASCII, at most 12 characters. */
    public static function series(string $value, string $what): void
    {
        self::ascii($value, $what, 12, upper: true);
    }

    /** The number of an e-invoice: 1 to 99 999 999. */
    public static function invoiceNumber(int $value, string $what): void
    {
        if ($value < 1 || $value > 99_999_999) {
            throw new InvalidArgumentException("{$what} must be 1 to 99 999 999, got {$value}.");
        }
    }

    /**
     * The lines of a bill and their tax per rate, checked against VatMath: at least one line, the tax lines
     * exactly those VatMath works out from the lines (in any order, one per tax code and rate).
     *
     * @param  list<CheckoutLine>  $lines
     * @param  list<VatLine>  $vat
     * @return array{net: int, vat: int, amount: int} the bill's totals
     */
    public static function billed(array $lines, array $vat): array
    {
        if ($lines === []) {
            throw new InvalidArgumentException('A bill has at least one line.');
        }

        $given = [];
        foreach ($vat as $line) {
            $key = $line->taxCode->value.'/'.$line->vatRateBp;
            if (isset($given[$key])) {
                throw new InvalidArgumentException("The tax lines name {$key} twice: one tax line per tax code and rate.");
            }
            $given[$key] = [$line->netVnd, $line->vatVnd];
        }
        $expected = [];
        foreach (VatMath::vatLines($lines) as $line) {
            $expected[$line->taxCode->value.'/'.$line->vatRateBp] = [$line->netVnd, $line->vatVnd];
        }
        ksort($given);
        ksort($expected);
        if ($given !== $expected) {
            throw new InvalidArgumentException('The tax lines are not the tax of the lines, worked out once per tax code and rate.');
        }

        return VatMath::totals($lines);
    }
}
