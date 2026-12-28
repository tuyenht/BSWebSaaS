<?php

declare(strict_types=1);

use App\Modules\Shared\Contracts\BotChallenge;
use App\Modules\Shared\Support\BotCheck\BotCheckCounts;
use App\Modules\Shared\Support\BotCheck\BotCheckOutcome;
use App\Modules\Shared\Support\BotCheck\BotCheckScope;
use App\Modules\Shared\Support\ClientAddress;
use App\Modules\Storefront\Http\Controllers\IssueBotCheck;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Tests\Fixtures\BotCheckBrowser;

/*
 * GET /_check/{contact|login}: one signed challenge for the host's website (none on the platform console), as JSON
 * that no cache keeps, without a session or a cookie, a bounded number per visitor.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    BotCheckBrowser::light();
    Cache::flush();
});

it('gives a new challenge each time, never stored, with no cookie', function (): void {
    $first = $this->get('http://a.test/_check/contact?form=contact')->assertOk()->assertHeader('Content-Type', 'application/json');
    $second = $this->get('http://a.test/_check/contact?form=contact')->assertOk();

    expect($first->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')->not->toContain('public')
        ->and($first->headers->getCookies())->toBe([])
        ->and($first->json('signature'))->not->toBe($second->json('signature'))
        ->and(array_keys($first->json()))->toBe(['parameters', 'signature', 'ttl']);
});

it('binds the challenge to the website of the host, the use and the form', function (): void {
    $check = app(BotChallenge::class);
    $contact = BotCheckBrowser::answer($this->get('http://a.test/_check/contact?form=contact')->json());
    $console = BotCheckBrowser::answer($this->get('http://'.config('tenancy.platform_host').'/_check/login')->assertOk()->json());

    expect($check->verify(BotCheckScope::Contact, 2, 'contact', $contact)->outcome)->toBe(BotCheckOutcome::WrongScope)
        ->and($check->verify(BotCheckScope::Contact, 1, 'contact', $contact)->outcome)->toBe(BotCheckOutcome::Verified)
        ->and($check->verify(BotCheckScope::Login, 1, '', $console)->outcome)->toBe(BotCheckOutcome::WrongScope)
        ->and($check->verify(BotCheckScope::Login, null, '', $console)->outcome)->toBe(BotCheckOutcome::Verified);
});

it('knows no other use, host or oversized form name', function (string $url): void {
    $this->get($url)->assertNotFound();
})->with([
    'http://a.test/_check/signup', 'http://nobody.test/_check/contact',
    fn (): string => 'http://'.config('tenancy.platform_host').'/_check/contact',
    fn (): string => 'http://a.test/_check/contact?form='.str_repeat('a', 300), 'http://a.test/_check/contact?form[]=x',
]);

it('stops a visitor who asks too often, and answers nothing it could keep', function (): void {
    $counts = app(BotCheckCounts::class);
    Redis::del('botcheck:'.$counts->day(), 'botcheck:'.$counts->day().':all');
    foreach (range(1, IssueBotCheck::MAX_ATTEMPTS) as $i) {
        RateLimiter::hit('bot-check:1:'.ClientAddress::bucket('127.0.0.1'), 60);
    }

    $this->get('http://a.test/_check/contact?form=contact')->assertStatus(429)->assertExactJson([])
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->get('http://b.test/_check/contact?form=contact')->assertOk(); // another website's count is its own

    expect($counts->perWebsite($counts->day()))->toEqual([1 => ['contact' => ['limited' => 1]], 2 => ['contact' => ['issued' => 1]]]);
});

it('answers without a challenge when the driver sets none, or on a fault of ours', function (): void {
    config(['botcheck.driver' => 'off']);
    $this->get('http://a.test/_check/contact')->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');

    Exceptions::fake();
    $this->mock(BotChallenge::class)->shouldReceive('issue')->andThrow(new RuntimeException('no key'));
    $this->get('http://a.test/_check/contact')->assertStatus(503)->assertExactJson([]);
    Exceptions::assertReported(RuntimeException::class);
});

it('leaves the policy header of the storefront as it was', function (): void {
    $policy = fn (string $driver): ?string => tap($this, fn () => config(['botcheck.driver' => $driver]))->get('http://a.test/')->headers->get('Content-Security-Policy');

    expect($policy('altcha'))->toBe($policy('off'))->toBeString()->not->toContain('worker-src')->not->toContain('blob:')
        ->not->toContain('wasm-unsafe-eval');
});
