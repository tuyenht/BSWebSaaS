<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

/**
 * The one check every link taken from site settings passes before it reaches an href: a web link
 * (http/https with a host) or a site-relative path, nothing else. A path that starts with `//` or
 * `/\` is a link to another host in every browser, so it is refused like `javascript:` or `data:`.
 * Phone and email links are built from a validated value, never passed through.
 */
final class SafeLink
{
    /** Longest link accepted; anything longer is not a hand-entered link. */
    public const int MAX_LENGTH = 2048;

    /**
     * The link when it is safe to print, else null.
     *
     * @param  list<string>  $hosts  when not empty, an absolute link must be on one of these hosts (or a subdomain)
     */
    public static function href(mixed $url, array $hosts = []): ?string
    {
        if (! is_string($url)) {
            return null;
        }
        $url = trim($url);
        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\s\x00-\x1F\x7F\\\\]/', $url) === 1) {
            return null;
        }

        if (str_starts_with($url, '/')) {
            return str_starts_with($url, '//') ? null : $url;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        return $hosts === [] || self::onHost($host, $hosts) ? $url : null;
    }

    /**
     * A web address and nothing else (http or https, with a host), for a link taken from the settings
     * that leads off the page it is printed on; null for anything else: blank, `javascript:`, no
     * scheme, a path.
     */
    public static function web(mixed $url): ?string
    {
        $href = self::href($url);

        return $href === null || str_starts_with($href, '/') ? null : $href;
    }

    /**
     * A path on this site and nothing else: one leading `/` not followed by `/` or `\`, no `://`
     * inside, no backslash, whitespace or control character anywhere — so a browser can never read
     * it as another host. Unlike href() it trims nothing: the value must already be exact.
     */
    public static function isSitePath(mixed $path): bool
    {
        return is_string($path)
            && strlen($path) <= self::MAX_LENGTH
            && ! str_contains($path, '://')
            && preg_match('/\A\/(?![\/\\\\])[^\s\p{C}\p{Z}\\\\]*\z/u', $path) === 1;
    }

    /**
     * An address on another website that a visitor may be sent to, in the one form it is stored and
     * followed in; null when it is not one. Strict on purpose — a redirect row must never become a
     * way to dress up a link:
     *  - `https://` and a host name, nothing before it: no `user@`, no `//host`, no other scheme;
     *  - the host is plain ASCII letters, digits and hyphens in dot-separated labels with a letter
     *    TLD: no IP address, no port, no single-label name (`localhost`), no punycode label
     *    (`xn--…`) and no non-ASCII letter, so a look-alike domain cannot be entered;
     *  - after the host only `/`, `?` or `#` and visible ASCII: no space, control character or
     *    backslash anywhere.
     * Only the scheme and the host are lower-cased (and outer spaces trimmed); the rest is kept.
     */
    public static function externalHttps(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }
        $url = trim($url);
        if (strlen($url) > self::MAX_LENGTH || preg_match('~\A(https)://([^/?#]+)((?:[/?#].*)?)\z~is', $url, $m) !== 1) {
            return null;
        }
        $host = strtolower($m[2]);
        $rest = $m[3];
        if (strlen($host) > 253 || preg_match('~\A(?:(?!xn--)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?!xn--)[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z~', $host) !== 1) {
            return null;
        }
        if ($rest !== '' && preg_match('~\A[\x21-\x5B\x5D-\x7E]*\z~', $rest) !== 1) {
            return null;
        }
        $clean = 'https://'.$host.$rest;
        $parts = parse_url($clean);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $host
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        return $clean;
    }

    /** Whether $url is, exactly, an address externalHttps() gives: the check before one is followed. */
    public static function isExternalHttps(mixed $url): bool
    {
        return is_string($url) && $url !== '' && self::externalHttps($url) === $url;
    }

    /** A tel: link from the digits (and a leading +) of a phone number; null when none are left. */
    public static function tel(mixed $phone): ?string
    {
        if (! is_string($phone)) {
            return null;
        }
        // "+84 (0)90…": the bracketed trunk 0 is not dialled after a country code (kept without one)
        $phone = (string) preg_replace('/^(\s*\+\d{1,3})\s*\(\s*0\s*\)/', '$1', $phone);
        $digits = (string) preg_replace('/[^\d+]/', '', $phone);
        $digits = ($digits !== '' && $digits[0] === '+' ? '+' : '').str_replace('+', '', $digits);

        return preg_match('/^\+?\d{3,20}$/', $digits) === 1 ? 'tel:'.$digits : null;
    }

    /**
     * A mailto: link for a valid email address, else null. The part before the `@` holds only
     * letters, digits and `. _ + -`: FILTER_VALIDATE_EMAIL also lets `?`, `&` and `%` through there,
     * and in a mailto: link those start or smuggle extra header fields (`x?cc=…`, `x%0D%0Abcc=…`).
     */
    public static function mailto(mixed $email): ?string
    {
        if (! is_string($email)) {
            return null;
        }
        $email = trim($email);

        return preg_match('/\A[A-Za-z0-9._+-]+@[^@]+\z/', $email) === 1 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? 'mailto:'.$email : null;
    }

    /**
     * A plain address as older content stored it, printed as it is when it cannot run script or
     * leave for another host: any relative path (`lien-he`, `/lien-he`), `www.…`, `#anchor` or
     * scheme (`sms:`, `zalo:`…) except javascript:, data: and vbscript:; never a protocol-relative
     * `//host` (or any mix of two leading slashes and backslashes), never a control or format
     * character (a browser drops those from inside a scheme, which is how `java\nscript:` works).
     */
    public static function plain(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }
        $url = trim($url);
        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\p{Cc}\p{Cf}]/u', $url) !== 0
            || preg_match('~\A[/\\\\]{2}~', $url) === 1) {
            return null;
        }
        $lower = strtolower($url);
        foreach (['javascript:', 'data:', 'vbscript:'] as $scheme) {
            if (str_starts_with($lower, $scheme)) {
                return null;
            }
        }

        return $url;
    }

    /**
     * @param  list<string>  $hosts
     */
    private static function onHost(string $host, array $hosts): bool
    {
        foreach ($hosts as $allowed) {
            $allowed = strtolower(trim($allowed));
            if ($allowed !== '' && ($host === $allowed || str_ends_with($host, '.'.$allowed))) {
                return true;
            }
        }

        return false;
    }
}
