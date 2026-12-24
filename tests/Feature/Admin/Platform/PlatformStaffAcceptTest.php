<?php

use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\Platform\Staff\Accept;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Admin\Support\Staff\PlatformStaffInvitationMail;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_invitations, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->admin = User::factory()->create(['name' => 'Trần Thu Hà']);
    app(PlatformStaffRoster::class)->setRole($this->admin, 'super_admin');
    $issued = app(InvitePlatformStaff::class)->handle($this->admin, 'nhung@example.test', 'support', 'Võ Nhung');
    [$this->token, $this->invitation] = [$issued->token, $issued->invitation];
    $this->link = PlatformStaffInvitationMail::url($this->token);
});

/** How many times the staff lock was asked for while $run ran. */
function staffLocksDuring(Closure $run): int
{
    $locks = 0;
    DB::listen(function (QueryExecuted $q) use (&$locks): void {
        $locks += str_contains($q->sql, 'pg_advisory_xact_lock') ? 1 : 0;
    });
    $run();

    return $locks;
}

it('opens for a guest on the console host only', function (): void {
    $this->get($this->link)->assertOk()
        ->assertSee(__('staff.accept_summary', ['inviter' => 'Trần Thu Hà']))
        ->assertSee(PlatformStaffWords::group('support'))
        ->assertSee(__('rbac.invitation.create_account'));
    Livewire::test(Accept::class, ['token' => $this->token])->assertSet('name', 'Võ Nhung');

    $path = (string) parse_url($this->link, PHP_URL_PATH);
    $this->get('http://a.test'.$path)->assertNotFound();
    $this->get('http://'.config('tenancy.platform_host').'/staff/invitations/short')->assertNotFound();
});

it('is limited to thirty openings a minute', function (): void {
    foreach (range(1, 30) as $n) {
        $this->get($this->link)->assertOk();
    }
    $this->get($this->link)->assertTooManyRequests();
});

it('makes the account and sends the person to the console sign-in, signed out', function (): void {
    Livewire::test(Accept::class, ['token' => $this->token])
        ->set('name', 'Võ Thị Hồng Nhung')->set('password', 'Mat-khau-rat-dai-2026')->set('password_confirmation', 'Mat-khau-rat-dai-2026')
        ->call('createAccount')->assertHasNoErrors()->assertRedirect(route('platform.login'));
    $user = User::query()->where('email', 'nhung@example.test')->sole();

    expect(auth()->check())->toBeFalse()
        ->and($user->name)->toBe('Võ Thị Hồng Nhung')
        ->and(app(PlatformStaffRoster::class)->roleOf($user))->toBe('support');
    $this->get($this->link)->assertOk()->assertSee(__('staff.error_used'));
});

it('asks for a name and a strong, repeated password', function (): void {
    Livewire::test(Accept::class, ['token' => $this->token])
        ->set('name', '')->set('password', 'ngan')->set('password_confirmation', 'khac')
        ->call('createAccount')->assertHasErrors(['name', 'password']);

    expect(User::query()->where('email', 'nhung@example.test')->exists())->toBeFalse();
});

it('joins an account that is signed in as the invited address', function (): void {
    $user = User::factory()->create(['email' => 'nhung@example.test']);
    Livewire::actingAs($user)->test(Accept::class, ['token' => $this->token])
        ->assertSee(__('staff.accept_join'))->call('join')->assertRedirect(route('platform.dashboard'));

    expect(app(PlatformStaffRoster::class)->roleOf($user))->toBe('support');
});

it('signs the account out of every other place once it joins the staff', function (bool $signedIn): void {
    $user = User::factory()->create(['email' => 'nhung@example.test']);
    $devices = app(SignedInDevices::class);
    $handler = app('session.store')->getHandler();
    $older = Str::random(40);   // an ended session stays marked: a fixed id would be ended in the next test too
    $here = session()->getId();
    foreach ([$older, $here] as $sid) {
        $handler->write($sid, 'x');
        $devices->record($user, $sid, 'Mozilla Windows Chrome/1', 1);
    }

    $page = $signedIn ? Livewire::actingAs($user) : Livewire::withQueryParams([]);
    $page->test(Accept::class, ['token' => $this->token])->call('join')->assertHasNoErrors();

    expect(app(PlatformStaffRoster::class)->roleOf($user))->toBe('support')
        ->and($handler->read($older))->toBe('')
        ->and($devices->ended($user->id, SignedInDevices::keyOf($older)))->toBeTrue()
        ->and($devices->ended($user->id, SignedInDevices::keyOf($here)))->toBe(! $signedIn);
})->with(['accepted while signed in' => true, 'accepted from the link' => false]);

it('lets an account taken off the staff earlier come back, and asks for its own sign-in', function (): void {
    $user = User::factory()->withAuthenticatorApp()->create(['email' => 'nhung@example.test']);
    $password = (string) $user->password;
    $this->app->instance('request', Request::create('http://'.config('tenancy.platform_host').'/login'));
    Livewire::test(Login::class)->set('email', 'nhung@example.test')->set('password', 'password')->call('login')->assertHasErrors('email');

    Livewire::test(Accept::class, ['token' => $this->token])
        ->assertSee(__('staff.accept_existing_hint', ['email' => 'nhung@example.test']))
        ->call('join')->assertHasNoErrors()->assertRedirect(route('platform.login'));

    expect(auth()->check())->toBeFalse()
        ->and(session('status'))->toBe(__('staff.accept_joined'))
        ->and(app(PlatformStaffRoster::class)->roleOf($user))->toBe('support')
        ->and((string) $user->refresh()->password)->toBe($password)
        ->and($user->two_factor_confirmed_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'platform.staff.joined')->sole()->meta['via'] ?? null)->toBe('link');
    $this->app->instance('request', Request::create('http://'.config('tenancy.platform_host').'/login'));
    Livewire::test(Login::class)->set('email', 'nhung@example.test')->set('password', 'password')->call('login')
        ->assertRedirect(route('platform.two-factor.challenge'));
    $this->get($this->link)->assertOk()->assertSee(__('staff.error_used'));
});

