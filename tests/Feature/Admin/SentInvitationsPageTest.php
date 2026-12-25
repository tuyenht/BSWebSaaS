<?php

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\NotMe;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailReversalOutcome;
use App\Modules\Admin\Support\SentInvitations;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Actions\WithdrawSentInvitation;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\SentInvitationOutcome;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Context\TenantContextMismatch;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonInterface;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The invitations an account sent around the change of its email, listed to the browser that has just
 * taken the account back and withdrawn one by one, by someone who is not signed in.
 */

const SI_PASSWORD = 'Mot-mat-khau-moi-2468';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate email_change_reversals, audit_logs, password_reset_tokens, invitations, invitation_roles, site_settings restart identity cascade');
    DB::table('users')->where('email', 'like', '%@sentinv.example.com')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    fakePwnedVerifier();
    app()->setLocale('vi');
    config(['support.mailbox' => 'hotro@nentang.test']);
    Notification::fake();
    RateLimiter::clear(ForgotPassword::fastKey('admin-not-me-invitation-ip-minute:'));
    $this->freezeSecond();
});

/** An account with a role on each of $sites. */
function siPerson(string $name = 'quan', int ...$sites): User
{
    $user = User::factory()->create(['email' => $name.'@sentinv.example.com', 'password' => Hash::make('old-password-123')]);
    foreach ($sites as $site) {
        app(Tenancy::class)->enter($site, function () use ($user): void {
            grantRole($user, 'editor', ['entries.view']);
            Role::findByName('editor', PermissionRegistry::GUARD)->forceFill(['is_system' => true, 'level' => 40])->save();
        });
    }
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** An invitation $sender sent on $site at $at, for the role «editor» of that website. */
function siInvite(int $site, User $sender, string $to, ?CarbonInterface $at = null, array $with = []): string
{
    $at ??= now();

    return app(Tenancy::class)->enter($site, function () use ($site, $sender, $to, $at, $with): string {
        $invitation = Invitation::query()->create([
            'email' => $to, 'token_hash' => hash('sha256', $to.$site), 'invited_by' => $sender->id,
            'sent_at' => $at, 'expires_at' => now()->addDays(7), ...$with,
        ]);
        $role = Role::query()->where('site_id', $site)->where('name', 'editor')->first();
        if ($role instanceof Role) {
            $invitation->roles()->attach($role->id, ['site_id' => $site]);
        }

        return $invitation->ulid;
    });
}

/** An account that may invite people to website 1, whose group «viewer» is below its own. */
function siInviter(): User
{
    $user = siPerson('quan', 1);
    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view', 'users.invite']);
        Role::findOrCreate('viewer', PermissionRegistry::GUARD)->forceFill(['is_system' => true, 'level' => 10])->save();
    });
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** $sender, signed in since before now, invites $to to website 1 as a «viewer». */
function siSends(User $sender, string $to): void
{
    app(InviteMember::class)->handle($sender, $to, [Role::findByName('viewer', PermissionRegistry::GUARD)]);
}

/** Somebody else moves the account to another address: the token of the notice's link. */
function siMoved(User $user): string
{
    return DB::transaction(function () use ($user): string {
        $old = $user->email;
        $user->forceFill(['email' => 'nguoila@sentinv.example.com'])->save();

        return (string) app(EmailChangeReversals::class)->issue($user, $old, $user->email);
    });
}

/** Press «Chặn và lấy lại tài khoản» on the console. */
function siBlock(string $token): mixed
{
    return Livewire::withQueryParams(['token' => $token])->test(NotMe::class)->call('block');
}

/** @return array<string, string> the reset link a press goes on to */
function siResetLink(mixed $pressed): array
{
    parse_str((string) parse_url((string) ($pressed->effects['redirect'] ?? ''), PHP_URL_QUERY), $query);

    return $query;
}

function siResetPage(array $link): mixed
{
    return Livewire::withQueryParams($link)->test(ResetPassword::class);
}

/** The reset page in the browser that has just taken $user's account back. */
function siTakenBack(User $user): mixed
{
    return siResetPage(siResetLink(siBlock(siMoved($user))))->assertSet('linkValid', true);
}

function siRow(string $ulid): object
{
    return DB::connection('pgsql_admin')->table('invitations')->where('ulid', $ulid)->sole();
}

/** @return list<string> the addresses listed, masked, in their order */
function siListed(mixed $page): array
{
    return array_column($page->get('invitations'), 'email');
}

function siRemoveRole(User $user, int $site): void
{
    DB::connection('pgsql_admin')->table('model_has_roles')->where('site_id', $site)->where('model_id', $user->id)->delete();
}

/** Somebody accepts the invitation of website 1 that $row is: they are a member there now. */
function siAccepted(object $row): User
{
    $member = siPerson('ngoc', 1);
    $row->update(['accepted_at' => now(), 'accepted_user_id' => $member->id]);

    return $member;
}

/** $count invitations $sender sent on $site, one a minute, the newest $newest minutes ago: «{$name}1» is the newest. */
function siMany(int $site, User $sender, string $name, int $count, int $newest = 0): void
{
    DB::connection('pgsql_admin')->table('invitations')->insert(array_map(static fn (int $i): array => [
        'ulid' => (string) Str::ulid(), 'site_id' => $site, 'email' => "{$name}{$i}@{$name}{$i}.example.com",
        'token_hash' => hash('sha256', $name.$i.'-'.$site), 'invited_by' => $sender->id, 'sent_at' => now()->subMinutes($newest + $i - 1),
        'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now(),
    ], range(1, $count)));
}

/** $user gets the role it holds on $site on $count more websites as well. */
function siJoinMore(User $user, int $site, int $count): void
{
    $admin = DB::connection('pgsql_admin');
    $role = $admin->table('model_has_roles')->where('site_id', $site)->where('model_id', $user->id)->value('role_id');
    foreach (range(1, $count) as $i) {
        $more = $admin->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => 'W'.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('model_has_roles')->insert(['site_id' => $more, 'role_id' => $role, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id]);
    }
}

/** The page of $token's link, opened (again) in this browser. */
function siOpen(string $token): mixed
{
    return Livewire::withQueryParams(['token' => $token])->test(NotMe::class);
}

function siTrashRole(User $user, int $site): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('roles')->where('id', $admin->table('model_has_roles')->where('site_id', $site)->where('model_id', $user->id)->value('role_id'))
        ->update(['deleted_at' => now()]);
}

