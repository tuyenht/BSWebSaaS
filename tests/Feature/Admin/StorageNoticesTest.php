<?php

use App\Modules\Admin\Console\NotifyStorageNearLimit;
use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Notifications\StorageNearLimitNotification;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Notifications\Channels\SiteDatabaseChannel;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Whoever runs a website's settings and may open its library hears, once each, when the website has
 * used 80 % and then 95 % of its plan's room (storage:notify-near-limit). The mark last told is kept
 * in site_counters, so a fall below a mark lets it be told again.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Notification::fake();
});

const SN_MB = 1048576;

const SN_QUIET_STATEMENTS = 8;

/** The media library on for $site, with a plan of $limitMb and $usedMb stored. */
function snSite(int $site, float $usedMb, int $limitMb = 100, bool $media = true): void
{
    if ($media) {
        DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => $site, 'module_key' => 'media', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->forgetInstance(Entitlement::class);
    app(Tenancy::class)->enter($site, fn () => SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => $limitMb]));
    snUse($site, $usedMb);
}

/** The website now stores $usedMb. */
function snUse(int $site, float $usedMb): void
{
    app(Tenancy::class)->enter($site, function () use ($usedMb): void {
        $counters = app(SiteCounters::class);
        $now = $counters->read([MediaStorage::BYTES])['values'][MediaStorage::BYTES];
        $counters->add(MediaStorage::BYTES, (int) round($usedMb * SN_MB) - $now);
    });
}

/** @param  list<string>  $rights */
function snMember(int $site = 1, array $rights = ['settings.manage', 'media.view'], array $preferences = []): User
{
    $user = User::factory()->create(['preferences' => $preferences]);
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'sn-'.md5(implode(',', $rights)), $rights));
    app(TeamContext::class)->forget();

    return $user->fresh();
}

function snRun(): void
{
    test()->artisan('storage:notify-near-limit')->assertSuccessful();
}

/** @return list<int> the marks $user was told, in order */
function snMarks(User $user): array
{
    return Notification::sent($user, StorageNearLimitNotification::class)
        ->map(fn (StorageNearLimitNotification $n): int => $n->mark)->values()->all();
}

function snTold(int $site): ?int
{
    $value = DB::connection('pgsql_admin')->table('site_counters')->where('site_id', $site)->where('metric', NotifyStorageNearLimit::TOLD)->value('value');

    return $value === null ? null : (int) $value;
}

it('reaches the marks at 80 and 95 percent, to a tenth of a megabyte as the meter reads', function (float $usedMb, int $mark): void {
    expect(MediaStorage::markReached((int) round($usedMb * SN_MB), 100 * SN_MB))->toBe($mark);
})->with([[0, 0], [79.9, 0], [80, 80], [94.9, 80], [95, 95], [100, 95], [140, 95]]);

it('tells once at 80 and once at 95, by bell and mail, and a second run writes nothing', function (): void {
    $user = snMember();
    snSite(1, 80);

    snRun();
    $before = DB::connection('pgsql_admin')->table('site_counters')->orderBy('id')->get(['metric', 'value', 'updated_at'])->toArray();
    $this->travel(1)->hours();
    snRun();

    expect(snMarks($user))->toBe([80])
        ->and(DB::connection('pgsql_admin')->table('site_counters')->orderBy('id')->get(['metric', 'value', 'updated_at'])->toArray())->toEqual($before)
        ->and(Notification::sent($user, StorageNearLimitNotification::class)->first()->via($user))->toBe([SiteDatabaseChannel::class, 'mail']);

    snUse(1, 96);
    snRun();
    snRun();

    expect(snMarks($user))->toBe([80, 95])->and(snTold(1))->toBe(95);
});

it('tells a website that jumps past 95 once', function (): void {
    $user = snMember();
    snSite(1, 97);

    snRun();

    expect(snMarks($user))->toBe([95]);
});

it('tells again after the room is freed and filled again, staying quiet on the way down', function (): void {
    $user = snMember();
    snSite(1, 96);
    snRun();

    snUse(1, 85);
    snRun();
    expect(snMarks($user))->toBe([95])->and(snTold(1))->toBe(80);

    snUse(1, 10);
    snRun();
    expect(snTold(1))->toBe(0);

    snUse(1, 81);
    snRun();
    expect(snMarks($user))->toBe([95, 80]);
});

it('says nothing under 80, without the media library, without room in the plan, in the trash or not open', function (string $case): void {
    $user = snMember();
    snSite(1, $case === 'under' ? 79.9 : 90, $case === 'no room' ? 0 : 100, $case !== 'no media');
    if ($case === 'trash') {
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['deleted_at' => now()]);
    }
    if (in_array($case, ['paused', 'suspended', 'archived', 'provisioning'], true)) {
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $case]);
    }

    snRun();

    Notification::assertNothingSent();
    expect(snTold(1))->toBeNull();
})->with(['under', 'no media', 'no room', 'trash', 'paused', 'suspended', 'archived', 'provisioning']);

