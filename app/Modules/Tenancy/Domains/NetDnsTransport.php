<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use NetDNS2\Data;
use NetDNS2\Packet\Request;
use NetDNS2\Packet\Response;
use NetDNS2\RR;
use Throwable;

/**
 * DnsTransport over PHP stream sockets (no `sockets` extension needed), with mikepultz/netdns2 only
 * encoding the question and decoding the reply (name compression, record formats). Plain DNS over
 * IPv4: UDP, or TCP with the two-byte length prefix.
 *
 * A reply counts only when it answers this exact question: same id, the response flag, and the
 * same name and type in its question section — a stray or forged datagram is skipped while the
 * real reply is awaited.
 *
 * The servers of a zone above a registered name (zoneServers) are asked of the system's resolvers
 * — the `nameserver` lines of /etc/resolv.conf — with recursion on, by the same sockets, so that
 * step keeps to its time limit too (the system resolver call has none of its own).
 */
final class NetDnsTransport implements DnsTransport
{
    /** Record types the lookup reads; any other record in a reply is passed over. */
    private const array TYPES = ['A', 'AAAA', 'CNAME', 'NS', 'TXT'];

    /** Aliases followed in a resolver's answer for a name server's address. */
    private const int MAX_ALIASES = 8;

    /** @var list<string>|null */
    private ?array $resolvers;

    /**
     * @param  list<string>|null  $resolvers  the recursive resolvers to ask for a zone's servers;
     *                                        null reads them from $resolvConf
     * @param  int  $port  the DNS port (53; tests point it at a server of their own)
     */
    public function __construct(
        ?array $resolvers = null,
        private readonly int $port = 53,
        private readonly string $resolvConf = '/etc/resolv.conf',
    ) {
        $this->resolvers = $resolvers;
    }

    #[\Override]
    public function ask(string $server, string $name, string $type, bool $overTcp, float $timeout): ?DnsReply
    {
        return $this->exchange($server, $name, $type, $overTcp, self::now() + $timeout, recursive: false);
    }

    #[\Override]
    public function zoneServers(string $zone, float $timeout): ?array
    {
        $deadline = self::now() + $timeout;
        $reply = $this->recursive($zone, 'NS', $deadline);

        if ($reply === null) {
            return null;
        }

        $zone = self::name($zone);
        $hosts = [];

        foreach ($reply->answers as $record) {
            if ($record->type === 'NS' && $record->name === $zone) {
                $hosts[$record->value] = [];
            }
        }

        if ($hosts === []) {
            return []; // the name exists but is no zone of its own, or does not exist at all
        }

        foreach ($reply->additional as $record) {
            if ($record->type === 'A' && isset($hosts[$record->name])) {
                $hosts[$record->name][] = $record->value;
            }
        }

        $ips = [];

        foreach ($hosts as $host => $glue) {
            foreach ($glue !== [] ? $glue : $this->resolverAddresses((string) $host, $deadline) as $ip) {
                $ips[$ip] = true;
            }
        }

        // Servers named but none of their addresses learned in time: unknown, not "no servers".
        return $ips === [] ? null : array_keys($ips);
    }

    /**
     * The id and wire form of a question, with recursion off unless $recursive.
     *
     * @return array{int, string}|null
     */
    public static function question(string $name, string $type, bool $recursive = false): ?array
    {
        try {
            $request = new Request($name, $type);
            $request->header->rd = $recursive ? 1 : 0;

            return [$request->header->id, $request->get()];
        } catch (Throwable) {
            return null;
        }
    }

