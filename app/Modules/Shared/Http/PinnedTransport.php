<?php

declare(strict_types=1);

namespace App\Modules\Shared\Http;

use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * The connection of one SafeHttp hop (a Guzzle handler): it goes only to the address that was
 * checked, always over cURL, and takes no more of the body than asked.
 *
 *  - CURLOPT_CONNECT_TO sends every host and port to that one address and port, so cURL looks no
 *    name up; the host name stays in the Host header and is what a certificate is verified against;
 *  - CURLOPT_PREREQFUNCTION ends the transfer before the request is written when the peer is any
 *    other address, and no proxy is used, one named in the environment included;
 *  - the body is written, unpacked, up to `$maxBytes` and one byte more (the one that says more was
 *    left), then the transfer ends. A redirect's body, and any body when `$maxBytes` is 0, is not
 *    waited for. The request's own `timeout` holds the transfer, body included.
 *
 * The connection is closed with the transfer: nothing is kept for the worker's next request.
 */
final readonly class PinnedTransport
{
    public function __construct(private string $ip, private int $port, private int $maxBytes) {}

    /** @param  array<string, mixed>  $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $body = new DroppingStream(Utils::streamFor(Utils::tryFopen('php://temp', 'w+')), $this->maxBytes + 1);
        $answer = null;
        $enough = false;

        $options['stream'] = false;
        $options['proxy'] = '';
        $options['sink'] = $body;
        $options['on_headers'] = function (ResponseInterface $response) use (&$answer, &$enough): void {
            $status = $response->getStatusCode();
            if ($status < 200) {
                return;    // an early answer; the final one follows
            }
            $answer = $response;
            if ($this->maxBytes === 0 || ($status >= 300 && $status < 400)) {
                $enough = true;
                throw new RuntimeException('The body is not wanted.');
            }
        };
        $options['curl'] = $this->pin() + (is_array($options['curl'] ?? null) ? $options['curl'] : []);

        return (new CurlHandler)($request, $options)->otherwise(
            // a transfer ended here, once it had given what was asked, is an answer and not a failure
            function (Throwable $reason) use ($body, &$answer, &$enough): PromiseInterface {
                if (! $answer instanceof ResponseInterface || (! $enough && $body->getSize() <= $this->maxBytes)) {
                    return Create::rejectionFor($reason);
                }
                $body->rewind();

                return Create::promiseFor($answer);
            },
        );
    }

    /** @return array<int, mixed> */
    private function pin(): array
    {
        return [
            // empty host and port: whatever the address says, however cURL reads it
            CURLOPT_CONNECT_TO => ['::'.(str_contains($this->ip, ':') ? '['.$this->ip.']' : $this->ip).':'.$this->port],
            CURLOPT_PREREQFUNCTION => fn (mixed $handle, string $peer): int => $this->isPinned($peer) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT,
            CURLOPT_FORBID_REUSE => true,
        ];
    }

    /** Whether the peer cURL connected to is the pinned address, however either is written. */
    private function isPinned(string $peer): bool
    {
        return filter_var($peer, FILTER_VALIDATE_IP) !== false && inet_pton($peer) === inet_pton($this->ip);
    }
}