it('tells only the members who run the settings and may open the library, and never mixes two websites', function (): void {
    $a = snMember(1);
    $noSettings = snMember(1, ['media.view']);
    $noLibrary = snMember(1, ['settings.manage']);
    $b = snMember(2);
    snSite(1, 82);
    snSite(2, 99);

    snRun();

    expect(snMarks($a))->toBe([80])->and(snMarks($b))->toBe([95])
        ->and(snMarks($noSettings))->toBe([])->and(snMarks($noLibrary))->toBe([])
        ->and(Notification::sent($a, StorageNearLimitNotification::class)->first()->tenantSiteId)->toBe(1)
        ->and(Notification::sent($b, StorageNearLimitNotification::class)->first()->tenantSiteId)->toBe(2)
        ->and(snTold(1))->toBe(80)->and(snTold(2))->toBe(95);
});

it('keeps the notice for the first person given the rights when nobody holds them yet', function (): void {
    snSite(1, 96);
    snMember(1, ['settings.manage']);
    snRun();
    expect(snTold(1))->toBeNull();

    $user = snMember();
    snRun();

    expect(snMarks($user))->toBe([95])->and(snTold(1))->toBe(95);
});

it('does not tell the first mark twice when nobody was left to hear the second', function (): void {
    $user = snMember();
    snSite(1, 85);
    snRun();
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $user->id)->delete();
    snUse(1, 96);
    snRun();
    expect(snTold(1))->toBe(80);

    snUse(1, 85);
    $next = snMember();
    snRun();

    expect(snMarks($next))->toBe([])->and(snTold(1))->toBe(80);
});

it('tells it the next night when the notices could not be queued', function (): void {
    $user = snMember();
    snSite(1, 85);
    Notification::swap($broken = Mockery::mock());
    $broken->shouldReceive('send')->once()->andReturnUsing(fn () => DB::afterCommit(fn () => throw new RuntimeException('queue down')));

    $this->artisan('storage:notify-near-limit')->expectsOutputToContain('Failed on 1 site(s)')->assertFailed();
    expect(snTold(1))->toBe(0);

    Notification::fake();
    snRun();

    expect(snMarks($user))->toBe([80])->and(snTold(1))->toBe(80);
});

it('queues only once the website’s work is committed', function (): void {
    $user = snMember();
    snSite(1, 90);
    snRun();

    expect(Notification::sent($user, StorageNearLimitNotification::class)->first()->afterCommit)->toBeTrue();
});

it('says the room is used up, not nearly, and that uploads stop only where they do', function (float $usedMb, bool $refused): void {
    config(['media.storage_enforce' => $refused]);
    $user = snMember(preferences: ['locale' => 'vi']);
    snSite(1, $usedMb);
    snRun();

    $notice = Notification::sent($user, StorageNearLimitNotification::class)->sole();
    app()->setLocale('vi');
    app(Tenancy::class)->enter(1, fn () => app(SiteDatabaseChannel::class)->send($user, $notice));
    $bell = app(Tenancy::class)->enter(1, fn () => SiteNotification::query()->sole()->summary());
    $mail = app(Tenancy::class)->enter(1, fn () => $notice->toMail($user));

    expect($bell)->toBe('Website đã dùng hết dung lượng của gói (100 MB).')
        ->and($mail->subject)->toBe(__('notifications.mail.storage_full_subject'))
        ->and($mail->introLines)->toBe([
            $bell,
            __('notifications.mail.storage_near_limit_keep'),
            ...($refused ? [__('notifications.mail.storage_near_limit_stop')] : []),
            __('notifications.mail.storage_near_limit_action'),
        ]);
})->with([[100, false], [140, false], [140, true]]);

it('says before the room is used up that uploads will stop, on a website where they do', function (): void {
    config(['media.storage_enforce' => true]);
    $user = snMember();
    snSite(1, 85);
    snRun();

    $mail = app(Tenancy::class)->enter(1, fn () => Notification::sent($user, StorageNearLimitNotification::class)->sole()->toMail($user));

    expect($mail->introLines)->toContain(__('notifications.mail.storage_near_limit_stop'));
});

it('follows each person’s choice of bell and mail', function (): void {
    $noMail = snMember(preferences: ['notifications' => ['system.storage_near_limit' => ['mail' => false]]]);
    $noBell = snMember(preferences: ['notifications' => ['system.storage_near_limit' => ['in_app' => false]]]);
    $neither = snMember(preferences: ['notifications' => ['system.storage_near_limit' => ['in_app' => false, 'mail' => false]]]);
    snSite(1, 90);

    snRun();

    $via = fn (User $user): array => Notification::sent($user, StorageNearLimitNotification::class)->first()->via($user);
    expect($via($noMail))->toBe([SiteDatabaseChannel::class])
        ->and($via($noBell))->toBe(['mail'])
        ->and(snMarks($neither))->toBe([]);
});