// ── what is listed ──────────────────────────────────────────────────────────────────────
it('lists what the account sent and nobody answered, on every website it is on, last sent first', function (): void {
    $user = siPerson('quan', 1, 2);
    app(Tenancy::class)->enter(2, fn () => SiteSetting::query()->create(['group_name' => 'general', 'key' => 'timezone', 'value' => ['tz' => 'Asia/Tokyo']]));
    $at = now()->subHours(5);
    siInvite(1, $user, 'ngoc@khach.example.com', $at);
    siInvite(2, $user, 'kevin@khach.example.com', $at->copy()->addHour());

    $page = siTakenBack($user);

    expect(siListed($page))->toBe(['ke***@khach.example.com', 'ng***@khach.example.com']);
    $page->assertSee('Tài khoản này có 2 lời mời thành viên đang chờ')
        ->assertSee('Gửi từ 72 giờ trước lúc đổi email tới nay')
        ->assertSee('A · nhóm '.__('rbac.role.editor').' · gửi '.$at->copy()->setTimezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y'))
        ->assertSee('B · nhóm '.__('rbac.role.editor').' · gửi '.$at->copy()->addHour()->setTimezone('Asia/Tokyo')->format('H:i d/m/Y'))
        ->assertSeeHtml('aria-label="Hủy lời mời gửi tới ke***@khach.example.com"')
        ->assertDontSee('kevin@khach.example.com')->assertDontSee('Xem thêm')->assertDontSee('Về trang đăng nhập');
});

it('lists none but those', function (Closure $sent): void {
    $user = siPerson('quan', 1, 2);
    $sent($user);

    expect(siListed(siTakenBack($user)->assertDontSee('lời mời thành viên đang chờ')))->toBe([]);
})->with([
    'one another person sent' => [fn (User $user) => siInvite(1, siPerson('khac', 1), 'a@khach.example.com')],
    'one on a website the account is no longer on' => [function (User $user): void {
        siInvite(2, $user, 'a@khach.example.com');
        siRemoveRole($user, 2);
    }],
    'one on a website where its role is in the trash' => [function (User $user): void {
        siInvite(1, $user, 'a@khach.example.com');
        siTrashRole($user, 1);
    }],
    'one sent before the line' => [fn (User $user) => siInvite(1, $user, 'a@khach.example.com', now()->subHours(EmailChangeReversals::LOOKBACK_HOURS)->subSecond())],
    'one accepted' => [fn (User $user) => siInvite(1, $user, 'a@khach.example.com', with: ['accepted_at' => now()])],
    'one withdrawn' => [fn (User $user) => siInvite(1, $user, 'a@khach.example.com', with: ['revoked_at' => now()])],
    'one that ran out' => [fn (User $user) => siInvite(1, $user, 'a@khach.example.com', with: ['expires_at' => now()])],
]);

it('lists one sent in the very second of the line', function (): void {
    $user = siPerson('quan', 1);
    siInvite(1, $user, 'a@khach.example.com', now()->subHours(EmailChangeReversals::LOOKBACK_HOURS));

    expect(siListed(siTakenBack($user)))->toHaveCount(1);
});

it('shows three and opens the rest in place', function (): void {
    $user = siPerson('quan', 1);
    foreach (range(1, 5) as $i) {
        siInvite(1, $user, "k{$i}@khach.example.com", now()->subMinutes($i));
    }

    $html = (string) siTakenBack($user)->assertSee('Tài khoản này có 5 lời mời')->assertSee('Xem thêm 2 lời mời')->html();
    expect(substr_count($html, 'class="rp-inv-row"'))->toBe(5)
        ->and(preg_match_all('/class="rp-inv-row"[^>]*x-show="all"/', $html))->toBe(2);
});

it('gives the exact number up to the most it lists', function (): void {
    $user = siPerson('quan', 1);
    siMany(1, $user, 'k', SentInvitations::ROWS);

    siTakenBack($user)->assertCount('invitations', 100)->assertSet('moreInvitations', false)
        ->assertSee('Tài khoản này có 100 lời mời thành viên đang chờ')
        ->assertDontSee('hơn 100')->assertDontSee('Trang chỉ liệt kê');
});

it('says there are more than it lists, lists the newest of every website, and the rest once reloaded', function (): void {
    $user = siPerson('quan', 1, 2);
    // the website read first has the older ones: its 60th is the 101st of all
    siMany(1, $user, 'a', 60, newest: 41);
    siMany(2, $user, 'b', 41);
    $link = siResetLink(siBlock(siMoved($user)));

    $page = siResetPage($link)->assertCount('invitations', 100)->assertSet('moreInvitations', true)
        ->assertSee('Tài khoản này có hơn 100 lời mời thành viên đang chờ')
        ->assertDontSee('có 101')
        ->assertSeeInOrder(['</ul>', 'Trang chỉ liệt kê 100 lời mời gửi gần nhất. Hủy bớt rồi tải lại trang trong vòng 30 phút kể từ lúc chặn để thấy các lời mời cũ hơn.', 'Xem thêm 97 lời mời'], false);
    $sites = array_count_values(array_column($page->get('invitations'), 'site'));
    expect($sites)->toBe(['B' => 41, 'A' => 59])
        ->and(siListed($page)[0])->toEndWith('@b1.example.com')
        ->and(siListed($page)[99])->toEndWith('@a59.example.com')
        ->and((string) $page->html())->not->toContain('a60.example.com');

    $page->call('withdrawInvitation', $page->get('invitations.0.ulid'))->assertSet('invitations.0.state', 'withdrawn')
        ->assertSee('hơn 100');
    $again = siResetPage($link)->assertCount('invitations', 100)->assertSet('moreInvitations', false)
        ->assertSee('Tài khoản này có 100 lời mời')->assertDontSee('Trang chỉ liệt kê');
    expect(siListed($again)[99])->toEndWith('@a60.example.com');
});

it('says when the account is on more websites than it reads, on each page and with nothing to list too', function (string $where, bool $invited): void {
    $line = 'Tài khoản này thuộc nhiều website; trang chỉ xem lời mời ở 20 website. Đăng nhập rồi mở «Thành viên» của từng website còn lại để xem lời mời ở đó.';
    $user = siPerson('quan', 2);
    siJoinMore($user, 2, SentInvitations::SITES - 1);
    if ($invited) {
        siInvite(2, $user, 'ngoc@khach.example.com');
    }
    $token = siMoved($user);
    if ($where === 'address_taken') {
        siPerson('quan');
    }

    $open = function () use ($where, $token): mixed {
        $pressed = siBlock($token);

        return $where === 'reset' ? siResetPage(siResetLink($pressed))->assertSet('linkValid', true) : $pressed->assertSet('state', $where);
    };
    $draw = fn (Closure $page): mixed => $where === 'set_elsewhere' ? app(Tenancy::class)->enter(1, $page) : $page();

    // the most it reads: nothing is left out, and nothing is said
    $draw(fn () => $open()->assertCount('invitations', $invited ? 1 : 0)->assertSet('moreSites', false)
        ->assertDontSee('thuộc nhiều website')->assertDontSee('website đã xem'));

    // one website more, and the page of the same browser opened again
    siJoinMore($user, 2, 1);
    $again = (string) $draw(function () use ($where, $token): mixed {
        if ($where !== 'reset') {
            return siOpen($token)->assertSet('state', $where);
        }
        $user = User::query()->where('email', 'quan@sentinv.example.com')->sole();

        return siResetPage(['token' => Password::broker()->createToken($user), 'email' => $user->email])->assertSet('linkValid', true);
    })->assertCount('invitations', $invited ? 1 : 0)->assertSet('moreSites', true)->assertSeeHtml('<p class="rp-hint"')->assertSee($line)->html();

    expect(substr_count($again, $line))->toBe(1);
    if ($invited) {
        expect($again)->toContain('<span>Có 1 lời mời thành viên đang chờ ở 20 website đã xem</span>');
        expect(strpos($again, $line))->toBeGreaterThan((int) strpos($again, '</ul>', (int) strpos($again, 'class="rp-inv-list"')))
            ->toBeLessThan((int) strpos($again, '</section>'));
    } else {
        expect($again)->not->toContain('lời mời thành viên đang chờ')->not->toContain('Gửi từ 72 giờ')->not->toContain('class="rp-inv"');
    }
})->with(['reset', 'address_taken', 'set_elsewhere'])->with(['with an invitation' => [true], 'with none' => [false]]);

it('counts in its heading the account, or only the websites it read when there are more', function (int $websites, int $sent, string $heading): void {
    $user = siPerson('quan', 1);
    siJoinMore($user, 1, $websites - 1);
    siMany(1, $user, 'k', $sent);

    expect((string) siTakenBack($user)->html())->toContain("<span>{$heading}</span>");
})->with([
    '20 websites, one' => [20, 1, 'Tài khoản này có 1 lời mời thành viên đang chờ'],
    '20 websites, some' => [20, 3, 'Tài khoản này có 3 lời mời thành viên đang chờ'],
    '20 websites, more than it lists' => [20, 101, 'Tài khoản này có hơn 100 lời mời thành viên đang chờ'],
    '21 websites, one' => [21, 1, 'Có 1 lời mời thành viên đang chờ ở 20 website đã xem'],
    '21 websites, some' => [21, 3, 'Có 3 lời mời thành viên đang chờ ở 20 website đã xem'],
    '21 websites, as many as it lists' => [21, 100, 'Có 100 lời mời thành viên đang chờ ở 20 website đã xem'],
    '21 websites, more than it lists' => [21, 101, 'Có hơn 100 lời mời thành viên đang chờ ở 20 website đã xem'],
]);

it('says how many websites it read, and from when the minutes run, in every language', function (string $locale, string $heading, string $block): void {
    $user = siPerson('quan', 1);
    siJoinMore($user, 1, SentInvitations::SITES);
    siMany(1, $user, 'k', SentInvitations::ROWS + 1);
    $link = siResetLink(siBlock(siMoved($user)));

    app()->setLocale($locale);
    siResetPage($link)->assertSee($heading)->assertSee($block);
})->with([
    'en' => ['en', 'More than 100 member invitations are waiting for an answer on the 20 websites checked', 'within 30 minutes of the block'],
    'ja' => ['ja', '確認した20サイトの返答待ちのメンバー招待は100件を超えています', 'ブロックした時点から30分以内'],
    'zh' => ['zh', '已查看的 20 个网站中有超过 100 个成员邀请正在等待回复', '阻止账号后的 30 分钟内'],
]);

it('counts the minutes from the block: opening the page again does not start them anew', function (string $where): void {
    $user = siPerson('quan', 1);
    siMany(1, $user, 'k', SentInvitations::ROWS + 1);
    $token = siMoved($user);
    if ($where === 'address_taken') {
        siPerson('quan');
    }
    $line = 'trong vòng 30 phút kể từ lúc chặn';
    $pressed = siBlock($token);
    $link = $where === 'reset' ? siResetLink($pressed) : [];
    $again = fn (): mixed => $where === 'reset' ? siResetPage($link)->assertSet('linkValid', true) : siOpen($token);

    $this->travel(SentInvitations::MINUTES * 60 - 1)->seconds();
    $again()->assertCount('invitations', 100)->assertSee($line);

    $this->travel(1)->seconds();
    $again()->assertCount('invitations', 0)->assertDontSee($line);
})->with(['reset', 'address_taken']);

// ── withdrawing ─────────────────────────────────────────────────────────────────────────
it('withdraws one, on record in its own website, and keeps its row in place', function (): void {
    $user = siPerson('quan', 1, 2);
    $kept = siInvite(1, $user, 'ngoc@khach.example.com');
    $gone = siInvite(2, $user, 'kevin@khach.example.com', now()->subMinute());

    siTakenBack($user)->call('withdrawInvitation', $gone)
        ->assertSee('Đã hủy lời mời gửi tới ke***@khach.example.com. Liên kết trong thư không dùng được nữa.')
        ->assertSet('invitations.0.state', 'waiting')->assertSet('invitations.1.state', 'withdrawn')
        ->assertDispatched('auth-focus', field: 'inv-'.$gone)
        ->assertDontSeeHtml('aria-label="Hủy lời mời gửi tới ke***@khach.example.com"');

    $audit = AuditLog::query()->where('action', 'rbac.invitation.revoked')->sole();
    expect(siRow($gone)->revoked_at)->not->toBeNull()->and(siRow($kept)->revoked_at)->toBeNull()
        ->and($audit->site_id)->toBe(2)->and($audit->actor_id)->toBe($user->id)
        ->and($audit->actor_label)->toBe('quan@sentinv.example.com')
        ->and($audit->auditable_id)->toBe(siRow($gone)->id)
        ->and($audit->meta)->toEqual(['email' => 'kevin@khach.example.com', 'via' => 'account_taken_back']);
});

it('asks again as it writes: one that may not be withdrawn any more stays, and the row says so', function (Closure $meanwhile): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);
    $meanwhile($user, DB::connection('pgsql_admin')->table('invitations')->where('ulid', $ulid));

    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'failed')
        ->assertSee('Chưa hủy được lời mời này. Bấm «Thử lại»; vẫn không được thì báo hỗ trợ.')
        ->assertSeeHtml('aria-label="Thử hủy lại lời mời gửi tới ng***@khach.example.com"');
    expect(siRow($ulid)->revoked_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'rbac.invitation.revoked')->count())->toBe(0);
})->with([
    'another member sent it again' => [fn (User $user, $row) => $row->update(['invited_by' => siPerson('khac', 1)->id])],
    'the account left the website' => [fn (User $user) => siRemoveRole($user, 1)],
    'the account\'s role there went to the trash' => [fn (User $user) => siTrashRole($user, 1)],
    'another member sent it again, and it was accepted' => [function (User $user, $row): void {
        siAccepted($row);
        $row->update(['invited_by' => siPerson('khac', 1)->id]);
    }],
    'it was accepted, and the account left the website' => [function (User $user, $row): void {
        siAccepted($row);
        siRemoveRole($user, 1);
    }],
    'whoever accepted it was removed again, and the account left the website too' => [function (User $user, $row): void {
        siRemoveRole(siAccepted($row), 1);
        siRemoveRole($user, 1);
    }],
    'another member sent it again, and whoever accepted it was removed again' => [function (User $user, $row): void {
        siRemoveRole(siAccepted($row), 1);
        $row->update(['invited_by' => siPerson('khac', 1)->id]);
    }],
    'whoever accepted it was removed again, and it was sent before the line' => [function (User $user, $row): void {
        siRemoveRole(siAccepted($row), 1);
        $row->update(['sent_at' => now()->subHours(EmailChangeReversals::LOOKBACK_HOURS)->subSecond()]);
    }],
    'it was sent before the line' => [fn (User $user, $row) => $row->update(['sent_at' => now()->subHours(EmailChangeReversals::LOOKBACK_HOURS)->subSecond()])],
]);

