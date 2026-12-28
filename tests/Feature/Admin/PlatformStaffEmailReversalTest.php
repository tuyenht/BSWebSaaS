<?php

use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailReversalOutcome;
use App\Modules\Admin\Support\SupportSessions;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Rbac\Actions\AcceptPlatformInvitation;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Exceptions\PlatformStaffRejectedException;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Taking back the account of a platform staff member after its sign-in email was changed: the support
 * sessions it started as other people end with it, a support link it issued before opens nothing, and
 * without an authenticator app of its own the account is not handed to whoever reads the earlier mailbox.
 * The invitations to the staff it sent around the change are withdrawn.
 */

const PSER_UA = 'Mozilla/5.0 (support desk)';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate email_change_reversals, audit_logs, site_notifications, platform_invitations restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Notification::fake();
});

function pserAddress(): string
{
    return 'ps-'.Str::lower(Str::random(12)).'@example.test';
}

/** A person with the platform role $role (none when null), and an authenticator app $appDays days old (none when null). */
function pserPerson(?string $role = 'support', ?int $appDays = null): User
{
    $user = User::factory()->create(['email' => pserAddress(), 'password' => Hash::make('old-password-123')]);
    if ($role !== null) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
        app(PlatformAccess::class)->forgetMemo();
    }
    if ($appDays !== null) {
        $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()->subDays($appDays)])->save();
    }

    return $user->fresh();
}

/** A member of website $site. */
function pserMember(int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'editor', ['entries.view']));
    app(TeamContext::class)->forget();

    return $user;
}

/** Moves $user to $to as a confirmed change does; the token that undoes it, null when there is none. */
function pserMove(User $user, string $to): ?string
{
    return DB::transaction(function () use ($user, $to): ?string {
        $from = $user->email;
        $user->forceFill(['email' => $to])->save();

        return app(EmailChangeReversals::class)->issue($user, $from, $to);
    });
}

/** $work in another browser: what this one holds is put back afterwards. */
function pserElsewhere(Closure $work): mixed
{
    $store = app('session')->driver();
    $held = $store->all();
    $store->flush();
    Auth::forgetGuards();
    try {
        return $work();
    } finally {
        $store->flush();
        $store->put($held);
        Auth::forgetGuards();
    }
}

function pserLink(User $staff, User $member, int $site = 1): string
{
    return app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail($site), $member, 'Khách nhờ sửa trang chủ', 60, PSER_UA);
}

function pserEnter(mixed $test, string $link, string $host = 'a.test'): mixed
{
    return $test->withHeader('User-Agent', PSER_UA)->get("http://{$host}/admin/support/enter?token={$link}");
}

// ── support sessions and links the account started ───────────────────────────

it('ends the support session the account started, on record, and no other staff member\'s', function (): void {
    $staff = pserPerson();
    $colleague = pserPerson();
    $token = (string) pserMove($staff, pserAddress());
    pserElsewhere(fn () => pserEnter($this, pserLink($colleague, pserMember(2), 2), 'b.test')->assertStatus(303));
    pserEnter($this, pserLink($staff, pserMember()))->assertStatus(303);
    $this->get('http://a.test/admin')->assertOk();
    $sessions = app(SupportSessions::class);
    $code = (string) array_key_first($sessions->openCodesOf($staff->id));
    expect($code)->not->toBe('');

    pserElsewhere(fn () => expect(app(EmailChangeReversals::class)->use($token))->not->toBeNull());

    $end = AuditLog::query()->where('action', SupportSessions::ENDED)->sole();
    expect($end->meta)->toBe(['why' => 'staff_taken_back'])
        ->and($end->support_session_ulid)->toBe($code)
        ->and($end->site_id)->toBe(1)
        ->and($end->actor_id)->toBe($staff->id)
        ->and($sessions->openCodesOf($staff->id))->toBe([])
        ->and($sessions->openCodesOf($colleague->id))->toHaveCount(1);
    $this->get('http://a.test/admin')->assertRedirect(route('platform.support.back', ['e' => 'ended', 's' => Site::query()->findOrFail(1)->ulid]));
    $this->assertGuest();
    expect(AuditLog::query()->where('action', SupportSessions::ENDED)->count())->toBe(1);
});

