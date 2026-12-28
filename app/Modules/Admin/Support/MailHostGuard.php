<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Http\SafeHttp;
use Closure;

/**
 * Keeps a site's typed-in SMTP server on the public internet and on a mail port. Checked when the
 * settings are saved and again right before each send (DNS can change in between); the send then
 * connects to the address checked here (SiteSmtpTransport), never to a second answer.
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
     * Every address the name resolves to, in the system resolver's own order: the machine's hosts file
     * first ("localhost", the container's own name), and DNS only for a name the file does not have.
     * DNS is asked once, by SafeHttp::lookup: for A, then for AAAA. Neither can be cut short here; the
     * C library sets how long each waits (by default 5 s, twice, for each name server of
     * /etc/resolv.conf), so a silent name server holds the check for about 20 s, and a second one for
     * as long again. A lookup that fails or runs out of time gives no address: UNRESOLVABLE.
     *
     * @param  (Closure(string, int): (list<array<string, mixed>>|false))|null  $query  dns_get_record when null
     * @return list<string>
     */
    public static function resolve(string $host, ?Closure $query = null, string $hostsFile = '/etc/hosts'): array
    {
        $listed = self::listed($host, $hostsFile);

        return $listed !== [] ? $listed : SafeHttp::lookup($host, $query);
    }

    /**
     * The addresses the hosts file gives the name, from every line that has it, IPv6 ones included;
     * none when the file cannot be read.
     *
     * @return list<string>
     */
    private static function listed(string $host, string $hostsFile): array
    {
        $name = strtolower(rtrim($host, '.'));

        $ips = [];
        foreach (is_readable($hostsFile) ? (file($hostsFile) ?: []) : [] as $line) {
            $fields = preg_split('/\s+/', strtolower(explode('#', $line, 2)[0]), flags: PREG_SPLIT_NO_EMPTY) ?: [];
            if (in_array($name, array_slice($fields, 1), true)) {
                $ips[] = $fields[0];
            }
        }

        return array_values(array_unique($ips));
    }
}
