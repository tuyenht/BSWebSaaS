<?php

use App\Modules\Shared\Support\TurnstileVerifier;
use Illuminate\Cache\ArrayStore;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

/*
 * Turnstile's server check. A caller may let a sign-in through when Cloudflare is out (no
 * connection, or a 5xx); any answer Cloudflare gives (a 4xx, a 429) is a refusal, never an outage.
 * A token longer than Cloudflare ever issues is refused before any call. A token counts once,
 * whatever it is used for: Cloudflare's own «already redeemed» state spreads with a delay, so a second
 * post of the same token is refused here, and so is every token when the store that remembers them fails.
 */

beforeEach(function (): void {
    Cache::flush();
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret-key']);
});

function verifyOnce(string $token = 'a-token', bool $failOpen = true): bool
{
    return app(TurnstileVerifier::class)->verify($token, '203.0.113.10', failOpenOnTransportError: $failOpen);
}

it('refuses a token Cloudflare answers with a 4xx or a 429, even for a caller that lets an outage through', function (int $status): void {
    Http::fake(['*siteverify*' => Http::response(['success' => false], $status)]);

    expect(verifyOnce())->toBeFalse();
})->with([400, 401, 413, 429]);

it('applies the caller\'s choice only when Cloudflare is out: a 5xx or no connection', function (bool $failOpen): void {
    Exceptions::fake();
    Http::fake(['*siteverify*' => Http::response('', 503)]);
    expect(verifyOnce('token-1', $failOpen))->toBe($failOpen);

    Http::fake(fn () => throw new ConnectionException('Connection timed out'));
    expect(verifyOnce('token-2', $failOpen))->toBe($failOpen);
})->with(['lets an outage through' => true, 'refuses on an outage' => false]);

it('refuses a token longer than Cloudflare issues without calling Cloudflare', function (): void {
    Http::fake(['*siteverify*' => Http::response(['success' => true])]);

    expect(verifyOnce(str_repeat('x', TurnstileVerifier::MAX_TOKEN_LENGTH + 1)))->toBeFalse();
    Http::assertNothingSent();

    expect(verifyOnce(str_repeat('x', TurnstileVerifier::MAX_TOKEN_LENGTH)))->toBeTrue();
    Http::assertSentCount(1);
});

it('takes a token once and refuses it the second time, for any purpose, without calling Cloudflare', function (): void {
    Http::fake(['*siteverify*' => Http::response(['success' => true])]);

    expect(verifyOnce())->toBeTrue()
        ->and(verifyOnce())->toBeFalse()
        ->and(app(TurnstileVerifier::class)->verify('a-token', '203.0.113.10', hostname: 'av1.baoson.net'))->toBeFalse();
    Http::assertSentCount(1);

    $this->travel(301)->seconds(); // past a token's life Cloudflare refuses it anyway; the key is gone
    expect(verifyOnce())->toBeTrue();
});

it('refuses every token when the store that remembers used tokens fails', function (): void {
    Exceptions::fake();
    Http::fake(['*siteverify*' => Http::response(['success' => true])]);
    Cache::extend('broken-replay', fn () => Cache::repository(new class extends ArrayStore
    {
        public function get($key)
        {
            throw new RuntimeException('store down');
        }

        public function add($key, $value, $seconds)
        {
            throw new RuntimeException('store down');
        }

        public function put($key, $value, $seconds)
        {
            throw new RuntimeException('store down');
        }
    }));
    config(['cache.stores.broken-replay' => ['driver' => 'broken-replay'], 'cache.limiter' => 'broken-replay']);

    expect(verifyOnce())->toBeFalse();
    Http::assertNothingSent();
    Exceptions::assertReported(RuntimeException::class);
});

it('waits at most 2 s to connect and 3 s in all for Cloudflare', function (): void {
    $seen = [];
    Http::fake(function ($request, array $options) use (&$seen) {
        $seen = ['connect' => $options['connect_timeout'] ?? null, 'total' => $options['timeout'] ?? null];

        return Http::response(['success' => true]);
    });

    verifyOnce();

    expect($seen)->toBe(['connect' => 2, 'total' => 3]);
});
