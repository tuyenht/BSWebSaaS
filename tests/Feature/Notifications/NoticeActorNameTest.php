<?php

use App\Modules\Admin\Livewire\NotificationBell;
use App\Modules\Admin\Livewire\Notifications;
use App\Modules\Admin\Livewire\Users\Index as Members;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryNotifier;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Messages\SiteNotice;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Notifications\Support\NotificationFeed;
use App\Modules\Notifications\Support\NotificationSearchText;
use App\Modules\Notifications\Support\Notify;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A notice names whoever caused it as the website's screens do (Cms\Support\SitePersonName): a member by
 * their name, the platform's staff as «Nhân viên hỗ trợ» in the reader's language, somebody with no role any
 * more as «Người đã rời website». The names of the last two are not in what is stored, so neither a page nor
 * the search can say them.
 */

const NAN_STAFF = 'Phúc Kỹ Thuật';

const NAN_MEMBER = 'Lan Biên Tập';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableMembers();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** Inside website 1, from a clean container as every request has. */
function nanIn(Closure $run): mixed
{
    app()->forgetScopedInstances();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();

    return app(Tenancy::class)->enter(1, $run);
}

/** @param  list<string>  $rights */
function nanMember(string $name, array $rights = ['entries.view'], int $level = 10): User
{
    $user = User::factory()->create(['name' => $name]);
    nanIn(function () use ($user, $rights, $level): void {
        grantRole($user, 'nan-'.$level, $rights);
        $user->roles()->first()?->forceFill(['level' => $level])->save();
    });

    return $user->fresh() ?? $user;
}

function nanStaff(string $name = NAN_STAFF, string $role = 'support'): User
{
    $user = User::factory()->withAuthenticatorApp()->create(['name' => $name]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));

    return $user->fresh() ?? $user;
}

/** From here on $staff is at the keyboard, signed in as $member. */
function nanSupport(User $staff, User $member): void
{
    request()->setLaravelSession(app('session')->driver());
    test()->actingAs($member);
    app(SupportSession::class)->start($staff, $member, 1, 'Sửa giúp bài', now()->addMinutes(30));
    expect(app(SupportSession::class)->active())->toBeTrue();
}

/** The notice $reader got when $actor put their post on the website. */
function nanPublished(User $reader, User $actor): SiteNotification
{
    return nanIn(function () use ($reader, $actor): SiteNotification {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $reader->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu xưởng', 'slug' => 'gioi-thieu-xuong', 'status' => 'draft']);
        app(EntryNotifier::class)->published($entry, 'vi', $actor);

        return SiteNotification::query()->where('user_id', $reader->id)->sole();
    });
}

/** Whether the search box of the notices page finds one of $reader's notices by $typed. */
function nanFinds(User $reader, string $typed): bool
{
    return nanIn(fn (): array => app(NotificationFeed::class)->matches($reader, null, false, NotificationSearchText::words($typed), 10)) !== [];
}

/** The bell's panel and the notices page, as $reader has them. */
function nanPages(User $reader): array
{
    return nanIn(fn (): array => [
        'bell' => Livewire::actingAs($reader)->test(NotificationBell::class)->call('load')->html(),
        'page' => Livewire::actingAs($reader)->test(Notifications::class)->html(),
    ]);
}

/** How many times $run asks what a person is on the website. */
function nanReads(Closure $run): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $run();

        return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'max(model_has_roles.site_id)')));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

it('keeps a member\'s name in the notice, and reads it on the bell and the page', function (): void {
    $reader = nanMember('Người Viết');
    $notice = nanPublished($reader, nanMember(NAN_MEMBER));

    expect($notice->data)->toMatchArray(['actor' => NAN_MEMBER, 'by_platform' => false])
        ->and($notice->summary())->toBe(__('notifications.workflow.published', ['actor' => NAN_MEMBER, 'title' => 'Giới thiệu xưởng']))
        ->and(nanFinds($reader, 'lan bien tap'))->toBeTrue();
    foreach (nanPages($reader) as $html) {
        expect($html)->toContain(NAN_MEMBER);
    }
});

