<?php

declare(strict_types=1);

namespace App\Modules\Shared\Http;

use Closure;
use ErrorException;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The SSRF choke point for every request the APP makes to an address it does not own (an image
 * link an admin pasted, a site's own public address for the SEO check, a domain whose certificate is
 * asked for). Every hop is validated:
 * http(s) only, no private/reserved IPs (literal or DNS-resolved, IPv6 with an IPv4 inside
 * included), the connection made only to the verified IP (PinnedTransport), redirects followed by
 * hand and re-validated, the whole call held to one time and one size, body included. Answers of
 * any status come back; what a status means is the caller's business.
 *
 * NOT final on purpose, and the resolver is a constructor argument: tests drive the guard (a
 * hostname resolving to a private address, or a public one Http::fake then answers) without real
 * DNS — DNS is resolved before Http is called, so Http::fake alone cannot stand in for it.
 */
class SafeHttp
{
    public const int MAX_REDIRECTS = 3;

    /** The most of a body that is taken when the caller names no limit. */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    /**
     * @param  (Closure(string): list<string>)|null  $resolver  every A/AAAA answer for a host; real DNS when null
     */
    public function __construct(private readonly ?Closure $resolver = null) {}

    /**
     * GET with manual redirect handling — every hop re-passes the gate. `$sameHost` refuses a
     * redirect to any other host, to another port, or from https down to http; http → https on the
     * same host (each on its default port) is fine.
     *
     * Time and size hold for the whole call: `$budget` (`$timeout` when null) covers every hop and
     * the body, in seconds, and no hop takes longer than `$timeout`. A name lookup counts too but
     * cannot be cut short: a slow one ends the call as soon as it returns. The body is taken up to
     * `$maxBytes`, counted unpacked; read it with readUpTo() and the same limit. With 0 only the
     * status and headers are waited for.
     *
     * `$plain` holds every hop to an ordinary public address: the default port of its scheme, and no user
     * name or password in it.
     *
     * @param  array<string, string>  $headers
     * @return array{response: Response, url: string} the final answer and its address
     *
     * @throws SafeHttpException
     */
    public function get(string $url, array $headers = [], float $timeout = 10, float $connectTimeout = 5, bool $sameHost = false, ?float $budget = null, int $maxBytes = self::MAX_BYTES, bool $plain = false): array
    {
        $started = hrtime(true);

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if ($plain) {
                self::assertPlain($url);
            }

            // Resolved and checked ONCE per hop; the connection then goes to that answer alone.
            $conn = $this->safeConnection($url);

            // cURL counts whole milliseconds and takes 0 for "no limit"
            $left = min($timeout, ($budget ?? $timeout) - (hrtime(true) - $started) / 1e9);
            if ($left < 0.001) {
                throw new SafeHttpException('fetch_unreachable');
            }

            $response = $this->send($conn, $url, $headers, $left, min($connectTimeout, $left), $maxBytes);

            if ($response->redirect()) {
                $location = (string) $response->header('Location');
                self::discard($response);
                if ($location === '') {
                    throw new SafeHttpException('redirect_invalid');
                }
                $next = self::absolutize($location, $url);
                if ($sameHost) {
                    self::assertSameOrigin(self::origin($url), self::origin($next));
                }
                $url = $next;

                continue;
            }

            return ['response' => $response, 'url' => $url];
        }

