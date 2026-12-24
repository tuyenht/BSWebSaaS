<?php

use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Shared\Http\SafeHttpException;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\LocalServer;

/*
 * The shared outbound guard over real connections: a request goes only to the address that was
 * checked, on every hop, and the whole call ends at its time and size. Http::fake answers above the
 * transport, so these tests talk to a small server of their own (tests/Fixtures/http-fixture-server.php)
 * on 127.0.0.x; the guard below takes those addresses for public ones. No test leaves the machine.
 */

/** @var LocalServer|null */
$httpFixture = null;

beforeAll(function () use (&$httpFixture): void {
    $httpFixture = LocalServer::start('http-fixture-server.php');
});

afterAll(function () use (&$httpFixture): void {
    $httpFixture?->stop();
    $httpFixture = null;
});

beforeEach(function () use (&$httpFixture): void {
    $this->server = $httpFixture;
    $this->server->clearLog();
});

/** @param array<string, list<string>> $names every name's addresses; a loopback address counts as public */
function loopbackGuard(array $names): SafeHttp
{
    return new class(static fn (string $host): array => $names[$host] ?? []) extends SafeHttp
    {
        #[Override]
        protected function allowsIp(string $ip): bool
        {
            return str_starts_with($ip, '127.') || $ip === '::1' || self::isPublicIp($ip);
        }
    };
}

function connectionRefusal(Closure $call): string
{
    try {
        $call();
    } catch (SafeHttpException $e) {
        return $e->reason;
    }

    return 'no refusal';
}

it('connects to the checked address, whatever the name answers a second time', function (): void {
    // the system itself resolves localhost to 127.0.0.1
    $port = $this->server->ports['http'];

    $response = loopbackGuard(['localhost' => ['127.0.0.2', '127.0.0.3']])->get("http://localhost:{$port}/ok")['response'];

    expect($response->status())->toBe(200)
        ->and(SafeHttp::readUpTo($response, 100))->toBe(['xin chào', false])
        ->and($this->server->received())->toBe([['to' => '127.0.0.2', 'line' => 'GET /ok HTTP/1.1', 'host' => "localhost:{$port}"]])
        // cURL reports the peer it reached; no other handler gives these figures
        ->and($response->handlerStats()['primary_ip'] ?? null)->toBe('127.0.0.2');
});

it('refuses an address no request can be written for, though its name has an answer', function (): void {
    $port = $this->server->ports['http'];

    expect(connectionRefusal(fn () => loopbackGuard(['a b.test' => ['127.0.0.2']])->get("http://a b.test:{$port}/ok")))->toBe('url_invalid')
        ->and($this->server->received())->toBe([]);
});

it('connects to an address written in the link', function (): void {
    $port = $this->server->ports['http'];

    expect(loopbackGuard([])->get("http://127.0.0.4:{$port}/ok")['response']->status())->toBe(200)
        ->and($this->server->received()[0]['to'])->toBe('127.0.0.4');
});

it('connects to a checked IPv6 address, by name or written in the link', function (string $host): void {
    $port = $this->server->ports['ipv6'];
    if ($port === 0) {
        $this->markTestSkipped('this machine has no IPv6 loopback');
    }

    expect(loopbackGuard(['vi-du.test' => ['::1']])->get("http://{$host}:{$port}/ok")['response']->status())->toBe(200)
        ->and($this->server->received()[0]['to'])->toBe('[::1]');
})->with(['vi-du.test', '[::1]']);

it('refuses a peer other than the checked address before the request is written', function (): void {
    // a route set for every request of the app leads the connection elsewhere: to a unix socket
    Http::globalOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => $this->server->dir.'/server.sock']]);
    $port = $this->server->ports['http'];

    expect(connectionRefusal(fn () => loopbackGuard(['localhost' => ['127.0.0.2']])->get("http://localhost:{$port}/ok")))->toBe('fetch_unreachable')
        ->and($this->server->received())->toBe([]);
});

