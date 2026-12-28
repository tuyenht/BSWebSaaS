<?php

use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale as SiteLocaleContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * P3 — the Pages list (design §3a). Status tabs + counts, name/slug search, sortable columns
 * that keep the parent/child tree intact, and the Trash view — all server-side, site-scoped by
 * BelongsToSite + RLS, gated by EntryPolicy::viewAny, at a flat query budget (no N+1).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function makePageEntry(User $author, string $title, string $slug, string $status = 'published', ?int $parentId = null): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => $status, 'author_id' => $author->id, 'parent_id' => $parentId]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);

    return $entry;
}

it('lists pages for a user who can view entries', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        makePageEntry($user, 'Trang chủ', 'home');
        makePageEntry($user, 'Giới thiệu', 'gioi-thieu');

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->assertOk()
            ->assertSee('Trang chủ')
            ->assertSee('Giới thiệu');
    });
});

it('shows the no-permission card without the entries.view permission, and refuses every later request', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'nobody', []);

        Livewire::actingAs($user->fresh())->test(Index::class)->assertSeeHtml('data-state="noperm"')
            ->set('search', 'a')->assertForbidden();
    });
});

it('filters by the status tab', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        makePageEntry($user, 'Bài đã đăng', 'a', 'published');
        makePageEntry($user, 'Bản nháp của tôi', 'b', 'draft');

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->call('setTab', 'draft')
            ->assertSee('Bản nháp của tôi')
            ->assertDontSee('Bài đã đăng');
    });
});

it('searches by title', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        makePageEntry($user, 'Liên hệ', 'lien-he');
        makePageEntry($user, 'Giới thiệu', 'gioi-thieu');

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->set('search', 'liên')
            ->assertSee('Liên hệ')
            ->assertDontSee('Giới thiệu');
    });
});

it('shows pages in another order as a flat list, each child naming the page it sits under', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        $parent = makePageEntry($user, 'Zeta', 'zeta');
        makePageEntry($user, 'Alpha child', 'alpha-child', 'published', $parent->id);
        makePageEntry($user, 'Beta', 'beta');

        // Sorted by name the tree is not drawn: 'Alpha child' leads on its own line and names Zeta above it.
        Livewire::actingAs($user->fresh())->test(Index::class)
            ->call('sortBy', 'name')
            ->assertSeeHtmlInOrder(['<span class="list-anc">Zeta › </span>Alpha child', 'Beta', 'Zeta'])
            ->assertSeeHtml('data-flat-note');
    });
});

it('shows soft-deleted pages only in the trash tab', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view', 'entries.delete.any']); // the Thùng rác is theirs who may remove
        $trashed = makePageEntry($user, 'Đã xoá rồi', 'da-xoa');
        makePageEntry($user, 'Còn sống', 'con-song');
        $trashed->delete();

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->assertSee('Còn sống')
            ->assertDontSee('Đã xoá rồi')
            ->call('setTab', 'trash')
            ->assertSee('Đã xoá rồi')
            ->assertDontSee('Còn sống');
    });
});

it('renders at a flat query budget regardless of row count', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view', 'entries.edit.any']);
        Livewire::actingAs($user->fresh())->test(Index::class); // warm permission/config caches

        $pages = [];
        foreach (range(1, 4) as $i) {
            $pages[$i] = makePageEntry($user, "Trang {$i}", "trang-{$i}");
        }
        $few = countQueries(fn () => Livewire::actingAs($user->fresh())->test(Index::class));

        // the new rows hang two levels below the first ones: a three-level tree costs the same
        foreach (range(5, 18) as $i) {
            $pages[$i] = makePageEntry($user, "Trang {$i}", "trang-{$i}", parentId: $i <= 10 ? $pages[$i % 4 + 1]->id : $pages[$i - 6]->id);
        }
        $many = countQueries(fn () => Livewire::actingAs($user->fresh())->test(Index::class));

        expect($many)->toBeLessThanOrEqual($few); // no per-row queries → count does not grow
    });
});

it('renders the language column with the site content-locales', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        SiteLocale::query()->firstOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true]);
        SiteLocale::query()->firstOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true]);

        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'author_id' => $user->id]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Chỉ tiếng Việt', 'slug' => 'vi-only', 'status' => 'published', 'body' => ['blocks' => []]]);

        // The column header + both content-locale chips render (vi has content, en is missing).
        Livewire::actingAs($user->fresh())->test(Index::class)
            ->assertSee(__('entries.col_language'))
            ->assertSeeInOrder(['VI', 'EN']);
    });
});

