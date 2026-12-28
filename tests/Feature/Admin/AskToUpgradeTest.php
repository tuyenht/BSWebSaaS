<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Notifications\UpgradeRequestedNotification;
use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\Mail\MailKinds;
use App\Modules\Admin\Support\NotificationLink;
use App\Modules\Admin\Support\Plans\AskToUpgrade;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/*
 * «Nhờ nâng gói»: a member asks the people who handle this website's plan and billing for a feature the
 * plan does not have. Told are this website's members with that right, never the asker, platform staff
 * without a role here, or anyone of another website; one asking per person and feature in 7 days, five a
 * day over all features.
 */

const ATU_KIND = 'member.upgrade_requested';
const ATU_CODE = 'settings.plan.upgrade_requested';
const ATU_FEATURE = 'ai.write_post';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config(['app.debug' => false]);
    app()->setLocale('vi');
    $this->freezeSecond();
});

// some cases ask days ahead: no row dated later than today reaches another file
afterEach(fn () => DB::connection('pgsql_admin')->statement('truncate site_notifications, audit_logs restart identity cascade'));

/** A new member of $site holding the role $role with exactly $permissions. */
function atuMember(string $role, array $permissions, string $name = 'Chị Lan', int $site = 1, array $preferences = []): User
{
    $user = User::factory()->create(['name' => $name, 'preferences' => $preferences]);
    app(Tenancy::class)->enter($site, fn () => grantRole($user, $role, $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

function atuOwner(string $name = 'Anh Vinh', int $site = 1, array $preferences = []): User
{
    return atuMember('owner', ['billing.manage', 'settings.manage'], $name, $site, $preferences);
}

function atuWriter(string $name = 'Chị Lan'): User
{
    return atuMember('writer', ['entries.view'], $name);
}

/** @return array{sent: bool, say: string} */
function atuAsk(User $asker, string $feature = ATU_FEATURE, int $site = 1): array
{
    return app(Tenancy::class)->enter($site, fn (): array => app(AskToUpgrade::class)->ask($asker, $feature));
}

function atuAskedOn(User $asker, string $feature = ATU_FEATURE, int $site = 1): ?string
{
    return app(Tenancy::class)->enter($site, fn (): ?string => app(AskToUpgrade::class)->askedOn($asker, $feature)?->toIso8601String());
}

/** @return list<int> who was told on $site, one entry per notice */
function atuTold(int $site = 1): array
{
    return app(Tenancy::class)->enter($site, fn (): array => SiteNotification::query()
        ->where('kind', ATU_KIND)->orderBy('user_id')->pluck('user_id')->all());
}

/** How many askings are on record, on every website. */
function atuKept(): int
{
    return AuditLog::query()->where('action', ATU_CODE)->count();
}

/** @return list<string> features a plan can switch on that a website without a plan does not have */
function atuFeatures(int $count): array
{
    $keys = array_keys(array_filter(FeatureRegistry::onPlans(), fn (array $feature): bool => $feature['kind'] === 'boolean' && ! (bool) $feature['default'] && ! ($feature['restricts'] ?? false)));
    expect(count($keys))->toBeGreaterThanOrEqual($count);

    return array_slice($keys, 0, $count);
}

it('tells the members who handle this website\'s plan and billing, and nobody else', function (): void {
    $owner = atuOwner();
    $payer = atuMember('payer', ['billing.manage'], 'Kế toán');
    $admin = atuMember('admin', ['settings.manage', 'users.manage']);
    $peer = atuWriter('Anh Nam');
    $otherOwner = atuOwner('Chủ website khác', 2);
    $asker = atuWriter();
    $staff = User::factory()->withAuthenticatorApp()->create();
    $chief = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(function () use ($staff, $chief): void {
        $staff->assignRole('support');
        $chief->assignRole('super_admin');
    });

    expect(atuAsk($asker))->toBe(['sent' => true, 'say' => __('admin.ask_upgrade.sent')])
        ->and(atuTold())->toBe([$owner->id, $payer->id])
        ->and(atuTold(2))->toBe([])
        ->and(array_intersect(atuTold(), [$admin->id, $peer->id, $otherOwner->id, $asker->id, $staff->id, $chief->id]))->toBe([]);
});

it('reads the roles of this website only: the same person may handle the billing of another one', function (): void {
    $owner = atuOwner();
    $asker = atuWriter();
    $elsewhere = atuWriter('Anh Bình');
    app(Tenancy::class)->enter(2, fn () => grantRole($elsewhere, 'owner', ['billing.manage']));
    // the asker handles the billing of website 2 and is a plain writer here
    app(Tenancy::class)->enter(2, fn () => $asker->assignRole('owner'));
    app(TeamContext::class)->forget();

    expect(atuAsk($asker)['sent'])->toBeTrue()
        ->and(atuTold())->toBe([$owner->id])
        ->and(atuTold(2))->toBe([]);
});

it('tells nobody who can no longer enter the website', function (): void {
    $removed = atuOwner('Đã rời website');
    $trashed = atuMember('old-payer', ['billing.manage'], 'Nhóm đã xóa');
    $direct = User::factory()->create();
    $owner = atuMember('payer', ['billing.manage'], 'Anh Vinh');
    app(Tenancy::class)->enter(1, function () use ($removed, $direct): void {
        $removed->syncRoles([]);
        $direct->givePermissionTo('billing.manage'); // a right of their own, and no role to enter with
        Role::query()->where('name', 'old-payer')->firstOrFail()->delete();
    });
    app(TeamContext::class)->forget();

    expect(atuAsk(atuWriter())['sent'])->toBeTrue()
        ->and(atuTold())->toBe([$owner->id])
        ->and(atuTold())->not->toContain($trashed->id);
});

it('sends one asking per person and feature in seven days, and says when it was', function (): void {
    $owner = atuOwner();
    $asker = atuWriter();
    $first = now()->toIso8601String();

    expect(atuAskedOn($asker))->toBeNull()
        ->and(atuAsk($asker)['sent'])->toBeTrue()
        ->and(atuAskedOn($asker))->toBe($first);

    $this->travel(6)->days();
    $again = atuAsk($asker);
    expect($again['sent'])->toBeFalse()
        ->and($again['say'])->toContain(FeatureRegistry::all()[ATU_FEATURE]['name'])->toContain('7 ngày')->not->toContain(ATU_FEATURE)
        ->and(atuAskedOn($asker))->toBe($first)
        ->and(atuTold())->toBe([$owner->id])
        ->and(atuKept())->toBe(1);

    $this->travel(1)->days(); // seven days since the first
    expect(atuAskedOn($asker))->toBeNull()
        ->and(atuAsk($asker)['sent'])->toBeTrue()
        ->and(atuTold())->toBe([$owner->id, $owner->id])
        ->and(atuKept())->toBe(2);
});

it('counts each person, each feature and each website on its own', function (): void {
    $owner = atuOwner();
    $otherOwner = atuOwner('Chủ website khác', 2);
    [$one, $two] = atuFeatures(2);
    $asker = atuWriter();
    app(Tenancy::class)->enter(2, fn () => grantRole($asker, 'writer', ['entries.view']));
    app(TeamContext::class)->forget();

    expect(atuAsk($asker, $one)['sent'])->toBeTrue()
        ->and(atuAskedOn($asker, $two))->toBeNull()
        ->and(atuAskedOn($asker, $one, 2))->toBeNull()
        ->and(atuAsk($asker, $two)['sent'])->toBeTrue()
        ->and(atuAsk(atuWriter('Anh Nam'), $one)['sent'])->toBeTrue()
        ->and(atuAsk($asker, $one, 2)['sent'])->toBeTrue()
        ->and(atuTold())->toBe([$owner->id, $owner->id, $owner->id])
        ->and(atuTold(2))->toBe([$otherOwner->id]);
});

it('takes five askings a person in a day over all features', function (): void {
    atuOwner();
    $asker = atuWriter();
    $features = atuFeatures(AskToUpgrade::PER_DAY + 1);
    $sixth = array_pop($features);
    foreach ($features as $feature) {
        expect(atuAsk($asker, $feature)['sent'])->toBeTrue();
    }

    expect(atuAsk($asker, $sixth))->toBe(['sent' => false, 'say' => __('admin.ask_upgrade.too_many', ['count' => 5])])
        ->and(atuKept())->toBe(5)
        ->and(atuAsk(atuWriter('Anh Nam'), $sixth)['sent'])->toBeTrue();

    $this->travel(1)->days();
    expect(atuAsk($asker, $sixth)['sent'])->toBeTrue();
});

it('refuses a feature the website has, one no plan opens, one that takes from the customer and an unknown one', function (): void {
    atuOwner();
    $asker = atuWriter();
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => ATU_FEATURE, 'value' => true]));
    $restricting = array_key_first(array_filter(FeatureRegistry::onPlans(), fn (array $feature): bool => $feature['restricts'] ?? false));

    expect(atuAsk($asker))->toBe(['sent' => false, 'say' => __('admin.ask_upgrade.has', ['feature' => FeatureRegistry::all()[ATU_FEATURE]['name']])]);
    foreach (['redirects.external', FeatureRegistry::AI_PER_WEBSITE, $restricting, 'made.up', ''] as $feature) {
        expect(atuAsk($asker, (string) $feature))->toBe(['sent' => false, 'say' => __('admin.ask_upgrade.unknown')]);
    }
    expect(atuTold())->toBe([])->and(atuKept())->toBe(0);
});

