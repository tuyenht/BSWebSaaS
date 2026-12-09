<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

/**
 * The address a website's leads are sent to («Gửi khách liên hệ sang phần mềm khác», board
 * c-integrations-panel): the rules it must meet when it is saved, and which resolved IP addresses
 * a send may reach.
 *
 * When saved (problem()):
 *  - the board's rules: it starts with https:// (any case), and is not a javascript:, data: or
 *    vbscript: link;
 *  - one line of printable ASCII, at most MAX bytes;
 *  - the part after https:// up to the first «/», «?» or «#» is exactly a host name and an optional
 *    port: no «user:pass@», no backslash, nothing a URL parser could read as another host;
 *  - the port is https's own, 443, left out or written as «:443»: any other port is refused, so a
 *    website cannot use «Gửi sự kiện thử» to learn which services answer on a host's other ports;
 *  - the host is a domain name (at least two labels, a letter top-level domain) with no dot at its
 *    end, never an IP address written out (dotted, decimal or hex) and never a name that only means a
 *    private network (localhost, *.local, *.internal…).
 *
 * When sent (publicIp()): every address the host resolves to must be public unicast. Refused:
 * IPv4 0/8, 10/8, 100.64/10, 127/8, 169.254/16 (169.254.169.254, the cloud metadata address, among
 * them), 172.16/12, 192.0.0/24, 192.0.2/24, 192.88.99/24, 192.168/16, 198.18/15, 198.51.100/24,
 * 203.0.113/24, multicast 224/4 and reserved 240/4; IPv6 anything outside global unicast 2000::/3
 * (so ::1, ::ffff:0:0/96 IPv4-mapped, 64:ff9b::/96 NAT64, fc00::/7 ULA, fe80::/10 link-local and
 * ff00::/8 multicast), and inside it 2001::/23 (Teredo and other protocol ranges), 2001:db8::/32,
 * 2002::/16 (6to4, which embeds an IPv4 address) and 3fff::/20.
 */
final class WebhookAddress
{
    /** The longest address kept, in bytes. */
    public const int MAX = 2048;

    /** The one port a webhook address may name: https's own. */
    public const int PORT = 443;

    /** Names that only ever mean a machine on a private network, as a whole host or its last labels. */
    private const array PRIVATE_NAMES = ['localhost', 'local', 'localdomain', 'internal', 'intranet', 'lan', 'home.arpa', 'corp', 'private'];

    private const array BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '169.254.169.254/32', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    private const string GLOBAL_V6 = '2000::/3';

    private const array BLOCKED_V6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    /**
     * What is wrong with $url (already trimmed) as a webhook address, or null when it may be saved.
     *
     * @return 'format'|'userinfo'|'long'|'port'|'dot'|'ip'|'private'|null
     */
    public static function problem(#[\SensitiveParameter] string $url): ?string
    {
        if ($url === '') {
            return 'format';
        }
        if (strlen($url) > self::MAX) {
            return 'long';
        }
        // the board's badUrl(): a script or data link, even with blanks or control characters inside
        $squashed = strtolower((string) preg_replace('/[\s\x00-\x1f]+/', '', $url));
        if (str_starts_with($squashed, 'javascript:') || str_starts_with($squashed, 'data:') || str_starts_with($squashed, 'vbscript:')) {
            return 'format';
        }
        // the board's pattern, then one line of printable ASCII with no backslash
        if (preg_match('/^https:\/\/.+/i', $url) !== 1 || preg_match('/[^\x21-\x7e]|\\\\/', $url) === 1) {
            return 'format';
        }

        $authority = (string) preg_replace('/[\/?#].*\z/s', '', substr($url, strlen('https://')));
        if (str_contains($authority, '@')) {
            return 'userinfo';
        }
        if (str_starts_with($authority, '[')) {
            return 'ip';   // an IPv6 address written out
        }
        if (preg_match('/\A([^:]+)(?::(\d{1,5}))?\z/', $authority, $m) !== 1) {
            return 'format';
        }
        if (isset($m[2]) && (int) $m[2] !== self::PORT) {
            return 'port';
        }
        if (str_ends_with($m[1], '.')) {
            return 'dot';  // «h.example.com.» names the same host, but the connection's pin is made for the name without it
        }
        $host = strtolower($m[1]);
        $parsed = parse_url($url);
        // the parser the framework uses must read the same host and no credentials
        if (! is_array($parsed) || strtolower(rtrim((string) ($parsed['host'] ?? ''), '.')) !== $host || isset($parsed['user']) || isset($parsed['pass'])) {
            return 'format';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false || preg_match('/(?:\A|\.)(?:\d+|0x[0-9a-f]*)\z/', $host) === 1) {
            return 'ip';   // dotted, or a last label a resolver could read as a number (2130706433, 0x7f.1)
        }
        foreach (self::PRIVATE_NAMES as $name) {
            if ($host === $name || str_ends_with($host, '.'.$name)) {
                return 'private';
            }
        }
        $labels = explode('.', $host);
        if (count($labels) < 2) {
            return 'private';  // a bare machine name (http://crm/) only resolves on a private network
        }
        if (strlen($host) > 253 || preg_match('/\A(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})\z/', (string) end($labels)) !== 1) {
            return 'format';
        }
        foreach ($labels as $label) {
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $label) !== 1) {
                return 'format';
            }
        }

        return null;
    }

    /** The host of a saved address (lower case, no trailing dot): the one part of it that may be logged. */
    public static function host(#[\SensitiveParameter] string $url): string
    {
        return strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));
    }

    /** The port a saved address names (PORT when it names none); a send refuses any other. */
    public static function port(#[\SensitiveParameter] string $url): int
    {
        $port = parse_url($url, PHP_URL_PORT);

        return is_int($port) ? $port : 443;
    }

    /** Whether a send may connect to $ip: a public unicast address (see the class docblock). */
    public static function publicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            foreach (self::BLOCKED_V4 as $range) {
                if (self::inRange($ip, $range)) {
                    return false;
                }
            }

            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false || ! self::inRange($ip, self::GLOBAL_V6)) {
            return false;
        }
        foreach (self::BLOCKED_V6 as $range) {
            if (self::inRange($ip, $range)) {
                return false;
            }
        }

        return true;
    }

    /** Whether $ip lies in $cidr (both of the same family). */
    private static function inRange(string $ip, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $address = inet_pton($ip);
        $base = inet_pton($network);
        if ($address === false || $base === false || strlen($address) !== strlen($base)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (strncmp($address, $base, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($base[$bytes]) & $mask);
    }
}