        throw new SafeHttpException('too_many_redirects');
    }

    /**
     * The status of the one answer the address itself gives: a redirect is an answer and is not
     * followed, and no body is taken. For a caller that wants to know whether the address answers at
     * all, its certificate verified. `$timeout` seconds hold the connection and the answer together; the
     * name lookup before them is not counted.
     *
     * @throws SafeHttpException
     */
    public function status(string $url, float $timeout = 10): int
    {
        $response = $this->send($this->safeConnection($url), $url, [], $timeout, $timeout, 0);
        self::discard($response);

        return $response->status();
    }

    /**
     * The body up to `$cap` bytes and whether more was left. `$cap` is at most the `$maxBytes` the
     * answer was asked with: past it the rest was never taken.
     *
     * @return array{0: string, 1: bool}
     */
    public static function readUpTo(Response $response, int $cap): array
    {
        $body = $response->toPsrResponse()->getBody();

        $bytes = '';
        while (! $body->eof()) {
            $bytes .= $body->read(65536);
            if (strlen($bytes) > $cap) {
                $body->close();

                return [substr($bytes, 0, $cap), true];
            }
        }

        return [$bytes, false];
    }

    /** Drop an answer's body unread (only its status and headers were wanted). */
    public static function discard(Response $response): void
    {
        $response->toPsrResponse()->getBody()->close();
    }

    /**
     * Every A/AAAA answer for the host from real DNS, the A ones first; none when the lookup fails.
     * The two are asked for one after the other: a name server that fails for one of them leaves the
     * other's answers standing. The host is asked for as a full name (its closing dot), so the
     * machine's search list adds no further wait when a name server stays silent.
     *
     * @param  (Closure(string, int): (list<array<string, mixed>>|false))|null  $query  dns_get_record when null
     * @return list<string>
     */
    public static function lookup(string $host, ?Closure $query = null): array
    {
        $query ??= dns_get_record(...);
        $name = rtrim($host, '.').'.';

        $ips = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            try {
                $records = $query($name, $type) ?: [];
            } catch (ErrorException) {
                continue;    // a DNS fault arrives as a PHP warning
            }
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }
        }

        return $ips;
    }

    /**
     * Every A/AAAA answer for the host. Protected (and the resolver injectable) so tests can drive
     * the guard without touching real DNS.
     *
     * @return list<string>
     */
    protected function resolveHostIps(string $host): array
    {
        return $this->resolver !== null ? ($this->resolver)($host) : self::lookup($host);
    }

    /**
     * One request to an address that passed safeConnection(), and to that address alone.
     *
     * @param  array{port: int, ip: string}  $conn
     * @param  array<string, string>  $headers
     */
    private function send(array $conn, string $url, array $headers, float $timeout, float $connectTimeout, int $maxBytes): Response
    {
        try {
            return Http::setHandler(new PinnedTransport($conn['ip'], $conn['port'], $maxBytes))
                ->withOptions(['allow_redirects' => false])
                ->timeout($timeout)->connectTimeout($connectTimeout)
                ->withHeaders($headers)
                ->get($url);
        } catch (HttpClientException $e) {
            // A timeout, a refused connection or an answer cut short is the address's problem,
            // not a server error.
            throw new SafeHttpException('fetch_unreachable', previous: $e);
        } catch (MalformedUriException $e) {
            throw new SafeHttpException('url_invalid', previous: $e);    // an address no request can be written for
        }
    }

    /**
     * Validate http(s) + host, resolve to a single publicly-routable IP, and return the exact
     * (port, ip) the request must be pinned to. EVERY resolved address is checked — a
     * hostname that resolves to even one private IP is rejected — and the pinned IP is one of
     * those verified answers. A host is either a plain IP literal or a name: number-like
     * spellings of an address are refused outright.
     *
     * @return array{port: int, ip: string}
     */
    private function safeConnection(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        $port = is_int($parts['port'] ?? null) ? $parts['port'] : ($scheme === 'https' ? 443 : 80);

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new SafeHttpException('url_invalid');
        }

        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $this->assertPublicIp($literal);

            return ['port' => $port, 'ip' => $literal];
        }

        // A host whose last label is a number (0x7f.0.0.1, 2130706433, 127.1, 0177.0.0.1) is another
        // spelling of an IPv4 address. No real hostname ends that way, so it is refused here rather
        // than left to DNS: a resolver that answered for such a name (a wildcard search domain)
        // would be vouching for loopback.
        if (preg_match('/(^|\.)(\d+|0x[0-9a-f]*)\.?$/i', $host) === 1) {
            throw new SafeHttpException('url_invalid');
        }

        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            throw new SafeHttpException('host_unresolvable');
        }
        foreach ($ips as $ip) {
            $this->assertPublicIp($ip);
        }

        return ['port' => $port, 'ip' => $ips[0]];
    }

    private function assertPublicIp(string $ip): void
    {
        if (! $this->allowsIp($ip)) {
            throw new SafeHttpException('private_address');
        }
    }

    /** Whether a request may go to the address. Protected so tests can serve from this machine. */
    protected function allowsIp(string $ip): bool
    {
        return self::isPublicIp($ip);
    }

    /** Whether a connection to the address stays on the public internet. */
    public static function isPublicIp(string $ip): bool
    {
        // An IPv6 address can carry an IPv4 one inside it — IPv4-mapped/compatible
        // (::ffff:169.254.169.254, ::a.b.c.d), SIIT (::ffff:0:a.b.c.d) or NAT64 (64:ff9b::a.b.c.d,
        // local-use 64:ff9b:1::/48) — and so smuggle a private IPv4 past an IPv6-only check:
        // validate the embedded IPv4 too.
        if (str_contains($ip, ':')) {
            $packed = @inet_pton($ip);
            if ($packed !== false && strlen($packed) === 16) {
                if (str_starts_with($packed, str_repeat("\x00", 10)."\xff\xff")
                    || str_starts_with($packed, str_repeat("\x00", 12))
                    || str_starts_with($packed, str_repeat("\x00", 8)."\xff\xff\x00\x00")
                    || str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\x00", 8))
                    || str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01")) {
                    $embedded = inet_ntop(substr($packed, 12));
                    if (! is_string($embedded) || ! self::isGlobal($embedded)) {
                        return false;
                    }
                }
                // site-local (fec0::/10) and multicast (ff00::/8) pass PHP's flags yet are never a server
                if ($packed[0] === "\xff" || ($packed[0] === "\xfe" && (ord($packed[1]) & 0xC0) === 0xC0)) {
                    return false;
                }
            }
        }

        return self::isGlobal($ip);
    }

    private static function isGlobal(string $ip): bool
    {
        // GLOBAL_RANGE adds the blocks that PHP counts as neither private nor reserved yet are
        // never public: carrier-grade NAT (100.64.0.0/10 — some clouds serve instance metadata
        // there), protocol, benchmark and documentation ranges, 6to4 and Teredo.
        $publicOnly = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE;
        if (filter_var($ip, FILTER_VALIDATE_IP, $publicOnly) === false) {
            return false;
        }

        // IPv4 multicast (224.0.0.0/4) passes PHP's flags yet is never a server, like IPv6 ff00::/8.
        $v4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);

        return $v4 === false || (ip2long($v4) & 0xF0000000) !== 0xE0000000;
    }

    /**
     * @return array{scheme: string, host: string, port: int}
     */
    private static function origin(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        return [
            'scheme' => $scheme,
            'host' => strtolower((string) ($parts['host'] ?? '')),
            'port' => is_int($parts['port'] ?? null) ? $parts['port'] : ($scheme === 'https' ? 443 : 80),
        ];
    }

    /**
     * One redirect hop kept where it was told to stay: the same host, and the same scheme and port
     * — or the step up from http to https, each on its default port. Compared hop by hop, so an
     * address that went up to https cannot come back down.
     *
     * @param  array{scheme: string, host: string, port: int}  $from
     * @param  array{scheme: string, host: string, port: int}  $to
     */
    private static function assertSameOrigin(array $from, array $to): void
    {
        if ($to['host'] !== $from['host']) {
            throw new SafeHttpException('redirect_off_host', $to['host']);
        }
        $same = $to['scheme'] === $from['scheme'] && $to['port'] === $from['port'];
        $upgrade = $from['scheme'] === 'http' && $from['port'] === 80 && $to['scheme'] === 'https' && $to['port'] === 443;
        if (! $same && ! $upgrade) {
            throw new SafeHttpException('redirect_off_host', $to['scheme'].'://'.$to['host'].':'.$to['port']);
        }
    }

    private static function assertPlain(string $url): void
    {
        $parts = parse_url($url);
        $default = strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80;
        if (isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? $default) !== $default) {
            throw new SafeHttpException('url_invalid');
        }
    }

    private static function absolutize(string $location, string $base): string
    {
        if (parse_url($location, PHP_URL_SCHEME) !== null) {
            return $location;
        }

        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '')
            .(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https').':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $dir = rtrim(dirname((string) ($parts['path'] ?? '/')), '/');

        return $origin.$dir.'/'.$location;
    }
}