it('lets whoever runs the settings switch the storage e-mail off', function (): void {
    $user = snMember();

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(Account::class)->set('tab', 'prefs')
        ->assertSee(__('admin.account.ntf_k_system_storage_near_limit'))
        ->call('setNotification', 'system.storage_near_limit', 'mail', false));

    expect($user->fresh()->preferences['notifications']['system.storage_near_limit'] ?? null)->toBe(['mail' => false]);
});

it('offers no switch to a member the notice never reaches', function (): void {
    $user = snMember(1, ['settings.manage']);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(Account::class)->set('tab', 'prefs')
        ->assertDontSee(__('admin.account.ntf_k_system_storage_near_limit')));
});

it('writes to each reader in their own language, numbers included', function (string $locale, string $left): void {
    $user = snMember(preferences: ['locale' => $locale]);
    snSite(1, 80.5);

    snRun();

    $notice = Notification::sent($user, StorageNearLimitNotification::class)->first();
    Notification::assertSentTo($user, StorageNearLimitNotification::class, fn ($n, array $channels, User $reader, ?string $written): bool => $written === $locale);

    app()->setLocale($locale);
    $data = $notice->toSiteDatabase($user);
    $line = (new SiteNotification(['kind' => $data['kind'], 'data' => $data['data']]))->summary();
    $mail = app(Tenancy::class)->enter(1, fn () => $notice->toMail($user));

    expect($data['data'])->toBe(['mark' => 80, 'left_bytes' => (int) round(19.5 * SN_MB), 'limit_bytes' => 100 * SN_MB])
        ->and($line)->toContain($left, '80%')
        ->and($mail->subject)->toBe(__('notifications.mail.storage_near_limit_subject'))
        ->and($mail->introLines)->toBe([$line, __('notifications.mail.storage_near_limit_keep'), __('notifications.mail.storage_near_limit_action')]);
})->with([['vi', '19,5 MB'], ['en', '19.5 MB'], ['ja', '19.5 MB'], ['zh', '19.5 MB']]);

it('sends, through the queue, in the website’s default language to a reader who picked none', function (): void {
    Notification::swap(new ChannelManager(app()));
    $user = snMember();
    snSite(1, 80.5);
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->update(['is_default' => false]);
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
    });
    $subjects = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$subjects): void {
        $subjects[] = $event->message->getSubject();
    });
    app()->setLocale('ja'); // the worker's own language says nothing about the reader

    snRun();

    $bell = app(Tenancy::class)->enter(1, fn () => SiteNotification::query()->where('user_id', $user->id)->sole());
    $read = function (string $locale) use ($bell): string {
        app()->setLocale($locale);

        return $bell->summary();
    };
    expect($subjects)->toBe([__('notifications.mail.storage_near_limit_subject', locale: 'en')])
        ->and($read('en'))->toContain('19.5 MB')
        ->and($read('vi'))->toBe('Dung lượng của website sắp đầy (đã dùng từ 80%) — còn 19,5 MB.');
});

it('never prints a bare placeholder for a notice with no figures', function (): void {
    $line = (new SiteNotification(['kind' => 'system.storage_near_limit', 'data' => []]))->summary();

    expect($line)->not->toContain(':mark')->not->toContain(':left');
});

it('reports a website that fails, still tells the others, and exits non-zero', function (): void {
    $a = snMember(1);
    $b = snMember(2);
    snSite(1, 90);
    snSite(2, 90);
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains($query, 'INSERT INTO site_counters') && app(CurrentSite::class)->id() === 1) {
            throw new RuntimeException('write broke');
        }
    });

    $this->artisan('storage:notify-near-limit')->expectsOutputToContain('Failed on 1 site(s)')->assertFailed();

    expect(snMarks($a))->toBe([])->and(snMarks($b))->toBe([80])->and(snTold(1))->toBeNull();
});

it('refuses a time budget that is not a whole number of minutes', function (): void {
    $this->artisan('storage:notify-near-limit', ['--minutes' => 'soon'])->assertExitCode(2);
});

it('costs a website under the marks a fixed, small number of statements', function (): void {
    snSite(1, 10);
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->delete();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        if ($query->connectionName === 'pgsql') {
            $statements[] = $query->sql;
        }
    });

    snRun();

    // the walk's page of ids, the tenant context, the website's row, its modules (2), its usage, the mark
    expect($statements)->toHaveCount(SN_QUIET_STATEMENTS);
});

it('runs every night, after the recount', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'storage:notify-near-limit'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('35 21 * * *')
        ->and($event->timezone)->toBe('UTC')
        ->and($event->withoutOverlapping)->toBeTrue();
});
