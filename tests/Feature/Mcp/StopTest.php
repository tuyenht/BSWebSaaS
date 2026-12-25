<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\Activity\Index;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailReversalOutcome;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Events\PasswordChanged;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Mcp\Actions\EndConnectionsOfPerson;
use App\Modules\Mcp\Actions\StopConnection;
use App\Modules\Mcp\Enums\StopReason;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Rbac\Actions\AcceptPlatformInvitation;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Actions\ManagePlatformStaff;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Contracts\OutsideConnections;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

require_once __DIR__.'/helpers.php';

/*
 * What ends a connection: somebody stops it, the person is taken off the platform's staff, their password
 * changes, they remove a passkey. The next call and the next renewal are both refused. And what only refuses both while it lasts: the
 * person may not manage websites, the website's owner lets no support staff in, the authenticator app is off.
 */

beforeEach(function (): void {
    mcpWebsites();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    mcpOn();
    $this->user = mcpStaff();
    $this->a = mcpHeld($this->user, MCP_SITE_A);
    $this->b = mcpHeld($this->user, MCP_SITE_B);
});

afterEach(function (): void {
    mcpOff();
});

/** @return array{client: string, ulid: string, token: string, refresh: string} a connection in use, and what its application holds */
function mcpHeld(User $user, string $ulid): array
{
    $client = mcpRegistered();
    $resource = mcpUrl('/mcp/sites/'.$ulid);
    $given = mcpExchange([...mcpCodeForm($client, mcpCode($user, $client, ['resource' => $resource])), 'resource' => $resource])->assertOk()->json();

    return ['client' => $client, 'ulid' => $ulid, 'token' => $given['access_token'], 'refresh' => $given['refresh_token']];
}

/** @param  array{client: string, ulid: string, token: string, refresh: string}  $held */
function mcpRenew(array $held): TestResponse
{
    return mcpExchange([...mcpRefreshForm($held['client'], $held['refresh']), 'resource' => mcpUrl('/mcp/sites/'.$held['ulid'])]);
}

/** @param  array{client: string, ulid: string, token: string, refresh: string}  $held */
function mcpEnded(array $held, string $error = 'invalid_client', int $status = 401): void
{
    app(PlatformAccess::class)->forgetMemo();
    mcpCall($held['token'], $held['ulid'])->assertUnauthorized();
    mcpRenew($held)->assertStatus($status)->assertJsonPath('error', $error);
}

/** @param  array{client: string, ulid: string, token: string, refresh: string}  $held */
function mcpWorks(array $held): void
{
    app(PlatformAccess::class)->forgetMemo();
    mcpCall($held['token'], $held['ulid'])->assertOk();
    mcpRenew($held)->assertOk();
}

/** @return list<array{site_id: int, actor_id: int|null, meta: array<string, mixed>}> */
function mcpStopLines(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'mcp.connection.stopped')->orderBy('id')->get()
        ->map(fn (object $line): array => ['site_id' => $line->site_id, 'actor_id' => $line->actor_id, 'meta' => json_decode($line->meta, true)])->all();
}

it('stops a connection for good, once, with one line in the website\'s log', function (): void {
    $grant = mcpGrant($this->a['client']);
    $stop = fn (): bool => app(Tenancy::class)->enter(1, fn (): bool => app(StopConnection::class)->handle($grant->id, $this->user, StopReason::Command));

    expect($stop())->toBeTrue()->and($stop())->toBeFalse();
    $after = mcpGrant($this->a['client']);
    expect($after->revoked_at)->not->toBeNull()
        ->and($after->revoked_by_id)->toBe($this->user->id)
        ->and(DB::table('oauth_clients')->where('id', $this->a['client'])->value('revoked'))->toBeTrue()
        ->and(DB::table('oauth_access_tokens')->where('client_id', $this->a['client'])->where('revoked', false)->count())->toBe(0)
        ->and(DB::table('oauth_refresh_tokens')->where('revoked', false)->count())->toBe(1)
        ->and(mcpStopLines())->toEqual([['site_id' => 1, 'actor_id' => $this->user->id, 'meta' => ['connection' => $grant->ulid, 'reason' => 'command', 'by_platform' => true]]]);
    mcpEnded($this->a);
    mcpWorks($this->b);
});