it('opens no support session with a link issued before the account was taken back', function (string $when): void {
    $staff = pserPerson();
    $token = (string) pserMove($staff, pserAddress());
    $link = pserLink($staff, pserMember());
    $takeBack = fn () => expect(app(EmailChangeReversals::class)->use($token))->not->toBeNull();
    $came = fn (): bool => true;
    if ($when === 'before it is opened') {
        $takeBack();
    } else {
        $came = justBeforeMemberLock($takeBack);
    }

    pserEnter($this, $link)->assertRedirect(route('platform.support.back', ['e' => 'link_invalid', 's' => Site::query()->findOrFail(1)->ulid]));

    $this->assertGuest();
    expect($came())->toBeTrue()
        ->and(AuditLog::query()->where('action', SupportSessions::ENTERED)->count())->toBe(0);
})->with(['before it is opened', 'as it is opened']);

it('refuses a support link that names no state of the account that issued it, and opens the one that does', function (): void {
    $staff = pserPerson();
    pserMove($staff, pserAddress());
    $member = pserMember();
    foreach ([[], ['account' => '']] as $account) {
        $link = pserLink($staff, $member);
        $key = 'support-sign-in:'.hash('sha256', $link);
        $kept = (array) Cache::get($key);
        expect($kept['account'])->toBe($staff->signInFingerprint());
        unset($kept['account']);
        Cache::put($key, [...$kept, ...$account], SupportSignIn::TOKEN_TTL);
        pserEnter($this, $link)->assertRedirectContains('e=link_invalid');
        $this->assertGuest();
    }

    pserEnter($this, pserLink($staff, $member))->assertStatus(303);
    $this->assertAuthenticatedAs($member);
});

// ── the authenticator app ────────────────────────────────────────────────────

it('gives a staff account without an app of its own no address and no reset token', function (string $role, bool $onWebsite, ?int $appDays): void {
    $staff = pserPerson($role, $appDays);
    $old = $staff->email;
    $new = pserAddress();
    $token = (string) pserMove($staff, $new);
    $use = fn () => app(EmailChangeReversals::class)->use($token);

    $result = $onWebsite ? app(Tenancy::class)->enter(1, $use) : $use();

    $fresh = $staff->fresh();
    $row = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'identity.email.reversed')->where('actor_id', $staff->id)->sole();
    expect($result?->outcome)->toBe(EmailReversalOutcome::StaffWithoutApp)
        ->and($result->resetToken)->toBeNull()
        ->and($result->previousEmail)->toBe($new)
        ->and($fresh->email)->toEndWith('@account.invalid')
        ->and($fresh->email_verified_at)->toBeNull()
        ->and($fresh->two_factor_secret)->toBeNull()
        ->and($fresh->two_factor_confirmed_at)->toBeNull()
        ->and(Hash::check('old-password-123', $fresh->password))->toBeFalse()
        ->and(DB::table('password_reset_tokens')->whereIn('email', [$old, $new, $fresh->email])->exists())->toBeFalse()
        ->and($row->actor_label)->toBe($new)
        ->and(json_decode((string) $row->meta, true))->toMatchArray(['outcome' => 'staff_without_app', 'authenticator_removed' => $appDays !== null]);
})->with(PermissionRegistry::platformRoleNames())->with(['with no website' => [false], 'on a website' => [true]])
    ->with(['its app is removed' => [1], 'it had none' => [null]]);