it('takes no asking for more of a limit, whether the website has some of it or none', function (string $limit): void {
    atuOwner();

    expect(FeatureRegistry::onPlans())->toHaveKey($limit)
        ->and(atuAsk(atuWriter(), $limit))->toBe(['sent' => false, 'say' => __('admin.ask_upgrade.unknown')])
        ->and(atuTold())->toBe([])
        ->and(atuKept())->toBe(0);
})->with(['users.max', 'ai.images_monthly']);

it('says so, sends nothing and keeps nothing when nobody would be told', function (): void {
    $asker = atuWriter();
    $nobody = ['sent' => false, 'say' => __('admin.ask_upgrade.nobody')];
    expect(atuAsk($asker))->toBe($nobody);

    atuOwner(preferences: ['notifications' => [ATU_KIND => ['in_app' => false]]]); // hears of it nowhere
    expect(atuAsk($asker))->toBe($nobody)
        ->and(atuTold())->toBe([])
        ->and(atuKept())->toBe(0)
        ->and(atuAskedOn($asker))->toBeNull();

    // nothing was kept, so the member may ask as soon as there is somebody
    $owner = atuMember('payer', ['billing.manage']);
    expect(atuAsk($asker)['sent'])->toBeTrue()->and(atuTold())->toBe([$owner->id]);
});