it('filters pages by content-locale', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        SiteLocale::query()->firstOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true]);
        SiteLocale::query()->firstOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true]);

        makePageEntry($user, 'Chỉ Việt', 'chi-viet'); // vi only
        $bilingual = makePageEntry($user, 'Song ngữ', 'song-ngu');
        $bilingual->translations()->create(['locale' => 'en', 'title' => 'Bilingual', 'slug' => 'bilingual', 'status' => 'draft', 'body' => ['blocks' => []]]);

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->call('toggleFilterValue', 'lang', 'en')
            ->assertSee('Song ngữ')
            ->assertDontSee('Chỉ Việt');
    });
});

it('filters pages by author (using the ulid, never the raw id)', function (): void {
    $ngoc = User::factory()->create(['name' => 'Ngọc Anh']);
    $minh = User::factory()->create(['name' => 'Minh Trí']);

    app(Tenancy::class)->enter(1, function () use ($ngoc, $minh): void {
        grantRole($ngoc, 'editor', ['entries.view']);
        makePageEntry($ngoc, 'Của Ngọc Anh', 'na');
        makePageEntry($minh, 'Của Minh Trí', 'mt');

        Livewire::actingAs($ngoc->fresh())->test(Index::class)
            ->call('toggleFilterValue', 'creator', $minh->ulid)
            ->assertSee('Của Minh Trí')
            ->assertDontSee('Của Ngọc Anh');
    });
});

it('clears all filters and restores the full list', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        SiteLocale::query()->firstOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true]);
        SiteLocale::query()->firstOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true]);
        makePageEntry($user, 'Trang một', 'mot');
        makePageEntry($user, 'Trang hai', 'hai');

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->call('toggleFilterValue', 'lang', 'en') // no page has en → both filtered out
            ->assertDontSee('Trang một')
            ->call('clearAllFilters')
            ->assertSee('Trang một')
            ->assertSee('Trang hai');
    });
});

it('changes a row status to published through the workflow', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = makePageEntry($editor, 'Nháp', 'nhap', 'draft');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('changeStatus', $page->ulid, 'published')
            ->assertDispatched('bs-toast');

        expect($page->fresh()->status)->toBe('published');
    });
});

it('sets rows-per-page to 10, 20 or 50, returns to the first page and ignores any other value', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        makePageEntry($user, 'Trang một', 'trang-mot');

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->assertSet('perPage', 20)
            ->set('page', 2)
            ->call('setPerPage', 50)->assertSet('perPage', 50)->assertSet('page', 1)
            ->call('setPerPage', 10)->assertSet('perPage', 10)
            ->call('setPerPage', 20)->assertSet('perPage', 20)
            ->call('setPerPage', 7)->assertSet('perPage', 20)
            ->call('setPerPage', 1000)->assertSet('perPage', 20)
            ->assertSee('Trang một');
    });
});

it('renders the rows-per-page group with aria-pressed on the current value', function (int $current): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user, $current): void {
        grantRole($user, 'editor', ['entries.view']);
        makePageEntry($user, 'Trang một', 'trang-mot');

        $html = Livewire::actingAs($user->fresh())->test(Index::class)->call('setPerPage', $current)->html();
        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $group = $dom->querySelector('[role="group"][aria-label="'.__('entries.rows_per_page_label').'"]');

        expect($group)->not->toBeNull();
        foreach ($group->querySelectorAll('button') as $button) {
            $value = (int) trim($button->textContent);
            expect($button->getAttribute('aria-pressed'))->toBe($value === $current ? 'true' : 'false')
                ->and($button->getAttribute('wire:click'))->toBe("setPerPage({$value})");
        }
        expect($group->querySelectorAll('button')->length)->toBe(3);
    });
})->with([10, 20, 50]);

