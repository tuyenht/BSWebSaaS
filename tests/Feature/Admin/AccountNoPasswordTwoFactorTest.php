<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/*
 * Every change to two-step sign-in on the account page asks for the password again. An account that has
 * none (it signs in with Google or Facebook only) sees those buttons off with the reason beside them,
 * and the server refuses the same actions with the same sentence. An account with a password keeps them.
 */

const NOPW_PASSWORD = 'old-password-123';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
    app()->setLocale('vi');
    Notification::fake();
});

/** A website member with a password, their authenticator app on or off. */
function nopwMember(bool $twoFactor): User
{
    $user = User::factory()->create(['password' => Hash::make(NOPW_PASSWORD)]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    RateLimiter::clear('account-reauth:'.$user->id);
    RateLimiter::clear('account-2fa:'.$user->id);
    RateLimiter::clear(SecondFactorGuesses::key($user));
    if ($twoFactor) {
        $service = app(TwoFactorService::class);
        $secret = $service->generateSecret();
        $service->enable($user, $secret, totpCode($secret, -1));
    }

    return $user->fresh();
}

/** The same account with no password on record (written past the hashing cast): a provider is its only way in. */
function nopwWithoutPassword(User $user): User
{
    User::query()->whereKey($user->id)->update(['password' => '']);

    return $user->fresh();
}

function nopwOnSite(Closure $steps): void
{
    app(Tenancy::class)->enter(1, $steps);
}

/** @return Livewire\Features\SupportTesting\Testable */
function nopwPage(User $user): mixed
{
    return Livewire::actingAs($user)->test(Account::class)->set('tab', 'security');
}

function nopwDom(mixed $page): HTMLDocument
{
    return HTMLDocument::createFromString($page->html(), LIBXML_NOERROR);
}

function nopwCard(HTMLDocument $dom, string $heading): Element
{
    $card = $dom->querySelector('section[aria-labelledby="'.$heading.'"]');
    expect($card)->not->toBeNull();

    return $card;
}

function nopwButton(Element $card, string $label): Element
{
    foreach ($card->querySelectorAll('button') as $button) {
        if (trim((string) $button->textContent) === $label) {
            return $button;
        }
    }

    throw new RuntimeException('No button «'.$label.'» in this card.');
}

/** What two-step sign-in keeps on the account, as stored (decrypted). */
function nopwState(User $user): array
{
    $fresh = $user->fresh();

    return [$fresh->two_factor_secret, $fresh->two_factor_recovery_codes, $fresh->two_factor_confirmed_at?->toIso8601String()];
}

function nopwAudits(User $user): int
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'auth.2fa.%')
        ->where('action', '!=', 'auth.2fa.enabled')->where('actor_id', $user->id)->count();
}

it('opens no two-step dialog for an account without a password, and says why', function (string $kind, bool $twoFactor): void {
    $user = nopwMember($twoFactor);
    nopwOnSite(fn () => nopwPage($user)->call('openDialog', $kind)
        ->assertSet('dialog', $kind)->assertSet('dialogOpen', true)->assertSet('toast', ''));

    $user = nopwWithoutPassword($user);
    nopwOnSite(fn () => nopwPage($user)->call('openDialog', $kind)
        ->assertSet('dialog', '')->assertSet('dialogOpen', false)
        ->assertSet('toast', __('admin.account.pk_why_no_password')));
})->with([
    'turn on' => ['enable', false],
    'new recovery codes' => ['regen', true],
    'turn off' => ['disable', true],
]);