it('is not for the people who handle the plan themselves, nor for anyone who is not a member here', function (): void {
    $owner = atuOwner();
    $payer = atuMember('payer', ['billing.manage']);
    $stranger = atuMember('writer', ['entries.view'], 'Người website khác', 2);
    $staff = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $outside = ['sent' => false, 'say' => __('admin.ask_upgrade.not_member')];

    // the plan page is named only to the one of them who can open it
    expect(atuAsk($owner))->toBe(['sent' => false, 'say' => __('admin.ask_upgrade.own', ['page' => __('admin.pu.title')])])
        ->and(atuAsk($payer))->toBe(['sent' => false, 'say' => __('admin.ask_upgrade.own_no_page')])
        ->and(__('admin.ask_upgrade.own_no_page'))->not->toContain(__('admin.pu.title'))
        ->and(atuAsk($stranger))->toBe($outside)
        ->and(atuAsk($staff))->toBe($outside)
        // no website, and roles read for another website than the current one
        ->and(app(AskToUpgrade::class)->ask(atuWriter(), ATU_FEATURE))->toBe($outside)
        ->and(app(Tenancy::class)->enter(1, function () use ($stranger): array {
            setPermissionsTeamId(2);

            return app(AskToUpgrade::class)->ask($stranger, ATU_FEATURE);
        }))->toBe($outside)
        ->and(atuTold())->toBe([])
        ->and(atuKept())->toBe(0);
});

it('lets nobody ask while support staff are signed in as the member', function (): void {
    atuOwner();
    $member = atuWriter();
    request()->setLaravelSession(app('session')->driver());
    auth()->login($member);
    $staff = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    app(SupportSession::class)->start($staff, $member, 1, 'Hỗ trợ kiểm tra lỗi', now()->addMinutes(30));

    expect(atuAsk($member))->toBe(['sent' => false, 'say' => __('admin.support.locked')])
        ->and(atuTold())->toBe([])
        ->and(atuKept())->toBe(0);
});