it('gives the address back to staff whose app stays, and to a member with or without one', function (?string $role, ?int $appDays, bool $keepsApp): void {
    $user = pserPerson($role, $appDays);
    if ($role === null) {
        app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
        app(TeamContext::class)->forget();
    }
    $old = $user->email;

    $result = app(EmailChangeReversals::class)->use((string) pserMove($user, pserAddress()));

    expect($result?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and($result->resetToken)->toBeString()
        ->and($user->fresh()->email)->toBe($old)
        ->and($user->fresh()->two_factor_confirmed_at !== null)->toBe($keepsApp);
})->with([
    'staff whose app stays' => ['super_admin', 100, true],
    'a member without an app' => [null, null, false],
    'a member whose app is removed' => [null, 1, false],
]);

it('lets no other request of a staff account hand over what was withheld', function (): void {
    $staff = pserPerson('super_admin', appDays: 1);
    $first = $staff->email;
    $earlier = (string) pserMove($staff, pserAddress());
    pserMove($staff, $first);
    $token = (string) pserMove($staff, pserAddress());
    $later = (string) pserMove($staff, pserAddress());
    $others = (string) pserMove(pserPerson('super_admin', appDays: 1), pserAddress());
    $reversals = app(EmailChangeReversals::class);
    expect($reversals->find($earlier)?->old_email)->toBe($first);

    expect($reversals->use($token)?->outcome)->toBe(EmailReversalOutcome::StaffWithoutApp)
        ->and($reversals->use($earlier))->toBeNull()
        ->and($reversals->use($later))->toBeNull()
        ->and($staff->fresh()->email)->toEndWith('@account.invalid')
        ->and($reversals->find($others))->not->toBeNull();
});

it('decides about staff by the role the account has now, not by an earlier answer', function (): void {
    $user = pserPerson(null);
    $platform = app(PlatformAccess::class);
    expect($platform->isOperator($user))->toBeFalse();
    $token = pserMove($user, pserAddress());
    $platform->onPlatform(fn () => $user->fresh()->assignRole('support'));

    expect(app(EmailChangeReversals::class)->use((string) $token)?->outcome)->toBe(EmailReversalOutcome::StaffWithoutApp);
});

// ── invitations to the staff the account sent ────────────────────────────────

/** An open invitation to the staff $by sent at $sentAt; its link's token is the address. */
function pserInvite(User $by, string $to, mixed $sentAt, array $with = []): PlatformInvitation
{
    return PlatformInvitation::query()->create([
        'email' => $to, 'role' => 'billing', 'token_hash' => PlatformInvitation::hashToken($to), 'invited_by' => $by->id,
        'sent_at' => $sentAt, 'expires_at' => now()->addDays(7), ...$with,
    ]);
}

/** @return list<string> the addresses whose invitation still waits for an answer */
function pserOpenInvitations(): array
{
    return PlatformInvitation::query()->whereNull('accepted_at')->whereNull('revoked_at')->orderBy('email')->pluck('email')->all();
}

it('withdraws at once the invitations to the staff the account sent from the line on, in one statement and on one record', function (?int $appDays, EmailReversalOutcome $outcome): void {
    $this->freezeSecond();
    $staff = pserPerson('super_admin', $appDays);
    $colleague = pserPerson('super_admin');
    $line = now()->subHours(EmailChangeReversals::LOOKBACK_HOURS);
    $first = $staff->email;
    $token = (string) pserMove($staff, pserAddress());
    pserInvite($staff, 'at-the-line@example.test', $line);
    pserInvite($staff, 'after@example.test', now(), ['role' => 'support']);
    pserInvite($staff, 'sent-again@example.test', now()->subHour(), ['created_at' => now()->subDays(20)]);
    pserInvite($staff, 'expired@example.test', now()->subHours(2), ['expires_at' => now()->subHour()]);
    pserInvite($staff, 'older@example.test', $line->copy()->subSecond());
    pserInvite($colleague, 'of-a-colleague@example.test', now());
    $joined = pserInvite($staff, 'joined@example.test', now(), ['accepted_at' => now()]);
    $gone = pserInvite($staff, 'gone@example.test', now(), ['revoked_at' => now()->subHour()]);
    pserInvite($staff, 'joined-at-the-line@example.test', $line, ['accepted_at' => now()]);
    pserInvite($staff, 'joined-before@example.test', $line->copy()->subSecond(), ['accepted_at' => now()]);
    pserInvite($colleague, 'joined-by-a-colleague@example.test', now(), ['accepted_at' => now()]);

    $updates = 0;
    DB::listen(function ($query) use (&$updates): void {
        $updates += (int) str_starts_with(ltrim($query->sql), 'update platform_invitations');
    });
    expect(app(EmailChangeReversals::class)->use($token)?->outcome)->toBe($outcome);

    expect(pserOpenInvitations())->toBe(['of-a-colleague@example.test', 'older@example.test'])
        ->and($updates)->toBe(1)
        ->and($joined->fresh()->revoked_at)->toBeNull()
        ->and($gone->fresh()->revoked_at?->equalTo(now()->subHour()))->toBeTrue()
        ->and(fn () => app(AcceptPlatformInvitation::class)->find('after@example.test'))->toThrow(PlatformStaffRejectedException::class, 'revoked');

    // those who accepted stay: how many is on the record of the account taken back
    expect(AuditLog::query()->where('action', 'identity.email.reversed')->sole()->meta)
        ->toMatchArray(['staff_invitations_accepted' => 2, 'website_invitations_accepted' => 0]);

    $row = AuditLog::query()->where('action', 'platform.staff.invitation_revoked')->sole();
    expect($row->site_id)->toBeNull()
        ->and($row->actor_id)->toBe($staff->id)
        ->and($row->actor_label)->toBe($outcome === EmailReversalOutcome::Restored ? $first : $staff->email)
        ->and($row->auditable_id)->toEqual($staff->id)
        ->and($row->meta['via'])->toBe('account_taken_back')
        ->and(explode(', ', $row->meta['role']))->toEqualCanonicalizing(['billing', 'support'])
        ->and(collect($row->meta['invitations'])->pluck('role', 'email')->sortKeys()->all())->toBe([
            'after@example.test' => 'support', 'at-the-line@example.test' => 'billing',
            'expired@example.test' => 'billing', 'sent-again@example.test' => 'billing',
        ]);
})->with([
    'the address goes back' => [30, EmailReversalOutcome::Restored],
    'the address is withheld' => [null, EmailReversalOutcome::StaffWithoutApp],
]);

it('writes nothing about invitations when the account sent none', function (): void {
    pserInvite(pserPerson('super_admin'), 'of-a-colleague@example.test', now());

    app(EmailChangeReversals::class)->use((string) pserMove(pserPerson('super_admin'), pserAddress()));

    expect(pserOpenInvitations())->toBe(['of-a-colleague@example.test'])
        ->and(AuditLog::query()->where('action', 'platform.staff.invitation_revoked')->exists())->toBeFalse();
});

it('takes nothing back when the withdrawal cannot be put on record, and the link works again after', function (): void {
    $staff = pserPerson('super_admin', 30);
    $token = (string) pserMove($staff, pserAddress());
    pserInvite($staff, 'after@example.test', now());
    $fails = true;
    DB::connection('pgsql')->beforeExecuting(function (string $sql, array $bindings) use (&$fails): void {
        if ($fails && str_starts_with($sql, 'insert into "audit_logs"') && in_array('platform.staff.invitation_revoked', $bindings, true)) {
            $fails = false;
            DB::select('select 1/0');
        }
    });

    expect(fn () => app(EmailChangeReversals::class)->use($token))->toThrow(QueryException::class)
        ->and($fails)->toBeFalse()
        ->and(pserOpenInvitations())->toBe(['after@example.test'])
        ->and(app(EmailChangeReversals::class)->use($token)?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and(pserOpenInvitations())->toBe([]);
});

it('withdraws them on a website\'s page too, as rows of no website', function (): void {
    $staff = pserPerson('super_admin');
    $token = (string) pserMove($staff, pserAddress());
    pserInvite($staff, 'after@example.test', now());

    app(Tenancy::class)->enter(1, fn () => app(EmailChangeReversals::class)->use($token));

    expect(pserOpenInvitations())->toBe([])
        ->and(AuditLog::query()->where('action', 'platform.staff.invitation_revoked')->sole()->site_id)->toBeNull();
});

it('leaves an account support gives an address again with its older invitations alone', function (): void {
    $staff = pserPerson('super_admin');
    $token = (string) pserMove($staff, pserAddress());
    pserInvite($staff, 'after@example.test', now());
    pserInvite($staff, 'older@example.test', now()->subHours(EmailChangeReversals::LOOKBACK_HOURS + 1));
    app(EmailChangeReversals::class)->use($token);

    $this->artisan('account:give-address', ['account' => $staff->ulid, 'email' => pserAddress(), '--by' => 'Support desk', '--reason' => 'checked on the phone', '--yes' => true])
        ->assertSuccessful();

    expect(pserOpenInvitations())->toBe(['older@example.test'])
        ->and(AuditLog::query()->where('action', 'platform.staff.invitation_revoked')->count())->toBe(1);
});

it('sends no invitation to the staff for a session whose account is taken back at that very moment', function (Closure $sends): void {
    $staff = pserPerson('super_admin', 10);
    $token = (string) pserMove($staff, pserAddress());
    // sent before the line, so taking the account back leaves it open
    $older = pserInvite($staff, 'older@example.test', now()->subHours(EmailChangeReversals::LOOKBACK_HOURS + 1));
    $sentAt = $older->fresh()->sent_at;
    $came = justBeforeMemberLock(fn () => app(EmailChangeReversals::class)->use($token));

    expect(fn () => $sends($staff->fresh(), $older))->toThrow(PasswordReplaced::class);

    expect($came())->toBeTrue()
        ->and(AuditLog::query()->where('action', 'identity.email.reversed')->count())->toBe(1)
        ->and(pserOpenInvitations())->toBe(['older@example.test'])
        ->and($older->fresh()->sent_at->equalTo($sentAt))->toBeTrue()
        ->and(AuditLog::query()->whereIn('action', [InvitePlatformStaff::INVITED, InvitePlatformStaff::RESENT])->exists())->toBeFalse();
})->with([
    'a new one' => [fn (User $staff) => app(InvitePlatformStaff::class)->handle($staff, 'moi@example.test', 'support')],
    'one mailed again' => [fn (User $staff, PlatformInvitation $older) => app(InvitePlatformStaff::class)->resend($staff, $older->ulid)],
]);

it('waits for an invitation the account is sending at that moment, then withdraws it', function (): void {
    $staff = pserPerson('super_admin', 10);
    $token = (string) pserMove($staff, pserAddress());
    $default = DB::getDefaultConnection();
    $sending = DB::connection('pgsql_admin');
    $waitedIn = null;

    // PHP runs one statement at a time: the invitation stays open on a second connection meanwhile
    $sending->beginTransaction();
    try {
        DB::setDefaultConnection('pgsql_admin');
        app(InvitePlatformStaff::class)->handle(User::query()->findOrFail($staff->id), 'moi@example.test', 'support');
        DB::setDefaultConnection($default);
        try {
            DB::transaction(function () use ($token): void {
                DB::statement("set local lock_timeout = '300ms'");
                app(EmailChangeReversals::class)->use($token);
            });
        } catch (QueryException $e) {
            $waitedIn = [$e->getCode(), preg_match('/^select \* from "users" where .* for update$/', $e->getSql())];
        }
        $sending->commit();
    } finally {
        DB::setDefaultConnection($default);
        $sending->transactionLevel() > 0 && $sending->rollBack();
    }

    // it waited in its first lock, holding nothing the invitation could still need
    expect($waitedIn)->toBe(['55P03', 1])
        ->and(pserOpenInvitations())->toBe(['moi@example.test'])
        ->and(app(EmailChangeReversals::class)->use($token)?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and(pserOpenInvitations())->toBe([]);
});

it('locks the sender before the invitation, as taking an account back does', function (Closure $sends): void {
    $staff = pserPerson('super_admin', 10);
    $older = pserInvite($staff, 'older@example.test', now()->subHour());
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (preg_match('/ from "(users|platform_invitations)" where .* for (update|share)$/', $query->sql, $found) === 1) {
            $locks[] = $found[1].' '.$found[2];
        }
    });

    $sends($staff, $older);

    expect($locks)->toBe(['users share', 'platform_invitations update']);
})->with([
    'a new one' => [fn (User $staff) => app(InvitePlatformStaff::class)->handle($staff, 'moi@example.test', 'support')],
    'one mailed again' => [fn (User $staff, PlatformInvitation $older) => app(InvitePlatformStaff::class)->resend($staff, $older->ulid)],
]);