it('refuses the action itself where the dialog was opened while there still was a password', function (string $kind, bool $twoFactor, string $method): void {
    $user = nopwMember($twoFactor);
    $before = nopwState($user);

    nopwOnSite(function () use ($user, $kind, $method): void {
        $page = nopwPage($user)->call('openDialog', $kind)->assertSet('dialogOpen', true);
        nopwWithoutPassword($user);
        auth()->setUser($user->fresh());

        // more tries than the password check allows: the reason stays, no «thử sai nhiều lần»
        foreach (['', 'gi-cung-duoc', NOPW_PASSWORD, 'a', 'b', 'c', 'd'] as $typed) {
            $page->set('confirmPassword', $typed)->call($method)->assertHasErrors('confirmPassword');
            expect($page->errors()->first('confirmPassword'))->toBe(__('admin.account.pk_why_no_password'));
        }
        $page->assertSet('tfaStep', 0)->assertSet('recoveryCodes', []);
        expect(session('account.tfa_secret'))->toBeNull();
    });

    expect(nopwState($user))->toBe($before)->and(nopwAudits($user))->toBe(0);
})->with([
    'turn on' => ['enable', false, 'startTwoFactor'],
    'new recovery codes' => ['regen', true, 'regenerateRecoveryCodes'],
    'turn off' => ['disable', true, 'disableTwoFactor'],
]);

it('keeps each dialog action working with a password', function (string $kind, bool $twoFactor, string $method): void {
    $user = nopwMember($twoFactor);
    $before = nopwState($user);

    nopwOnSite(function () use ($user, $kind, $method): void {
        $page = nopwPage($user)->call('openDialog', $kind)->set('confirmPassword', NOPW_PASSWORD)->call($method)->assertHasNoErrors();
        match ($kind) {
            'enable' => $page->assertSet('tfaStep', 1),
            'regen' => $page->assertCount('recoveryCodes', 8),
            default => $page->assertSet('dialogOpen', false),
        };
    });

    $kind === 'enable' ? expect(nopwState($user))->toBe($before) : expect(nopwState($user))->not->toBe($before);
})->with([
    'turn on' => ['enable', false, 'startTwoFactor'],
    'new recovery codes' => ['regen', true, 'regenerateRecoveryCodes'],
    'turn off' => ['disable', true, 'disableTwoFactor'],
]);

it('moves the app to a new phone only for an account with a password', function (): void {
    $user = nopwMember(true);
    $before = nopwState($user);

    nopwOnSite(function () use ($user, $before): void {
        // step 1 opens with a password, and is refused with the reason once there is none
        $page = nopwPage($user)->call('openMove')->assertSet('mvStep', 1)->assertSet('toast', '');
        nopwWithoutPassword($user);
        auth()->setUser($user->fresh());
        $page->set('mvPassword', '')->set('mvOld', totpCode($before[0]))->call('checkMove')
            ->assertSet('mvStep', 1)->assertHasErrors('mvPassword')->assertHasNoErrors('mvOld');
        expect($page->errors()->first('mvPassword'))->toBe(__('admin.account.pk_why_no_password'))
            ->and(session('account.tfa_move'))->toBeNull();

        nopwPage($user->fresh())->call('openMove')->assertSet('mvStep', 0)
            ->assertSet('toast', __('admin.account.pk_why_no_password'));

        // with a password again, the same code of the old app (never taken above) passes step 1
        User::query()->whereKey($user->id)->update(['password' => Hash::make(NOPW_PASSWORD)]);
        nopwPage($user->fresh())->call('openMove')
            ->set('mvPassword', NOPW_PASSWORD)->set('mvOld', totpCode($before[0]))->call('checkMove')
            ->assertHasNoErrors()->assertSet('mvStep', 2);
    });

    expect(nopwState($user))->toBe($before)->and(nopwAudits($user))->toBe(0);
});

it('draws the two-step buttons off with the reason once at the foot of the card', function (bool $twoFactor, array $labels): void {
    $labels = array_map(fn (string $key): string => __('admin.account.'.$key), $labels);
    $user = nopwMember($twoFactor);

    nopwOnSite(function () use ($user, $labels): void {
        $with = nopwCard(nopwDom(nopwPage($user)), 'ac-h-tfa');
        expect($with->querySelector('#ac-tfa-nopw'))->toBeNull();
        foreach ($labels as $label) {
            $button = nopwButton($with, $label);
            expect($button->hasAttribute('aria-disabled'))->toBeFalse()
                ->and($button->hasAttribute('aria-describedby'))->toBeFalse()
                ->and((string) $button->getAttribute('wire:click'))->not->toBe('');
        }

        $why = __('admin.account.pk_why_no_password');
        $without = nopwCard(nopwDom(nopwPage(nopwWithoutPassword($user))), 'ac-h-tfa');
        expect(trim((string) $without->querySelector('#ac-tfa-nopw')?->textContent))->toBe($why)
            ->and(substr_count((string) $without->textContent, $why))->toBe(1);
        foreach ($labels as $label) {
            $button = nopwButton($without, $label);
            expect($button->getAttribute('aria-disabled'))->toBe('true')
                ->and($button->getAttribute('aria-describedby'))->toBe('ac-tfa-nopw')
                ->and($button->hasAttribute('disabled'))->toBeFalse()
                ->and($button->hasAttribute('wire:click'))->toBeFalse();
        }
    });
})->with([
    'two-step sign-in off' => [false, ['tfa_start']],
    'two-step sign-in on' => [true, ['regen', 'mv_open', 'tfa_disable']],
]);