it('mails only the people who chose to hear of it by mail', function (): void {
    Notification::fake();
    $quiet = atuOwner();
    $both = atuMember('payer', ['billing.manage'], 'Kế toán', preferences: ['locale' => 'en', 'notifications' => [ATU_KIND => ['mail' => true]]]);
    $mailOnly = atuMember('payer', ['billing.manage'], 'Kế toán 2', preferences: ['notifications' => [ATU_KIND => ['in_app' => false, 'mail' => true]]]);
    $unreachable = atuMember('payer', ['billing.manage'], 'Kế toán 3', preferences: ['notifications' => [ATU_KIND => ['mail' => true]]]);
    $unreachable->forceFill(['email' => User::unreachableEmail()])->save();

    expect(atuAsk(atuWriter())['sent'])->toBeTrue();

    Notification::assertSentTo($both, UpgradeRequestedNotification::class, fn ($n, array $channels, User $reader, ?string $locale): bool => $channels === ['mail'] && $n->tenantSiteId === 1 && $locale === 'en');
    Notification::assertSentTo($mailOnly, UpgradeRequestedNotification::class);
    Notification::assertNotSentTo([$quiet, $unreachable], UpgradeRequestedNotification::class);
    expect(MailKinds::of(UpgradeRequestedNotification::class))->toBe(MailKinds::OTHER);
});

it('names the plan page in the mail only to those who can open it, at one cost however many are told', function (): void {
    Notification::fake();
    $byMail = ['notifications' => [ATU_KIND => ['in_app' => false, 'mail' => true]]];
    $opens = atuOwner(preferences: $byMail);
    $cannot = atuMember('payer', ['billing.manage'], 'Kế toán', preferences: $byMail);
    $askers = array_map(fn (int $n): User => atuWriter('Người nhờ '.$n), range(1, 4));
    $cost = function () use (&$askers): int {
        $asker = array_shift($askers);

        return countQueries(fn () => expect(atuAsk($asker)['sent'])->toBeTrue());
    };
    $page = __('notifications.mail.upgrade_requested_action', ['page' => __('admin.pu.title')]);
    $names = fn (User $reader): array => Notification::sent($reader, UpgradeRequestedNotification::class)
        ->map(fn (UpgradeRequestedNotification $mail): bool => in_array($page, app(Tenancy::class)->enter(1, fn (): array => $mail->toMail($reader)->introLines), true))->all();

    $cost(); // a change of roles clears the permission caches: one asking fills them before each measure
    $two = $cost();
    expect($names($opens))->toBe([true, true])->and($names($cannot))->toBe([false, false]);

    atuOwner('Chủ thứ hai', preferences: $byMail);
    atuMember('payer', ['billing.manage'], 'Kế toán 2', preferences: $byMail);
    $cost();
    expect($cost())->toBe($two);
});

it('counts as told somebody who hears of it by mail alone', function (): void {
    Notification::fake();
    atuOwner(preferences: ['notifications' => [ATU_KIND => ['in_app' => false, 'mail' => true]]]);

    expect(atuAsk(atuWriter())['sent'])->toBeTrue()->and(atuKept())->toBe(1);
    Notification::assertSentTimes(UpgradeRequestedNotification::class, 1);
});