it('answers that one is gone when whoever accepted it is no member now, and does not say that anybody did', function (Closure $meanwhile): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);
    $meanwhile($user, DB::connection('pgsql_admin')->table('invitations')->where('ulid', $ulid));
    $before = (array) siRow($ulid);

    // the very words of one that was withdrawn or ran out
    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'withdrawn')
        ->assertSee('Đã hủy lời mời gửi tới ng***@khach.example.com. Liên kết trong thư không dùng được nữa.')
        ->assertDontSee('đã nhận lời mời')->assertDontSee('Chưa hủy được lời mời này')->assertDontSee('ngoc@');
    expect((array) siRow($ulid))->toBe($before)
        ->and(AuditLog::query()->where('action', 'rbac.invitation.revoked')->count())->toBe(0);
})->with([
    'their account is gone' => [fn (User $user, $row) => $row->update(['accepted_at' => now()->subSeconds(5)])],
    'they were removed from the website again' => [fn (User $user, $row) => siRemoveRole(siAccepted($row), 1)],
    'they are on another website alone' => [fn (User $user, $row) => $row->update(['accepted_at' => now(), 'accepted_user_id' => siPerson('ngoc', 2)->id])],
    'their role is in the trash' => [function (User $user, $row): void {
        $ngoc = siPerson('ngoc');
        $row->update(['accepted_at' => now(), 'accepted_user_id' => $ngoc->id]);
        app(Tenancy::class)->enter(1, fn () => grantRole($ngoc, 'viewer', ['entries.view']));
        siTrashRole($ngoc, 1);
    }],
]);

