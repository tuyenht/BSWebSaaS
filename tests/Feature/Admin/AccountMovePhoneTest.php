<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * «Chuyển sang điện thoại mới» (board 23, «Bảo mật»): the member moves their authenticator app to a
 * new phone while two-step sign-in stays on. Step 1 asks for the password and a code of the old app
 * (or one unused recovery code), step 2 shows a new secret kept on the server, step 3 takes a code
 * of the new app and only then replaces the secret (and takes the recovery code) in one go. Steps
 * cannot be skipped, «Hủy» changes nothing, staff signed in for support only look, and the move is
 * on record and told to the member. Platform staff, who cannot turn the app off, move it the same way.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
    app()->setLocale('vi');
});

/** A website member with the authenticator app on (set up one step back, so the current step is free). */
function movePhoneMember(): User
{
    $user = User::factory()->create(['password' => Hash::make('old-password-123')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    return movePhoneWithApp($user);
}

/** A platform operator (also an editor on website 1) with the authenticator app on. */
function movePhoneOperator(): User
{
    $user = User::factory()->create(['password' => Hash::make('old-password-123')]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    return movePhoneWithApp($user);
}

function movePhoneWithApp(User $user): User
{
    RateLimiter::clear('account-reauth:'.$user->id);
    RateLimiter::clear('account-2fa:'.$user->id);
    RateLimiter::clear(SecondFactorGuesses::key($user));
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));

    return $user->fresh();
}

/** @return Livewire\Features\SupportTesting\Testable */
function movePhonePage(User $user): mixed
{
    return Livewire::actingAs($user)->test(Account::class)->set('tab', 'security');
}

function movePhoneConsolePage(User $user): mixed
{
    app()->instance('request', Request::create('http://'.config('tenancy.platform_host').'/account'));

    return Livewire::actingAs($user)->test(Account::class)->set('tab', 'security');
}

function movePhoneAudits(User $user): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.2fa.moved')->where('actor_id', $user->id)->pluck('meta')->all();
}

/** The new secret the pending move shows in step 2. */
function movePhonePendingSecret(): string
{
    return (string) (session('account.tfa_move')['secret'] ?? '');
}

/** The account's two-factor columns as stored (decrypted). */
function movePhoneState(User $user): array
{
    $fresh = $user->fresh();

    return [
        'secret' => $fresh->two_factor_secret,
        'codes' => $fresh->two_factor_recovery_codes,
        'confirmed_at' => $fresh->two_factor_confirmed_at?->toIso8601String(),
    ];
}

it('moves the app to a new phone with a code of the old one, keeping two-step sign-in on and the recovery codes', function (): void {
    Notification::fake();
    $user = movePhoneMember();
    $before = movePhoneState($user);
    $oldSecret = $before['secret'];

    app(Tenancy::class)->enter(1, function () use ($user, $oldSecret): void {
        $page = movePhonePage($user)->assertSee('Chuyển sang điện thoại mới')
            ->call('openMove')->assertSet('mvStep', 1)
            ->assertSee('Bước 1/3 · Xác nhận là bạn')->assertSee('Mất điện thoại cũ? Nhập một mã khôi phục, ví dụ ABCD-2345.')
            ->set('mvPassword', 'old-password-123')->set('mvOld', substr_replace(totpCode($oldSecret), ' ', 3, 0))
            ->call('checkMove')->assertHasNoErrors()->assertSet('mvStep', 2)->assertSet('mvPassword', '')->assertSet('mvOld', '')
            ->assertSee('Bước 2/3 · Quét mã trên điện thoại mới')->assertSee('Mở ứng dụng xác thực trên điện thoại mới.');

        $new = movePhonePendingSecret();
        expect($new)->not->toBe('')->not->toBe($oldSecret);
        // the new secret is shown, never kept in the page's public state
        expect(json_encode($page->instance()->all()))->not->toContain($new);
        // nothing is changed yet: the old app still works until step 3
        expect($user->fresh()->two_factor_secret)->toBe($oldSecret);

        $page->call('moveNext')->assertSet('mvStep', 3)->assertSee('Bước 3/3 · Nhập mã trên điện thoại mới')
            ->set('mvNew', '12 34')->call('confirmMove')->assertHasErrors(['mvNew'])->assertSee('Mã gồm đúng 6 số, ví dụ 123 456.')
            ->set('mvNew', totpCode($new))->call('confirmMove')->assertHasNoErrors()->assertSet('mvStep', 4)
            ->assertSee('Đã chuyển sang điện thoại mới. Ứng dụng trên điện thoại cũ không còn dùng được.')
            ->assertSee('Mã khôi phục giữ nguyên, không cần tạo lại: còn 8/8 mã chưa dùng.')
            ->assertSet('toast', 'Đã chuyển sang điện thoại mới.')
            ->call('finishMove')->assertSet('mvStep', 0);
    });

    $after = movePhoneState($user);
    expect($after['secret'])->not->toBe($oldSecret)
        ->and($after['confirmed_at'])->toBe($before['confirmed_at'])
        ->and($after['codes'])->toBe($before['codes'])
        ->and(session('account.tfa_move'))->toBeNull();

    // the old app's codes stop working, the new app's work (a step the move did not take)
    $service = app(TwoFactorService::class);
    expect($service->verifyOnce($user->fresh(), totpCode($oldSecret, 1)))->toBeFalse()
        ->and($service->verifyOnce($user->fresh(), totpCode($after['secret'], 1)))->toBeTrue();

    expect(movePhoneAudits($user))->toHaveCount(1)
        ->and(json_decode((string) movePhoneAudits($user)[0], true))->toBe(['factor' => 'totp']);
    Notification::assertSentTo($user, TwoFactorDisabledNotification::class, function (TwoFactorDisabledNotification $notice) use ($user): bool {
        $row = $notice->toSiteDatabase($user);

        return $row['kind'] === 'security.two_factor_disabled' && ($row['data']['sentence'] ?? null) === 'moved'
            && $notice->toMail($user)->subject === 'Xác thực 2 lớp đã chuyển sang điện thoại mới';
    });
});