it('gives the pager and the rows-per-page buttons the 40 / 44 row hit area, stopping at half the gap', function (): void {
    $css = (string) file_get_contents(resource_path('css/app.css'));

    // the ::after is placed from inside the border: a bordered button adds its border width, or its
    // touch target stops 1px short on each side (42px, measured on the rows-per-page buttons)
    expect(preg_match('/@utility hit-area-row \{(.*?)\n\}/s', $css, $m))->toBe(1)
        ->and($m[1])->toContain('--hit-size: var(--spacing-control);', '--hit-size: var(--spacing-hit);', 'any-pointer: coarse', 'var(--hit-gap, 0.5rem) / -2 - var(--hit-border, 0px)')
        ->and(preg_match('/@utility pager-link \{(.*?)\n\}/s', $css, $p))->toBe(1)
        ->and(preg_replace('/\s+/', ' ', $p[1]))->toContain('&.border { --hit-border: 1px; }');
});

it('schedules a row for a future time', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = makePageEntry($editor, 'Hẹn giờ', 'hen-gio', 'draft');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('scheduleEntry', $page->ulid, now()->addDay()->format('Y-m-d\TH:i'))
            ->assertDispatched('bs-toast');

        expect($page->fresh()->status)->toBe('scheduled');
    });
});

it('rejects scheduling a page for a past time so the publish-due cron cannot insta-publish it', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = makePageEntry($editor, 'Quá khứ', 'qua-khu', 'draft');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('scheduleEntry', $page->ulid, now()->subDay()->format('Y-m-d\TH:i'))
            ->assertReturned(__('entries.sched_err_past'))   // kept on the dialog's field, not a message
            ->assertNotDispatched('bs-toast');

        expect($page->fresh()->status)->toBe('draft'); // rejected — still a draft, never scheduled
    });
});

it('duplicates a row into a fresh draft copy', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create']);
        makePageEntry($editor, 'Gốc', 'goc');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('duplicate', Entry::query()->where('type', 'page')->firstOrFail()->ulid)
            ->assertDispatched('bs-toast');

        expect(Entry::query()->where('type', 'page')->count())->toBe(2);
    });
});

it('trashes then restores a row', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.delete.any']);
        $page = makePageEntry($editor, 'Xoá thử', 'xoa-thu');

        $component = Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('trash', $page->ulid)
            ->assertSet('toastMsg', __('entries.trashed_one', ['name' => 'Xoá thử']))
            ->assertSet('trashUndo', [$page->ulid]);
        expect($page->fresh()->trashed())->toBeTrue();

        $component->call('restore', $page->ulid);
        expect($page->fresh()->trashed())->toBeFalse();
    });
});

it('permanently deletes a trashed row', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.delete.any']);
        $page = makePageEntry($editor, 'Xoá hẳn', 'xoa-han');
        $page->delete();

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('forceDelete', $page->ulid)
            ->assertDispatched('bs-toast');

        expect(Entry::withTrashed()->where('ulid', $page->ulid)->exists())->toBeFalse();
    });
});

it('refuses a viewer without publish a status change, with the reason and no error page', function (): void {
    $viewer = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($viewer): void {
        grantRole($viewer, 'viewer', ['entries.view']);
        $page = makePageEntry($viewer, 'Chỉ xem', 'chi-xem', 'published');

        Livewire::actingAs($viewer->fresh())->test(Index::class)
            ->call('changeStatus', $page->ulid, 'draft')
            ->assertOk()
            ->assertDispatched('bs-toast', text: __('entries.refused_status'), stay: true);

        expect($page->fresh()->status)->toBe('published');
    });
});

it('selects all visible rows then clears them', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view']);
        $a = makePageEntry($editor, 'A', 'a');
        $b = makePageEntry($editor, 'B', 'b');

        $component = Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('toggleSelectAll', [$a->ulid, $b->ulid]);
        expect($component->get('selected'))->toEqualCanonicalizing([$a->ulid, $b->ulid]);

        $component->call('clearSelection');
        expect($component->get('selected'))->toBe([]);
    });
});

it('bulk-trashes the selected rows and clears the selection', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.delete.any']);
        $a = makePageEntry($editor, 'A', 'a');
        $b = makePageEntry($editor, 'B', 'b');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->set('selected', [$a->ulid, $b->ulid])
            ->call('bulkTrash')
            ->assertSet('trashUndo', [$a->ulid, $b->ulid])
            ->assertSet('selected', []);

        expect($a->fresh()->trashed())->toBeTrue()
            ->and($b->fresh()->trashed())->toBeTrue();
    });
});

