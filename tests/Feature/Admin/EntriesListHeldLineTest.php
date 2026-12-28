<?php

use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Support\Entries\HeldLine;
use App\Modules\Cms\Actions\ApproveEntryForLater;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryStatusAudit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

/*
 * A row left as a draft or waiting by the scheduler says, where its date stands, that it did not go up,
 * when it was due and why. The words come from the newest status line of the audit trail, so any later
 * change of status ends them.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** 08:00 on 05/03/2026 in the website's clock. */
const HELD_SLOT = '2026-03-05T01:00:00+00:00';

function heldEditor(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view', 'entries.edit.any']));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** A page of the current website with status $status. */
function heldPage(string $status = 'draft', int $n = 1): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => $status, 'published_at' => $status === 'published' ? now()->subDay() : null]);
    $page->translations()->create(['locale' => 'vi', 'title' => "Trang {$n}", 'slug' => "trang-{$n}", 'status' => 'draft', 'body' => ['blocks' => []]]);

    return $page;
}

/** The line the scheduler writes when it takes $page off the schedule. */
function heldAudit(Entry $page, array $mark, ?string $to = null): void
{
    EntryStatusAudit::record($page, 'scheduled', $to ?? $page->status, 'scheduler', null, $mark, actorLabel: 'system');
}

it('says when a post was due, why it did not go up and what to do, for each reason', function (string $status, array $mark, string $why, string $next): void {
    $user = heldEditor();

    app(Tenancy::class)->enter(1, function () use ($user, $status, $mark, $why, $next): void {
        heldAudit(heldPage($status), $mark + ['slot' => HELD_SLOT]);

        Livewire::actingAs($user)->test(Index::class)
            ->assertSeeHtml('data-held')
            ->assertSee("Chưa đăng được lúc 05/03/2026 · 08:00: {$why}. {$next}");
    });
})->with([
    'approver gone' => ['pending', ['held' => 'approver'], 'không còn người duyệt nào đứng sau giờ hẹn này', 'Cần duyệt lại.'],
    'right lost' => ['pending', ['held' => 'right'], 'người duyệt không còn quyền đăng bài này', 'Cần duyệt lại.'],
    'flow changed' => ['pending', ['held' => 'flow'], 'quy trình duyệt của chuyên mục đã đổi sau khi bài được duyệt', 'Cần duyệt lại.'],
    'back to the flow start' => ['draft', ['held' => 'right'], 'giờ hẹn này không còn được duyệt theo quy trình duyệt hiện tại của chuyên mục', 'Hãy hẹn giờ lại.'],
    'address taken' => ['draft', ['held' => 'address', 'path' => '/lien-he', 'locale' => null], 'đường dẫn /lien-he đã có nội dung khác dùng, cần đổi đường dẫn trước', 'Hãy hẹn giờ lại.'],
    'address taken, another language' => ['draft', ['held' => 'address', 'path' => '/contact', 'locale' => 'en'], 'đường dẫn /en/contact đã có nội dung khác dùng, cần đổi đường dẫn trước', 'Hãy hẹn giờ lại.'],
    'document incomplete' => ['draft', ['held' => 'document'], 'còn thiếu thông tin bắt buộc của văn bản', 'Hãy hẹn giờ lại.'],
    'content errors' => ['draft', ['held' => 'blocked', 'errors' => 3], 'nội dung dựng còn 3 lỗi phải sửa', 'Hãy hẹn giờ lại.'],
    'outside the plan' => ['draft', ['held' => 'plan'], 'gói hiện tại không có mục của bài, cần người quản lý thanh toán của website nâng gói trước', 'Hãy hẹn giờ lại.'],
]);

it('asks for a new approval, not a new time, of a draft whose section runs an approval flow', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = heldPage();
        heldAudit($page, ['held' => 'plan', 'slot' => HELD_SLOT]);

        expect(HeldLine::forRows([$page], null, governed: true)[$page->ulid])->toEndWith('Cần duyệt lại.');
    });
});

