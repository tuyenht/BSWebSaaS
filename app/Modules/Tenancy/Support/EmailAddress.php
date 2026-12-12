<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

/**
 * The two forms of an email typed at sign-up.
 *
 *  - normalize(): the address itself, as mail is sent to it and the account keeps it: trimmed, lower
 *    case, its domain in ASCII (an internationalised domain such as «bảosơn.vn» becomes its
 *    xn-- form). Null when it is no valid address, and null too when the name part is not a plain
 *    dot-atom (letters, digits and the usual symbols, single dots between them): a quoted name such
 *    as «"an"@gmail.com» or «"an+x"@gmail.com» reaches the same inbox as an@gmail.com, but no
 *    folding below would see that, so one inbox could pass as any number of people.
 *  - identity(): the person behind the address, for "one sign-up, one trial per person" and the
 *    sign-up limits: as normalize(), with a `+tag` dropped from the name part (an@x.vn and
 *    an+2@x.vn are one inbox) and the dots left at its end by that dropped (john.+x@x.vn is
 *    john@x.vn), and, for Gmail only (gmail.com, googlemail.com, which are one service), the dots in
 *    the name dropped and the domain written gmail.com. Other providers may treat dots as part of
 *    the name, so theirs are kept. What it returns is itself a valid address whose identity is
 *    itself, so an identity passed back in is unchanged; anything that would not be is null.
 *
 * In the base module (Tenancy) because two modules need the one rule: the sign-up (its limits) and
 * Billing's trial claims (Billing\Support\TrialClaimNormaliserV1), whose stored claims a second copy
 * of the rule would drift away from.
 */
final class EmailAddress
{
    /** Domains whose name part ignores dots (one Google service under two names). */
    private const array GMAIL = ['gmail.com', 'googlemail.com'];

    /** A plain dot-atom name part (RFC 5322 atext, single dots between): no quotes, no backslash. */
    private const string DOT_ATOM = '/\A[a-z0-9!#$%&\'*+\/=?^_`{|}~-]+(?:\.[a-z0-9!#$%&\'*+\/=?^_`{|}~-]+)*\z/';

    public static function normalize(string $typed): ?string
    {
        // a pasted address may carry no-break or other Unicode spaces around it
        $typed = trim((string) preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $typed));
        if ($typed === '' || ! mb_check_encoding($typed, 'UTF-8')) {
            return null;
        }

        $at = strrpos($typed, '@');
        if ($at === false) {
            return null;
        }
        $local = mb_strtolower(substr($typed, 0, $at));
        $domain = self::asciiDomain(substr($typed, $at + 1));
        if ($domain === null || preg_match(self::DOT_ATOM, $local) !== 1) {
            return null;
        }

        $address = $local.'@'.$domain;

        return filter_var($address, FILTER_VALIDATE_EMAIL) === false ? null : $address;
    }

    public static function identity(string $typed): ?string
    {
        $address = self::normalize($typed);
        if ($address === null) {
            return null;
        }

        [$local, $domain] = explode('@', $address, 2);
        // a tag goes with the dots before it: john.+x is john, never «john.», which is no address
        $untagged = rtrim(explode('+', $local, 2)[0], '.');
        if ($untagged !== '') {
            $local = $untagged;
        }

        if (in_array($domain, self::GMAIL, true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        $identity = $local.'@'.$domain;

        // what the sign-up and the trial claims store must come back unchanged when it is read again
        return $local !== '' && self::normalize($identity) === $identity ? $identity : null;
    }

    /** The address's domain in ASCII, or null when the address is not valid. */
    public static function domain(string $typed): ?string
    {
        $address = self::normalize($typed);

        return $address === null ? null : explode('@', $address, 2)[1];
    }

    /** A domain in lower-case ASCII (IDN → xn--), without a trailing dot; null when it is not one. */
    public static function asciiDomain(string $domain): ?string
    {
        $domain = rtrim(mb_strtolower(trim($domain)), '.');
        if ($domain === '') {
            return null;
        }

        if (preg_match('/[^\x20-\x7e]/', $domain) === 1) {
            $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) {
                return null;
            }
            $domain = strtolower($ascii);
        }

        return preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}\z/', $domain) === 1 ? $domain : null;
    }
}
