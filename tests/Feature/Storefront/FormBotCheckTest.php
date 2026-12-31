<?php

declare(strict_types=1);

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Notifications\NewLeadNotification;
use App\Modules\Shared\Support\BotCheck\BotCheckCounts;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\BotCheckBrowser;

/*
 * The background bot check on a contact form only counts: whatever the visitor's browser sends with the post, or
 * leaves out, the lead is saved, mailed and thanked for as it is without the check.
 */

beforeEach(function (): void {
    seedTenancy();
    Notification::fake();
    BotCheckBrowser::light();
    Cache::flush();
    config(['services.turnstile.secret_key' => '']);
    // Tomorrow's numbers too: a test that lets an answer expire may post after midnight, on a day another file counted on.
    foreach ([0, -1] as $daysAgo) {
        $day = app(BotCheckCounts::class)->day($daysAgo);
        Redis::del('botcheck:'.$day, 'botcheck:'.$day.':all');
    }

    app(Tenancy::class)->enter(1, fn () => Form::query()->create([
        'key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'notify_emails' => ['sales@anvinh.test'], 'status' => 'active',
    ]));
});

/** @param  array<string, mixed>  $with */
function sendCheckedForm(array $with = []): TestResponse
{
    return test()->post('http://a.test/forms/contact', ['name' => 'Khách A', 'phone' => '0900000000', 'message' => 'Cần báo giá', ...$with]);
}

/** @return array<string, int> what the contact form of website 1 counted today, without the challenges given out */
function formChecksCounted(): array
{
    $counts = app(BotCheckCounts::class);

    return array_diff_key($counts->perWebsite($counts->day())[1]['contact'] ?? [], ['issued' => 0]);
}

/** An answer to a fresh challenge from the page's own address. */
function solvedForm(string $url = 'http://a.test/_check/contact?form=contact'): string
{
    return BotCheckBrowser::answer(test()->get($url)->json(), 900);
}

it('treats the lead the same for every outcome, and counts it', function (Closure $sent, array $counted): void {
    sendCheckedForm(['_check' => $sent()])->assertRedirect()->assertSessionHas('form_success')->assertSessionHasNoErrors();

    $lead = app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->sole());
    expect($lead->status)->toBe('new')->and($lead->is_spam)->toBeFalse()->and($lead->data)->not->toHaveKey('_check')
        ->and(formChecksCounted())->toEqual($counted);
    Notification::assertSentOnDemandTimes(NewLeadNotification::class, 1);
})->with([
    'verified' => [fn (): string => solvedForm(), ['verified' => 1, 'time_desktop_0' => 1]],
    'missing' => [fn (): string => '', ['missing' => 1]],
    'still solving' => [fn (): string => 'wait', ['missing' => 1, 'waiting' => 1]],
    'no answer got' => [fn (): string => 'fail', ['missing' => 1, 'failed' => 1]],
    'expired' => [function (): string {
        $answer = solvedForm();
        test()->travel(301)->seconds();

        return $answer;
    }, ['expired' => 1]],
    'an end written by the sender' => [fn (): string => BotCheckBrowser::changed(solvedForm(), ['challenge.parameters.expiresAt' => 0]), ['bad_signature' => 1]],
    'bad signature' => [fn (): string => BotCheckBrowser::changed(solvedForm(), ['challenge.signature' => 'x']), ['bad_signature' => 1]],
    'bad solution' => [fn (): string => BotCheckBrowser::changed(solvedForm(), ['solution.derivedKey' => '00']), ['bad_solution' => 1]],
    'another website' => [fn (): string => solvedForm('http://b.test/_check/contact?form=contact'), ['wrong_scope' => 1]],
    'nested' => [fn (): array => ['a' => ['b' => ['c' => 'd']]], ['bad_signature' => 1]],
    'oversized' => [fn (): string => str_repeat('x', 300_000), ['bad_signature' => 1]],
    'no UTF-8' => [fn (): string => "\xc3\x28", ['bad_signature' => 1]],
]);

it('counts a post Turnstile refused apart, and one it passed with the others', function (bool $passes, array $counted): void {
    config(['tenancy.base_domains' => ['test'], 'tenancy.primary_base' => 'test', 'services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret-key']);
    Http::fake(['*siteverify*' => Http::response(['success' => $passes, 'hostname' => 'a.test'])]);

    sendCheckedForm(['cf-turnstile-response' => 'a-token', '_check' => ''])->assertRedirect()->assertSessionHas('form_success');

    expect(formChecksCounted())->toEqual($counted);
})->with([
    'refused' => [false, ['turnstile_refused' => 1]],
    'passed' => [true, ['missing' => 1, 'turnstile_passed' => 1, 'turnstile_only' => 1]],
]);

it('takes a second lead that brings a used answer', function (): void {
    $answer = solvedForm();
    sendCheckedForm(['_check' => $answer])->assertSessionHas('form_success');
    sendCheckedForm(['_check' => $answer])->assertSessionHas('form_success');

    expect(formChecksCounted())->toMatchArray(['verified' => 1, 'replayed' => 1])
        ->and(app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->where('status', 'new')->count()))->toBe(2);
});

it('takes the lead while the store of used answers is down', function (): void {
    $answer = solvedForm();
    app(RateLimiter::class); // the form's own limits keep the store they have
    config(['cache.limiter' => 'no-such-store']);

    sendCheckedForm(['_check' => $answer])->assertSessionHas('form_success')->assertSessionHasNoErrors();
    expect(formChecksCounted())->toEqual(['store_error' => 1]);
});

it('counts nothing for a filled honeypot or a post the form refuses', function (): void {
    sendCheckedForm(['company_website' => 'spam', '_check' => ''])->assertRedirect();
    sendCheckedForm(['name' => '', 'message' => ''])->assertSessionHasErrors();

    expect(formChecksCounted())->toBe([]);
});