it('never stores the name of the platform\'s staff, and says «Nhân viên hỗ trợ» in the reader\'s language', function (string $how): void {
    $reader = nanMember('Người Viết');
    $staff = nanStaff();
    $actor = $staff;
    if ($how === 'signed in as a member') {
        $actor = nanMember(NAN_MEMBER);
        nanSupport($staff, $actor);
    }
    $notice = nanPublished($reader, $actor);

    expect($notice->data)->toHaveKey('by_platform', true)->not->toHaveKey('actor')
        ->and((string) json_encode([$notice->data, $notice->search_text], JSON_UNESCAPED_UNICODE))
        ->not->toContain(NAN_STAFF)->not->toContain(NAN_MEMBER)->not->toContain('phuc ky thuat')->not->toContain('lan bien tap');

    foreach (['vi' => 'Nhân viên hỗ trợ', 'en' => 'Support staff', 'ja' => 'サポート担当者', 'zh' => '支持人员'] as $locale => $words) {
        app()->setLocale($locale);
        expect($notice->summary())->toBe(__('notifications.workflow.published', ['actor' => $words, 'title' => 'Giới thiệu xưởng']))->toContain($words)
            ->and(nanFinds($reader, $words))->toBeTrue($locale);
        foreach (nanPages($reader) as $where => $html) {
            expect(str_contains($html, $words))->toBeTrue("{$where} {$locale}")
                ->and($html)->not->toContain(NAN_STAFF)->not->toContain(NAN_MEMBER);
        }
    }
    expect(nanFinds($reader, 'phuc ky thuat'))->toBeFalse();
})->with(['by their role', 'signed in as a member']);

it('names a member who is staff of the platform too by their name, as the website\'s screens do', function (): void {
    $both = nanMember(NAN_MEMBER);
    app(PlatformAccess::class)->onPlatform(fn () => $both->assignRole('support'));

    expect(nanPublished(nanMember('Người Viết'), $both)->data)->toMatchArray(['actor' => NAN_MEMBER, 'by_platform' => false]);
});

it('marks a member as staff only for what is done in their own name during the support session', function (): void {
    [$member, $other] = [nanMember(NAN_MEMBER), nanMember('An Khác')];
    nanSupport(nanStaff(), $member);

    nanIn(function () use ($member, $other): void {
        expect(SitePersonName::actorFacts($member, 1))->toBe(['by_platform' => true])
            ->and(SitePersonName::actorFacts($other, 1))->toBe(['actor' => 'An Khác', 'by_platform' => false]);
    });
});

it('reads a notice stored before the mark as it was stored', function (): void {
    $reader = nanMember('Người Viết');
    nanIn(fn () => Notify::user($reader->id, 'workflow.published', ['entry' => 'x', 'locale' => 'vi', 'title' => 'Bài cũ', 'actor' => 'Anh Nam']));
    $notice = nanIn(fn (): SiteNotification => SiteNotification::query()->where('user_id', $reader->id)->sole());

    expect($notice->summary())->toBe(__('notifications.workflow.published', ['actor' => 'Anh Nam', 'title' => 'Bài cũ']))
        ->and(nanFinds($reader, 'anh nam'))->toBeTrue();
});

it('says who acted in the reader\'s language where there is no name to say', function (Closure $actor, array $stored, array $words): void {
    $reader = nanMember('Người Viết');
    $notice = nanPublished($reader, $actor());

    expect(Arr::only($notice->data, ['actor', 'by_platform']))->toBe($stored)
        ->and((string) json_encode($notice->getAttributes(), JSON_UNESCAPED_UNICODE))->not->toContain('Hà Đã Nghỉ')->not->toContain('ha da nghi');
    foreach ($words as $locale => $said) {
        app()->setLocale($locale);
        expect($notice->summary())->toBe(__('notifications.workflow.published', ['actor' => $said, 'title' => 'Giới thiệu xưởng']))
            ->and(nanFinds($reader, $said))->toBeTrue($locale);
        foreach (nanPages($reader) as $where => $html) {
            expect(str_contains($html, $said))->toBeTrue("{$where} {$locale}")
                ->and($html)->not->toContain('Hà Đã Nghỉ');
        }
    }
})->with([
    'a member whose account has no name' => [
        fn (): User => nanMember(''), ['actor' => '', 'by_platform' => false],
        ['vi' => '(không tên)', 'en' => '(unnamed)', 'ja' => '（名称未設定）', 'zh' => '（未命名）'],
    ],
    'somebody with no role here and none on the platform' => [
        fn (): User => User::factory()->create(['name' => 'Hà Đã Nghỉ']), ['by_platform' => null],
        ['vi' => 'Người đã rời website', 'en' => 'Someone who left the website', 'ja' => 'サイトを離れた人', 'zh' => '已离开网站的人'],
    ],
]);