it('keeps the bell and the asking when the mail cannot be sent', function (): void {
    Exceptions::fake();
    $owner = atuOwner(preferences: ['notifications' => [ATU_KIND => ['mail' => true]]]);
    config(['queue.default' => 'no-such-queue']);

    expect(atuAsk(atuWriter())['sent'])->toBeTrue()
        ->and(atuTold())->toBe([$owner->id])
        ->and(atuKept())->toBe(1);
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('takes the notices and the asking back together when the page\'s own work fails', function (): void {
    atuOwner(preferences: ['notifications' => [ATU_KIND => ['mail' => true]]]);
    $asker = atuWriter();
    Queue::fake();

    expect(fn () => app(Tenancy::class)->enter(1, function () use ($asker): void {
        expect(app(AskToUpgrade::class)->ask($asker, ATU_FEATURE)['sent'])->toBeTrue()
            ->and(SiteNotification::query()->where('kind', ATU_KIND)->count())->toBe(1);
        throw new RuntimeException('the page failed');
    }))->toThrow(RuntimeException::class, 'the page failed');

    expect(atuTold())->toBe([])->and(atuKept())->toBe(0)->and(atuAskedOn($asker))->toBeNull();
    Queue::assertNothingPushed();

    // the same asking, on a page that ends well, leaves all three
    expect(atuAsk($asker)['sent'])->toBeTrue()->and(atuTold())->toHaveCount(1)->and(atuKept())->toBe(1);
    Queue::assertPushed(SendQueuedNotifications::class, 1);
});

it('leaves no notice and no mail when the asking cannot be put on record, though the page goes on', function (): void {
    atuOwner(preferences: ['notifications' => [ATU_KIND => ['mail' => true]]]);
    $asker = atuWriter();
    Queue::fake();
    $toldBefore = null;
    AuditLog::creating(function (AuditLog $row) use (&$toldBefore): void {
        if ($row->action === ATU_CODE) {
            $toldBefore = SiteNotification::query()->where('kind', ATU_KIND)->count();
            throw new RuntimeException('no room on record');
        }
    });

    app(Tenancy::class)->enter(1, function () use ($asker): void {
        expect(fn () => app(AskToUpgrade::class)->ask($asker, ATU_FEATURE))->toThrow(RuntimeException::class, 'no room on record');
    });

    expect($toldBefore)->toBe(1)->and(atuTold())->toBe([])->and(atuKept())->toBe(0);
    Queue::assertNothingPushed();
});

it('reads the member and the feature by name, in every language, and leads to the plan page', function (string $locale, string $name): void {
    $owner = atuOwner();
    $asker = atuWriter();
    atuAsk($asker);
    app()->setLocale($locale);

    foreach (['notifications.member.upgrade_requested', 'notifications.mail.upgrade_requested_subject', 'notifications.mail.upgrade_requested_action',
        'admin.bell.act.plan', 'admin.audit.act.'.ATU_CODE, 'admin.account.ntf_k_member_upgrade_requested', 'admin.account.ntf_d_member_upgrade_requested',
        ...array_map(fn (string $say): string => 'admin.ask_upgrade.'.$say, ['sent', 'already', 'too_many', 'nobody', 'own', 'own_no_page', 'has', 'unknown', 'not_member'])] as $key) {
        expect(Lang::has($key, $locale, false))->toBeTrue("{$key} missing in {$locale}");
    }

    [$summary, $link] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        auth()->setUser($owner);
        $notice = SiteNotification::query()->where('user_id', $owner->id)->sole();

        return [$notice->summary(), NotificationLink::for($notice)];
    });
    expect($summary)->toBe(__('notifications.member.upgrade_requested', ['actor' => 'Chị Lan', 'feature' => $name]))
        ->and($summary)->toContain('Chị Lan')->toContain($name)->not->toContain(ATU_FEATURE)
        ->and(atuAsk($asker)['say'])->toContain($name)
        ->and($link)->toBe(['url' => '/admin/settings/plan-usage#pu-plans', 'act' => __('admin.bell.act.plan')]);
})->with([['vi', 'Trợ lý viết bài'], ['en', 'Writing assistant'], ['zh', '写作助手'], ['ja', 'ライティングアシスタント']]);

it('gives no link to somebody whose roles do not open the plan page', function (): void {
    $payer = atuMember('payer', ['billing.manage']);
    atuAsk(atuWriter());

    $link = app(Tenancy::class)->enter(1, function () use ($payer): ?array {
        auth()->setUser($payer);

        return NotificationLink::for(SiteNotification::query()->where('user_id', $payer->id)->sole());
    });

    expect($link)->toBeNull();
});

it('never shows an e-mail address: a member without a name reads as unnamed', function (): void {
    $owner = atuOwner();
    $asker = atuWriter('  ');
    atuAsk($asker);

    $notice = app(Tenancy::class)->enter(1, fn () => SiteNotification::query()->where('user_id', $owner->id)->sole());

    expect($notice->data)->toEqual(['by_platform' => false, 'actor' => '  ', 'requester' => $asker->ulid, 'feature_key' => ATU_FEATURE])
        ->and($notice->summary())->toContain('(không tên)')
        ->and(json_encode($notice->getAttributes()))->not->toContain($asker->email);
});