it('turns the button for new recovery codes off after a move too', function (): void {
    $user = nopwMember(true);

    nopwOnSite(function () use ($user): void {
        $page = nopwPage($user)->call('openMove')->set('mvPassword', NOPW_PASSWORD)
            ->set('mvOld', totpCode((string) $user->two_factor_secret))->call('checkMove')->call('moveNext');
        $page->set('mvNew', totpCode((string) session('account.tfa_move')['secret']))->call('confirmMove')->assertSet('mvStep', 4);
        expect(nopwButton(nopwCard(nopwDom($page), 'ac-h-tfa'), __('admin.account.regen'))->getAttribute('wire:click'))->toBe("openDialog('regen')");

        nopwWithoutPassword($user);
        auth()->setUser($user->fresh());
        $button = nopwButton(nopwCard(nopwDom($page->call('$refresh')), 'ac-h-tfa'), __('admin.account.regen'));
        expect($button->getAttribute('aria-disabled'))->toBe('true')
            ->and($button->getAttribute('aria-describedby'))->toBe('ac-tfa-nopw')
            ->and($button->hasAttribute('wire:click'))->toBeFalse();
    });
});

it('puts the reason in place of the button on the security check rows still to do', function (): void {
    $why = __('admin.account.pk_why_no_password');
    $off = nopwMember(false);
    $few = nopwMember(true);
    $few->forceFill(['two_factor_recovery_codes' => array_slice($few->two_factor_recovery_codes, 0, 2)])->save();
    $full = nopwMember(true);
    $row = fn (User $user, string $key): Element => nopwCard(nopwDom(nopwPage($user->fresh())), 'ac-h-chk')->querySelector('[data-chk="'.$key.'"]');

    nopwOnSite(function () use ($why, $off, $few, $full, $row): void {
        foreach ([[$off, 'app'], [$few, 'codes']] as [$user, $key]) {
            $with = $row($user, $key);
            expect($with->querySelector('[data-chk-btn="'.$key.'"]'))->not->toBeNull()
                ->and((string) $with->textContent)->not->toContain($why);

            $without = $row(nopwWithoutPassword($user), $key);
            expect($without->querySelector('button'))->toBeNull()
                ->and(trim((string) $without->querySelector('.ac-why')?->textContent))->toBe($why);
        }

        // a finished task reads «Đã xong», with nothing to explain; the devices row keeps its button
        nopwWithoutPassword($full);
        foreach (['app', 'codes'] as $key) {
            expect((string) $row($full, $key)->textContent)->toContain(__('admin.account.chk_done'))->not->toContain($why);
        }
        expect($row($full, 'devices')->querySelector('[data-chk-btn="devices"]'))->not->toBeNull();
    });
});

