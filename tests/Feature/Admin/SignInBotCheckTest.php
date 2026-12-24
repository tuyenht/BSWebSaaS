<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Contracts\BotChallenge;
use App\Modules\Shared\Support\BotCheck\BotCheckCounts;
use App\Modules\Shared\Support\BotCheck\BotCheckScope;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\BotCheckBrowser;

/*
 * The background bot check on the sign-in page and the password-reset request only counts: the page answers the same
 * whatever the browser sends with it. Tries whose password was right are counted apart, as real people's.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    config(['services.turnstile.secret_key' => '']);
    Notification::fake();
    BotCheckBrowser::light();
    Cache::flush();
    $day = app(BotCheckCounts::class)->day();
    Redis::del('botcheck:'.$day, 'botcheck:'.$day.':all');
});

function tryCheckedSignIn(string $check, string $password = 'correct-horse'): Testable
{
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    return Livewire::test(Login::class)->set('email', $user->email)->set('password', $password)->set('botCheck', $check)->call('login');
}

function solvedSignIn(): string
{
    return BotCheckBrowser::answer(app(BotChallenge::class)->issue(BotCheckScope::Login, null), 1500);
}

/** @return array<string, int> */
function signInChecksCounted(string $page = 'login'): array
{
    $counts = app(BotCheckCounts::class);

    return $counts->totals($counts->day())[$page] ?? [];
}

it('signs in the same for every outcome, and counts it', function (Closure $sent, array $counted): void {
    tryCheckedSignIn($sent())->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'));

    expect(signInChecksCounted())->toEqual($counted);
})->with([
    'verified' => [fn (): string => solvedSignIn(), ['verified' => 1, 'time_desktop_1' => 1, 'passed' => 1]],
    'missing' => [fn (): string => '', ['missing' => 1, 'passed' => 1, 'passed_unverified' => 1]],
    'still solving' => [fn (): string => 'wait', ['missing' => 1, 'waiting' => 1, 'passed' => 1, 'passed_unverified' => 1, 'passed_waiting' => 1]],
    'no answer got' => [fn (): string => 'fail', ['missing' => 1, 'failed' => 1, 'passed' => 1, 'passed_unverified' => 1, 'passed_failed' => 1]],
    'a contact form\'s' => [fn (): string => BotCheckBrowser::answer(app(BotChallenge::class)->issue(BotCheckScope::Contact, null)), ['wrong_scope' => 1, 'passed' => 1, 'passed_unverified' => 1]],
    'changed' => [fn (): string => BotCheckBrowser::changed(solvedSignIn(), ['challenge.parameters.cost' => 1]), ['bad_signature' => 1, 'passed' => 1, 'passed_unverified' => 1]],
    'oversized' => [fn (): string => str_repeat('x', 50_000), ['bad_signature' => 1, 'passed' => 1, 'passed_unverified' => 1]],
]);

it('ends a shape the page never sends as Livewire ends it for the Turnstile token', function (string $page): void {
    config(['app.debug' => false]);

    Livewire::test($page)->set('botCheck', ['a' => ['b' => 1]])->assertStatus(419);
    Livewire::test(Login::class)->set('turnstileToken', ['a' => ['b' => 1]])->assertStatus(419);
    expect(signInChecksCounted())->toBe([])->and(signInChecksCounted('reset'))->toBe([]);
})->with(['sign-in' => [Login::class], 'reset' => [ForgotPassword::class]]);

it('counts an emptied answer, sent in the same request as the try, as missing', function (string $page, string $call, string $counted): void {
    Livewire::test($page)->set('email', 'nobody@example.test')
        ->update([['method' => $call, 'params' => [], 'path' => '']], ['botCheck' => null, ...($page === Login::class ? ['password' => 'wrong-password'] : [])])
        ->assertOk();

    expect(signInChecksCounted($counted))->toEqual(['missing' => 1]);
})->with(['sign-in' => [Login::class, 'login', 'login'], 'reset' => [ForgotPassword::class, 'submit', 'reset']]);

it('signs in while the store of used answers is down', function (): void {
    $answer = solvedSignIn();
    app(RateLimiter::class);
    config(['cache.limiter' => 'no-such-store']);

    tryCheckedSignIn($answer)->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'));
    expect(signInChecksCounted())->toEqual(['store_error' => 1, 'passed' => 1]);
});

it('refuses a wrong password the same with a good answer, and has a new one asked for', function (): void {
    tryCheckedSignIn(solvedSignIn(), 'wrong')->assertHasErrors('email')->assertNoRedirect()
        ->assertSet('botCheck', '')->assertDispatched('bs-turnstile-reset');

    expect(signInChecksCounted())->not->toHaveKey('passed')->toMatchArray(['verified' => 1]);
});

it('answers a reset request the same with and without an answer', function (string $check, array $counted): void {
    Livewire::test(ForgotPassword::class)->set('email', 'nobody@example.test')->set('botCheck', $check)->call('submit')
        ->assertHasNoErrors()->assertSet('sent', true)->assertSet('botCheck', '')->assertDispatched('bs-check-spent');

    expect(signInChecksCounted('reset'))->toEqual($counted)->and(signInChecksCounted())->toBe([]);
})->with([
    'none' => ['', ['missing' => 1]],
    'still solving' => ['wait', ['missing' => 1, 'waiting' => 1]],
    'no answer got' => ['fail', ['missing' => 1, 'failed' => 1]],
    'unreadable' => ['%%%', ['bad_signature' => 1]],
]);

it('puts the field on both pages, with nothing to see', function (string $page): void {
    Livewire::test($page)->assertSeeHtml('<input type="hidden" wire:model="botCheck" data-bs-check="/_check/login">');
})->with(['sign-in' => [Login::class], 'reset' => [ForgotPassword::class]]);
