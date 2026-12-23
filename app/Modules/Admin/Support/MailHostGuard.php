<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Http\SafeHttp;
use Closure;

/**
 * Keeps a site's typed-in SMTP server on the public internet. The server name and port come from a
 * site admin, and «Gửi thử» opens a connection to them, so without this a site could point the app
 * at the platform's own private services (database pool, cache, metadata endpoints) and read from
 * success, error or timeout what answers there. Checked when the settings are saved and again right
 * before each send (DNS can change in between); the send then connects to the address checked here
 * (SiteSmtpTransport), never to a second answer. Mail ports only.
 *
 * A name that does not resolve is refused when saving (a typo, or a name that could answer a private
 * address later); at send time the caller lets it through with no address to connect to, so a passing
 * DNS fault only delays mail.
 */
final class MailHostGuard
{
    /** Submission (587, 2587), implicit TLS (465), relay (25) and the providers' alternate (2525). */
    public const array PORTS = [25, 465, 587, 2525, 2587];

    public const string PRIVATE = 'private';

    public const string UNRESOLVABLE = 'unresolvable';

    /** @var Closure(string): list<string> */
    private Closure $resolver;

    /** @param  (Closure(string): list<string>)|null  $resolver  every address the name resolves to (tests inject one) */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::resolve(...);
    }

    public function allowsPort(int $port): bool
    {
        return in_array($port, self::PORTS, true);
    }

    /**
     * Why a connection to this server name (or literal address) is refused, or null when it may go.
     *
     * @return self::PRIVATE|self::UNRESOLVABLE|null
     */
    public function refusal(string $host): ?string
    {
        return $this->check($host)['refusal'];
    }

    /**
     * The refusal, and the address a connection may go to: one of those checked, an IPv4 one first
     * as most mail servers answer on it. Null when refused, or when there is no name.
     *
     * @return array{refusal: self::PRIVATE|self::UNRESOLVABLE|null, address: string|null}
     */
    public function check(string $host): array
    {
        $host = strtolower(trim(trim($host), '[]'));
        if ($host === '') {
            return ['refusal' => null, 'address' => null];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return SafeHttp::isPublicIp($host) ? ['refusal' => null, 'address' => $host] : ['refusal' => self::PRIVATE, 'address' => null];
        }

        // The connection reads a name whose last label is a number (0x7f.1, 2130706433, 127.1,
        // 0177.0.0.1) as an IPv4 address and goes there, whatever DNS says. No real server name
        // ends that way.
        if (preg_match('/(^|\.)(\d+|0x[0-9a-f]*)\.?$/i', $host) === 1) {
            return ['refusal' => self::PRIVATE, 'address' => null];
        }

        $ips = ($this->resolver)($host);
        if ($ips === []) {
            return ['refusal' => self::UNRESOLVABLE, 'address' => null];
        }
        foreach ($ips as $ip) {
            if (! SafeHttp::isPublicIp($ip)) {
                return ['refusal' => self::PRIVATE, 'address' => null];
            }
        }

        return ['refusal' => null, 'address' => array_find($ips, static fn (string $ip): bool => ! str_contains($ip, ':')) ?? $ips[0]];
    }

    /**
     * DNS answers plus the system resolver's, which also reads /etc/hosts ("localhost", the
     * container's own names). A DNS fault leaves the system resolver's answer.
     *
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        $system = gethostbynamel($host);

        return array_values(array_unique([...SafeHttp::lookup($host), ...($system === false ? [] : $system)]));
    }
}