it('takes a recovery code only when the move finishes, and leaves it unused when cancelled', function (): void {
    Notification::fake();
    $user = movePhoneMember();
    $before = movePhoneState($user);
    $code = $before['codes'][2];

    // Step 1 with the recovery code (typed in small letters, spaced), then «Hủy» on step 2 and on step 3.
    app(Tenancy::class)->enter(1, function () use ($user, $code): void {
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', ' '.Str::lower($code).' ')
            ->call('checkMove')->assertHasNoErrors()->assertSet('mvStep', 2)->assertSet('mvUsedRecovery', true);
        expect($user->fresh()->two_factor_recovery_codes)->toContain($code);
        $page->call('cancelMove')->assertSet('mvStep', 0)->assertSet('mvUsedRecovery', false);

        $page->call('openMove')->set('mvPassword', 'old-password-123')->set('mvOld', $code)->call('checkMove')
            ->call('moveNext')->assertSet('mvStep', 3)
            ->call('cancelMove')->assertSet('mvStep', 0);
    });
    expect(movePhoneState($user))->toBe($before)
        ->and(session('account.tfa_move'))->toBeNull()
        ->and(movePhoneAudits($user))->toBe([]);
    Notification::assertNothingSent();

    // The whole move: the code is taken with the new secret, the other seven stay.
    app(Tenancy::class)->enter(1, function () use ($user, $code): void {
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', str_replace('-', '', $code))->call('checkMove')
            ->assertSet('mvStep', 2)->call('moveNext');
        // the session keeps a keyed hash of the code, never one anybody can compute from the code alone
        expect(session('account.tfa_move')['recovery'])->toBe(TwoFactorService::recoveryDigest($code))
            ->not->toBe(hash('sha256', $code));
        $page->set('mvNew', totpCode(movePhonePendingSecret()))->call('confirmMove')->assertHasNoErrors()->assertSet('mvStep', 4)
            ->assertSee('còn 7/8 mã chưa dùng (mã bạn nhập ở bước 1 đã được tính là đã dùng).');
    });

    $after = movePhoneState($user);
    expect($after['secret'])->not->toBe($before['secret'])
        ->and($after['confirmed_at'])->toBe($before['confirmed_at'])
        ->and($after['codes'])->toBe(array_values(array_filter($before['codes'], fn (string $c): bool => $c !== $code)))
        ->and(json_decode((string) movePhoneAudits($user)[0], true))->toBe(['factor' => 'recovery']);
});