it('says who accepted before the press and is a member now, and offers no button for them', function (): void {
    $user = siPerson('quan', 1);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['name' => '<b>An</b> Vinh']);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);
    siAccepted(DB::connection('pgsql_admin')->table('invitations')->where('ulid', $ulid));
    $before = (array) siRow($ulid);

    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'joined')
        ->assertSee('ng***@khach.example.com đã nhận lời mời và đã là thành viên <b>An</b> Vinh, nên không còn lời mời để hủy. Không phải người bạn mời: đăng nhập vào website đó rồi gỡ họ ở «Thành viên», hoặc nhờ người quản lý website đó gỡ.')
        ->assertDontSeeHtml('<b>An</b>')
        ->assertSeeHtml('<p class="rp-inv-note" role="status" id="inv-'.$ulid.'" tabindex="-1">')
        ->assertDispatched('auth-focus', field: 'inv-'.$ulid)
        ->assertDontSeeHtml('class="rp-inv-btn"')->assertDontSee('Chưa hủy được lời mời này')
        ->assertDontSee('ngoc@');

    // the row has no button any more, and a press made up for it changes nothing
    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'joined');
    expect((array) siRow($ulid))->toBe($before)
        ->and(AuditLog::query()->where('action', 'rbac.invitation.revoked')->count())->toBe(0);
});

it('says it on the website the invitation is on, whichever website the page is on', function (): void {
    $user = siPerson('quan', 1, 2);
    $ulid = siInvite(2, $user, 'kevin@khach.example.com');
    $token = siMoved($user);
    // before the website's transaction opens: the other connection sees only what is committed
    $kevin = siPerson('kevin');

    app(Tenancy::class)->enter(1, function () use ($token, $ulid, $kevin): void {
        $page = siResetPage(siResetLink(siBlock($token)))->assertCount('invitations', 1);
        $admin = DB::connection('pgsql_admin');
        $admin->table('invitations')->where('ulid', $ulid)->update(['accepted_at' => now(), 'accepted_user_id' => $kevin->id]);
        $role = $admin->table('roles')->where('site_id', 2)->where('name', 'editor')->value('id');
        $admin->table('model_has_roles')->insert(['site_id' => 2, 'role_id' => $role, 'model_type' => $kevin->getMorphClass(), 'model_id' => $kevin->id]);

        $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'joined')->assertSee('đã là thành viên B, nên');
        expect(app(CurrentSite::class)->id())->toBe(1);
    });
});

it('tells nobody that an invitation another person sent was accepted', function (): void {
    $user = siPerson('quan', 1);
    siInvite(1, $user, 'a@khach.example.com');
    $page = siTakenBack($user);
    $theirs = siInvite(1, siPerson('khac', 1), 'ngoc@khach.example.com');
    siAccepted(DB::connection('pgsql_admin')->table('invitations')->where('ulid', $theirs));

    $page->call('withdrawInvitation', $theirs)->assertSet('invitations.0.state', 'waiting')->assertDontSee('đã nhận lời mời');
    expect(app(SentInvitations::class)->withdraw($theirs))->toBe(SentInvitationOutcome::Failed);
});

