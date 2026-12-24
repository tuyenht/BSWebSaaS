<?php

declare(strict_types=1);

use App\Modules\Shared\Contracts\BotChallenge;
use App\Modules\Shared\Support\BotCheck\BotCheckCounts;
use App\Modules\Shared\Support\BotCheck\BotCheckGauge;
use App\Modules\Shared\Support\BotCheck\BotCheckOutcome;
use App\Modules\Shared\Support\BotCheck\BotCheckResult;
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
    // every day a test here reads: a file that ran before, on a date of its own, may have counted posts on one of them
    foreach (range(0, BotCheckCounts::KEEP_DAYS - 1) as $ago) {
        $day = 'botcheck:'.$this->counts->day($ago);
        Redis::del($day, $day.':all');
    }
});

it('counts each outcome with its solving time by kind of device, and keeps nothing else', function (): void {
    $gauge = app(BotCheckGauge::class);
    $phone = 'Mozilla/5.0 (Linux; Android 14) Mobile Safari/537.36 Secret/1';
    $answer = fn (float $ms): string => BotCheckBrowser::answer(app(BotChallenge::class)->issue(BotCheckScope::Contact, 1, 'lien-he-rieng'), $ms);

    $gauge->observe(BotCheckScope::Contact, 1, 'lien-he-rieng', $answer(400), $phone);
    $gauge->observe(BotCheckScope::Contact, 1, 'lien-he-rieng', $answer(2500), 'Mozilla/5.0 (Windows NT 10.0)');
    $gauge->observe(BotCheckScope::Contact, 2, 'lien-he-rieng', 'wait', $phone, turnstile: true);
    $gauge->observe(BotCheckScope::Contact, 2, 'lien-he-rieng', 'fail', $phone);
    $gauge->observe(BotCheckScope::Login, null, '', 'khach@example.com 203.0.113.9', $phone, 'reset');

    $day = $this->counts->day();
    expect($this->counts->totals($day))->toEqualCanonicalizing([
        'contact' => ['verified' => 2, 'time_phone_0' => 1, 'time_desktop_1' => 1, 'missing' => 2, 'waiting' => 1, 'failed' => 1, 'turnstile_passed' => 1, 'turnstile_only' => 1],
        'reset' => ['bad_signature' => 1],
    ])->and($this->counts->perWebsite($day)[2])->toEqual(['contact' => ['missing' => 2, 'waiting' => 1, 'failed' => 1, 'turnstile_passed' => 1, 'turnstile_only' => 1]])
        // the numbers per website are many, and kept less long than their sums
        ->and(Redis::ttl('botcheck:'.$day))->toBeGreaterThan(13 * 86400)->toBeLessThanOrEqual(14 * 86400)
        ->and(Redis::ttl('botcheck:'.$day.':all'))->toBeGreaterThan(34 * 86400)->toBeLessThanOrEqual(35 * 86400);

    // every name stored is a website, a page and a counter of ours; every value a number
    foreach (Redis::hgetall('botcheck:'.$day) as $field => $value) {
        expect($field)->toMatch('/\A(\d+|platform):(contact|login|reset):[a-z_]+[0-3]?\z/')->and((int) $value)->toBeGreaterThan(0);
    }
});

it('keeps a post Turnstile refused out of every other number', function (): void {
    $gauge = app(BotCheckGauge::class);
    $answer = BotCheckBrowser::answer(app(BotChallenge::class)->issue(BotCheckScope::Contact, 1, 'contact'));
    $gauge->observe(BotCheckScope::Contact, 1, 'contact', $answer, null, turnstile: true);
    foreach (['', 'wait', 'fail', 'x'] as $sent) {
        $gauge->observe(BotCheckScope::Contact, 1, 'contact', $sent, null, turnstile: false);
    }

    $contact = $this->counts->totals($this->counts->day())['contact'];
    expect($contact)->toEqual(['verified' => 1, 'time_desktop_0' => 1, 'turnstile_passed' => 1, 'turnstile_refused' => 4])
        ->and(BotCheckCounts::rates('contact', $contact))->toMatchArray(['checked' => 1, 'refused' => 0, 'turnstile_passed' => 1, 'turnstile_only' => 0, 'turnstile_refused' => 4]);
});

it('leaves a post out of what Turnstile passed when our own store failed', function (): void {
    $challenge = $this->mock(BotChallenge::class);
    $challenge->shouldReceive('verify')->andReturn(new BotCheckResult(BotCheckOutcome::StoreError));

    app(BotCheckGauge::class)->observe(BotCheckScope::Contact, 1, 'contact', 'x', null, turnstile: true);
    expect($this->counts->totals($this->counts->day())['contact'])->toEqual(['store_error' => 1]);
});