it('puts the board wording on each step 1 mistake and changes nothing', function (): void {
    $user = movePhoneMember();
    $before = movePhoneState($user);

    app(Tenancy::class)->enter(1, function () use ($user, $before): void {
        $page = movePhonePage($user)->call('openMove');

        $page->call('checkMove')->assertSet('mvStep', 1)
            ->assertHasErrors(['mvPassword', 'mvOld'])->assertSee('Nhập mật khẩu bạn đang dùng.')
            ->assertSee('Nhập mã 6 số trên điện thoại cũ. Mất điện thoại cũ thì nhập một mã khôi phục.');

        $page->set('mvPassword', 'old-password-123')->set('mvOld', '12ab')->call('checkMove')->assertSet('mvStep', 1)
            ->assertHasErrors(['mvOld'])
            // recovery codes are 8 characters, ABCD-2345, as they are made (10, abcde-12345, before)
            ->assertSee('Mã chưa đúng dạng. Nhập 6 số trên điện thoại cũ (ví dụ 123 456) hoặc một mã khôi phục 8 ký tự (ví dụ ABCD-2345).');

        // a wrong password: the code is not even looked at (nor taken)
        $page->set('mvPassword', 'wrong-password')->set('mvOld', totpCode($before['secret']))->call('checkMove')->assertSet('mvStep', 1)
            ->assertHasErrors(['mvPassword'])->assertHasNoErrors(['mvOld'])
            ->assertSee('Mật khẩu chưa đúng. Gõ lại — chú ý chữ hoa và bộ gõ tiếng Việt.');

        // an expired code of the old app, then a wrong one: the input is kept
        $page->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret'], -10))->call('checkMove')
            ->assertSet('mvStep', 1)->assertHasErrors(['mvOld'])
            ->assertSee('Mã chưa đúng hoặc đã hết hạn. Mở ứng dụng trên điện thoại cũ và nhập 6 số đang hiện');
        $page->set('mvPassword', 'old-password-123')->set('mvOld', '000000')->call('checkMove')
            ->assertSet('mvStep', 1)->assertHasErrors(['mvOld'])->assertSet('mvOld', '000000');
    });

    expect(movePhoneState($user))->toBe($before)->and(session('account.tfa_move'))->toBeNull();
});

it('refuses a recovery code that was already used, or never existed, in words that fit both', function (): void {
    $user = movePhoneMember();
    $code = $user->two_factor_recovery_codes[0];
    expect(app(TwoFactorService::class)->consumeRecoveryCode($user, $code))->toBeTrue();
    $before = movePhoneState($user);

    // the account keeps only its unused codes, so a used code and a made-up one cannot be told apart
    foreach ([$code, 'zzzzz-99999'] as $typed) {
        app(Tenancy::class)->enter(1, fn () => movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', $typed)->call('checkMove')
            ->assertSet('mvStep', 1)->assertHasErrors(['mvOld'])
            ->assertSee('Mã khôi phục sai hoặc đã dùng rồi — mỗi mã chỉ dùng một lần. Kiểm tra lại, hoặc nhập một mã khác trong bộ 8 mã của bạn.')
            ->assertDontSee('Mã khôi phục này đã dùng rồi'));
    }

    expect(movePhoneState($user))->toBe($before)->and(session('account.tfa_move'))->toBeNull();
});

it('stops step 1 after five wrong codes, counting each try before its code is checked', function (): void {
    $user = movePhoneMember();
    $before = movePhoneState($user);

    app(Tenancy::class)->enter(1, function () use ($user, $before): void {
        $page = movePhonePage($user)->call('openMove')->set('mvPassword', 'old-password-123');
        foreach (range(1, 5) as $try) {
            $page->set('mvOld', '000000')->call('checkMove')->assertSet('mvStep', 1)
                ->assertSee('Mã chưa đúng hoặc đã hết hạn.');
        }
        // the sixth try is refused before its code is looked at, even a right one
        $page->set('mvOld', totpCode($before['secret']))->call('checkMove')->assertSet('mvStep', 1)
            ->assertHasErrors(['mvOld'])->assertSee('Bạn đã thử sai nhiều lần. Hãy thử lại sau');
        // counted too: a try is counted first and checked after, so tries sent side by side
        // cannot each pass the limit check before any of them is counted
        expect(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(6);
    });

    expect(movePhoneState($user))->toBe($before)->and(session('account.tfa_move'))->toBeNull();
});

/** The member's own «too many second-factor guesses» rows (the shared test database keeps older runs' rows). */
function movePhoneLocks(User $user): int
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.2fa.locked')->where('actor_id', $user->id)->count();
}

