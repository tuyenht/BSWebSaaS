<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * POSTs one signed JSON body to a website's webhook address, guarded against reaching anything but
 * a public host on the internet (server-side request forgery):
 *
 *  - the stored address must still meet WebhookAddress::problem() (a row edited by hand is not sent),
 *    port 443 included: the connection is made to that port only;
 *  - its host is resolved once (HostResolver) and every address it gives must be public
 *    (WebhookAddress::publicIp()), else nothing is sent (Blocked);
 *  - the connection is pinned to that one address: cURL's CURLOPT_RESOLVE maps host:443 to it
 *    (resolveEntry()), so no second lookup can swap it (DNS rebinding), and CURLOPT_PREREQFUNCTION
 *    aborts before the request is written if the peer cURL connected to is any other address
 *    (samePeer(): a proxy, a parser that read another host);
 *  - no redirect is followed, 5 s in all and 3 s to connect, and the answer's body is not read past
 *    BODY_MAX bytes (bodyReadable(): a longer or unannounced body stops the transfer once its status
 *    is known; none is asked for compressed).
 *
 * Time. The lookup comes before the 5 s and is bounded by the system resolver (SystemHostResolver):
 * about 10 s, at most about 20 s for a host with no IPv4 answer, so one send takes at most about 25 s.
 * The lead job's own timeout covers that; «Gửi sự kiện thử» runs it inside the admin's request
 * (TestEvent).
 *
 * Signing. Every POST carries:
 *  - `X-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<body>">`, keyed with the website's
 *    signing key (the key exactly as stored, its 64 hexadecimal characters as bytes). The receiver
 *    recomputes the HMAC over the raw body it received, compares in constant time, and refuses a t
 *    too far from its own clock (five minutes is usual) to stop a replay;
 *  - `X-Event-Id: <uuid>`, the same for every try of the same lead, for the receiver's dedupe.
 *
 * Nothing here logs: the caller logs WebhookDelivery::logContext() — the host, never the address.
 */
final readonly class WebhookSender
{
    public const int TIMEOUT = 5;

    public const int CONNECT_TIMEOUT = 3;

    /** The most of an answer's body that is read. */
    public const int BODY_MAX = 4096;

    public const string SIGNATURE_HEADER = 'X-Signature';

    public const string EVENT_HEADER = 'X-Event-Id';

    public function __construct(private HostResolver $resolver) {}

    /** The X-Signature value for $body sent at $time. */
    public static function signature(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $body, int $time): string
    {
        return 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, $key);
    }

    public function send(#[\SensitiveParameter] string $url, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $body, string $eventId): WebhookDelivery
    {
        $host = WebhookAddress::host($url);
        if (WebhookAddress::problem($url) !== null || WebhookAddress::port($url) !== WebhookAddress::PORT) {
            return new WebhookDelivery(WebhookOutcome::Blocked, $host);
        }

        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            return new WebhookDelivery(WebhookOutcome::Failed, $host, error: 'unresolved');
        }
        foreach ($addresses as $address) {
            if (! WebhookAddress::publicIp($address)) {
                return new WebhookDelivery(WebhookOutcome::Blocked, $host);
            }
        }
        $pinned = self::pick($addresses);

        $status = null;
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->withOptions(self::options($host, $pinned, $status))
                ->withHeaders([self::SIGNATURE_HEADER => self::signature($key, $body, now()->getTimestamp()), self::EVENT_HEADER => $eventId])
                ->withBody($body, 'application/json')
                ->post($url);
            $status = $response->status();
        } catch (Throwable $e) {
            // once the answer's status line has come, a body cut at BODY_MAX does not change the answer
            if ($status === null) {
                return new WebhookDelivery(WebhookOutcome::Failed, $host, error: $e::class);
            }
        }

        return new WebhookDelivery(self::outcome($status), $host, $status);
    }

    /** What an answer's status means: 2xx taken; 408, 429 and 5xx worth another try; anything else final. */
    public static function outcome(int $status): WebhookOutcome
    {
        return match (true) {
            $status >= 200 && $status < 300 => WebhookOutcome::Delivered,
            $status === 408, $status === 429, $status >= 500 => WebhookOutcome::Failed,
            default => WebhookOutcome::Refused,
        };
    }

    /**
     * The request options that pin the connection to $ip, follow no redirect and cap the answer.
     *
     * @return array<string, mixed>
     */
    private static function options(string $host, string $ip, ?int &$status): array
    {
        return [
            'allow_redirects' => false,
            // the answer is taken as sent: no compressed body is asked for or unpacked
            'decode_content' => false,
            'curl' => [
                CURLOPT_RESOLVE => [self::resolveEntry($host, $ip)],
                // called once connected, before the request is written: any other peer is refused
                CURLOPT_PREREQFUNCTION => static fn (mixed $handle, string $peer): int => self::samePeer($peer, $ip) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT,
            ],
            'on_headers' => static function (ResponseInterface $response) use (&$status): void {
                $status = $response->getStatusCode();
                if (! self::bodyReadable($response->getHeaderLine('Content-Length'))) {
                    throw new RuntimeException('The answer is not read past its status.');
                }
            },
        ];
    }

    /** The CURLOPT_RESOLVE entry that sends $host's port 443 to $ip (an IPv6 address in brackets). */
    public static function resolveEntry(string $host, string $ip): string
    {
        return $host.':'.WebhookAddress::PORT.':'.(str_contains($ip, ':') ? '['.$ip.']' : $ip);
    }

    /** Whether an answer's body may be read: it announced a Content-Length of at most BODY_MAX bytes. */
    public static function bodyReadable(string $contentLength): bool
    {
        return preg_match('/\A\d{1,9}\z/', $contentLength) === 1 && (int) $contentLength <= self::BODY_MAX;
    }

    /** @param non-empty-list<string> $addresses an IPv4 address first, as most receivers answer on it */
    private static function pick(array $addresses): string
    {
        foreach ($addresses as $address) {
            if (! str_contains($address, ':')) {
                return $address;
            }
        }

        return $addresses[0];
    }

    /** Whether the peer cURL connected to is the pinned address (the same address however it is written). */
    public static function samePeer(string $peer, string $ip): bool
    {
        if (filter_var($peer, FILTER_VALIDATE_IP) === false || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return inet_pton($peer) === inet_pton($ip);
    }
}