it('uses no proxy named in the environment', function (): void {
    $port = $this->server->ports['http'];
    $names = ['http_proxy', 'HTTP_PROXY', 'all_proxy', 'ALL_PROXY'];
    foreach ($names as $name) {
        putenv("{$name}=http://127.0.0.1:{$port}");
    }

    try {
        loopbackGuard(['vi-du.test' => ['127.0.0.2']])->get("http://vi-du.test:{$port}/ok");
    } finally {
        array_map(putenv(...), $names);
    }

    expect($this->server->received())->toBe([['to' => '127.0.0.2', 'line' => 'GET /ok HTTP/1.1', 'host' => "vi-du.test:{$port}"]]);
});

it('checks and pins the address again at each redirect', function (): void {
    $port = $this->server->ports['http'];
    $guard = loopbackGuard(['vi-du.test' => ['127.0.0.2'], 'localhost' => ['127.0.0.3'], 'noi-bo.test' => ['10.0.0.5']]);

    $answer = $guard->get("http://vi-du.test:{$port}/redirect?to=http://localhost:{$port}/ok");
    expect($answer['url'])->toBe("http://localhost:{$port}/ok")
        ->and(array_column($this->server->received(), 'to'))->toBe(['127.0.0.2', '127.0.0.3'])
        ->and(connectionRefusal(fn () => $guard->get("http://vi-du.test:{$port}/redirect?to=http://noi-bo.test:{$port}/ok")))->toBe('private_address')
        ->and(connectionRefusal(fn () => $guard->get("http://vi-du.test:{$port}/redirect?to=ftp://vi-du.test/ok")))->toBe('url_invalid')
        ->and($this->server->received())->toHaveCount(4);
});

it('verifies the certificate against the host name, not the address', function (): void {
    $port = $this->server->ports['https'];
    $guard = loopbackGuard(['vi-du.test' => ['127.0.0.2'], 'khac.test' => ['127.0.0.2']]);

    // an authority nobody trusts
    expect(connectionRefusal(fn () => $guard->get("https://vi-du.test:{$port}/ok")))->toBe('fetch_unreachable');

    Http::globalOptions(['verify' => $this->server->ca()]);
    expect($guard->get("https://vi-du.test:{$port}/ok")['response']->status())->toBe(200)
        ->and(connectionRefusal(fn () => $guard->get("https://khac.test:{$port}/ok")))->toBe('fetch_unreachable')
        ->and($this->server->received())->toHaveCount(1);
});

it('ends the whole call at its time, a slow body and every redirect included', function (string $path, array $limits): void {
    $port = $this->server->ports['http'];
    $started = hrtime(true);

    $reason = connectionRefusal(function () use ($port, $path, $limits): void {
        SafeHttp::readUpTo(loopbackGuard([])->get("http://127.0.0.2:{$port}{$path}", ...$limits)['response'], 1000);
    });

    expect($reason)->toBe('fetch_unreachable')
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.5);
})->with([
    'a slow body' => ['/drip', ['timeout' => 1.0]],
    'a slow body after a redirect' => ['/redirect?to=/drip', ['timeout' => 1.0]],
    'the budget of the call' => ['/drip', ['timeout' => 8.0, 'budget' => 1.0]],
]);

it('stops an oversized body at the limit, counted unpacked', function (string $path): void {
    $port = $this->server->ports['http'];

    $response = loopbackGuard(['vi-du.test' => ['127.0.0.2']])->get("http://vi-du.test:{$port}{$path}", maxBytes: 1000)['response'];

    expect($response->status())->toBe(200)
        ->and($response->toPsrResponse()->getBody()->getSize())->toBe(1001)   // the one byte that says more was left
        ->and(SafeHttp::readUpTo($response, 1000))->toBe([str_repeat('x', 1000), true]);
})->with(['sent plain' => '/big?bytes=30000000', 'sent compressed' => '/gzip?bytes=30000000', 'one byte over' => '/big?bytes=1001']);