it('counts step 1 codes against the sign-in budget: wrong codes at sign-in leave fewer tries here, and the lock is on record', function (): void {
    $user = movePhoneMember();
    $before = movePhoneState($user);

    // three wrong codes at the sign-in challenge
    session(['2fa.user_id' => $user->getAuthIdentifier()]);
    foreach (range(1, 3) as $try) {
        Livewire::test(TwoFactorChallenge::class)->set('code', '000000')->call('verify')->assertHasErrors('code');
    }

    app(Tenancy::class)->enter(1, function () use ($user, $before): void {
        $page = movePhonePage($user)->call('openMove')->set('mvPassword', 'old-password-123');
        foreach (range(1, 2) as $try) {
            $page->set('mvOld', '000000')->call('checkMove')->assertSet('mvStep', 1)->assertSee('Mã chưa đúng hoặc đã hết hạn.');
        }
        expect(movePhoneLocks($user))->toBe(0);
        // the sixth guess in all is refused, even a right one, and goes on record as sign-in's lock does
        $page->set('mvOld', totpCode($before['secret']))->call('checkMove')->assertSet('mvStep', 1)
            ->assertHasErrors(['mvOld'])->assertSee('Bạn đã thử sai nhiều lần. Hãy thử lại sau');
    });

    expect(movePhoneLocks($user))->toBe(1)
        ->and(RateLimiter::availableIn(SecondFactorGuesses::key($user)))->toBeGreaterThan(300)
        ->and(movePhoneState($user))->toBe($before);
});

it('locks the sign-in challenge after five wrong codes at step 1, even for a right code', function (): void {
    $user = movePhoneMember();
    $secret = $user->two_factor_secret;

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = movePhonePage($user)->call('openMove')->set('mvPassword', 'old-password-123');
        foreach (range(1, 5) as $try) {
            $page->set('mvOld', '000000')->call('checkMove')->assertSet('mvStep', 1);
        }
    });

    session(['2fa.user_id' => $user->getAuthIdentifier()]);
    Livewire::test(TwoFactorChallenge::class)->set('code', totpCode($secret))->call('verify')
        ->assertHasErrors('code')->assertSee('Quá nhiều lần thử.')->assertNoRedirect();
    expect(movePhoneLocks($user))->toBe(1);
});

it('stops step 3 after five wrong codes of the new app, counting each try before its code is checked', function (): void {
    $user = movePhoneMember();
    $before = movePhoneState($user);

    app(Tenancy::class)->enter(1, function () use ($user, $before): void {
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret']))->call('checkMove')->call('moveNext')
            ->assertSet('mvStep', 3);
        expect(RateLimiter::attempts('account-2fa:'.$user->id))->toBe(0); // step 1 passed: its count was cleared
        foreach (range(1, 5) as $try) {
            $page->set('mvNew', '000000')->call('confirmMove')->assertSet('mvStep', 3)
                ->assertSee('Mã chưa đúng hoặc đã hết hạn. Mở ứng dụng trên điện thoại mới');
        }
        $page->set('mvNew', totpCode(movePhonePendingSecret()))->call('confirmMove')->assertSet('mvStep', 3)
            ->assertHasErrors(['mvNew'])->assertSee('Bạn đã thử sai nhiều lần. Hãy thử lại sau');
        expect(RateLimiter::attempts('account-2fa:'.$user->id))->toBe(6)
            ->and(session('account.tfa_move')['step'] ?? null)->toBe(3);
    });

    expect(movePhoneState($user))->toBe($before)->and(movePhoneAudits($user))->toBe([]);
});

it('never shows nor finishes a move that another account started in the same session', function (): void {
    $user = movePhoneMember();
    $other = movePhoneMember();
    $before = movePhoneState($user);
    $otherBefore = movePhoneState($other);

    // on opening the page: the session signed in as another account since (with the app on too)
    app(Tenancy::class)->enter(1, function () use ($user, $other, $before): void {
        movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret']))->call('checkMove')->assertSet('mvStep', 2);
        $key = implode(' ', str_split(movePhonePendingSecret(), 4));
        movePhonePage($other)->assertSet('mvStep', 0)->assertDontSee($key)->assertDontSee('Bước 2/3');
    });
    expect(session('account.tfa_move'))->toBeNull();

    // on any redraw of step 2, and on any step: the record names another account
    app(Tenancy::class)->enter(1, function () use ($user, $other, $before): void {
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret'], 1))->call('checkMove')->assertSet('mvStep', 2);
        $key = implode(' ', str_split(movePhonePendingSecret(), 4));
        session()->put('account.tfa_move', [...session('account.tfa_move'), 'user' => $other->id]);
        $page->call('$refresh')->assertSet('mvStep', 0)->assertSet('toastTone', 'info')->assertDontSee($key);
        expect(session('account.tfa_move'))->toBeNull();

        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret'], 2))->call('checkMove')
            ->call('moveNext')->assertSet('mvStep', 3);
        session()->put('account.tfa_move', [...session('account.tfa_move'), 'user' => $other->id]);
        $page->call('confirmMove')->assertSet('mvStep', 0)->assertSet('toastTone', 'info');
        expect(session('account.tfa_move'))->toBeNull();
    });

    expect(movePhoneState($user))->toBe($before)->and(movePhoneState($other))->toBe($otherBefore)
        ->and(movePhoneAudits($user))->toBe([])->and(movePhoneAudits($other))->toBe([]);
});

