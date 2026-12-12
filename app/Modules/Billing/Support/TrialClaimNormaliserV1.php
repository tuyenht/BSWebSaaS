<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Tenancy\Support\ContactPhone;

/**
 * Normalisation version 1 of a trial claim: the person behind a value, so one person gets one trial.
 *
 *  - email: trimmed (Unicode spaces too), lower case, the domain in ASCII (an internationalised
 *    domain becomes its xn-- form, no trailing dot), a `+tag` dropped from the name part, and for
 *    Gmail alone (gmail.com and googlemail.com are one service) the dots of the name dropped and
 *    the domain written gmail.com. Other providers may read dots as part of the name, so theirs
 *    stay. Null when it is no valid address.
 *  - phone: E.164 (Tenancy\Support\ContactPhone::normalize; a number typed in its national form
 *    reads the home country from config/customers.php, so changing that on a running platform is
 *    a new version).
 *
 * The sign-up's own email rule (the identity form) must be this class, not a copy of it: two copies
 * would drift, and a claim written under one would be missed under the other.
 */
final class TrialClaimNormaliserV1 implements TrialClaimNormaliser
{
    /** Domains whose name part ignores dots (one Google service under two names). */
    private const array GMAIL = ['gmail.com', 'googlemail.com'];

    public function normalise(TrialClaimKind $kind, string $value): ?string
    {
        return match ($kind) {
            TrialClaimKind::Email => self::email($value),
            TrialClaimKind::Phone => ContactPhone::normalize($value),
        };
    }

    private static function email(string $typed): ?string
    {
        $typed = (string) preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $typed);
        $at = strrpos($typed, '@');
        if ($typed === '' || ! mb_check_encoding($typed, 'UTF-8') || $at === false) {
            return null;
        }

        $local = mb_strtolower(substr($typed, 0, $at));
        $domain = self::asciiDomain(substr($typed, $at + 1));
        if ($local === '' || $domain === null || filter_var($local.'@'.$domain, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $untagged = explode('+', $local, 2)[0];
        if ($untagged !== '') {
            $local = $untagged;
        }
        if (in_array($domain, self::GMAIL, true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return $local === '' ? null : $local.'@'.$domain;
    }

    /** A domain in lower-case ASCII (IDN → xn--), without a trailing dot; null when it is not one. */
    private static function asciiDomain(string $domain): ?string
    {
        $domain = rtrim(mb_strtolower(trim($domain)), '.');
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