it('stops nothing from inside another website', function (): void {
    $grant = mcpGrant($this->a['client']);

    expect(app(Tenancy::class)->enter(2, fn (): bool => app(StopConnection::class)->handle($grant->id, null, StopReason::Command)))->toBeFalse()
        ->and(mcpStopLines())->toBe([]);
    mcpWorks($this->a);
});

it('refuses a code that was not traded yet once the connection is stopped', function (): void {
    $code = mcpCode($this->user, $this->a['client']);
    $id = mcpGrant($this->a['client'])->id;
    app(Tenancy::class)->enter(1, fn () => app(StopConnection::class)->handle($id, null, StopReason::Command));

    mcpExchange(mcpCodeForm($this->a['client'], $code))->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
});

it('serves a super admin who holds no role on any website', function (): void {
    expect(DB::table('model_has_roles')->where('model_id', $this->user->id)->pluck('site_id')->all())->toBe([PermissionRegistry::PLATFORM_TEAM_ID]);
    mcpWorks($this->a);
    mcpWorks($this->b);
});

it('refuses a person while they may not manage websites, and serves them again once they may', function (Closure $change): void {
    $change($this->user->fresh());

    mcpEnded($this->a, 'invalid_grant', 400);
    mcpEnded($this->b, 'invalid_grant', 400);
    expect(mcpGrant($this->a['client'])->revoked_at)->toBeNull()->and(mcpStopLines())->toBe([]);

    mcpStaffRole($this->user->fresh(), 'super_admin');
    mcpWorks($this->a);
    mcpWorks($this->b);
})->with([
    'support' => [fn (User $user) => mcpStaffRole($user, 'support')],
    'billing' => [fn (User $user) => mcpStaffRole($user, 'billing')],
    'support, with a role on the website from before' => [function (User $user): void {
        mcpStaffRole($user, 'support');
        app(Tenancy::class)->enter(1, fn () => grantRole($user, 'owner', PermissionRegistry::TENANT_PERMISSIONS));
    }],
    'a member of the website, not staff' => [function (User $user): void {
        mcpStaffRole($user, null);
        app(Tenancy::class)->enter(1, fn () => grantRole($user, 'owner', PermissionRegistry::TENANT_PERMISSIONS));
    }],
]);

it('refuses the very next call after the person is moved to a group without the right', function (): void {
    mcpCall($this->a['token'])->assertOk();
    app(ManagePlatformStaff::class)->changeRole(mcpStaff(), $this->user->fresh(), 'super_admin', 'support');

    mcpCall($this->a['token'])->assertUnauthorized();
});

it('goes by the right to manage websites, not by the name of the group', function (): void {
    $group = app(PlatformAccess::class)->onPlatform(fn (): Role => Role::findByName('support', PermissionRegistry::GUARD));
    mcpStaffRole($this->user->fresh(), 'support');
    $group->givePermissionTo('platform.sites.manage');
    mcpWorks($this->a);

    $group->revokePermissionTo('platform.sites.manage');
    mcpEnded($this->b, 'invalid_grant', 400);
});

it('refuses, and does not break, where the right itself is not in the database', function (): void {
    mcpStaffRole($this->user->fresh(), 'support');
    DB::connection('pgsql_admin')->table('permissions')->where('name', 'platform.sites.manage')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    mcpEnded($this->a, 'invalid_grant', 400);
});

it('refuses while the website\'s owner lets no support staff in, there only, and serves again once they do', function (): void {
    mcpSupportAccess(false);

    mcpEnded($this->a, 'invalid_grant', 400);
    mcpCall($this->b['token'], MCP_SITE_B)->assertOk();
    expect(mcpGrant($this->a['client'])->revoked_at)->toBeNull()->and(mcpStopLines())->toBe([]);

    mcpSupportAccess(true);
    mcpSupportAccess(false, 2);
    mcpWorks($this->a);
    mcpEnded($this->b, 'invalid_grant', 400);
});

it('ends every connection of a person taken off the staff, for good, and nobody else\'s', function (): void {
    $waiting = mcpRegistered();
    $code = mcpCode($this->user, $waiting);
    $other = mcpHeld(mcpStaff(), MCP_SITE_A);
    mcpOffStaff($this->user);

    // invited back: nothing of before works again
    mcpStaffRole($this->user->fresh(), 'super_admin');
    mcpEnded($this->a);
    mcpEnded($this->b);
    mcpExchange(mcpCodeForm($waiting, $code))->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    mcpWorks($other);
    // the websites' own rows stay as they were: no website is entered for this
    expect(mcpGrant($this->a['client'])->revoked_at)->toBeNull();

    mcpWorks(mcpHeld($this->user->fresh(), MCP_SITE_A));
});