it('refuses a wrong code of the new app and keeps the old secret', function (): void {
    $user = movePhoneMember();
    $before = movePhoneState($user);

    app(Tenancy::class)->enter(1, function () use ($user, $before): void {
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret']))->call('checkMove')->call('moveNext');
        // a code of the OLD app does not prove the new phone
        $page->set('mvNew', totpCode($before['secret'], 1))->call('confirmMove')->assertSet('mvStep', 3)->assertHasErrors(['mvNew'])
            ->assertSee('Mã chưa đúng hoặc đã hết hạn. Mở ứng dụng trên điện thoại mới và nhập 6 số đang hiện');
        $page->set('mvNew', totpCode(movePhonePendingSecret(), -10))->call('confirmMove')->assertSet('mvStep', 3)->assertHasErrors(['mvNew']);
        // «Quay lại» shows the same new code; «Hủy» drops it
        $pending = movePhonePendingSecret();
        $page->call('moveBack')->assertSet('mvStep', 2)->assertSet('mvNew', '');
        expect(movePhonePendingSecret())->toBe($pending);
        $page->call('cancelMove')->assertSet('mvStep', 0);
    });

    expect(movePhoneState($user))->toBe($before)->and(session('account.tfa_move'))->toBeNull();
});

it('cannot skip a step by calling a later one directly', function (): void {
    $user = movePhoneMember();
    $before = movePhoneState($user);

    app(Tenancy::class)->enter(1, function () use ($user, $before): void {
        // nothing open: step 1, step 2 → 3 and the confirm do nothing
        movePhonePage($user)
            ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret']))->call('checkMove')
            ->assertSet('mvStep', 0)
            ->call('moveNext')->assertSet('mvStep', 0)
            ->set('mvNew', '123456')->call('confirmMove')->assertSet('mvStep', 0);
        expect(session('account.tfa_move'))->toBeNull();

        // past step 1 (session on step 2), the confirm is refused until «Tiếp tục»: the move is dropped
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret'], 1))->call('checkMove')->assertSet('mvStep', 2);
        $page->set('mvNew', totpCode(movePhonePendingSecret()))->call('confirmMove')
            ->assertSet('mvStep', 0)->assertSet('toastTone', 'info');
        expect(session('account.tfa_move'))->toBeNull();

        // the step is the server's own: the page cannot set it
        expect(fn () => movePhonePage($user)->set('mvStep', 3))->toThrow(CannotUpdateLockedPropertyException::class);
    });

    expect(movePhoneState($user))->toBe($before);
});

it('drops a move left open for more than ten minutes, or overtaken by another change to the account', function (): void {
    $user = movePhoneMember();
    $before = movePhoneState($user);

    app(Tenancy::class)->enter(1, function () use ($user, $before): void {
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret']))->call('checkMove')->call('moveNext');
        $code = totpCode(movePhonePendingSecret());
        $this->travel(11)->minutes();
        $page->set('mvNew', $code)->call('confirmMove')->assertSet('mvStep', 0)->assertSet('toastTone', 'info')
            ->assertSee('Việc chuyển sang điện thoại mới đã quá 10 phút');
        $this->travelBack();
    });
    expect(movePhoneState($user))->toBe($before);

    // The account set up again with another secret meanwhile (another tab): the move is refused.
    $page = null;
    app(Tenancy::class)->enter(1, function () use ($user, $before, &$page): void {
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret'], 1))->call('checkMove')->call('moveNext');
    });
    $other = app(TwoFactorService::class)->generateSecret();
    $user->fresh()->forceFill(['two_factor_secret' => $other])->save();
    app(Tenancy::class)->enter(1, fn () => $page->set('mvNew', totpCode(movePhonePendingSecret()))->call('confirmMove')->assertSet('mvStep', 0));
    expect($user->fresh()->two_factor_secret)->toBe($other);
});