it('has words for every reason the scheduler writes, and says nothing for one it does not know', function (): void {
    $reasons = array_filter((new ReflectionClass(ApproveEntryForLater::class))->getConstants(), static fn (mixed $value, string $name): bool => str_starts_with($name, 'HELD_'), ARRAY_FILTER_USE_BOTH);
    expect($reasons)->not->toBeEmpty();
    foreach ($reasons as $reason) {
        expect(Lang::hasForLocale("entries.list.held_why_{$reason}", 'vi'))->toBeTrue("no words for {$reason}");
    }

    app(Tenancy::class)->enter(1, function (): void {
        $page = heldPage();
        heldAudit($page, ['held' => 'something-new', 'slot' => HELD_SLOT]);

        expect(HeldLine::forRows([$page], null, governed: false))->toBe([]);
    });
});

it('words the reason for «Văn bản» in that section', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = heldPage('pending');
        heldAudit($page, ['held' => 'right', 'slot' => HELD_SLOT]);

        expect(HeldLine::forRows([$page], 'legal_documents', governed: true)[$page->ulid])
            ->toContain('người duyệt không còn quyền đăng văn bản này');
    });
});

it('falls back to the time of the line when an older line has no due time', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $this->travelTo(now()->startOfDay()->setTime(3, 0));
        $page = heldPage();
        heldAudit($page, ['held' => 'plan']);
        $day = now()->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y');

        expect(HeldLine::forRows([$page], null, governed: false)[$page->ulid])->toContain("lúc {$day} · 10:00:");
    });
});

it('stops saying it after any later change of status', function (string $status, array $extra): void {
    $user = heldEditor();

    app(Tenancy::class)->enter(1, function () use ($user, $status, $extra): void {
        $page = heldPage('pending');
        heldAudit($page, ['held' => 'right', 'slot' => HELD_SLOT]);
        $page->update(['status' => $status, 'published_at' => $status === 'draft' || $status === 'pending' ? null : now()->addHour()]);
        EntryStatusAudit::record($page, 'pending', $status, 'status-menu', null, $extra);

        Livewire::actingAs($user)->test(Index::class)->assertDontSeeHtml('data-held')->assertDontSee('Chưa đăng được lúc');
    });
})->with([
    'sent back to a draft' => ['draft', []],
    'waiting again' => ['pending', []],
    'scheduled anew' => ['scheduled', []],
    'published' => ['published', []],
]);

it('says nothing of a row whose status no longer is the one the scheduler left, or that is in the Trash', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $moved = heldPage('pending', 1);
        heldAudit($moved, ['held' => 'right'], to: 'draft');
        $trashed = heldPage('draft', 2);
        heldAudit($trashed, ['held' => 'plan']);
        $trashed->delete();

        expect(HeldLine::forRows([$moved, $trashed], null, governed: false))->toBe([]);
    });
});

it('never reads another website\'s line for the same entry number', function (): void {
    $user = heldEditor();
    $id = app(Tenancy::class)->enter(1, fn (): int => heldPage()->id);
    app(Tenancy::class)->enter(2, function () use ($id): void {
        $other = (new Entry)->forceFill(['id' => $id, 'ulid' => '01HZZZZZZZZZZZZZZZZZZZZZZZ']);
        EntryStatusAudit::record($other, 'scheduled', 'draft', 'scheduler', null, ['held' => 'plan'], actorLabel: 'system');
    });

    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(Index::class)->assertSee('Trang 1')->assertDontSeeHtml('data-held');
    });
});

it('reads the trail once for the page\'s held rows, one or twenty, and not at all without a draft or waiting row', function (): void {
    $user = heldEditor();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        $read = function () use ($user): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($user->fresh())->test(Index::class)->call('setPerPage', 50);
            $sql = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return [count($sql), count(array_filter($sql, fn (string $q): bool => str_contains($q, 'audit_logs')))];
        };

        heldPage('published', 100);
        expect($read()[1])->toBe(0);

        heldAudit(heldPage('draft', 1), ['held' => 'plan', 'slot' => HELD_SLOT]);
        $read();   // warms permissions and preferences
        $one = $read();
        foreach (range(2, 20) as $n) {
            heldAudit(heldPage('draft', $n), ['held' => 'plan', 'slot' => HELD_SLOT]);
        }
        $twenty = $read();

        // the list is drawn twice (mounted, then its page size set): one read each time
        expect($one[1])->toBe(2)->and($twenty[1])->toBe(2)->and($twenty[0])->toBeLessThanOrEqual($one[0]);
    });
});