it('goes on, reporting once, when the counters cannot be written', function (): void {
    Exceptions::fake();
    Redis::shouldReceive('connection')->andThrow(new RuntimeException('down'));

    expect(app(BotCheckGauge::class)->observe(BotCheckScope::Contact, 1, 'contact', '', null)->outcome->value)->toBe('missing');
    Exceptions::assertReportedCount(1);
});

it('works out the share that would have been turned away and the 95th solving time', function (): void {
    expect(BotCheckCounts::rates('contact', ['verified' => 97, 'missing' => 2, 'expired' => 1, 'store_error' => 5, 'waiting' => 1, 'failed' => 1, 'time_phone_0' => 94, 'time_phone_1' => 5, 'time_phone_3' => 1]))
        ->toBe(['checked' => 100, 'refused' => 3, 'waiting' => 1, 'failed' => 1, 'turnstile_passed' => 0, 'turnstile_only' => 0, 'turnstile_refused' => 0, 'p95' => ['phone' => 1, 'desktop' => null]])
        // guesses at the sign-in (never `passed`) say nothing about people
        ->and(BotCheckCounts::rates('login', ['missing' => 5000, 'verified' => 199, 'passed' => 200, 'passed_unverified' => 1, 'passed_failed' => 1, 'failed' => 9]))
        ->toMatchArray(['checked' => 200, 'refused' => 1, 'failed' => 1]);
});

it('prints the rates per page and per website', function (): void {
    $this->counts->add(7, 'contact', ['issued', 'verified', 'time_phone_1']);
    $this->counts->add(7, 'contact', ['missing', 'failed', 'turnstile_passed', 'turnstile_only']);
    $this->counts->add(7, 'contact', ['limited']);
    $this->counts->add(7, 'contact', ['turnstile_refused']);
    $this->counts->add(7, 'login', ['missing', 'passed', 'passed_unverified']);
    $this->counts->add(7, 'reset', ['verified']);

    Artisan::call('bot-check:rates', ['--days' => 1]);
    $printed = Artisan::output();
    expect($printed)->toMatch('/\| all +\| contact \| 1 +\| 1 +\| 2 +\| 1 \(50\.00%\) +\| 0 \(0\.00%\) +\| 1 \(50\.00%\) +\| 1 \(100\.00%\) +\| 1 +\| under 3 s/')
        ->toMatch('/\| 7 +\| contact/')->toContain('contact: failed 1 · issued 1 · limited 1')
        // neither page has a Turnstile number: a dash, never a zero that reads as a result
        ->toMatch('/\| all +\| login +(\|[^|]+){6}\| - +\| - +\|/')
        ->toMatch('/\| all +\| reset +(\|[^|]+){6}\| - +\| - +\|/')
        // its challenges are in the sign-in's number
        ->toMatch('/\| all +\| reset +\| - +\| - +\| 1 /')->toContain('so they are in the sign-in\'s numbers')
        ->toContain('read the two together')
        // what the numbers cannot tell
        ->toContain('are what the sender said')
        ->toContain('`missing` holds both bots and people whose script did not run')
        ->toContain('p95: solving only');
});

it('puts the websites with the most checks first', function (): void {
    foreach (range(1, 3) as $i) {
        $this->counts->add(7, 'contact', ['limited']);
    }
    $this->counts->add(7, 'contact', ['verified']);
    $this->counts->add(8, 'contact', ['verified']);
    $this->counts->add(8, 'contact', ['missing']);

    Artisan::call('bot-check:rates', ['--days' => 1, '--sites' => 1]);
    expect(Artisan::output())->toMatch('/\| 8 +\| contact/')->not->toMatch('/\| 7 +\| contact/');
});

it('lists the websites only for the days their numbers are kept', function (): void {
    $this->counts->add(7, 'contact', ['verified']);
    $old = 'botcheck:'.$this->counts->day(20);
    Redis::hset($old, '8:contact:verified', 1);
    Redis::hset($old.':all', 'contact:verified', 1);

    Artisan::call('bot-check:rates', ['--days' => 35]);
    $long = Artisan::output();
    Artisan::call('bot-check:rates', ['--days' => 14]);
    $short = Artisan::output();
    Redis::del($old, $old.':all');

    expect($long)->toContain('Last 35 days')->toContain('the last 14 days only')->not->toMatch('/\| 8 +\| contact/')
        ->toMatch('/\| all +\| contact \| 0 +\| 0 +\| 2 /')
        ->and($short)->toContain('Last 14 days')->not->toContain('days only')->toMatch('/\| 7 +\| contact/');
});