it('shows a typed name as text, on the page and in the mail', function (): void {
    $owner = atuOwner();
    atuAsk(atuWriter('<b>Lan</b> [bấm](https://khac.test)'));

    $page = $this->actingAs($owner)->withSession(['locale' => 'vi'])->get('http://a.test/admin/notifications')->assertOk()->getContent();
    $mail = app(Tenancy::class)->enter(1, fn (): string => (string) (new UpgradeRequestedNotification(['by_platform' => false, 'actor' => '<b>Lan</b> [bấm](https://khac.test)'], ATU_FEATURE, true))->toMail($owner)->render());

    expect($page)->toContain('&lt;b&gt;Lan&lt;/b&gt;')->not->toContain('<b>Lan</b>')
        ->and($mail)->toContain('&lt;b&gt;Lan&lt;/b&gt; [bấm](https://khac.test)')->not->toContain('<b>Lan</b>')->not->toContain('href="https://khac.test')
        ->and($mail)->toContain(FeatureRegistry::all()[ATU_FEATURE]['name'])->not->toContain(ATU_FEATURE);
});

it('says only that support asked, in the mail, when the platform did', function (): void {
    $owner = atuOwner();
    app()->setLocale('vi');
    $mail = app(Tenancy::class)->enter(1, fn (): string => (string) (new UpgradeRequestedNotification(['by_platform' => true, 'actor' => 'Tên Nội Bộ'], ATU_FEATURE, true))->toMail($owner)->render());

    expect($mail)->toContain('Nhân viên hỗ trợ nhờ nâng gói')->not->toContain('Tên Nội Bộ');
});

it('leaves one line in the website\'s trail, with the feature', function (): void {
    atuOwner();
    $asker = atuWriter();
    atuAsk($asker);

    $row = AuditLog::query()->where('action', ATU_CODE)->sole();

    expect($row->site_id)->toBe(1)
        ->and($row->getAttribute('actor_id'))->toBe($asker->id)
        ->and($row->meta)->toBe(['feature' => ATU_FEATURE])
        ->and(AuditCatalog::GROUPS['settings'])->toContain(ATU_CODE)
        ->and(AuditCatalog::SITE_VISIBLE[ATU_CODE])->toBe(['feature'])
        ->and(app(AuditCatalog::class)->label(ATU_CODE))->toBe('Nhờ nâng gói');
});

it('offers its two switches to the people it reaches, and to nobody else', function (): void {
    $owner = atuOwner();
    $writer = atuWriter();
    $label = __('admin.account.ntf_k_member_upgrade_requested');

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(Account::class)->set('tab', 'prefs')
        ->assertSee($label)->call('setNotification', ATU_KIND, 'mail', true));
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($writer)->test(Account::class)->set('tab', 'prefs')
        ->assertDontSee($label)->call('setNotification', ATU_KIND, 'mail', true));

    expect($owner->fresh()->preferences['notifications'][ATU_KIND] ?? null)->toBe(['mail' => true])
        ->and($writer->fresh()->preferences['notifications'][ATU_KIND] ?? null)->toBeNull();
});

it('asks at a fixed cost: one more notice for each person told, nothing for the other members', function (): void {
    atuOwner();
    $askers = array_map(fn (int $n): User => atuWriter('Người nhờ '.$n), range(1, 6));
    $cost = function () use (&$askers): int {
        $asker = array_shift($askers);

        return countQueries(fn () => expect(atuAsk($asker)['sent'])->toBeTrue());
    };

    $cost(); // a change of roles clears the permission caches: one asking fills them before each measure
    $alone = $cost();
    foreach (range(1, 5) as $n) {
        atuWriter('Thành viên '.$n);
    }
    $cost();
    $withMembers = $cost();
    atuMember('payer', ['billing.manage']);
    atuMember('payer', ['billing.manage']);
    $cost();

    expect($withMembers)->toBe($alone)
        ->and($cost() - $alone)->toBe(2);
});