it('keeps someone off the staff when their connections could not be ended, and says so', function (): void {
    Exceptions::fake();
    DB::listen(fn (QueryExecuted $query) => str_starts_with($query->sql, 'update "oauth_clients"') ? throw new RuntimeException('no answer') : null);
    mcpOffStaff($this->user);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'no answer');
    expect(app(PlatformStaffRoster::class)->roleOf($this->user))->toBeNull()->and(DB::transactionLevel())->toBe(0);
    mcpEnded($this->a, 'invalid_grant', 400);
});

it('ends what a failed ending left behind when the person joins the staff again', function (Closure $joins): void {
    Exceptions::fake();
    $fails = true;
    DB::listen(function (QueryExecuted $query) use (&$fails): void {
        if ($fails && str_starts_with($query->sql, 'update "oauth_clients"')) {
            $fails = false;
            throw new RuntimeException('no answer');
        }
    });
    mcpOffStaff($this->user);
    expect($fails)->toBeFalse();

    $joins($this->user->fresh());
    expect(app(PlatformStaffRoster::class)->roleOf($this->user->fresh()))->toBe('super_admin');
    mcpEnded($this->a);
    mcpEnded($this->b);

    mcpWorks(mcpHeld($this->user->fresh(), MCP_SITE_A));
})->with([
    'by an invitation' => [fn (User $user) => app(AcceptPlatformInvitation::class)
        ->asSignedInUser(app(InvitePlatformStaff::class)->handle(mcpStaff(), $user->email, 'super_admin')->token, $user)],
    'on the server itself' => [fn (User $user) => test()->artisan('rbac:bootstrap-super-admin', ['--email' => $user->email, '--name' => 'Ops'])->assertSuccessful()->run()],
]);

it('shows the platform in the website\'s log, never the name of its staff', function (): void {
    config(['admin.brand.name' => 'Nền Tảng Thử']);
    enableMembers();
    $form = mcpCodeForm($this->a['client'], mcpCode($this->user, $this->a['client'], ['scope' => 'mcp:read']));
    app('auth')->forgetGuards();
    mcpExchange($form)->assertOk();
    mcpExchange($form)->assertStatus(400);
    $this->artisan('mcp:revoke', ['site' => 'a.test', '--user' => $this->user->email, '--force' => true])->assertSuccessful();

    // each line says it by itself: nobody was signed in for the last two
    $said = DB::connection('pgsql_admin')->table('audit_logs')->where('site_id', 1)->where('action', 'like', 'mcp.%')->pluck('meta');
    expect($said)->toHaveCount(4)->and($said->filter(fn (string $meta): bool => json_decode($meta, true)['by_platform'] ?? false))->toHaveCount(4);

    $reader = User::factory()->create(['name' => 'Ngọc Anh']);
    app(Tenancy::class)->enter(1, function () use ($reader): void {
        grantRole($reader, 'reader', ['activity.view']);
        $page = Livewire::actingAs($reader->fresh())->test(Index::class);
        $rows = $page->viewData('rows');

        expect($rows->pluck('action')->all())->toBe(['mcp.connection.stopped', 'mcp.connection.token_reused', 'mcp.connection.scopes_changed', 'mcp.connection.allowed']);
        $page->assertSee('Nền Tảng Thử')->assertDontSee('Nguyễn Thu Hà')->assertDontSee($this->user->email);
        foreach ($rows->pluck('ulid') as $row) {
            $page->call('openDetail', $row)->assertSet('open', $row)->assertSee('Nền Tảng Thử')->assertDontSee('Nguyễn Thu Hà')->assertDontSee($this->user->email);
        }
    });
});

it('refuses a person while their authenticator app is off, and serves them again once it is on', function (): void {
    $this->user->forceFill(['two_factor_confirmed_at' => null])->save();

    mcpEnded($this->a, 'invalid_grant', 400);
    mcpEnded($this->b, 'invalid_grant', 400);
    expect(mcpGrant($this->a['client'])->revoked_at)->toBeNull()->and(mcpStopLines())->toBe([]);

    $this->user->forceFill(['two_factor_confirmed_at' => now()])->save();
    mcpWorks($this->a);
    mcpWorks($this->b);
});

