<?php

use App\Modules\Admin\Livewire\NotificationBell;
use App\Modules\Admin\Livewire\Notifications;
use App\Modules\Admin\Livewire\Users\Index as Members;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryNotifier;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Notifications\Support\NotificationFeed;
use App\Modules\Notifications\Support\NotificationSearchText;
use App\Modules\Notifications\Support\Notify;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A notice names whoever caused it as the website's screens do (Cms\Support\SitePersonName): a member by
 * their name, the platform's staff as «Nhân viên hỗ trợ» in the reader's language. The staff member's name is
 * not in what is stored, so neither a page nor the search can say it.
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
            expect($html)->toContain($words, "{$where} {$locale}")->not->toContain(NAN_STAFF)->not->toContain(NAN_MEMBER);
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

it('tells a member the platform\'s staff changed their roles without saying who', function (): void {
    $staff = nanStaff(role: 'super_admin');
    $member = nanMember(NAN_MEMBER);
    nanMember('Người Khác', ['media.view'], 5);

    nanIn(fn () => Livewire::actingAs($staff)->test(Members::class)
        ->call('openPanel', $member->ulid)->set('panelRoles', ['nan-5'])->call('saveRoles')->assertHasNoErrors());

    $notice = nanIn(fn (): SiteNotification => SiteNotification::query()->where('user_id', $member->id)->sole());
    expect($notice->kind)->toBe('member.role_changed')
        ->and($notice->data)->toHaveKey('by_platform', true)->not->toHaveKey('actor')
        ->and($notice->summary())->toStartWith('Nhân viên hỗ trợ')
        ->and((string) json_encode($notice->getAttributes(), JSON_UNESCAPED_UNICODE))->not->toContain(NAN_STAFF);
});

it('writes a notice at the same cost for the same move, whoever made it', function (): void {
    $reader = nanMember('Người Viết');
    $cost = function (User $actor) use ($reader): int {
        DB::connection('pgsql_admin')->statement('truncate site_notifications restart identity');

        return nanIn(function () use ($reader, $actor): int {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $reader->id]);

            return countQueries(fn () => app(EntryNotifier::class)->published($entry, 'vi', $actor));
        });
    };

    expect($cost(nanStaff()))->toBe($cost(nanMember(NAN_MEMBER)));
});
