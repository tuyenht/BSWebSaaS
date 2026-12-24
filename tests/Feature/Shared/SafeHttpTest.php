<?php

use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Shared\Http\SafeHttpException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * The shared outbound guard: http(s) only, every resolved address public (IPv6 with an IPv4 inside
 * included), the request pinned to the checked IP, each redirect hop re-checked, and — when asked
 * — redirects kept on the same host. DNS is answered by the test (the resolver), never for real.
 */

function guardResolving(string ...$ips): SafeHttp
{
    return new SafeHttp(static fn (string $host): array => array_values($ips));
}

function guardRefusal(Closure $call): string
{
    try {
        $call();
    } catch (SafeHttpException $e) {
        return $e->reason;
    }

    return 'no refusal';
}

beforeEach(fn () => Http::preventStrayRequests());

it('refuses a host that resolves to a private or reserved address', function (string $ip): void {
    expect(guardRefusal(fn () => guardResolving($ip)->get('https://vi-du-đ.test/')))->toBe('private_address');
    Http::assertNothingSent();
})->with(['10.0.0.5', '127.0.0.1', '169.254.169.254', '192.168.1.1', '100.64.0.1', '::1', 'fd00::1', 'fe80::1', 'fec0::1', 'ff02::1', '224.0.0.1']);

it('refuses a host when even one of its addresses is private', function (): void {
    expect(guardRefusal(fn () => guardResolving('93.184.216.34', '10.0.0.5')->get('https://vi-du.test/')))->toBe('private_address');
});

it('refuses an IPv6 address that carries a private IPv4 inside', function (string $ip): void {
    expect(guardRefusal(fn () => guardResolving($ip)->get('https://vi-du.test/')))->toBe('private_address')
        ->and(guardRefusal(fn () => guardResolving()->get("https://[{$ip}]/")))->toBe('private_address');
})->with(['::ffff:169.254.169.254', '::ffff:10.0.0.1', '::127.0.0.1', '64:ff9b::a00:1', '::7f00:1', '::ffff:0:7f00:1', '64:ff9b:1::7f00:1']);