it('gives no role from the link to an account whose address was never confirmed', function (): void {
    $user = User::factory()->unverified()->create(['email' => 'nhung@example.test']);
    Livewire::test(Accept::class, ['token' => $this->token])->assertSee(__('staff.error_unconfirmed'))->assertDontSee(__('staff.accept_join'))
        ->call('join')->assertHasErrors('invitation')->assertNoRedirect();

    expect(app(PlatformStaffRoster::class)->roleOf($user))->toBeNull()
        ->and($this->invitation->refresh()->accepted_at)->toBeNull();
});

it('makes no second account for an address that has one, and leaves its password alone', function (): void {
    User::factory()->create(['email' => 'nhung@example.test']);
    Livewire::test(Accept::class, ['token' => $this->token])
        ->set('name', 'A')->set('password', 'Mat-khau-rat-dai-2026')->set('password_confirmation', 'Mat-khau-rat-dai-2026')
        ->call('createAccount')->assertHasErrors('invitation');
    expect(Hash::check('Mat-khau-rat-dai-2026', (string) User::query()->where('email', 'nhung@example.test')->sole()->password))->toBeFalse();
});

it('tells someone signed in with another address to sign out, with a plain form', function (): void {
    $other = User::factory()->create(['email' => 'khac@example.test']);
    Livewire::actingAs($other)->test(Accept::class, ['token' => $this->token])
        ->assertSee(__('staff.accept_wrong_account', ['invited' => 'nhung@example.test', 'current' => 'khac@example.test']))
        ->assertSeeHtml('action="'.route('platform.logout').'"')
        ->call('join')->assertHasErrors('invitation')->assertNoRedirect();

    expect(app(PlatformStaffRoster::class)->roleOf($other))->toBeNull();
});

it('says at once that a website account, or someone on the staff already, cannot join', function (): void {
    $member = User::factory()->create(['email' => 'nhung@example.test']);
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'support', ['entries.view']));
    app(TeamContext::class)->forget();
    $this->get($this->link)->assertOk()->assertSee(__('staff.error_website_account'))->assertDontSee(__('staff.accept_join'));
    Livewire::test(Accept::class, ['token' => $this->token])->call('join')->assertHasErrors('invitation');
    Livewire::actingAs($member)->test(Accept::class, ['token' => $this->token])->call('join')->assertHasErrors('invitation');
    expect(app(PlatformStaffRoster::class)->roleOf($member))->toBeNull();

    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(PlatformStaffRoster::class)->setRole($this->admin, 'super_admin');
    app(PlatformStaffRoster::class)->setRole($member, 'billing');
    $this->get($this->link)->assertOk()->assertSee(__('staff.error_already_staff'));
});

it('says before anything is typed that the sender may no longer invite', function (): void {
    $second = User::factory()->withAuthenticatorApp()->create();
    app(PlatformStaffRoster::class)->setRole($second, 'super_admin');
    app(PlatformStaffRoster::class)->setRole($this->admin, 'support');

    Livewire::test(Accept::class, ['token' => $this->token])->assertSee(__('staff.error_no_longer_valid'))
        ->assertDontSee(__('rbac.invitation.create_account'))
        ->set('name', 'A')->set('password', 'Mat-khau-rat-dai-2026')->set('password_confirmation', 'Mat-khau-rat-dai-2026')
        ->call('createAccount')->assertHasErrors('invitation');
    expect(User::query()->where('email', 'nhung@example.test')->exists())->toBeFalse();
});

it('says why a link does nothing, and never waits for the staff lock over it', function (string $state, string $reason): void {
    $token = $this->token;
    match ($state) {
        'unknown' => $token = Str::random(64),
        'expired' => $this->travel(8)->days(),
        'withdrawn' => app(InvitePlatformStaff::class)->revoke($this->admin, $this->invitation->ulid),
    };
    $locks = staffLocksDuring(function () use ($token, $reason): void {
        Livewire::test(Accept::class, ['token' => $token])->assertSee(__('staff.error_'.$reason))
            ->assertDontSee('nhung@example.test')->assertDontSee('Trần Thu Hà')
            ->set('name', 'A')->set('password', 'Mat-khau-rat-dai-2026')->set('password_confirmation', 'Mat-khau-rat-dai-2026')
            ->call('createAccount')->assertHasErrors('invitation');
        Livewire::actingAs(User::factory()->create())->test(Accept::class, ['token' => $token])->call('join')->assertHasErrors('invitation');
    });

    expect($locks)->toBe(0)->and(User::query()->where('email', 'nhung@example.test')->exists())->toBeFalse();
})->with([['unknown', 'invalid'], ['expired', 'expired'], ['withdrawn', 'revoked']]);

it('keeps the token out of the browser\'s hands', function (): void {
    expect(fn () => Livewire::test(Accept::class, ['token' => $this->token])->set('token', Str::random(64)))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('is closed inside a support session', function (): void {
    $member = User::factory()->create(['email' => 'nhung@example.test']);
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    $this->actingAs($member);
    // Livewire's test requests skip the middleware, so nothing starts the session on them
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    app(SupportSession::class)->start($this->admin, $member, 1, 'Kiểm tra', now()->addMinutes(30));

    Livewire::test(Accept::class, ['token' => $this->token])->assertForbidden();
    expect(PlatformInvitation::query()->sole()->isOpen())->toBeTrue();
});