/** Both places where a person changes the password of an account that exists. */
dataset('ways to change a password', [
    'on the account page' => [function (User $user): void {
        app()->instance('request', Request::create(mcpUrl('/account')));
        Livewire::actingAs($user)->test(Account::class)
            ->set('current_password', 'password')->set('password', 'a-new-password-456')->set('password_confirmation', 'a-new-password-456')
            ->call('changePassword')->assertHasNoErrors();
    }],
    'through a reset link' => [function (User $user): void {
        auth()->logout();
        $token = Password::createToken($user);
        app(Tenancy::class)->enter(1, fn () => Livewire::withQueryParams(['token' => $token, 'email' => $user->email])->test(ResetPassword::class)
            ->set('password', 'a-new-password-456')->set('password_confirmation', 'a-new-password-456')
            ->call('resetPassword')->assertHasNoErrors());
    }],
]);

it('ends every connection of a person whose password changes, and nobody else\'s', function (Closure $change): void {
    fakePwnedVerifier();
    $waiting = mcpRegistered();
    $code = mcpCode($this->user, $waiting);
    $other = mcpHeld(mcpStaff(), MCP_SITE_A);
    $change($this->user->fresh());

    expect(Hash::check('a-new-password-456', $this->user->fresh()->password))->toBeTrue();
    mcpEnded($this->a);
    mcpEnded($this->b);
    mcpExchange(mcpCodeForm($waiting, $code))->assertUnauthorized();
    mcpWorks($other);
    // the website's own row stays as it was: no website is entered for this
    expect(mcpGrant($this->a['client'])->revoked_at)->toBeNull();
})->with('ways to change a password');

it('keeps the old password when the connections could not be ended', function (Closure $change): void {
    fakePwnedVerifier();
    Event::listen(PasswordChanged::class, fn () => throw new RuntimeException('a later listener fails'));
    try {
        $change($this->user->fresh());
    } catch (RuntimeException) {
    }

    expect(Hash::check('password', $this->user->fresh()->password))->toBeTrue();
    mcpWorks($this->a);
})->with('ways to change a password');

/** A passkey of $user for the address $host, straight in the table. */
function mcpPasskey(User $user, string $host): Passkey
{
    return Passkey::query()->create(['user_id' => $user->id, 'rp_id' => $host, 'credential_id' => Str::random(22), 'credential' => [], 'name' => 'Laptop văn phòng']);
}

/** Runs $do on $user's security tab, opened on the console or, with a website's address, on website A. */
function mcpSecurityTab(User $user, string $host, Closure $do): void
{
    $onWebsite = $host !== config('tenancy.platform_host');
    app()->instance('request', Request::create("https://{$host}".($onWebsite ? '/admin/account' : '/account')));
    $open = static fn () => $do(Livewire::actingAs($user)->test(Account::class)->set('tab', 'security'));
    $onWebsite ? app(Tenancy::class)->enter(1, $open) : $open();
}

/** @return list<array<string, mixed>> the details of each line a passkey's removal left in the log */
function mcpRemovalLines(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.passkey.removed')->orderBy('id')->pluck('meta')
        ->map(fn (string $meta): array => json_decode($meta, true))->all();
}