it('gives a body of exactly the limit whole', function (string $path): void {
    $port = $this->server->ports['http'];

    $response = loopbackGuard(['vi-du.test' => ['127.0.0.2']])->get("http://vi-du.test:{$port}{$path}", maxBytes: 1000)['response'];

    expect(SafeHttp::readUpTo($response, 1000))->toBe([str_repeat('x', 1000), false]);
})->with(['sent plain' => '/big?bytes=1000', 'sent compressed' => '/gzip?bytes=1000']);

it('waits for no body when only the status and headers are wanted', function (): void {
    $port = $this->server->ports['http'];
    $started = hrtime(true);

    $response = loopbackGuard(['vi-du.test' => ['127.0.0.2']])->get("http://vi-du.test:{$port}/drip", timeout: 5, maxBytes: 0)['response'];

    expect($response->status())->toBe(200)
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.5);
});

it('gives the status of the address itself: a redirect is the answer and no body is waited for', function (string $path, int $status): void {
    $port = $this->server->ports['http'];
    $started = hrtime(true);

    expect(loopbackGuard(['vi-du.test' => ['127.0.0.2']])->status("http://vi-du.test:{$port}{$path}", 5))->toBe($status)
        ->and($this->server->received())->toHaveCount(1)
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.5);
})->with(['a redirect' => ['/redirect?to=/ok', 302], 'a slow body' => ['/drip', 200]]);

it('gives no status for a certificate that does not verify', function (): void {
    $port = $this->server->ports['https'];

    expect(connectionRefusal(fn () => loopbackGuard(['vi-du.test' => ['127.0.0.2']])->status("https://vi-du.test:{$port}/ok", 5)))->toBe('fetch_unreachable')
        ->and($this->server->received())->toBe([]);
});

it('reads the final answer, not an early one', function (int $maxBytes): void {
    $port = $this->server->ports['http'];

    expect(loopbackGuard(['vi-du.test' => ['127.0.0.2']])->get("http://vi-du.test:{$port}/early", maxBytes: $maxBytes)['response']->status())->toBe(200);
})->with([0, 1000]);

it('cannot be reached when the server leaves in the middle of its answer', function (int $status): void {
    $port = $this->server->ports['http'];

    expect(connectionRefusal(fn () => loopbackGuard([])->get("http://127.0.0.2:{$port}/cut?status={$status}")))->toBe('fetch_unreachable');
})->with([200, 500]);

it('keeps the addresses of one family when the name server fails for the other', function (int $failing, array $expected): void {
    $query = static fn (string $host, int $type): array => match (true) {
        $type === $failing => throw new ErrorException('dns_get_record(): A temporary server error occurred.'),
        $type === DNS_A => [['type' => 'A', 'ip' => '93.184.216.34']],
        default => [['type' => 'AAAA', 'ipv6' => '2606:4700::1111']],
    };

    expect(SafeHttp::lookup('vi-du.test', $query))->toBe($expected);
})->with([
    'none fails' => [0, ['93.184.216.34', '2606:4700::1111']],
    'IPv6 fails' => [DNS_AAAA, ['93.184.216.34']],
    'IPv4 fails' => [DNS_A, ['2606:4700::1111']],
]);

it('asks for the host as a full name, once per family', function (string $host): void {
    $asked = [];
    SafeHttp::lookup($host, function (string $name, int $type) use (&$asked): array {
        $asked[] = [$name, $type];

        return [];
    });

    expect($asked)->toBe([['vi-du.test.', DNS_A], ['vi-du.test.', DNS_AAAA]]);
})->with(['vi-du.test', 'vi-du.test.']);

it('takes a failed name lookup for a name with no address', function (): void {
    // a label over 63 letters cannot be asked for: the lookup fails at once, on this machine
    $host = str_repeat('a', 64).'.test';

    expect(connectionRefusal(fn () => new SafeHttp()->get("https://{$host}/")))->toBe('host_unresolvable');
});