it('bulk-publishes the selected rows', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $a = makePageEntry($editor, 'A', 'a', 'draft');
        $b = makePageEntry($editor, 'B', 'b', 'draft');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->set('selected', [$a->ulid, $b->ulid])
            ->call('bulkPublish')
            ->assertSet('selected', []);

        expect($a->fresh()->status)->toBe('published')
            ->and($b->fresh()->status)->toBe('published');
    });
});

it('bulk send skips rows the person may not send and counts only what moved', function (): void {
    $author = User::factory()->create();
    $colleague = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $colleague): void {
        grantRole($author, 'author', ['entries.view', 'entries.edit.own', 'entries.submit']);
        $mine = makePageEntry($author, 'Bản nháp của tôi', 'cua-toi', 'draft');
        $theirs = makePageEntry($colleague, 'Bản nháp đồng nghiệp', 'dong-nghiep', 'draft');
        $live = makePageEntry($author, 'Trang đang chạy', 'dang-chay', 'published');
        Exceptions::fake();

        // A row the author may not send is not an error: it is skipped, and the toast says what was sent.
        Livewire::actingAs($author->fresh())->test(Index::class)
            ->set('selected', [$mine->ulid, $theirs->ulid, $live->ulid])
            ->call('bulkPublish')
            ->assertSet('selected', [])
            ->assertDispatched('bs-toast', text: __('entries.bulk_sent', ['count' => 1]).' '.__('entries.bulk_skipped', ['count' => 2]));

        Exceptions::assertNothingReported();
        expect($mine->fresh()->status)->toBe('pending')
            ->and($theirs->fresh()->status)->toBe('draft')
            ->and($live->fresh()->status)->toBe('published');
    });
});

it('never bulk-publishes or sends a row that is in the trash', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $draft = makePageEntry($editor, 'Bản nháp', 'ban-nhap', 'draft');
        $trashed = makePageEntry($editor, 'Đã xóa', 'da-xoa', 'draft');
        $trashed->delete();

        // A selection forged with a trashed ulid: the trash is not a road to the website.
        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->set('selected', [$draft->ulid, $trashed->ulid])
            ->call('bulkPublish')
            ->assertDispatched('bs-toast', text: __('entries.bulk_published', ['count' => 1]).' '.__('entries.bulk_skipped', ['count' => 1]));

        $trashed = Entry::withTrashed()->whereKey($trashed->id)->first();
        expect($draft->fresh()->status)->toBe('published')
            ->and($trashed->trashed())->toBeTrue()
            ->and($trashed->status)->toBe('draft')
            ->and(SiteRoute::query()->where('entry_id', $trashed->id)->exists())->toBeFalse();
    });
});

it("refuses a forged status change that would send a colleague's draft", function (): void {
    $author = User::factory()->create();
    $colleague = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $colleague): void {
        grantRole($author, 'author', ['entries.view', 'entries.edit.own', 'entries.submit']);
        $theirs = makePageEntry($colleague, 'Bản nháp đồng nghiệp', 'dong-nghiep', 'draft');

        Livewire::actingAs($author->fresh())->test(Index::class)
            ->call('changeStatus', $theirs->ulid, 'published')
            ->assertOk()
            ->assertDispatched('bs-toast', text: __('entries.refused_status'), stay: true);

        expect($theirs->fresh()->status)->toBe('draft');
    });
});

it('inline-renames a page title', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        // may publish: a live page's edits by someone who may not wait in its pending change instead
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = makePageEntry($editor, 'Tên cũ', 'ten-cu');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('saveTitle', $page->ulid, 'Tên mới')
            ->assertDispatched('bs-toast');

        expect($page->translationFor('vi')->fresh()->title)->toBe('Tên mới');
    });
});

it('inline-edits a published page slug and moves its route with a 301', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = makePageEntry($editor, 'Giới thiệu', 'gioi-thieu', 'draft');
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $editor->fresh());

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('saveSlug', $page->ulid, 'Về chúng tôi');

        expect($page->translationFor('vi')->fresh()->slug)->toBe('ve-chung-toi')
            ->and(SiteRoute::query()->where('entry_id', $page->id)->value('path'))->toBe('/ve-chung-toi')
            ->and(Redirect::query()->where('from_path', '/gioi-thieu')->where('to_path', '/ve-chung-toi')->exists())->toBeTrue();
    });
});

it('locks the home page slug against inline edits', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any']);
        $home = makePageEntry($editor, 'Trang chủ', 'home');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('saveSlug', $home->ulid, 'khong-cho-doi');

        expect($home->translationFor('vi')->fresh()->slug)->toBe('home'); // unchanged
    });
});