it('says how many applications stop with a passkey, then ends the person\'s on every website and nobody else\'s', function (?string $website, string $locale, string $warning, string $toast): void {
    Notification::fake();
    $host = $website ?? config('tenancy.platform_host');
    $passkey = mcpPasskey($this->user, $host);
    // allowed but never traded its code: it ends too, and is not one of those that work
    $waiting = mcpRegistered();
    $code = mcpCode($this->user, $waiting);
    $other = mcpHeld(mcpStaff(), MCP_SITE_A);

    // after the requests above, which set the language themselves
    app()->setLocale($locale);
    mcpSecurityTab($this->user->fresh(), $host, fn ($page) => $page
        ->assertDontSee($warning)
        ->call('openPasskeyRemove', $passkey->ulid)
        ->assertSeeHtmlInOrder([e(__('admin.account.dlg_pk_del_body')), e($warning)])
        ->call('removePasskey')
        ->assertSet('dialogOpen', false)
        ->assertSet('toast', $toast));

    expect($passkey->fresh())->toBeNull()
        ->and(mcpRemovalLines())->toEqual([['hostname' => $host, 'connections_ended' => 2]]);
    Notification::assertSentToTimes($this->user, TwoFactorDisabledNotification::class, 1);
    mcpEnded($this->a);
    mcpEnded($this->b);
    mcpExchange(mcpCodeForm($waiting, $code))->assertUnauthorized();
    mcpWorks($other);
    // the website's own row stays as it was: no website is entered for this
    expect(mcpGrant($this->a['client'])->revoked_at)->toBeNull();
})->with([
    'on the console' => [null],
    'on a website' => ['a.test'],
])->with([
    'in Vietnamese' => ['vi', '2 ứng dụng bạn đã cho kết nối vào website cũng sẽ dừng. Muốn dùng tiếp thì cho phép lại từ ứng dụng đó.',
        'Đã xóa khóa «Laptop văn phòng» và dừng 2 kết nối. Đã gửi thông báo tới chuông và email của bạn.'],
    'in English' => ['en', '2 applications you let connect to a website will stop too. To keep using one, allow it again from that application.',
        'Passkey "Laptop văn phòng" removed and 2 connections stopped. A notice was sent to your bell and email.'],
]);

it('counts only the applications that could still work, and ends as many as it said', function (): void {
    Notification::fake();
    $past = ['expires_at' => now()->subMinute()];
    $admin = DB::connection('pgsql_admin');
    $tokens = fn (string $client) => $admin->table('oauth_access_tokens')->where('client_id', $client);
    $lapsed = mcpHeld($this->user, MCP_SITE_A);
    $admin->table('oauth_refresh_tokens')->whereIn('access_token_id', $tokens($lapsed['client'])->pluck('id'))->update($past);
    $tokens($lapsed['client'])->update($past);
    $stopped = mcpGrant($this->a['client']);
    app(Tenancy::class)->enter(1, fn (): bool => app(StopConnection::class)->handle($stopped->id, null, StopReason::Command));
    // its access token ran out, and it can renew it
    $tokens($this->b['client'])->update($past);

    expect(app(OutsideConnections::class)->countOf($this->user->id))->toBe(1)
        ->and(app(OutsideConnections::class)->countOf(mcpStaff()->id))->toBe(0);

    $host = config('tenancy.platform_host');
    $passkey = mcpPasskey($this->user, $host);
    app()->setLocale('en');
    mcpSecurityTab($this->user->fresh(), $host, fn ($page) => $page
        ->call('openPasskeyRemove', $passkey->ulid)
        ->assertSee('1 application you let connect to a website will stop too. To keep using it, allow it again from that application.')
        ->call('removePasskey')
        ->assertSet('toast', 'Passkey "Laptop văn phòng" removed and 1 connection stopped. A notice was sent to your bell and email.'));

    expect(mcpRemovalLines())->toEqual([['hostname' => $host, 'connections_ended' => 1]])
        ->and(app(OutsideConnections::class)->countOf($this->user->id))->toBe(0);
    mcpEnded($this->b);
});

it('removes the passkey and ends the connections though the line in the log cannot be written', function (): void {
    Notification::fake();
    Exceptions::fake();
    $host = config('tenancy.platform_host');
    $passkey = mcpPasskey($this->user, $host);
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'insert into "audit_logs"') && in_array('auth.passkey.removed', $query->bindings, true)) {
            throw new RuntimeException('the log is full');
        }
    });

    mcpSecurityTab($this->user->fresh(), $host, fn ($page) => $page->call('openPasskeyRemove', $passkey->ulid)->call('removePasskey')
        ->assertSet('dialogOpen', false));

    expect($passkey->fresh())->toBeNull()->and(mcpRemovalLines())->toBe([]);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the log is full');
    Notification::assertSentToTimes($this->user, TwoFactorDisabledNotification::class, 1);
    mcpEnded($this->a);
    mcpEnded($this->b);
});