it('sends the member back to step 1 when the recovery code was used elsewhere before step 3', function (): void {
    $user = movePhoneMember();
    $code = $user->two_factor_recovery_codes[5];

    app(Tenancy::class)->enter(1, function () use ($user, $code): void {
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', $code)->call('checkMove')->call('moveNext');
        // signed in elsewhere with that same code meanwhile
        expect(app(TwoFactorService::class)->consumeRecoveryCode($user->fresh(), $code))->toBeTrue();
        $before = movePhoneState($user);
        $page->set('mvNew', totpCode(movePhonePendingSecret()))->call('confirmMove')
            ->assertSet('mvStep', 1)->assertHasErrors(['mvOld'])->assertSee('Mã khôi phục này đã dùng rồi');
        expect(movePhoneState($user))->toBe($before);
    });

    expect(movePhoneAudits($user))->toBe([])->and(session('account.tfa_move'))->toBeNull();
});

it('lets platform staff move the app on the console and on a website, where they cannot turn it off', function (string $plane): void {
    Notification::fake();
    $operator = movePhoneOperator();
    $old = $operator->two_factor_secret;

    $run = function () use ($operator, $old, $plane): void {
        $page = $plane === 'console' ? movePhoneConsolePage($operator) : movePhonePage($operator);
        $page->assertSee('Nhân sự nền tảng không tắt được xác thực 2 lớp. Đổi điện thoại thì bấm «Chuyển sang điện thoại mới»; mất điện thoại thì dùng một mã khôi phục ở bước đầu.')
            ->assertDontSee('Tài khoản chỉ còn mật khẩu bảo vệ')
            ->call('openMove')->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($old))->call('checkMove')
            ->assertSet('mvStep', 2)->call('moveNext');
        $page->set('mvNew', totpCode(movePhonePendingSecret()))->call('confirmMove')->assertHasNoErrors()->assertSet('mvStep', 4);
    };
    $plane === 'console' ? $run() : app(Tenancy::class)->enter(1, $run);

    $fresh = $operator->fresh();
    expect($fresh->two_factor_secret)->not->toBe($old)
        ->and($fresh->two_factor_confirmed_at)->not->toBeNull()
        ->and(movePhoneAudits($operator))->toHaveCount(1);
})->with(['console', 'website']);

it('only lets support staff look: every step of the move is refused during a support session', function (string $method): void {
    $user = movePhoneMember();
    $before = movePhoneState($user);

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($user);
    app(SupportSession::class)->start($user, $user, 1, 'Kiểm tra', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    app(Tenancy::class)->enter(1, fn () => movePhonePage($user)->assertSee('Chỉ xem.')
        ->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($before['secret']))->set('mvNew', '123456')
        ->call($method)->assertForbidden());

    expect(movePhoneState($user))->toBe($before)->and(session('account.tfa_move'))->toBeNull();
})->with(['openMove', 'checkMove', 'moveNext', 'moveBack', 'confirmMove', 'cancelMove', 'finishMove']);

it('offers no move while two-step sign-in is off', function (): void {
    $user = User::factory()->create(['password' => Hash::make('old-password-123')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));

    app(Tenancy::class)->enter(1, fn () => movePhonePage($user->fresh())->assertDontSee('Chuyển sang điện thoại mới')
        ->call('openMove')->assertSet('mvStep', 0));

    expect(session('account.tfa_move'))->toBeNull();
});

it('moves the app with a recovery code issued earlier as 10 small letters and digits, typed in capitals', function (): void {
    Notification::fake();
    $user = movePhoneMember();
    $user->forceFill(['two_factor_recovery_codes' => ['abcde-12345', 'fghij-67890']])->save();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $page = movePhonePage($user)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', 'ABCDE12345')->call('checkMove')
            ->assertHasNoErrors()->assertSet('mvStep', 2)->assertSet('mvUsedRecovery', true)->call('moveNext');
        $page->set('mvNew', totpCode(movePhonePendingSecret()))->call('confirmMove')->assertHasNoErrors()->assertSet('mvStep', 4);
    });

    expect(movePhoneState($user)['codes'])->toBe(['fghij-67890']);
});