it('slugifies a Vietnamese slug server-side', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any']);
        $page = makePageEntry($editor, 'Trang', 'trang', 'draft');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('saveSlug', $page->ulid, 'Đặt lịch hẹn');

        expect($page->translationFor('vi')->fresh()->slug)->toBe('dat-lich-hen');
    });
});

it('reads a Chinese slug out in Latin letters', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any']);
        $page = makePageEntry($editor, 'Trang', 'trang', 'draft');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('saveSlug', $page->ulid, '产品图片');

        expect($page->translationFor('vi')->fresh()->slug)->toBe('chan-pin-tu-pian');
    });
});

it('tells the editor to type the path when a name has no Latin reading', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any']);
        $page = makePageEntry($editor, 'Trang', 'trang', 'draft');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('saveSlug', $page->ulid, 'រូបភាពផលិតផល')
            ->assertDispatched('bs-toast', text: __('entries.slug_untranslatable'));

        expect($page->translationFor('vi')->fresh()->slug)->toBe('trang');
    });
});

it('never moves a live child when the slug of its trashed parent is edited inline', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'permalinks', 'key' => 'pages'], ['value' => ['pattern' => 'nested']]);
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $parent = makePageEntry($editor, 'Dịch vụ', 'dich-vu', 'draft');
        app(PublishEntry::class)->handle($parent->fresh(), 'vi', $editor->fresh());
        $child = makePageEntry($editor, 'Gia công', 'gia-cong', 'draft', $parent->id);
        app(PublishEntry::class)->handle($child->fresh(), 'vi', $editor->fresh());
        $parent->delete(); // trashing keeps the routes: the child stays live at /dich-vu/gia-cong
        expect(SiteRoute::query()->where('entry_id', $child->id)->value('path'))->toBe('/dich-vu/gia-cong');

        $component = Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('setTab', 'trash')
            ->call('saveSlug', $parent->ulid, 'dich-vu-moi');

        expect(SiteRoute::query()->where('entry_id', $child->id)->value('path'))->toBe('/dich-vu/gia-cong')
            ->and(Entry::withTrashed()->find($parent->id)?->translationFor('vi')?->slug)->toBe('dich-vu');
        $component->assertOk()->assertDispatched('bs-toast', text: __('entries.row_stale'));
    });
});

it('never renames a trashed row inline', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any']);
        $page = makePageEntry($editor, 'Tên cũ', 'ten-cu');
        $page->delete();

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('setTab', 'trash')
            ->call('saveTitle', $page->ulid, 'Tên mới')
            ->assertOk()
            ->assertDispatched('bs-toast', text: __('entries.row_stale'));

        expect(Entry::withTrashed()->find($page->id)?->translationFor('vi')?->title)->toBe('Tên cũ');
    });
});

it('offers no inline title or slug editor on the Trash tab', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.delete.any']);
        makePageEntry($editor, 'Trang trong thùng rác', 'trang-thung-rac')->delete();

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('setTab', 'trash')
            ->assertSee('Trang trong thùng rác')
            ->assertDontSeeHtml('$wire.saveTitle(')
            ->assertDontSeeHtml('$wire.saveSlug(');
    });
});

it('refuses an inline title longer than the editor allows, and saves one at the limit', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any']);
        $page = makePageEntry($editor, 'Tên cũ', 'ten-cu', 'draft');

        $component = Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('saveTitle', $page->ulid, str_repeat('ă', 201));

        expect($page->translationFor('vi')->fresh()->title)->toBe('Tên cũ');
        $component->assertDispatched('bs-toast', text: __('entries.title_too_long', ['max' => 200]));

        $component->call('saveTitle', $page->ulid, str_repeat('ă', 200))
            ->assertDispatched('bs-toast', text: __('entries.title_saved', ['noun' => __('entries.noun_page')]));
        expect($page->translationFor('vi')->fresh()->title)->toBe(str_repeat('ă', 200));
    });
});