it('keeps the passkey, and tells nobody, when the connections could not be ended', function (): void {
    Notification::fake();
    $host = config('tenancy.platform_host');
    $passkey = mcpPasskey($this->user, $host);
    app()->instance(OutsideConnections::class, new class(app(EndConnectionsOfPerson::class)) implements OutsideConnections
    {
        public function __construct(private EndConnectionsOfPerson $real) {}

        public function countOf(int $userId): int
        {
            return $this->real->countOf($userId);
        }

        public function endAllOf(int $userId): int
        {
            $this->real->endAllOf($userId);

            throw new RuntimeException('fails after the connections were marked');
        }
    });

    expect(fn () => mcpSecurityTab($this->user->fresh(), $host, fn ($page) => $page->call('openPasskeyRemove', $passkey->ulid)->call('removePasskey')))
        ->toThrow(RuntimeException::class);

    expect($passkey->fresh())->not->toBeNull()->and(mcpRemovalLines())->toBe([]);
    Notification::assertNothingSent();
    mcpWorks($this->a);
    mcpWorks($this->b);
});

it('ends nothing for a passkey that is not there, or is another person\'s or another address\'s', function (): void {
    Notification::fake();
    $host = config('tenancy.platform_host');
    app()->instance('request', Request::create(mcpUrl('/account')));
    $remove = fn (string $ulid) => app(AccountPasskeys::class)->remove($this->user, $ulid);

    expect($remove((string) Str::ulid()))->toBeNull()
        ->and($remove(mcpPasskey(mcpStaff(), $host)->ulid))->toBeNull()
        ->and($remove(mcpPasskey($this->user, 'a.test')->ulid))->toBeNull()
        ->and(mcpRemovalLines())->toBe([]);
    Notification::assertNothingSent();
    mcpWorks($this->a);
    mcpWorks($this->b);
});

it('removes no passkey and ends nothing during a support session', function (): void {
    $passkey = mcpPasskey($this->user, 'a.test');
    $request = Request::create('https://a.test/admin/account');
    $request->setLaravelSession(app('session')->driver());
    app()->instance('request', $request);
    auth()->login($this->user);
    app(SupportSession::class)->start($this->user, $this->user, 1, 'Kiểm tra', now()->addMinutes(30));

    expect(app(AccountPasskeys::class)->remove($this->user, $passkey->ulid))->toBeNull()
        ->and($passkey->fresh())->not->toBeNull()
        ->and(app(OutsideConnections::class)->countOf($this->user->id))->toBe(2);
});

it('holds the person\'s row before the passkey and the applications', function (): void {
    Notification::fake();
    app()->instance('request', Request::create(mcpUrl('/account')));
    $passkey = mcpPasskey($this->user, config('tenancy.platform_host'));
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked[] = $query->sql;
    });

    app(AccountPasskeys::class)->remove($this->user, $passkey->ulid);

    $at = fn (string $pattern): int|false => collect($asked)->search(fn (string $sql): bool => preg_match($pattern, $sql) === 1);
    $person = $at('/from "users".*for update/');
    expect($person)->toBeInt()
        ->and($at('/delete from "user_passkeys"/'))->toBeGreaterThan($person)
        ->and($at('/from "oauth_clients".*for update/'))->toBeGreaterThan($person);
});

it('shows how many connections stopped in the platform\'s log, never in a website\'s', function (): void {
    $row = (new AuditLog)->forceFill(['action' => 'auth.passkey.removed', 'meta' => ['hostname' => 'a.test', 'connections_ended' => 2]]);

    expect((new AuditEntryView([], 'Bảo Sơn'))->details($row))->toBe([['label' => __('admin.audit.meta.connections_ended'), 'value' => '2']])
        ->and(AuditCatalog::SITE_VISIBLE['auth.passkey.removed'])->toBe([]);
});

/**
 * The sign-in address of $user changes; returns the token that takes the account back.
 *
 * @param  bool  $ownApp  their authenticator app has been in place for long: such staff get the address back
 */
function mcpAddressMoved(User $user, bool $ownApp): string
{
    if ($ownApp) {
        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_secret_set_at' => now()->subDays(30)])->save();
    }

    return (string) DB::transaction(function () use ($user): ?string {
        $from = $user->email;
        $user->forceFill(['email' => 'moved-'.$from])->save();

        return app(EmailChangeReversals::class)->issue($user, $from, $user->email);
    });
}

