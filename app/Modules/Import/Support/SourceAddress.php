<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Shared\Support\Cast;
use Normalizer;

/**
 * An address on an old website: as it was read (`url`), and the SHA-256 (hex) that says two spellings are
 * the same page (`key`, stored as import_items.source_key).
 *
 * The same page: with http or https, with or without «www.», the host in any case (and in letters or in
 * its xn-- form), with or without a trailing slash, an anchor or a tracking parameter, and with its
 * letters typed («giới-thiệu», «会社») or percent-encoded. Every other parameter counts: `?p=12` and
 * `?p=13` are two pages, and `hasQuery` says there is one. Only text is compared: no address is ever opened.
 */
final readonly class SourceAddress
{
    public const int MAX_LENGTH = 2048;

    /** Parameters that say where a visitor came from, never which page it is. */
    private const string TRACKING = '/\A(?:utm_[a-z0-9_]+|fbclid|gclid|gclsrc|dclid|gbraid|wbraid|msclkid|yclid|ttclid|twclid|srsltid|igshid|mc_cid|mc_eid|_ga|_gl|zarsrc)\z/i';

    private function __construct(
        public string $url,
        public string $key,
        public bool $hasQuery,
    ) {}

    /** Null when it is not a full http or https address with a host (or is too long, or not readable text). */
    public static function of(string $raw): ?self
    {
        $url = trim($raw);
        if (strlen($url) > self::MAX_LENGTH || ! self::readable($url)
            || preg_match('~\Ahttps?://([^/?#]*)([^?#]*)(?:\?([^#]*))?(?:#.*)?\z~isu', $url, $m) !== 1) {
            return null;
        }
        $port = '';
        $host = $m[1];
        if (preg_match('/\A(.*):(\d{0,5})\z/s', $host, $split) === 1) {
            $host = $split[1];
            $port = in_array((int) $split[2], [0, 80, 443], true) ? '' : ':'.(int) $split[2];
        }
        $host = self::host($host);
        if ($host === null) {
            return null;
        }

        $path = rtrim(self::plain($m[2], '/?#%'), '/');
        $query = [];
        foreach (explode('&', $m[3] ?? '') as $pair) {
            [$name, $value] = [...explode('=', str_replace('+', ' ', $pair), 2), ''];
            if ($name !== '' && preg_match(self::TRACKING, rawurldecode($name)) !== 1) {
                $query[] = self::plain($name, '&=+#%').'='.self::plain($value, '&=+#%');
            }
        }

        return new self($url, hash('sha256', $host.$port.$path.($query === [] ? '' : '?'.implode('&', $query))), $query !== []);
    }

    /**
     * The path (with its query and anchor) of a full or protocol-relative address on one of $hosts, «/» for
     * the home page; null for every other address, and for one with a user name or an unusual port.
     *
     * @param  list<string>  $hosts
     */
    public static function pathOn(string $url, array $hosts): ?string
    {
        if (preg_match('~\A(?:https?:)?//([^/?#\\\\]*+)([^?#]*+)((?:\?[^#]*+)?+(?:#.*)?+)\z~is', $url, $m) !== 1) {
            return null;
        }
        // no host name is that long, and reading one in letters outside ASCII takes time that grows faster than it
        $host = strlen($m[1]) > self::MAX_LENGTH ? null : self::host((string) preg_replace('/:(?:80|443)\z/', '', $m[1]));
        if ($host === null || ! in_array($host, array_map(self::host(...), $hosts), true)) {
            return null;
        }

        // «//name» and «/\name» would lead to another website
        return '/'.ltrim($m[2], '/\\').$m[3];
    }

    /** A host name in lower case, without «www.»; null when it is not one. */
    public static function host(string $raw): ?string
    {
        $host = rtrim(mb_strtolower(trim($raw)), '.');
        if (preg_match('/[^\x00-\x7F]/', $host) === 1) {
            // a longer one is no host name, and the time this takes grows with the square of its length
            $host = mb_strlen($host) <= 253 && function_exists('idn_to_ascii') ? (string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : '';
        }
        if (str_starts_with($host, 'www.') && substr_count($host, '.') > 1) {
            $host = substr($host, 4);
        }

        return strlen($host) <= 253 && preg_match('/\A[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?)*\z/', $host) === 1 ? $host : null;
    }

    /** Whether the text is UTF-8 without control characters (what the database can store and a person can read). */
    public static function readable(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8') && preg_match('/[\x00-\x1F\x7F]/', $text) !== 1;
    }

    /**
     * One spelling of a part of an address: what is percent-encoded and what is typed come out the same,
     * except the characters in $apart, which mean something else once encoded (`%2F` is not «/»).
     */
    private static function plain(string $part, string $apart): string
    {
        $typed = (string) preg_replace_callback('/%([0-9A-Fa-f]{2})|%/', static function (array $m) use ($apart): string {
            $byte = isset($m[1]) ? (string) hex2bin($m[1]) : '%';

            return str_contains($apart, $byte) ? rawurlencode($byte) : $byte;
        }, $part);
        // a letter with its mark typed as one character or as two (a Mac file name) is the same letter
        if (class_exists(Normalizer::class) && mb_check_encoding($typed, 'UTF-8')) {
            $typed = Cast::string(Normalizer::normalize($typed, Normalizer::FORM_C));
        }

        return (string) preg_replace_callback('~[^A-Za-z0-9\-._\~/%]~', static fn (array $m): string => rawurlencode($m[0]), $typed);
    }
}
