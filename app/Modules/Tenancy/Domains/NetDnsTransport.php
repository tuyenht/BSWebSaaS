<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use NetDNS2\Data;
use NetDNS2\Packet\Request;
use NetDNS2\Packet\Response;
use NetDNS2\RR;
use Throwable;

/**
 * DnsTransport over PHP stream sockets (no `sockets` extension needed), with pear/net_dns2 only
 * encoding the question and decoding the reply (name compression, record formats). Plain DNS on
 * port 53 over IPv4: UDP, or TCP with the two-byte length prefix.
 *
 * A reply counts only when it answers this exact question: same id, the response flag, and the
 * same name and type in its question section — a stray or forged datagram is skipped while the
 * real reply is awaited.
 */
final class NetDnsTransport implements DnsTransport
{
    /** Record types the lookup reads; any other record in a reply is passed over. */
    private const array TYPES = ['A', 'AAAA', 'CNAME', 'NS', 'TXT'];

    #[\Override]
    public function ask(string $server, string $name, string $type, bool $overTcp, float $timeout): ?DnsReply
    {
        if ($timeout <= 0 || filter_var($server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        $question = self::question($name, $type);

        if ($question === null) {
            return null;
        }

        [$id, $packet] = $question;
        $deadline = hrtime(true) / 1e9 + $timeout;

        $socket = @stream_socket_client(($overTcp ? 'tcp' : 'udp').'://'.$server.':53', $errno, $error, $timeout);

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

    #[\Override]
    public function zoneServers(string $zone): array
    {
        $ips = [];

        foreach (self::systemRecords($zone, DNS_NS) as $ns) {
            if (! is_string($ns['target'] ?? null)) {
                continue;
            }

            foreach (self::systemRecords($ns['target'], DNS_A) as $a) {
                if (is_string($a['ip'] ?? null)) {
                    $ips[$a['ip']] = true;
                }
            }
        }

        return array_keys($ips);
    }

    /**
     * The id and wire form of a question with recursion off.
     *
     * @return array{int, string}|null
     */
    public static function question(string $name, string $type): ?array
    {
        try {
            $request = new Request($name, $type);
            $request->header->rd = 0;

            return [$request->header->id, $request->get()];
        } catch (Throwable) {
            return null;
        }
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

    /**
     * @return list<array<mixed>>
     */
    private static function systemRecords(string $host, int $type): array
    {
        try {
            $records = dns_get_record($host, $type);
        } catch (Throwable) {
            return [];
        }

        return is_array($records) ? array_values(array_filter($records, is_array(...))) : [];
    }
}