it('ends every connection of a person whose account is taken back, whether or not its earlier address returns, and nobody else\'s', function (bool $ownApp, EmailReversalOutcome $outcome): void {
    $other = mcpHeld(mcpStaff(), MCP_SITE_A);
    $earlier = $this->user->email;
    $token = mcpAddressMoved($this->user->fresh(), $ownApp);
    mcpCall($this->a['token'])->assertOk();

    expect(app(EmailChangeReversals::class)->use($token)?->outcome)->toBe($outcome);
    $now = $this->user->fresh()->email;
    expect($now === $earlier)->toBe($ownApp)->and($now)->not->toBe('moved-'.$earlier);
    mcpEnded($this->a);
    mcpEnded($this->b);
    mcpWorks($other);
})->with([
    'an authenticator app of their own: the address returns' => [true, EmailReversalOutcome::Restored],
    'staff without one: the address does not return' => [false, EmailReversalOutcome::StaffWithoutApp],
]);

it('takes nothing back when the connections could not be ended', function (): void {
    $token = mcpAddressMoved($this->user->fresh(), true);
    $before = $this->user->fresh()->getAttributes();
    Event::listen(PasswordChanged::class, fn () => throw new RuntimeException('a later listener fails'));

    expect(fn () => app(EmailChangeReversals::class)->use($token))->toThrow(RuntimeException::class, 'a later listener fails');
    expect($this->user->fresh()->getAttributes())->toBe($before)
        ->and(app(EmailChangeReversals::class)->find($token))->not->toBeNull();
    mcpWorks($this->a);
    mcpWorks($this->b);
});

it('ends every connection of a person support gives an address again, and nobody else\'s', function (): void {
    $other = mcpHeld(mcpStaff(), MCP_SITE_A);
    $this->user->fresh()->forceFill(['email' => User::unreachableEmail(), 'email_verified_at' => null])->save();
    mcpWorks($this->a);

    test()->artisan('account:give-address', [
        'account' => $this->user->ulid, 'email' => 'again@example.test', '--by' => 'Support desk', '--reason' => 'checked on the phone', '--yes' => true,
    ])->assertSuccessful()->run();

    expect($this->user->fresh()->email)->toBe('again@example.test');
    mcpEnded($this->a);
    mcpEnded($this->b);
    mcpWorks($other);
});

it('lets a person connect again after the password changed, with an application that registers anew', function (): void {
    event(new PasswordChanged($this->user));
    mcpEnded($this->a);

    test()->actingAs($this->user)->get(mcpConsentUrl($this->a['client']))->assertSee('Yêu cầu không còn dùng được');
    mcpWorks(mcpHeld($this->user, MCP_SITE_A));
});

it('lists the open connections of a website by its code or its address, and changes nothing', function (): void {
    event(new PasswordChanged($this->user));
    $code = DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('code');
    $running = mcpHeld($this->user, MCP_SITE_A);
    mcpCall($running['token'])->assertOk();

    foreach (['a.test', 'A.TEST', $code] as $given) {
        Artisan::call('mcp:revoke', ['site' => $given]);
        $shown = Artisan::output();
        expect($shown)->toContain(mcpGrant($running['client'])->ulid)
            ->not->toContain(mcpGrant($this->a['client'])->ulid)->not->toContain('nữa')
            ->toContain('Nguyễn Thu Hà')->not->toContain($this->user->email)
            ->not->toContain((string) app(Tenancy::class)->enter(2, fn (): string => McpGrant::query()->sole()->ulid));
    }
    mcpWorks($running);
});