it('holds the edges of the blocks that are never a public server', function (string $first, string $last, ?string $before, ?string $after): void {
    expect(SafeHttp::isPublicIp($first))->toBeFalse()
        ->and(SafeHttp::isPublicIp($last))->toBeFalse();
    foreach (array_filter([$before, $after]) as $neighbour) {
        expect(SafeHttp::isPublicIp($neighbour))->toBeTrue();
    }
})->with([
    'the old 6to4 relay' => ['192.88.99.0', '192.88.99.255', '192.88.98.255', '192.88.100.0'],
    'IPv4 multicast and all above it' => ['224.0.0.0', '255.255.255.255', '223.255.255.255', null],
    'IPv6 documentation' => ['3fff::', '3fff:fff:ffff:ffff:ffff:ffff:ffff:ffff', '3ffe:ffff:ffff:ffff:ffff:ffff:ffff:ffff', '3fff:1000::'],
    'IPv6 below the public block' => ['::', '1fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', null, '2000::'],
    'IPv6 above the public block' => ['4000::', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', '3fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', null],
]);

// segment routing lies in space not given out for public use: its neighbours are refused with it
it('refuses IPv6 outside the block given out for public use', function (string $ip): void {
    expect(SafeHttp::isPublicIp($ip))->toBeFalse();
})->with([
    'segment routing, first' => ['5f00::'],
    'segment routing, last' => ['5f00:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
    'just before segment routing' => ['5eff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
    'just after segment routing' => ['5f01::'],
    'the dummy prefix' => ['100:0:0:1::1'],
    'reserved, next to link-local' => ['fe00::1'],
    'IPv4-mapped' => ['::ffff:93.184.216.34'],
    'IPv4-compatible' => ['::93.184.216.34'],
    'IPv4-translated' => ['::ffff:0:93.184.216.34'],
    'local-use NAT64' => ['64:ff9b:1::93.184.216.34'],
    'just after the NAT64 form' => ['64:ff9b::1:0:0'],
    'with a zone' => ['fe80::1%eth0'],
    'a public one with a zone' => ['2606:4700::1111%eth0'],
    'a public one in the NAT64 form with a NUL after it' => ["64:ff9b::93.184.216.34\0"],
]);

it('refuses the special ranges inside the public IPv6 block', function (string $ip): void {
    expect(SafeHttp::isPublicIp($ip))->toBeFalse();
})->with([
    '6to4' => ['2002:a00:1::1'],
    'Teredo' => ['2001:0:a00:1::1'],
    'the older documentation block' => ['2001:db8::1'],
]);

it('takes public IPv6 addresses, and the NAT64 form of a public IPv4 one only', function (string $ip, bool $public): void {
    expect(SafeHttp::isPublicIp($ip))->toBe($public);
})->with([
    ['2606:4700::1111', true],
    ['2001:4860:4860::8888', true],
    ['64:ff9b::93.184.216.34', true],
    ['64:ff9b::10.0.0.1', false],
    ['64:ff9b::192.88.99.1', false],
    ['64:ff9b::224.0.0.1', false],
]);

it('refuses a redirect to a private address, checked again at the new hop', function (): void {
    Http::fake([
        'https://93.184.216.34/start' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
        '*' => Http::response('bí mật', 200),
    ]);

    expect(guardRefusal(fn () => guardResolving()->get('https://93.184.216.34/start')))->toBe('private_address');
    Http::assertSentCount(1);
});

it('sends the caller’s headers to an address that resolves to a public IP', function (): void {
    Http::fake(['https://vi-du.test/' => Http::response('ổn', 200)]);

    $answer = guardResolving('93.184.216.34')->get('https://vi-du.test/', ['User-Agent' => 'Thử nghiệm']);

    expect($answer['response']->status())->toBe(200);
    Http::assertSent(fn (Request $request): bool => $request->header('User-Agent') === ['Thử nghiệm']);
});

it('keeps redirects on the same host when asked, and names where the redirect wanted to go', function (): void {
    Http::fake([
        'http://vi-du.test/' => Http::response('', 301, ['Location' => 'https://vi-du.test/']),
        'https://vi-du.test/' => Http::response('', 301, ['Location' => 'https://khac.test/']),
        '*' => Http::response('', 200),
    ]);

    try {
        guardResolving('93.184.216.34')->get('http://vi-du.test/', sameHost: true);
        $this->fail('expected a refusal');
    } catch (SafeHttpException $e) {
        expect($e->reason)->toBe('redirect_off_host')->and($e->host)->toBe('khac.test');
    }
    Http::assertSentCount(2);
});

it('refuses a redirect on the same host to another port, or from https down to http', function (string $from, string $to): void {
    Http::fake([$from => Http::response('', 302, ['Location' => $to]), '*' => Http::response('', 200)]);

    try {
        guardResolving('93.184.216.34')->get($from, sameHost: true);
        $this->fail('expected a refusal');
    } catch (SafeHttpException $e) {
        expect($e->reason)->toBe('redirect_off_host');
    }
    Http::assertSentCount(1);
})->with([
    'https to another port' => ['https://vi-du.test/', 'https://vi-du.test:8443/'],
    'http to another port' => ['http://vi-du.test/', 'http://vi-du.test:8080/'],
    'http to https on another port' => ['http://vi-du.test/', 'https://vi-du.test:8443/'],
    'https down to http' => ['https://vi-du.test/', 'http://vi-du.test/'],
]);

it('takes the default port written out as the same port', function (): void {
    Http::fake([
        'https://vi-du.test/' => Http::response('', 301, ['Location' => 'https://vi-du.test:443/vi']),
        '*' => Http::response('ổn', 200),
    ]);

    expect(guardResolving('93.184.216.34')->get('https://vi-du.test/', sameHost: true)['response']->status())->toBe(200);
});

it('follows at most three redirects', function (): void {
    Http::fake(['*' => Http::response('', 302, ['Location' => '/lại-nữa'])]);

    expect(guardRefusal(fn () => guardResolving('93.184.216.34')->get('https://vi-du.test/')))->toBe('too_many_redirects');
    Http::assertSentCount(4);
});

it('refuses other schemes and a host that does not resolve', function (): void {
    expect(guardRefusal(fn () => guardResolving('93.184.216.34')->get('file:///etc/passwd')))->toBe('url_invalid')
        ->and(guardRefusal(fn () => guardResolving()->get('https://khong-co.test/')))->toBe('host_unresolvable');
});

it('reads a body up to a cap and says whether more was left', function (): void {
    Http::fake(['*' => Http::response(str_repeat('ă', 600), 200)]);

    $response = guardResolving('93.184.216.34')->get('https://vi-du.test/')['response'];
    [$bytes, $more] = SafeHttp::readUpTo($response, 1000);

    expect(strlen($bytes))->toBe(1000)->and($more)->toBeTrue();
});

it('keeps every hop to default ports and addresses without a user name when asked to', function (string $to): void {
    Http::fake(['https://vi-du.test/' => Http::response('', 302, ['Location' => $to]), '*' => Http::response('ổn', 200)]);
    $guard = guardResolving('93.184.216.34');

    expect(guardRefusal(fn () => $guard->get($to, plain: true)))->toBe('url_invalid')
        ->and(guardRefusal(fn () => $guard->get('https://vi-du.test/', plain: true)))->toBe('url_invalid');
    Http::assertSentCount(1);
    expect($guard->get('https://vi-du.test/')['response']->status())->toBe(200);
})->with(['https://vi-du.test:8443/', 'http://vi-du.test:443/', 'https://ai@vi-du.test/', 'https://ai:do@khac.test/']);

it('takes a default port written out as an ordinary address', function (): void {
    Http::fake(['*' => Http::response('ổn', 200)]);

    expect(guardResolving('93.184.216.34')->get('https://vi-du.test:443/', plain: true)['response']->status())->toBe(200)
        ->and(guardResolving('93.184.216.34')->get('http://vi-du.test:80/', plain: true)['response']->status())->toBe(200);
});