it('writes nothing over one whose link had stopped working, and answers that it is gone', function (array $now): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);
    $now = array_map(static fn (int $seconds): CarbonInterface => now()->subSeconds($seconds), $now);
    DB::connection('pgsql_admin')->table('invitations')->where('ulid', $ulid)->update($now);
    $before = (array) siRow($ulid);

    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'withdrawn');
    expect((array) siRow($ulid))->toBe($before)
        ->and(AuditLog::query()->where('action', 'rbac.invitation.revoked')->count())->toBe(0);
})->with([
    'withdrawn already' => [['revoked_at' => 5]],
    'ran out' => [['expires_at' => 5]],
]);

it('touches no invitation it did not list, and does not say it withdrew one', function (): void {
    $user = siPerson('quan', 1);
    siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);
    $others = siInvite(1, siPerson('khac', 1), 'a@khach.example.com');
    $later = siInvite(1, $user, 'b@khach.example.com');

    foreach ([$others, $later, (string) Str::ulid(), "' or 1=1"] as $ulid) {
        $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'waiting');
        expect(app(SentInvitations::class)->withdraw($ulid))->toBe(SentInvitationOutcome::Failed);
    }
    expect(DB::connection('pgsql_admin')->table('invitations')->whereNotNull('revoked_at')->count())->toBe(0);
});

it('answers presses that come too fast in the row, withdrawing nothing', function (): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);
    RateLimiter::increment(ForgotPassword::fastKey('admin-not-me-invitation-ip-minute:'), 60, ForgotPassword::FLOORS_PER_IP_MINUTE);

    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'too_fast')->assertSee('Quá nhiều lần thử.')->assertSee('Thử lại');
    expect(siRow($ulid)->revoked_at)->toBeNull();

    RateLimiter::clear(ForgotPassword::fastKey('admin-not-me-invitation-ip-minute:'));
    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'withdrawn');
});

// ── who may ─────────────────────────────────────────────────────────────────────────────
it('gives the right to the browser that took the account back, for a while, and no longer', function (Closure $ends): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $link = siResetLink(siBlock(siMoved($user)));
    $page = siResetPage($link)->assertCount('invitations', 1);
    $ends($user, $page);

    // the page still open has every row and its state, and may do nothing with them
    $page->call('withdrawInvitation', $ulid);
    expect(siRow($ulid)->revoked_at)->toBeNull()
        ->and(app(SentInvitations::class)->withdraw($ulid))->toBe(SentInvitationOutcome::Failed)
        ->and(app(SentInvitations::class)->list())->toBe(['rows' => [], 'more' => false, 'moreSites' => false]);
})->with([
    'another browser' => [fn () => session()->invalidate()],
    'the time is up' => [fn () => test()->travel(SentInvitations::MINUTES)->minutes()],
    'the password was set in another browser' => [fn (User $user) => $user->fresh()->forceFill(['password' => Hash::make(SI_PASSWORD)])->save()],
    'somebody signed in here' => [function (): void {
        Auth::login(siPerson('khac', 1));
        Auth::logoutCurrentDevice();
    }],
]);

it('still has it a second before the time is up', function (): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);

    $this->travel(SentInvitations::MINUTES * 60 - 1)->seconds();
    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'withdrawn');
});

it('ends with the new password', function (): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);

    $page->set('password', SI_PASSWORD)->set('password_confirmation', SI_PASSWORD)->call('resetPassword')->assertHasNoErrors()
        ->assertSet('done', true)->assertSet('invitations', [])->assertDontSee('ngoc@khach.example.com');
    expect(session()->has(SentInvitations::GRANT))->toBeFalse();

    $page->call('withdrawInvitation', $ulid)->assertSet('invitations', []);
    expect(siRow($ulid)->revoked_at)->toBeNull();
});

it('shows nothing beside a dead link, an ordinary reset link, or another account\'s', function (): void {
    $user = siPerson('quan', 1);
    siInvite(1, $user, 'ngoc@khach.example.com');
    $other = siPerson('khac', 1);

    // an ordinary reset link, in a browser that took nothing back
    siResetPage(['token' => Password::broker()->createToken($user), 'email' => $user->email])
        ->assertSet('linkValid', true)->assertSet('invitations', []);

    $link = siResetLink(siBlock(siMoved($user)));
    siResetPage(['token' => Password::broker()->createToken($other), 'email' => $other->email])
        ->assertSet('linkValid', true)->assertSet('invitations', []);
    siResetPage(['token' => 'khong-dung', 'email' => $user->fresh()->email])
        ->assertSet('linkValid', false)->assertSet('invitations', [])->assertDontSee('lời mời thành viên');

    // the link dies while the page is open
    $page = siResetPage($link)->assertCount('invitations', 1);
    DB::table('password_reset_tokens')->delete();
    $page->set('password', SI_PASSWORD)->set('password_confirmation', SI_PASSWORD)->call('resetPassword')
        ->assertSet('linkValid', false)->assertSet('invitations', [])->assertDontSee('lời mời thành viên');
});

it('gives nothing for a dead «Không phải tôi» link', function (): void {
    siBlock(str_repeat('a', 64))->assertSet('state', 'dead')->assertSet('invitations', [])->assertSee('Về trang đăng nhập');
    expect(session()->has(SentInvitations::GRANT))->toBeFalse();
});

// ── the pages ───────────────────────────────────────────────────────────────────────────
it('lists them under the support box when the address could not go back, the way to sign in last', function (string $state): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $token = siMoved($user);
    if ($state === 'address_taken') {
        siPerson('quan');
    } else {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('support'));
        app(PlatformAccess::class)->forgetMemo();
    }

    $page = siBlock($token)->assertSet('state', $state)
        ->assertSeeHtmlInOrder(['hotro@nentang.test', 'Tài khoản này có 1 lời mời thành viên đang chờ', 'Hủy lời mời', 'Về trang đăng nhập']);
    expect(substr_count((string) $page->html(), 'Về trang đăng nhập'))->toBe(1);

    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'withdrawn');
    expect(siRow($ulid)->revoked_at)->not->toBeNull()
        // the address the account was found by until now, not the one no mail can reach
        ->and(AuditLog::query()->where('action', 'rbac.invitation.revoked')->sole()->actor_label)->toBe('nguoila@sentinv.example.com');
})->with(['address_taken', 'staff_without_app']);