it('refuses an inline slug longer than the editor allows, and saves one at the limit', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any']);
        $page = makePageEntry($editor, 'Trang', 'trang', 'draft');

        $component = Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('saveSlug', $page->ulid, str_repeat('a', 201));

        expect($page->translationFor('vi')->fresh()->slug)->toBe('trang');
        $component->assertDispatched('bs-toast', text: __('entries.slug_too_long', ['max' => 200]));

        $component->call('saveSlug', $page->ulid, str_repeat('a', 200))
            ->assertDispatched('bs-toast', text: __('entries.slug_saved'));
        expect($page->translationFor('vi')->fresh()->slug)->toBe(str_repeat('a', 200));
    });
});

it('answers a Trash-row action on a page someone restored meanwhile with a toast, not a 404', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.delete.any']);
        $page = makePageEntry($editor, 'Vừa khôi phục', 'vua-khoi-phuc');
        $page->delete();

        $component = Livewire::actingAs($editor->fresh())->test(Index::class)->call('setTab', 'trash');
        Entry::withTrashed()->find($page->id)?->restore(); // a colleague restores it from their screen

        $component->call('forceDelete', $page->ulid)
            ->assertOk()
            ->assertDispatched('bs-toast', text: __('entries.row_stale'));
        $component->call('restore', $page->ulid)
            ->assertOk()
            ->assertDispatched('bs-toast', text: __('entries.row_stale'));

        expect(Entry::query()->whereKey($page->id)->exists())->toBeTrue(); // still live, never purged
    });
});

it('answers a live-row action on a page someone trashed meanwhile with a toast, not a 404', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.delete.any', 'entries.create', 'entries.publish']);
        $page = makePageEntry($editor, 'Vừa xoá', 'vua-xoa', 'draft');

        $component = Livewire::actingAs($editor->fresh())->test(Index::class);
        $page->delete(); // a colleague trashes it from their screen

        $component->call('trash', $page->ulid)->assertOk()->assertDispatched('bs-toast', text: __('entries.row_stale'));
        $component->call('duplicate', $page->ulid)->assertOk()->assertDispatched('bs-toast', text: __('entries.row_stale'));
        $component->call('changeStatus', $page->ulid, 'draft')->assertOk()->assertDispatched('bs-toast', text: __('entries.row_stale'));
        $component->call('scheduleEntry', $page->ulid, now()->addDay()->format('Y-m-d\TH:i'))
            ->assertOk()
            ->assertDispatched('bs-toast', text: __('entries.row_stale'));

        $fresh = Entry::withTrashed()->find($page->id);
        expect($fresh?->status)->toBe('draft')
            ->and($fresh?->published_at)->toBeNull()
            ->and(Entry::withTrashed()->where('type', 'page')->count())->toBe(1); // nothing duplicated
    });
});

it('answers an unknown row the same way as a row that changed', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.delete.any']);

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('restore', (string) Str::ulid())
            ->assertOk()
            ->assertDispatched('bs-toast', text: __('entries.row_stale'));
    });
});

it('clamps an out-of-range per_page back to the default on a live update', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        makePageEntry($user, 'Trang một', 'trang-mot');

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->set('page', 3)
            ->set('perPage', 0)
            ->assertSet('perPage', 20) // 0 (and any value outside 10/20/50) resets to the default
            ->assertSet('page', 1); // …and strands nobody on a now-invalid page number

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->set('perPage', 999999)
            ->assertSet('perPage', 20);
    });
});

it('does not degenerate when the URL supplies a zero per_page', function (): void {
    // perPage is a #[Url] property, so `?per_page=0` sets it directly during mount — a path
    // updatedPerPage() never sees (that hook only fires on a later property *change*). Without
    // mount()'s own clamp, paginate() divides the row total by a zero perPage and 500s.
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        makePageEntry($user, 'Trang một', 'trang-mot');
    });

    $this->actingAs($user)->get('http://a.test/admin/content?per_page=0')->assertOk();
});

it('navigates to a specific page via the footer pager', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view']);
        foreach (range(1, 25) as $i) {
            makePageEntry($user, "Trang {$i}", "trang-{$i}");
        }

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->call('gotoPage', 2)
            ->assertSet('page', 2);
    });
});

/** A status pill reading «Chưa đăng» (the note beside a title starts with the same words, then a colon). */
function notPublicPill(): string
{
    return '<span>'.__('entries.status_not_public').'<';
}

/**
 * A live page whose Vietnamese (default) version is a draft and whose English one is published, the
 * English language open to visitors or not.
 */
