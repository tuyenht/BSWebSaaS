<?php

use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;

/*
 * Step two shows one way at a time (the owner's board «Bước 2 khi đăng nhập», 17/12): the safest
 * the account has opens first — the passkey (a key for this host and a browser that can use it),
 * then the code (the app's or the emailed one), then a recovery code — and «Dùng cách khác» lists
 * the others, safest first, the recovery code last. Nothing remembers a weaker way used before.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    app()->instance('request', Request::create('https://site-a.test/admin/two-factor-challenge'));
});

/** A member waiting at step two with the app ($app) or the emailed code, with a passkey here or not. @return array{User, ?string} */
function oneWayMember(bool $app, bool $passkey): array
{
    $user = User::factory()->create(['email' => 'hoa'.Str::lower(Str::random(6)).'@anvinh.vn']);
    $secret = null;
    if ($app) {
        $service = app(TwoFactorService::class);
        $secret = $service->generateSecret();
        $service->enable($user, $secret, totpCode($secret, -1));
    }
    if ($passkey) {
        $options = app(AccountPasskeys::class)->options($user, 'password');
        expect(app(AccountPasskeys::class)->add($user, (new SoftPasskey('site-a.test'))->create((string) $options), 'Điện thoại'))->not->toBeNull();
    }
    Auth::logout();
    session()->forget(['passkey.assert', 'passkey.register', AccountPasskeys::FRESH_GRANT]);
    session(['2fa.user_id' => $user->id]);

    return [$user->fresh(), $secret];
}

function oneWayScreen(bool $app): string
{
    return $app ? TwoFactorChallenge::class : EmailOtpChallenge::class;
}

/** The names of the rows in «Dùng cách khác», in the order drawn. @return list<string> */
function oneWayRows(string $html): array
{
    // Livewire marks each Blade block with an HTML comment: not part of the name
    $html = (string) preg_replace('/<!--.*?-->/s', '', $html);
    preg_match_all('/<button type="button" class="auth-step-opt"[^>]*>.*?<b>(.*?)(?:<span class="auth-step-tag">.*?<\/span>)?<\/b>/s', $html, $m);

    return array_map(fn (string $name): string => html_entity_decode(trim($name)), $m[1]);
}

it('opens on the safest way the account has, for each mix of passkey, code kind and browser', function (bool $passkey, bool $app, bool $browser, string $way): void {
    Notification::fake();
    [$user] = oneWayMember($app, $passkey);

    app(Tenancy::class)->enter(1, function () use ($app, $browser, $way, $passkey, $user): void {
        $page = Livewire::test(oneWayScreen($app));
        if (! $browser) {
            // what admin-passkey.js says when the browser cannot use passkeys
            $page->set('pkSupported', false);
        }
        $page->assertSet('method', '');

        if ($way === 'pk') {
            $page->assertSee(__('auth.step2_pk_use'))
                ->assertSee(__('auth.step2_pk_hint'))
                ->assertSee(__('auth.step2_sub_pk'))
                ->assertDontSeeHtml('id="code"')
                ->assertDontSee(__('auth.step2_send', ['email' => EmailChange::mask($user->email, '•••')]));
        } else {
            $page->assertDontSee(__('auth.step2_pk_use'))
                ->assertSeeHtml('id="code"')
                ->assertSee($app ? __('auth.step2_label_app') : __('auth.step2_label_email'))
                ->assertDontSee(__('auth.step2_hint_recovery'));
        }
        // a browser that cannot use the member's passkey says so, straight on the code
        if ($passkey && ! $browser) {
            $page->assertSee(__('auth.step2_pk_unsupported'));
        } else {
            $page->assertDontSee(__('auth.step2_pk_unsupported'));
        }
        // a passkey holder is mailed no code until the passkey way closes (a member without one got
        // theirs from step one, as before)
        if (! $app) {
            Notification::assertSentToTimes($user, EmailOtpNotification::class, $passkey && ! $browser ? 1 : 0);
        }
        // more than one way: «Dùng cách khác»
        $others = $app || $way === 'pk';
        $others ? $page->assertSee(__('auth.step2_other')) : $page->assertDontSee(__('auth.step2_other'));
    });
})->with([
    'passkey · app · browser ok' => [true, true, true, 'pk'],
    'passkey · app · no browser' => [true, true, false, 'code'],
    'passkey · email · browser ok' => [true, false, true, 'pk'],
    'passkey · email · no browser' => [true, false, false, 'code'],
    'no passkey · app · browser ok' => [false, true, true, 'code'],
    'no passkey · app · no browser' => [false, true, false, 'code'],
    'no passkey · email · browser ok' => [false, false, true, 'code'],
    'no passkey · email · no browser' => [false, false, false, 'code'],
]);