it('lists them to someone who is no longer a member of this website, with no way to sign in there', function (): void {
    $user = siPerson('quan', 2);
    $ulid = siInvite(2, $user, 'kevin@khach.example.com');
    $token = siMoved($user);

    app(Tenancy::class)->enter(1, function () use ($token, $ulid): void {
        siBlock($token)->assertSet('state', 'set_elsewhere')->assertNoRedirect()
            ->assertSeeHtmlInOrder(['Đã chặn xong', 'Tài khoản này có 1 lời mời thành viên đang chờ', 'B · nhóm', 'Hủy lời mời'])
            ->assertDontSee('Về trang đăng nhập')
            ->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'withdrawn');
    });
    expect(siRow($ulid)->revoked_at)->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'rbac.invitation.revoked')->sole()->actor_label)->toBe('quan@sentinv.example.com');
});

it('shows the page again on a reload, with what still waits, though the link is used', function (?int $here, string $state, string $says): void {
    $user = siPerson('quan', 2);
    $gone = siInvite(2, $user, 'kevin@khach.example.com');
    siInvite(2, $user, 'ngoc@khach.example.com', now()->subMinute());
    $token = siMoved($user);
    if ($state === 'address_taken') {
        siPerson('quan');
    } elseif ($state === 'staff_without_app') {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('support'));
        app(PlatformAccess::class)->forgetMemo();
    }

    $pages = function () use ($token, $gone, $state, $says): void {
        siBlock($token)->assertSet('state', $state)->assertCount('invitations', 2)->call('withdrawInvitation', $gone);
        $page = siOpen($token)->assertSet('state', $state)->assertSet('token', '')
            ->assertSee('Đã chặn tài khoản')->assertSee($says)->assertDontSee('Liên kết này không còn dùng được');
        expect(siListed($page))->toBe(['ng***@khach.example.com']);
        // it can only show: the change is undone already
        $page->call('block')->assertSet('state', $state)->assertNoRedirect();
        siOpen(str_repeat('a', 64))->assertSet('state', 'dead')->assertSet('invitations', []);
    };
    $here === null ? $pages() : app(Tenancy::class)->enter($here, $pages);
})->with([
    'the address is somebody else\'s' => [null, 'address_taken', 'Email đăng nhập chưa về được qu***@sentinv.example.com'],
    'staff without the authenticator app' => [null, 'staff_without_app', 'Tài khoản nhân sự nền tảng cần ứng dụng xác thực riêng'],
    'no longer a member of this website' => [1, 'set_elsewhere', 'Email đăng nhập đã về qu***@sentinv.example.com'],
]);

it('calls the used link dead when the address went back, though the right goes on', function (): void {
    $user = siPerson('quan', 1);
    siInvite(1, $user, 'ngoc@khach.example.com');
    $token = siMoved($user);
    $link = siResetLink(siBlock($token));

    siOpen($token)->assertSet('state', 'dead')->assertSet('invitations', [])->assertSet('oldAddress', '')
        ->assertSee('Liên kết này không còn dùng được')->assertDontSee('sentinv.example.com');
    // the reset page is where that browser goes on
    siResetPage($link)->assertCount('invitations', 1);
});

it('asks first with a second link, another account\'s, and then puts that account in the place of the first', function (): void {
    $first = siPerson('quan', 1);
    $firsts = siInvite(1, $first, 'ngoc@khach.example.com');
    $firstToken = siMoved($first);
    siPerson('quan');
    siBlock($firstToken)->assertSet('state', 'address_taken')->assertCount('invitations', 1);

    $second = siPerson('lan', 1);
    $seconds = siInvite(1, $second, 'kevin@khach.example.com');
    $secondToken = siMoved($second);
    siPerson('lan');

    // opened: it asks, says nothing of the first account, and takes nothing from it
    $page = siOpen($secondToken)->assertSet('state', 'ask')->assertSet('invitations', [])
        ->assertSee('la***@sentinv.example.com')->assertDontSee('qu***@')->assertDontSee('ng***@khach.example.com');
    expect(siListed(siOpen($firstToken)->assertSet('state', 'address_taken')))->toBe(['ng***@khach.example.com']);

    $page->call('block')->assertSet('state', 'address_taken');
    expect(siListed($page))->toBe(['ke***@khach.example.com'])
        ->and(app(SentInvitations::class)->withdraw($firsts))->toBe(SentInvitationOutcome::Failed)
        ->and(siRow($firsts)->revoked_at)->toBeNull();
    siOpen($firstToken)->assertSet('state', 'dead')->assertSet('invitations', []);
    $page->call('withdrawInvitation', $seconds)->assertSet('invitations.0.state', 'withdrawn');
});

it('calls the link dead again once the right is over', function (Closure $ends): void {
    $user = siPerson('quan', 1);
    siInvite(1, $user, 'ngoc@khach.example.com');
    $token = siMoved($user);
    siPerson('quan');
    siBlock($token)->assertSet('state', 'address_taken');
    $ends($user);

    siOpen($token)->assertSet('state', 'dead')->assertSet('invitations', [])->assertDontSee('sentinv.example.com');
})->with([
    'another browser' => [fn () => session()->invalidate()],
    'the time is up' => [fn () => test()->travel(SentInvitations::MINUTES)->minutes()],
    'the account has another password' => [fn (User $user) => $user->fresh()->forceFill(['password' => Hash::make(SI_PASSWORD)])->save()],
    'somebody signed in here' => [function (): void {
        Auth::login(siPerson('khac', 1));
        Auth::logoutCurrentDevice();
    }],
]);

it('leaves the way to sign in out where this website\'s sign-in page does not open', function (bool $invited): void {
    $user = siPerson('quan', 1);
    if ($invited) {
        siInvite(1, $user, 'ngoc@khach.example.com');
    }
    $token = siMoved($user);
    siPerson('quan');   // the earlier address is somebody else's by now
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);

    app(Tenancy::class)->enter(1, fn () => siBlock($token)->assertSet('state', 'address_taken')
        ->assertCount('invitations', $invited ? 1 : 0)->assertSee('hotro@nentang.test')->assertDontSee('Về trang đăng nhập'));
})->with(['with an invitation listed' => [true], 'with none' => [false]]);

it('keeps what one page lists when another page of the browser could not read it', function (): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);
    $fails = true;
    DB::connection('pgsql')->beforeExecuting(function (string $sql) use (&$fails): void {
        if ($fails && str_contains($sql, 'from "invitations"')) {
            $fails = false;
            DB::select('select 1/0');
        }
    });

    expect(app(SentInvitations::class)->list())->toBe(['rows' => [], 'more' => false, 'moreSites' => false])->and($fails)->toBeFalse();
    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'withdrawn');
    expect(siRow($ulid)->revoked_at)->not->toBeNull();
});