function liveWithoutDefaultPage(User $author, bool $englishOpen = true, string $slug = 'gioi-thieu'): Entry
{
    SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => $englishOpen]);
    $page = makePageEntry($author, 'Giới thiệu', $slug);
    $page->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about-'.$slug, 'status' => 'published', 'body' => ['blocks' => []]]);
    SiteRoute::query()->create(['locale' => 'en', 'path' => '/company/about-'.$slug, 'entry_id' => $page->id]);

    return $page;
}

it('names the published language and links to its address when the default version is not published', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        liveWithoutDefaultPage($user);

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->assertSee(__('entries.status_published_langs', ['names' => __('entries.lang_short_en')]))
            ->assertSee(__('entries.lc_unpublished_note', ['names' => __('entries.lang_short_vi')]))
            ->assertSeeHtml('href="/en/company/about-gioi-thieu"')
            ->assertDontSeeHtml('href="/gioi-thieu"')
            ->assertDontSeeHtml(notPublicPill());
    });
});

it('reads «Chưa đăng» and opens the preview when visitors can open no version', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = liveWithoutDefaultPage($user, englishOpen: false);

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->assertSeeHtml(notPublicPill())
            ->assertSee(__('entries.lc_unpublished_why', ['lang' => __('entries.lang_inline', ['name' => __('entries.lang_short_vi')])]))
            ->assertSeeHtml('href="'.route('admin.entries.preview', ['ulid' => $page->ulid]).'"')
            ->assertDontSeeHtml('href="/gioi-thieu"')
            ->assertDontSeeHtml('href="/en/company/about-gioi-thieu"');
    });
});

it('puts the default version up from the status menu of a «Chưa đăng» row', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = liveWithoutDefaultPage($user, englishOpen: false);

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->assertSeeHtml('changeStatus(')
            ->call('changeStatus', $page->ulid, 'published')
            ->assertDontSeeHtml(notPublicPill())
            ->assertDontSee(__('entries.lc_unpublished_note', ['names' => __('entries.lang_short_vi')]))
            ->assertSeeHtml('href="/gioi-thieu"');

        expect($page->translations()->where('locale', 'vi')->value('status'))->toBe('published');
    });

    $this->get('http://a.test/gioi-thieu')->assertOk();
});

it('offers «Đã đăng» on a live row whose default version is not published, the Home page too', function (bool $englishOpen, string $slug): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user, $englishOpen, $slug): void {
        grantRole($user, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = liveWithoutDefaultPage($user, $englishOpen, $slug);
        $offered = fn (): bool => preg_match('/changeStatus\([^)]*published/', html_entity_decode(listMenusOpen(Livewire::actingAs($user->fresh())->test(Index::class)->html()))) === 1;

        expect($offered())->toBeTrue();
        $page->translations()->where('locale', 'vi')->update(['status' => 'published']);
        expect($offered())->toBeFalse();
    });
})->with([[true, 'gioi-thieu'], [false, 'gioi-thieu'], [false, 'home']]);

it('says only that the default language is not translated on a live row with no text in it, and previews the one it has', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = liveWithoutDefaultPage($user, englishOpen: false);
        $page->translations()->where('locale', 'vi')->delete();

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->assertSeeHtml(notPublicPill())
            ->assertDontSee(__('entries.lc_unpublished_note', ['names' => __('entries.lang_short_vi')]))
            ->assertSeeHtml('href="'.route('admin.entries.preview', ['ulid' => $page->ulid, 'locale' => 'en']).'"');
    });
});

it('says nothing about an unpublished default version on a row that is not live', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        liveWithoutDefaultPage($user)->update(['status' => 'draft']);

        Livewire::actingAs($user->fresh())->test(Index::class)
            ->assertDontSeeHtml(notPublicPill())
            ->assertDontSee(__('entries.lc_unpublished_note', ['names' => __('entries.lang_short_vi')]));
    });
});

it('reads the published versions of such rows without a query per row', function (): void {
    $user = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($user): void {
        grantRole($user, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $queries = function () use ($user): int {
            app(SiteLocaleContext::class)->forget();
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($user->fresh())->test(Index::class);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        liveWithoutDefaultPage($user, slug: 'mot');
        $queries();   // warm the once-per-process reads
        $one = $queries();
        liveWithoutDefaultPage($user, slug: 'hai');
        liveWithoutDefaultPage($user, slug: 'ba');

        expect($queries())->toBeLessThanOrEqual($one);
    });
});