it('says how to get a password in place of asking for one the account does not have', function (): void {
    $why = __('admin.account.pk_why_no_password');
    $user = nopwMember(false);

    nopwOnSite(function () use ($user, $why): void {
        $card = nopwCard(nopwDom(nopwPage($user)), 'ac-h-pw');
        $button = $card->querySelector('.ac-foot button');
        expect($button->getAttribute('wire:click'))->toBe('changePassword')
            ->and($button->hasAttribute('aria-disabled'))->toBeFalse()
            ->and($card->querySelector('input[disabled]'))->toBeNull()
            ->and((string) $card->textContent)->not->toContain($why);

        nopwWithoutPassword($user);
        auth()->setUser($user->fresh());
        $page = nopwPage($user->fresh());
        $card = nopwCard(nopwDom($page), 'ac-h-pw');
        $button = $card->querySelector('.ac-foot button');
        expect($button->hasAttribute('wire:click'))->toBeFalse()
            ->and($button->getAttribute('aria-disabled'))->toBe('true')
            ->and($button->getAttribute('aria-describedby'))->toBe('ac-pw-nopw')
            ->and(trim((string) $card->querySelector('#ac-pw-nopw')?->textContent))->toBe($why)
            ->and($card->querySelector('input:not([disabled])'))->toBeNull();

        // a page opened before says the same, and counts no try
        foreach (['', 'a password typed here'] as $typed) {
            $page->set('current_password', $typed)->set('password', 'ghep-vai-tu-de-nho-7')->set('password_confirmation', 'ghep-vai-tu-de-nho-7')->call('changePassword')->assertSet('passwordChanged', false);
            expect($page->errors()->first('current_password'))->toBe($why);
        }
        expect(RateLimiter::attempts('account-reauth:'.$user->id))->toBe(0)
            ->and($user->fresh()->getAuthPassword())->toBe('');
    });
});