it('refuses the platform\'s staff a role change and tells nobody', function (): void {
    $staff = nanStaff(role: 'super_admin');
    $member = nanMember(NAN_MEMBER);
    nanMember('Người Khác', ['media.view'], 5);

    nanIn(fn () => Livewire::actingAs($staff)->test(Members::class)
        ->set('panelFor', $member->ulid)->set('panelRoles', ['nan-5'])->call('saveRoles')
        ->assertSet('toast', __('admin.staff.locked')));

    expect(nanIn(fn (): array => $member->roles()->pluck('name')->all()))->toBe(['nan-10'])
        ->and(nanIn(fn (): int => SiteNotification::query()->count()))->toBe(0);
});

it('words a role change made by the platform\'s staff without a name', function (): void {
    $member = nanMember(NAN_MEMBER);
    nanIn(fn () => $member->notify(new SiteNotice('member.role_changed', ['by_platform' => true, 'roles' => [['name' => 'viewer', 'system' => true]]])));

    $notice = nanIn(fn (): SiteNotification => SiteNotification::query()->where('user_id', $member->id)->sole());
    expect($notice->summary())->toBe(__('notifications.member.role_changed', ['actor' => 'Nhân viên hỗ trợ', 'roles' => __('rbac.role.viewer')]));
});

it('reads nothing about the person for a notice nobody gets', function (): void {
    $author = nanMember('Người Viết', ['entries.view', 'entries.publish']);

    nanIn(function () use ($author): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $author->id]);
        $notifier = app(EntryNotifier::class);

        // their own post, put online by themselves
        expect(countQueries(fn () => $notifier->published($entry, 'vi', $author)))->toBe(0)
            // waiting for a review only they could give
            ->and(nanReads(fn () => $notifier->awaitingReview($entry, 'vi', $author, 'entries.publish')))->toBe(0)
            ->and(SiteNotification::query()->count())->toBe(0);
    });
});

it('reads what the person is once for a whole bulk action, and again in the next request', function (Closure $person, array $stored): void {
    $reader = nanMember('Người Viết');
    $actor = $person();
    $bulk = fn (): array => nanIn(function () use ($reader, $actor): array {
        $entries = array_map(fn (): Entry => Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $reader->id]), range(1, 3));
        $reads = nanReads(function () use ($entries, $actor): void {
            foreach ($entries as $entry) {
                app(EntryNotifier::class)->published($entry, 'vi', $actor);
            }
        });

        return [$reads, SiteNotification::query()->get()->map(fn (SiteNotification $notice): array => Arr::only($notice->data, ['actor', 'by_platform']))->all()];
    });

    [$reads, $facts] = $bulk();
    expect($reads)->toBe(1)->and($facts)->toBe([$stored, $stored, $stored]);

    DB::connection('pgsql_admin')->statement('truncate site_notifications restart identity');
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $actor->id)->delete();
    [$reads, $facts] = $bulk();
    expect($reads)->toBe(1)->and($facts)->toBe(array_fill(0, 3, ['by_platform' => null]));
})->with([
    'by a member' => [fn (): User => nanMember(NAN_MEMBER), ['actor' => NAN_MEMBER, 'by_platform' => false]],
    'by the platform\'s staff' => [fn (): User => nanStaff(), ['by_platform' => true]],
]);

it('keeps what one person is apart from another\'s, and one website from another', function (): void {
    [$member, $staff] = [nanMember(NAN_MEMBER), nanStaff()];

    nanIn(function () use ($member, $staff): void {
        expect(SitePersonName::actorFacts($member, 1))->toBe(['actor' => NAN_MEMBER, 'by_platform' => false])
            ->and(SitePersonName::actorFacts($staff, 1))->toBe(['by_platform' => true])
            ->and(SitePersonName::actorFacts($member, 2))->toBe(['by_platform' => null]);
    });
});