it('lists the other ways safest first, tags the safest, keeps the recovery code last, and goes back', function (): void {
    oneWayMember(true, true);

    $page = Livewire::test(TwoFactorChallenge::class)
        ->call('openMethods')
        ->assertSet('methodsOpen', true)
        ->assertDispatched('auth-focus', field: 'step2-list-title')
        ->assertSee(__('auth.step2_list_title'))
        ->assertSee(__('auth.step2_list_hint'))
        ->assertSee(__('auth.step2_sub_list', ['way' => __('auth.step2_way_pk')]))
        ->assertSee(__('auth.step2_list_back', ['way' => __('auth.step2_way_pk')]))
        // the list takes the body's place
        ->assertDontSee(__('auth.step2_pk_use'))
        ->assertDontSee(__('auth.step2_back'));
    expect(oneWayRows($page->html()))->toBe([__('auth.step2_opt_app'), __('auth.recovery_label')])
        ->and($page->html())->not->toContain('auth-step-tag');

    $page->call('closeMethods')
        ->assertSet('methodsOpen', false)
        ->assertDispatched('auth-focus', field: 'step2-other')
        ->assertSee(__('auth.step2_pk_use'));

    // from the code: the passkey first, tagged «An toàn nhất», the recovery code last
    $page->call('useMethod', 'code')->assertDispatched('auth-focus', field: 'code')->call('openMethods');
    expect(oneWayRows($page->html()))->toBe([__('auth.step2_opt_pk'), __('auth.recovery_label')])
        ->and(substr_count($page->html(), 'auth-step-tag'))->toBe(1);
    expect((string) preg_replace('/<!--.*?-->/s', '', $page->html()))
        ->toContain('<b>'.__('auth.step2_opt_pk').'<span class="auth-step-tag">'.__('auth.step2_safest').'</span></b>');

    // from the recovery code: the passkey, then the code
    $page->call('useMethod', 'recovery')->call('openMethods');
    expect(oneWayRows($page->html()))->toBe([__('auth.step2_opt_pk'), __('auth.step2_opt_app')]);
    $page->assertSee(__('auth.step2_list_back', ['way' => __('auth.step2_way_recovery')]));

    // the passkey picked again: its button takes the cursor
    $page->call('useMethod', 'pk')->assertSet('methodsOpen', false)->assertDispatched('auth-focus', field: 'step2-pk')
        ->assertSee(__('auth.step2_pk_use'));
});

it('lists only the code for an emailed-code account with a passkey, and nothing without one', function (): void {
    Notification::fake();
    [$holder] = oneWayMember(false, true);

    app(Tenancy::class)->enter(1, function () use ($holder): void {
        $page = Livewire::test(EmailOtpChallenge::class)->call('openMethods');
        expect(oneWayRows($page->html()))->toBe([__('auth.step2_opt_email')]);
        $page->assertSee(__('auth.step2_opt_email_desc', ['email' => EmailChange::mask($holder->email, '•••')]));
        // the emailed step has no recovery code
        $page->call('useMethod', 'recovery')->assertSet('method', '')->assertSet('methodsOpen', true);

        oneWayMember(false, false);
        Livewire::test(EmailOtpChallenge::class)
            ->assertDontSee(__('auth.step2_other'))
            ->call('openMethods')
            ->assertSet('methodsOpen', false);
    });
});

it('takes a recovery code only once it was picked from the list', function (): void {
    [$user] = oneWayMember(true, false);
    $recovery = $user->two_factor_recovery_codes[0];

    $page = Livewire::test(TwoFactorChallenge::class)
        ->assertDontSee(__('auth.step2_hint_recovery'))
        ->set('code', $recovery)
        ->call('verify')
        ->assertHasErrors('code')
        ->assertSee(__('auth.step2_err_format'));
    $this->assertGuest();
    expect(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(0)
        ->and(fn () => $page->set('method', 'recovery'))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $page->set('methodsOpen', true))->toThrow(CannotUpdateLockedPropertyException::class);

    // a way the account does not have is not taken
    $page->call('useMethod', 'pk')->assertSet('method', '');

    $page->call('useMethod', 'recovery')
        ->assertSee(__('auth.step2_sub_recovery'))
        ->assertSee(__('auth.step2_hint_recovery'))
        ->set('code', $recovery)
        ->call('verify')
        ->assertHasNoErrors()
        // signed in, and offered a passkey for this host (no passkey here yet)
        ->assertSet('phase', 'offer');
    $this->assertAuthenticatedAs($user);
});