it('gives a support session its own reason, not the missing password', function (): void {
    $user = nopwWithoutPassword(nopwMember(true));
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($user);
    app(SupportSession::class)->start($user, $user, 1, 'Kiểm tra', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    nopwOnSite(function () use ($user): void {
        $page = nopwPage($user)->assertDontSee(__('admin.account.pk_why_no_password'));
        $button = nopwButton(nopwCard(nopwDom($page), 'ac-h-tfa'), __('admin.account.mv_open'));
        expect($button->hasAttribute('disabled'))->toBeTrue()
            ->and($button->getAttribute('aria-describedby'))->toBe('ac-lockwhy');
    });
});

it('never shows nor finishes a setup that another account started in the same session', function (): void {
    $user = nopwMember(false);
    $other = nopwWithoutPassword(nopwMember(false));

    nopwOnSite(function () use ($user, $other): void {
        nopwPage($user)->call('openDialog', 'enable')->set('confirmPassword', NOPW_PASSWORD)
            ->call('startTwoFactor')->assertSet('tfaStep', 1);
        expect(session('account.tfa_secret_user'))->toBe($user->id);

        // the session signed in as someone else since: the setup is gone when the page opens
        nopwPage($other)->assertSet('tfaStep', 0);
        expect(session('account.tfa_secret'))->toBeNull();

        // and on the last step of a page that was already open
        $page = nopwPage($user)->call('openDialog', 'enable')->set('confirmPassword', NOPW_PASSWORD)
            ->call('startTwoFactor')->call('twoFactorNext')->assertSet('tfaStep', 2);
        $secret = (string) session('account.tfa_secret');
        session()->put('account.tfa_secret_user', $other->id);
        $page->set('tfaCode', totpCode($secret))->call('confirmTwoFactor')->assertSet('recoveryCodes', [])
            ->assertSet('tfaStep', 0)->assertSet('toast', __('admin.account.tfa_gone'));
        expect(session('account.tfa_secret'))->toBeNull();
    });

    expect($user->fresh()->two_factor_confirmed_at)->toBeNull()
        ->and($other->fresh()->two_factor_confirmed_at)->toBeNull();
});

it('closes a setup left open too long, on either step, and says how to start again', function (int $step): void {
    $user = nopwMember(false);
    nopwOnSite(function () use ($user, $step): void {
        $page = nopwPage($user)->call('openDialog', 'enable')->set('confirmPassword', NOPW_PASSWORD)->call('startTwoFactor');
        if ($step === 2) {
            $page->call('twoFactorNext');
        }
        $page->assertSet('tfaStep', $step);
        $this->travel(11)->minutes();
        $page->call('$refresh')->assertSet('tfaStep', 0)->assertSet('toastTone', 'info')->assertSet('toast', __('admin.account.tfa_gone'));
        $button = nopwButton(nopwCard(nopwDom($page), 'ac-h-tfa'), __('admin.account.tfa_start'));
        expect($button->hasAttribute('disabled'))->toBeFalse();
        $this->travelBack();
    });
})->with([1, 2]);

it('closes a setup without a word when two-step sign-in was turned on elsewhere meanwhile', function (): void {
    $user = nopwMember(false);
    nopwOnSite(function () use ($user): void {
        $page = nopwPage($user)->call('openDialog', 'enable')->set('confirmPassword', NOPW_PASSWORD)->call('startTwoFactor');
        $service = app(TwoFactorService::class);
        $secret = $service->generateSecret();
        $service->enable($user, $secret, totpCode($secret));
        $page->call('$refresh')->assertSet('tfaStep', 0)->assertSet('toast', '');
    });
});

it('refuses platform staff without a password on the console with the same sentence', function (): void {
    $operator = User::factory()->create(['password' => Hash::make(NOPW_PASSWORD)]);
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $operator = nopwWithoutPassword($operator);
    app()->instance('request', Request::create('http://'.config('tenancy.platform_host').'/account'));

    $page = nopwPage($operator)->call('openDialog', 'enable')
        ->assertSet('dialogOpen', false)->assertSet('toast', __('admin.account.pk_why_no_password'));
    $button = nopwButton(nopwCard(nopwDom($page), 'ac-h-tfa'), __('admin.account.tfa_start'));
    expect($button->getAttribute('aria-disabled'))->toBe('true');
    $page->assertSee(__('admin.account.tfa_plat_need_body_no_password'))->assertDontSee(__('admin.account.tfa_plat_need_body'));

    $operator->forceFill(['password' => Hash::make(NOPW_PASSWORD)])->save();
    nopwPage($operator->fresh())->assertSee(__('admin.account.tfa_plat_need_body'))->assertDontSee(__('admin.account.tfa_plat_need_body_no_password'));
});

it('names the way to set a password in every language: the link of the sign-in page', function (string $locale): void {
    app()->setLocale($locale);
    $why = __('admin.account.pk_why_no_password');
    $link = str_replace(['?', '？'], '', __('auth.forgot_password'));

    expect($why)->toContain($link)->toContain('Google/Facebook')->not->toContain('«')->not->toContain('「修改密码」')
        ->and(__('admin.account.pk_no_step_no_password'))->toContain($link)
        ->and(__('admin.account.tfa_plat_need_body_no_password'))->toContain($link);

    $user = nopwWithoutPassword(nopwMember(false));
    nopwOnSite(function () use ($user, $locale, $why): void {
        app()->setLocale($locale);
        $page = nopwPage($user)->assertSee(__('admin.account.pk_no_step_no_password'))->assertDontSee(__('admin.account.pk_no_step'));
        $dom = nopwDom($page);
        expect(trim((string) nopwCard($dom, 'ac-h-tfa')->querySelector('#ac-tfa-nopw')?->textContent))->toBe($why)
            ->and(trim((string) nopwCard($dom, 'ac-h-chk')->querySelector('[data-chk="app"] .ac-why')?->textContent))->toBe($why);
        $page->call('openDialog', 'enable')->assertSet('toast', $why);
    });
})->with(['vi', 'en', 'ja', 'zh']);

it('draws a button that is off without the colours it has under the mouse', function (string $variant, string $color): void {
    $draw = fn (string $off): string => Blade::render(
        '<x-bs-admin::button :variant="$variant" :color="$color" aria-disabled="'.$off.'">Tắt</x-bs-admin::button>',
        ['variant' => $variant, 'color' => $color],
    );

    expect($draw('true'))->not->toContain('hover:')->toContain('aria-disabled:cursor-not-allowed')
        ->and($draw('false'))->toContain('hover:');
})->with([['outline', 'danger'], ['outline', 'neutral'], ['ghost', 'danger']]);

it('keeps the hover class of a solid button drawn off, as the browser may turn it on later', function (): void {
    expect(Blade::render('<x-bs-admin::button color="primary" aria-disabled="true">Lưu</x-bs-admin::button>'))
        ->toContain('hover:brightness-95')->toContain('aria-disabled:filter-none');
});