it('says it is gone in a page opened before another page withdrew it', function (): void {
    $user = siPerson('quan', 1);
    $ulid = siInvite(1, $user, 'ngoc@khach.example.com');
    $page = siTakenBack($user);

    expect(app(SentInvitations::class)->withdraw($ulid))->toBe(SentInvitationOutcome::Withdrawn)
        ->and(app(SentInvitations::class)->list())->toBe(['rows' => [], 'more' => false, 'moreSites' => false]);
    $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'withdrawn');
    expect(AuditLog::query()->where('action', 'rbac.invitation.revoked')->count())->toBe(1);
});

it('works on a website\'s own page, for its other websites and a closed one too, and stays in that website', function (string $status): void {
    $user = siPerson('quan', 1, 2);
    DB::connection('pgsql_admin')->table('sites')->update(['status' => $status]);
    $here = siInvite(1, $user, 'ngoc@khach.example.com');
    $there = siInvite(2, $user, 'kevin@khach.example.com', now()->subMinute());
    $token = siMoved($user);

    app(Tenancy::class)->enter(1, function () use ($token, $there, $here): void {
        $stays = function (): void {
            expect(app(CurrentSite::class)->id())->toBe(1)
                ->and(DB::scalar("select current_setting('app.current_site_id', true)"))->toBe('1')
                ->and(Invitation::query()->count())->toBe(1);
        };
        $page = siResetPage(siResetLink(siBlock($token)))->assertCount('invitations', 2);
        $stays();
        $page->call('withdrawInvitation', $there)->assertSet('invitations.1.state', 'withdrawn');
        $stays();
        $page->call('withdrawInvitation', $here)->assertSet('invitations.0.state', 'withdrawn');
        $stays();
    });
    expect(siRow($there)->revoked_at)->not->toBeNull()->and(siRow($here)->revoked_at)->not->toBeNull();
})->with(['active', 'paused', 'suspended']);

it('withdraws nothing it cannot write or put on record: the row says so, and the page and its transaction still work', function (string $write): void {
    $user = siPerson('quan', 1, 2);
    $ulid = siInvite(2, $user, 'kevin@khach.example.com');
    $token = siMoved($user);
    $fails = false;
    DB::connection('pgsql')->beforeExecuting(function (string $sql) use (&$fails, $write): void {
        if ($fails && str_starts_with($sql, $write)) {
            $fails = false;
            DB::select('select 1/0');
        }
    });

    app(Tenancy::class)->enter(1, function () use ($token, $ulid, &$fails): void {
        $page = siResetPage(siResetLink(siBlock($token)))->assertCount('invitations', 1);
        $fails = true;
        $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'failed')->assertSee('Chưa hủy được lời mời này');
        expect($fails)->toBeFalse()->and(app(CurrentSite::class)->id())->toBe(1)
            ->and(DB::scalar("select current_setting('app.current_site_id', true)"))->toBe('1');

        $page->call('withdrawInvitation', $ulid)->assertSet('invitations.0.state', 'withdrawn');
    });
    // the first press kept nothing: the second one is what withdrew it, on record
    expect(siRow($ulid)->revoked_at)->not->toBeNull()->and(AuditLog::query()->where('action', 'rbac.invitation.revoked')->count())->toBe(1);
})->with(['the invitation' => 'update "invitations"', 'the record' => 'insert into "audit_logs"']);

it('goes no further when the database shows another website than the one entered, and leaves that website', function (?int $page, Closure $asks): void {
    $user = siPerson('quan', 1, 2);
    $ulid = siInvite(2, $user, 'kevin@khach.example.com');
    siTakenBack($user);
    $armed = true;
    DB::connection('pgsql')->beforeExecuting(function (string $sql) use (&$armed): void {
        if ($armed && str_starts_with($sql, "select current_setting('app.current_site_id'") && app(CurrentSite::class)->hasId() && app(CurrentSite::class)->id() === 2) {
            $armed = false;

            throw new TenantContextMismatch('1', 2);
        }
    });
    $asked = function () use ($page, $asks, $ulid): void {
        expect(fn () => $asks($ulid))->toThrow(TenantContextMismatch::class);
        expect(app(CurrentSite::class)->hasId() ? app(CurrentSite::class)->id() : null)->toBe($page)
            ->and((string) DB::scalar("select current_setting('app.current_site_id', true)"))->toBe((string) $page);
    };

    $page === null ? $asked() : app(Tenancy::class)->enter($page, $asked);
    expect($armed)->toBeFalse()
        ->and(siRow($ulid)->revoked_at)->toBeNull()
        ->and(AuditLog::query()->where('action', 'rbac.invitation.revoked')->count())->toBe(0);
})->with(['on the console' => [null], 'on a website' => [1]])->with([
    'listing' => [fn (string $ulid) => app(SentInvitations::class)->list()],
    'withdrawing' => [fn (string $ulid) => app(SentInvitations::class)->withdraw($ulid)],
]);

// ── how many were accepted already, on the record of the account taken back ─────────────────
it('puts on record how many invitations sent to websites from the line on were accepted already', function (?int $here): void {
    $user = siPerson('quan', 1, 2);
    $colleague = siPerson('lan', 1, 2);
    $line = now()->subHours(EmailChangeReversals::LOOKBACK_HOURS);
    $accepted = ['accepted_at' => now()];
    siInvite(1, $user, 'a@khach.example.com', now()->subHour(), $accepted);
    siInvite(2, $user, 'b@khach.example.com', now(), $accepted);
    siInvite(2, $user, 'c@khach.example.com', $line, $accepted);
    siInvite(1, $user, 'before@khach.example.com', $line->copy()->subSecond(), $accepted);
    siInvite(1, $user, 'waiting@khach.example.com');
    siInvite(2, $user, 'withdrawn@khach.example.com', now(), ['revoked_at' => now()]);
    siInvite(2, $colleague, 'by-lan@khach.example.com', now(), $accepted);
    $token = siMoved($user);

    $use = function () use ($token, $here): void {
        expect(app(EmailChangeReversals::class)->use($token)?->outcome)->toBe(EmailReversalOutcome::Restored)
            ->and(app(CurrentSite::class)->hasId() ? app(CurrentSite::class)->id() : null)->toBe($here)
            ->and((string) DB::scalar("select current_setting('app.current_site_id', true)"))->toBe((string) $here);
    };
    $here === null ? $use() : app(Tenancy::class)->enter($here, $use);

    $row = AuditLog::query()->where('action', 'identity.email.reversed')->sole();
    expect($row->site_id)->toBe($here)
        ->and($row->meta)->toMatchArray(['website_invitations_accepted' => 3, 'staff_invitations_accepted' => 0])
        ->not->toHaveKey('website_invitations_accepted_partial');
})->with(['on the console' => [null], 'on a website' => [1]]);