it('lists the fifty newest open connections and says how many more there are', function (): void {
    $admin = DB::connection('pgsql_admin');
    $add = function (int $minutesAgo, bool $stopped = false, bool $applicationStopped = false) use ($admin): string {
        $client = (string) Str::uuid7();
        $admin->table('oauth_clients')->insert(['id' => $client, 'name' => 'Claude Code', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => $applicationStopped, 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('mcp_grants')->insert(['ulid' => $ulid = (string) Str::ulid(), 'site_id' => 1, 'user_id' => $this->user->id, 'oauth_client_id' => $client, 'scopes' => '{mcp:read}',
            'created_at' => now()->subMinutes($minutesAgo), 'revoked_at' => $stopped ? now() : null]);

        return $ulid;
    };
    // the connection of beforeEach is the newest; these follow it, given in another order than their times
    $open = [];
    foreach ([...range(50, 26), ...range(1, 25)] as $minutes) {
        $open[$minutes] = $add($minutes);
    }
    ksort($open);
    $closed = [$add(1, stopped: true), $add(2, applicationStopped: true)];
    $shown = function (): array {
        Artisan::call('mcp:revoke', ['site' => 'a.test']);
        preg_match_all('/\b[0-9A-HJKMNP-TV-Z]{26}\b/', $said = Artisan::output(), $found);

        return [$found[0], $said];
    };

    [$listed, $said] = $shown();
    expect($listed)->toBe([mcpGrant($this->a['client'])->ulid, ...array_slice(array_values($open), 0, 49)])
        ->and(array_intersect($closed, $listed))->toBe([])
        ->and($said)->toContain('Còn 1 kết nối đang mở nữa, được cho phép trước các kết nối trên.');

    $admin->table('mcp_grants')->where('ulid', $open[50])->update(['revoked_at' => now()]);
    [$listed, $said] = $shown();
    expect($listed)->toHaveCount(50)->and($said)->not->toContain('nữa');
});

it('stops one connection from the command line, after asking', function (): void {
    $ulid = mcpGrant($this->a['client'])->ulid;
    $ask = 'Thu hồi kết nối '.$ulid.' của website '.DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('name').'?';

    $this->artisan('mcp:revoke', ['site' => 'a.test', 'connection' => $ulid])->expectsConfirmation($ask, 'no')->expectsOutputToContain('Không có gì thay đổi.')->assertFailed();
    mcpCall($this->a['token'])->assertOk();

    $this->artisan('mcp:revoke', ['site' => 'a.test', 'connection' => $ulid])->expectsConfirmation($ask, 'yes')
        ->expectsOutputToContain('Đã thu hồi kết nối '.$ulid.'. Mã truy cập mất hiệu lực ngay.')->assertSuccessful();
    mcpEnded($this->a);
    mcpWorks($this->b);

    $this->artisan('mcp:revoke', ['site' => 'a.test', 'connection' => $ulid])->expectsOutputToContain('Kết nối này đã được thu hồi trước đó.')->assertSuccessful();
    expect(mcpStopLines())->toHaveCount(1);
});

it('stops every connection of one person on that website only', function (): void {
    $second = mcpHeld($this->user, MCP_SITE_A);
    $other = mcpHeld(mcpStaff(), MCP_SITE_A);

    $this->artisan('mcp:revoke', ['site' => 'a.test', '--user' => $this->user->email, '--force' => true])
        ->expectsOutputToContain('Đã thu hồi 2 kết nối của '.$this->user->email.'.')->assertSuccessful();
    mcpEnded($this->a);
    mcpEnded($second);
    mcpWorks($this->b);
    mcpWorks($other);

    $this->artisan('mcp:revoke', ['site' => 'a.test', '--user' => $this->user->email, '--force' => true])->expectsOutputToContain('không có kết nối nào đang mở')->assertSuccessful();
});

it('says what it did not find, and never names another website\'s connection', function (Closure $input, string $said): void {
    $this->artisan('mcp:revoke', [...$input->call($this), '--force' => true])->expectsOutputToContain($said)->assertFailed();
    expect(mcpStopLines())->toBe([]);
})->with([
    'an address that still waits for its proof' => [function (): array {
        DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 1, 'hostname' => 'waiting.test', 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);

        return ['site' => 'waiting.test'];
    }, 'Không tìm thấy website «waiting.test».'],
    'an unknown website' => [fn (): array => ['site' => 'nobody.test'], 'Không tìm thấy website «nobody.test».'],
    'another website\'s connection' => [fn (): array => ['site' => 'a.test', 'connection' => mcpGrant($this->b['client'], 2)->ulid], 'Không tìm thấy kết nối này ở website '],
    'an unknown person' => [fn (): array => ['site' => 'a.test', '--user' => 'nobody@example.test'], 'Không có tài khoản nào dùng e-mail nobody@example.test.'],
    'a connection and a person' => [fn (): array => ['site' => 'a.test', 'connection' => MCP_SITE_A, '--user' => 'x@example.test'], 'Chọn một'],
]);

it('says so when a website has no open connection', function (): void {
    event(new PasswordChanged($this->user));

    // the list and the question about one person mean the same by «open»
    foreach ([[], ['--user' => $this->user->email]] as $of) {
        $this->artisan('mcp:revoke', ['site' => 'a.test', ...$of])->expectsOutputToContain('không có kết nối nào đang mở')->assertSuccessful();
    }
});