    /** One question to one server before $deadline: over UDP or TCP as asked. */
    private function exchange(string $server, string $name, string $type, bool $overTcp, float $deadline, bool $recursive): ?DnsReply
    {
        $timeout = $deadline - self::now();

        if ($timeout <= 0 || filter_var($server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        $question = self::question($name, $type, $recursive);

        if ($question === null) {
            return null;
        }

        [$id, $packet] = $question;

        $socket = @stream_socket_client(($overTcp ? 'tcp' : 'udp').'://'.$server.':'.$this->port, $errno, $error, $timeout);

        if ($socket === false) {
            return null;
        }

        try {
            return $overTcp
                ? $this->overTcp($socket, $packet, $id, $name, $type, $deadline)
                : $this->overUdp($socket, $packet, $id, $name, $type, $deadline);
        } finally {
            fclose($socket);
        }
    }

    /**
     * A resolver's answer to $name/$type (recursion on): the first resolver that answers, again
     * over TCP when the UDP reply was cut short. Null when none answered before $deadline.
     */
    private function recursive(string $name, string $type, float $deadline): ?DnsReply
    {
        foreach ($this->resolvers() as $resolver) {
            $reply = $this->exchange($resolver, $name, $type, false, $deadline, recursive: true);

            if ($reply !== null && $reply->truncated) {
                $reply = $this->exchange($resolver, $name, $type, true, $deadline, recursive: true);
            }

            if ($reply !== null && ! $reply->truncated && in_array($reply->rcode, [DnsReply::NOERROR, DnsReply::NXDOMAIN], true)) {
                return $reply;
            }

            if ($deadline - self::now() <= 0) {
                return null;
            }
        }

        return null;
    }

    /**
     * The IPv4 addresses a resolver gives for a name server's name, following the aliases in its
     * answer; empty when none came in time.
     *
     * @return list<string>
     */
    private function resolverAddresses(string $host, float $deadline): array
    {
        $reply = $this->recursive($host, 'A', $deadline);

        if ($reply === null) {
            return [];
        }

        $name = self::name($host);
        $aliases = [];
        $addresses = [];

        foreach ($reply->answers as $record) {
            if ($record->type === 'CNAME') {
                $aliases[$record->name] = $record->value;
            } elseif ($record->type === 'A') {
                $addresses[$record->name][] = $record->value;
            }
        }

        for ($step = 0; ! isset($addresses[$name]) && isset($aliases[$name]) && $step < self::MAX_ALIASES; $step++) {
            $name = $aliases[$name];
        }

        return $addresses[$name] ?? [];
    }

    /**
     * The resolvers to ask: as given, else the IPv4 `nameserver` lines of the resolver config.
     *
     * @return list<string>
     */
    private function resolvers(): array
    {
        if ($this->resolvers !== null) {
            return $this->resolvers;
        }

        $lines = @file($this->resolvConf, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $found = [];

        foreach ($lines === false ? [] : $lines as $line) {
            if (preg_match('/^\s*nameserver\s+(\S+)/', $line, $match) === 1
                && filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $found[] = $match[1];
            }
        }

        // Only a list that names a resolver is kept: an unreadable or empty config is read again next time.
        if ($found !== []) {
            $this->resolvers = $found;
        }

        return $found;
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /** The reply in $raw when it answers question $id for $name/$type, else null. */
    public static function reply(string $raw, int $id, string $name, string $type): ?DnsReply
    {
        try {
            $response = new Response($raw, strlen($raw));
        } catch (Throwable) {
            return null;
        }

        $header = $response->header;

        if ($header->id !== $id || $header->qr !== 1) {
            return null;
        }

        // A cut-short reply carries no sections to read: the caller asks again over TCP.
        if ($header->tc === 1) {
            return new DnsReply(authoritative: $header->aa === 1, truncated: true, rcode: $header->rcode->value);
        }

        $question = $response->question[0] ?? null;

        if (count($response->question) !== 1 || $question === null
            || self::name($question->qname->value()) !== self::name($name)
            || $question->qtype->label() !== strtoupper($type)) {
            return null;
        }

        try {
            return new DnsReply(
                authoritative: $header->aa === 1,
                rcode: $header->rcode->value,
                answers: self::records($response->answer),
                authority: self::records($response->authority),
                additional: self::records($response->additional),
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  resource  $socket
     */
    private function overUdp($socket, string $packet, int $id, string $name, string $type, float $deadline): ?DnsReply
    {
        if (fwrite($socket, $packet) !== strlen($packet)) {
            return null;
        }

        // A connected UDP socket only receives from the server asked; still, keep reading until a
        // datagram answers this question or time runs out.
        while (self::waitReadable($socket, $deadline)) {
            $datagram = fread($socket, 65535);

            if ($datagram === false || $datagram === '') {
                return null;
            }

            $reply = self::reply($datagram, $id, $name, $type);

            if ($reply !== null) {
                return $reply;
            }
        }

        return null;
    }

    /**
     * @param  resource  $socket
     */
    private function overTcp($socket, string $packet, int $id, string $name, string $type, float $deadline): ?DnsReply
    {
        $framed = pack('n', strlen($packet)).$packet;

        if (fwrite($socket, $framed) !== strlen($framed)) {
            return null;
        }

        $prefix = self::readExactly($socket, 2, $deadline);
        $length = $prefix === null ? false : unpack('n', $prefix);

        if (! is_array($length) || ! is_int($length[1] ?? null) || $length[1] === 0) {
            return null;
        }

        $message = self::readExactly($socket, $length[1], $deadline);

        return $message === null ? null : self::reply($message, $id, $name, $type);
    }

    /**
     * @param  resource  $socket
     */
    private static function readExactly($socket, int $bytes, float $deadline): ?string
    {
        $data = '';

        while (strlen($data) < $bytes) {
            if (! self::waitReadable($socket, $deadline)) {
                return null;
            }

            $chunk = fread($socket, max(1, $bytes - strlen($data)));

            if ($chunk === false || $chunk === '') {
                return null;
            }

            $data .= $chunk;
        }

        return $data;
    }

    /**
     * @param  resource  $socket
     */
    private static function waitReadable($socket, float $deadline): bool
    {
        $left = $deadline - hrtime(true) / 1e9;

        if ($left <= 0) {
            return false;
        }

        $read = [$socket];
        $write = null;
        $except = null;
        $seconds = (int) floor($left);

        return @stream_select($read, $write, $except, $seconds, (int) (($left - $seconds) * 1e6)) === 1;
    }

    /**
     * @param  array<int, RR>  $records
     * @return list<DnsRecord>
     */
    private static function records(array $records): array
    {
        $list = [];

        foreach ($records as $record) {
            $type = $record->type->label();

            if (! in_array($type, self::TYPES, true)) {
                continue;
            }

            $value = match ($type) {
                'A', 'AAAA' => self::data($record->__get('address')),
                'CNAME' => self::name(self::data($record->__get('cname'))),
                'NS' => self::name(self::data($record->__get('nsdname'))),
                default => self::text($record->__get('text')),
            };

            if ($value !== '') {
                $list[] = new DnsRecord(self::name($record->name->value()), $type, $value);
            }
        }

        return $list;
    }

    private static function data(mixed $value): string
    {
        return $value instanceof Data ? $value->value() : '';
    }

    /**
     * A TXT record's character strings joined, read from their wire form: the decoded value would
     * be turned into Unicode wherever it contains `xn--`.
     */
    private static function text(mixed $strings): string
    {
        $text = '';

        foreach (is_array($strings) ? $strings : [] as $string) {
            if ($string instanceof Data) {
                $text .= substr($string->encode(), 1);
            }
        }

        return $text;
    }

    /**
     * Lower-case ASCII without the trailing dot. The library hands back internationalised names in
     * Unicode; they are compared in their ASCII (punycode) form, as stored.
     */
    private static function name(string $name): string
    {
        $name = strtolower(rtrim(trim($name), '.'));

        if ($name !== '' && preg_match('/[^\x00-\x7f]/', $name) === 1) {
            $ascii = idn_to_ascii($name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            return $ascii === false ? '' : $ascii;
        }

        return $name;
    }
}