it('takes the account back though the accepted invitations cannot be counted, and says that number is not known', function (?int $here, string $count, string $unknown): void {
    Exceptions::fake();
    $user = siPerson('quan', 1, 2);
    siInvite(2, $user, 'b@khach.example.com', now(), ['accepted_at' => now()]);
    $token = siMoved($user);
    $met = lockConflictOnce($count);

    $use = function () use ($token, $here): void {
        expect(app(EmailChangeReversals::class)->use($token)?->outcome)->toBe(EmailReversalOutcome::Restored)
            ->and(app(CurrentSite::class)->hasId() ? app(CurrentSite::class)->id() : null)->toBe($here)
            ->and((string) DB::scalar("select current_setting('app.current_site_id', true)"))->toBe((string) $here);
    };
    $here === null ? $use() : app(Tenancy::class)->enter($here, $use);

    $row = AuditLog::query()->where('action', 'identity.email.reversed')->sole();
    expect($met())->toBeTrue()
        ->and($user->fresh()->email)->toBe('quan@sentinv.example.com')
        ->and($row->site_id)->toBe($here)
        ->and($row->meta)->toMatchArray([
            'website_invitations_accepted' => 1, 'staff_invitations_accepted' => 0, 'websites_created' => 0, $unknown => null,
        ]);
    Exceptions::assertReported(DeadlockException::class);
})->with(['on the console' => [null], 'on a website' => [1]])->with([
    'of websites' => ['select count(*) as "aggregate" from "invitations"', 'website_invitations_accepted'],
    'of the staff' => ['select count(*) as "aggregate" from "platform_invitations"', 'staff_invitations_accepted'],
    'of the websites it made' => ['select count(distinct "site_id") as "aggregate" from "audit_logs"', 'websites_created'],
]);

it('takes nothing back when the connection is lost while the accepted invitations are counted', function (string $count): void {
    $user = siPerson('quan', 1);
    $token = siMoved($user);
    $before = $user->fresh()->only(['email', 'password']);
    $met = connectionLostOnce($count);

    // going on would save the rest statement by statement, and say the account is back
    expect(fn () => app(EmailChangeReversals::class)->use($token))->toThrow(PDOException::class)
        ->and($met())->toBeTrue()
        ->and($user->fresh()->only(['email', 'password']))->toBe($before)
        ->and(AuditLog::query()->where('action', 'identity.email.reversed')->exists())->toBeFalse()
        // the link still works
        ->and(app(EmailChangeReversals::class)->use($token)?->outcome)->toBe(EmailReversalOutcome::Restored);
})->with([
    'of websites' => ['select count(*) as "aggregate" from "invitations"'],
    'of the staff' => ['select count(*) as "aggregate" from "platform_invitations"'],
    'of the websites it made' => ['select count(distinct "site_id") as "aggregate" from "audit_logs"'],
]);

// ── what it costs ───────────────────────────────────────────────────────────────────────
it('asks a fixed number of statements a website, and stops at the most it reads', function (): void {
    $user = siPerson('quan', 1);
    siTakenBack($user);
    $list = function (): int {
        app(SiteTime::class)->forget();

        return countQueries(fn () => app(SentInvitations::class)->list());
    };

    $one = $list();
    siJoinMore($user, 1, 1);
    // the website's context, the check of it that tests always make, its invitations
    $each = $list() - $one;
    expect($each)->toBe(3)->and($one)->toBe(3 + $each);

    // the invitations' groups and the website's time zone, once for the website however many there are
    siInvite(1, $user, 'a@khach.example.com');
    siInvite(1, $user, 'b@khach.example.com');
    expect($list())->toBe($one + $each + 2);

    siJoinMore($user, 1, SentInvitations::SITES + 5);
    expect($list())->toBe(3 + SentInvitations::SITES * $each + 2);
});

it('counts the accepted ones with a fixed number of statements a website, stops at the most it reads, and says there may be more', function (): void {
    $user = siPerson('quan', 1);
    $cost = function () use ($user): int {
        $token = siMoved($user->fresh());

        return countQueries(fn () => app(EmailChangeReversals::class)->use($token));
    };
    $partial = fn (): bool => AuditLog::query()->where('action', 'identity.email.reversed')->orderByDesc('id')->firstOrFail()->meta['website_invitations_accepted_partial'] ?? false;

    $one = $cost();
    foreach (range(1, 3) as $i) {
        siInvite(1, $user, $i.'@khach.example.com', now(), ['accepted_at' => now()]);
    }
    expect($cost())->toBe($one);

    // the website's context, the check of it that tests always make, the count
    siJoinMore($user, 1, SentInvitations::SITES - 1);
    $most = $cost();
    expect($most)->toBe($one + (SentInvitations::SITES - 1) * 3)->and($partial())->toBeFalse();

    siJoinMore($user, 1, 5);
    expect($cost())->toBe($most)->and($partial())->toBeTrue();
});

it('sends no invitation to a website for a session whose account is taken back at that very moment', function (): void {
    $user = siInviter();
    $token = siMoved($user);
    $signedIn = $user->fresh();

    app(Tenancy::class)->enter(1, function () use ($signedIn, $token): void {
        $came = justBeforeMemberLock(fn () => app(EmailChangeReversals::class)->use($token));

        expect(fn () => siSends($signedIn, 'moi@example.test'))->toThrow(PasswordReplaced::class)
            ->and($came())->toBeTrue()
            ->and(AuditLog::query()->where('action', 'identity.email.reversed')->count())->toBe(1)
            ->and(Invitation::query()->count())->toBe(0)
            ->and(AuditLog::query()->where('action', 'rbac.invitation.sent')->exists())->toBeFalse();
    });
});

it('waits for an invitation the account is sending to a website at that moment, which its owner may then withdraw', function (): void {
    $user = siInviter();
    $token = siMoved($user);
    $default = DB::getDefaultConnection();
    $sending = DB::connection('pgsql_admin');
    $waitedIn = null;

    // PHP runs one statement at a time: the invitation stays open on a second connection meanwhile
    $sending->beginTransaction();
    try {
        DB::setDefaultConnection('pgsql_admin');
        app(Tenancy::class)->enter(1, fn () => siSends(User::query()->findOrFail($user->id), 'moi@example.test'));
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
        ->and(app(EmailChangeReversals::class)->use($token)?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and(app(Tenancy::class)->enter(1, fn (): array => app(WithdrawSentInvitation::class)
            ->open($user, EmailChangeReversals::doubtfulSince(now()))->pluck('email')->all()))->toBe(['moi@example.test']);
});
