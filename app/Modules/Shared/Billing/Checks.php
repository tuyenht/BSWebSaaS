<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use InvalidArgumentException;

/**
 * The checks the billing values share: the shape the database holds on the column a value is written to
 * (migrations 2121–2123: its CHECK, type and length), so a value that passes here is not refused there for
 * its own shape. A few checks are stricter than the column and fail closed (a ulid's shape, a length in
 * bytes where the column counts characters, a no-break space counted as blank). Rules across rows are the
 * database's alone (a number or order code already taken, the adjustments of a checkout), and so is the
 * issue time against the database's clock at the moment it is written.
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

    /** The largest value of an `integer` column (a line's quantity). */
    public const int INT4_MAX = 2_147_483_647;

    /** Money in whole VND, never below zero (D5). */
    public static function money(int $vnd, string $what): void
    {
        if ($vnd < 0) {
            throw new InvalidArgumentException("{$what} is money and cannot be below zero, got {$vnd}.");
        }
    }

    /**
     * Text with at least one character that is not a space, no control character (PostgreSQL stores no
     * NUL, and jsonb writes each other one as six bytes), of at most $max characters.
     */
    public static function text(string $value, string $what, int $max): void
    {
        if (preg_match('/[^\s\p{Z}]/u', $value) !== 1) {
            throw new InvalidArgumentException("{$what} cannot be blank.");
        }
        if (preg_match('/\p{Cc}/u', $value) === 1) {
            throw new InvalidArgumentException("{$what} cannot hold a control character (a line break, a tab, NUL).");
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

    /** A link the customer or staff follow: https only, no control character, at most $max characters. */
    public static function https(string $value, string $what, int $max): void
    {
        if (! str_starts_with($value, 'https://') || strlen($value) > $max || preg_match('/\A\P{Cc}*\z/u', $value) !== 1) {
            throw new InvalidArgumentException("{$what} must be an https link of at most {$max} characters, with no control character.");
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
