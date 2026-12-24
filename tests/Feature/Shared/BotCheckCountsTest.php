<?php

declare(strict_types=1);

use App\Modules\Shared\Contracts\BotChallenge;
use App\Modules\Shared\Support\BotCheck\BotCheckCounts;
use App\Modules\Shared\Support\BotCheck\BotCheckGauge;
use App\Modules\Shared\Support\BotCheck\BotCheckScope;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Redis;
use Tests\Fixtures\BotCheckBrowser;

/*
 * The numbers of the background bot check: per day, website and page, nothing about a person, and no fault of the
 * counters' store reaches the page. `bot-check:rates` turns them into the shares a check that refuses is judged by.
 */

beforeEach(function (): void {
    BotCheckBrowser::light();
    Cache::flush();
    $this->counts = app(BotCheckCounts::class);
    Redis::del('botcheck:'.$this->counts->day(), 'botcheck:'.$this->counts->day().':all');
});

it('counts each outcome with its solving time by kind of device, and keeps nothing else', function (): void {
    $gauge = app(BotCheckGauge::class);
    $phone = 'Mozilla/5.0 (Linux; Android 14) Mobile Safari/537.36 Secret/1';
    $answer = fn (float $ms): string => BotCheckBrowser::answer(app(BotChallenge::class)->issue(BotCheckScope::Contact, 1, 'lien-he-rieng'), $ms);

    $gauge->observe(BotCheckScope::Contact, 1, 'lien-he-rieng', $answer(400), $phone);
    $gauge->observe(BotCheckScope::Contact, 1, 'lien-he-rieng', $answer(2500), 'Mozilla/5.0 (Windows NT 10.0)');
    $gauge->observe(BotCheckScope::Contact, 2, 'lien-he-rieng', 'wait', $phone, turnstilePassed: true);
    $gauge->observe(BotCheckScope::Login, null, '', 'khach@example.com 203.0.113.9', $phone, 'reset');

    $day = $this->counts->day();
    expect($this->counts->totals($day))->toEqualCanonicalizing([
        'contact' => ['verified' => 2, 'time_phone_0' => 1, 'time_desktop_1' => 1, 'missing' => 1, 'waiting' => 1, 'turnstile_only' => 1],
        'reset' => ['bad_signature' => 1],
    ])->and($this->counts->perWebsite($day)[2])->toBe(['contact' => ['missing' => 1, 'waiting' => 1, 'turnstile_only' => 1]])
        ->and(Redis::ttl('botcheck:'.$day))->toBeGreaterThan(34 * 86400)->toBeLessThanOrEqual(35 * 86400);

    // every name stored is a website, a page and a counter of ours; every value a number
    foreach (Redis::hgetall('botcheck:'.$day) as $field => $value) {
        expect($field)->toMatch('/\A(\d+|platform):(contact|login|reset):[a-z_]+[0-3]?\z/')->and((int) $value)->toBeGreaterThan(0);
    }
});

it('goes on, reporting once, when the counters cannot be written', function (): void {
    Exceptions::fake();
    Redis::shouldReceive('connection')->andThrow(new RuntimeException('down'));

    expect(app(BotCheckGauge::class)->observe(BotCheckScope::Contact, 1, 'contact', '', null)->outcome->value)->toBe('missing');
    Exceptions::assertReportedCount(1);
});

it('works out the share that would have been turned away and the 95th solving time', function (): void {
    expect(BotCheckCounts::rates('contact', ['verified' => 97, 'missing' => 2, 'expired' => 1, 'store_error' => 5, 'waiting' => 1, 'time_phone_0' => 94, 'time_phone_1' => 5, 'time_phone_3' => 1]))
        ->toBe(['checked' => 100, 'refused' => 3, 'waiting' => 1, 'turnstile' => 0, 'p95' => ['phone' => 1, 'desktop' => null]])
        // guesses at the sign-in (never `passed`) say nothing about people
        ->and(BotCheckCounts::rates('login', ['missing' => 5000, 'verified' => 199, 'passed' => 200, 'passed_unverified' => 1]))
        ->toMatchArray(['checked' => 200, 'refused' => 1]);
});

it('prints the rates per page and per website', function (): void {
    $this->counts->add(7, 'contact', ['issued', 'verified', 'time_phone_1']);
    $this->counts->add(7, 'contact', ['missing']);

    Artisan::call('bot-check:rates', ['--days' => 1]);
    expect(Artisan::output())->toMatch('/\| all +\| contact \| 1 +\| 2 +\| 1 \(50\.00%\) +\| 0 \(0\.00%\) +\| 0 +\| under 3 s/')
        ->toMatch('/\| 7 +\| contact/')->toContain('contact: issued 1');
});