it('keeps one budget of wrong tries across the ways', function (): void {
    $this->freezeSecond();
    [$user] = oneWayMember(true, true);
    $stranger = new SoftPasskey('site-a.test');
    $stranger->create((string) app(PasskeyService::class)->registrationOptions($user, 'site-a.test'));

    $page = Livewire::test(TwoFactorChallenge::class)->call('useMethod', 'code');
    foreach (range(1, 2) as $ignored) {
        $page->set('code', '000000')->call('verify')->assertHasErrors('code');
    }
    $page->call('useMethod', 'recovery')->set('code', 'ZZZZ-ZZZZ')->call('verify')->assertHasErrors('code');
    expect(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(3);

    // a passkey answer that is not this member's counts in the same budget
    $page->call('useMethod', 'pk')->call('passkeyBegin');
    $page->call('passkeyAnswer', $stranger->get($page->get('pkOptions')));
    expect(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(4);

    $page->call('useMethod', 'code')->set('code', '000000')->call('verify');
    expect(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(5);
    $page->set('code', '000000')->call('verify')
        ->assertSee(__('auth.too_many_attempts', ['seconds' => SecondFactorGuesses::retryIn($user)]));
    $this->assertGuest();
});

it('says the lock on the passkey way when the app codes spent the budget', function (): void {
    $this->freezeSecond();
    [$user] = oneWayMember(true, true);

    $page = Livewire::test(TwoFactorChallenge::class)->call('useMethod', 'code');
    foreach (range(1, SecondFactorGuesses::ATTEMPTS) as $ignored) {
        $page->set('code', '000000')->call('verify')->assertHasErrors('code');
    }
    expect(RateLimiter::tooManyAttempts(SecondFactorGuesses::key($user), SecondFactorGuesses::ATTEMPTS))->toBeTrue();

    // the passkey way drawn as the board's locked state: the line once, the button closed
    $page->call('openMethods')->call('useMethod', 'pk')
        ->assertSet('pkMsg', 'locked')
        ->assertSee(__('auth.step2_pk_locked'))
        ->assertDispatched('step2-passkey-locked')
        ->assertDispatched('auth-focus', field: 'step2-pk');
    expect($page->html())->toMatch('/<button type="button" id="step2-pk"[^>]*aria-disabled="true"/')
        ->and(substr_count($page->html(), e(__('auth.step2_pk_locked'))))->toBe(1);

    // and its click opens no prompt
    $page->call('passkeyBegin')->assertSet('pkState', '')->assertDispatched('step2-passkey-abort');
    $this->assertGuest();
});

it('remembers no way: a new visit opens on the safest again, and no cookie is set', function (): void {
    oneWayMember(true, true);

    $page = Livewire::test(TwoFactorChallenge::class);
    // what the screen itself keeps (the waiting member, the passkey challenge): picking adds nothing
    $keys = collect(session()->all())->keys()->sort()->values()->all();
    $page->call('useMethod', 'recovery')->assertSet('method', 'recovery');
    expect(Cookie::getQueuedCookies())->toBe([]);

    Livewire::test(TwoFactorChallenge::class)
        ->assertSet('method', '')
        ->assertSee(__('auth.step2_pk_use'))
        ->assertDontSee(__('auth.step2_hint_recovery'));
    expect(collect(session()->all())->keys()->sort()->values()->all())->toBe($keys);
});

it('makes every row a real button', function (): void {
    oneWayMember(true, true);

    $html = Livewire::test(TwoFactorChallenge::class)->call('openMethods')->html();
    expect(substr_count($html, '<button type="button" class="auth-step-opt" wire:click="useMethod('))->toBe(2)
        ->and($html)->toContain('<ul class="auth-step-list" aria-labelledby="step2-list-title">')
        ->and($html)->toContain('id="step2-list-title" tabindex="-1"')
        ->and($html)->not->toContain('aria-expanded');
});

it('closes an open passkey prompt when another way is picked', function (): void {
    oneWayMember(true, true);

    Livewire::test(TwoFactorChallenge::class)
        ->call('passkeyBegin')->assertSet('pkState', 'wait')
        ->call('openMethods')
        ->call('useMethod', 'code')
        ->assertSet('pkState', '')
        ->assertDispatched('step2-passkey-abort')
        ->assertSeeHtml('id="code"');
});
