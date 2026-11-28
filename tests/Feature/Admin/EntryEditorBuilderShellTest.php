<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\SeoFields;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Js;
use Livewire\Livewire;

/*
 * The full-screen page builder over the content editor (board 27): who gets it, what it saves
 * with, what its context bar says a save does, «Trang này», the website-look card, and the
 * delete question of its «Bố cục». The builder edits through the editor's own methods, so what
 * is tested here is what the server hands it; the frame and the panels are admin-builder.js.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** A page of the current site with $blocks, published by $by when $live. */
function pbPage(User $by, array $blocks = [], bool $live = false, string $slug = 'gioi-thieu'): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => $blocks]]);
    if ($live) {
        app(PublishEntry::class)->handle($entry->fresh() ?? $entry, 'vi', $by->fresh() ?? $by);
    }

    return $entry->fresh() ?? $entry;
}

/** A `posts` section (post_cat category, category permalinks) and a post in it put live by $publisher. */
function pbLivePost(User $publisher): Entry
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->create([
        'key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id,
        'permission_prefix' => 'entries', 'sort_order' => 1,
    ]);
    SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => 'posts', 'value' => ['pattern' => 'category']]);
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $publisher->id]);
    $entry->translations()->create([
        'locale' => 'vi', 'title' => 'Bản đang đăng', 'slug' => 'bai-1', 'status' => 'draft',
        'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Mở đầu']]]],
    ]);
    $entry->assignCategories([$category->id]);
    app(PublishEntry::class)->handle($entry->fresh(), 'vi', $publisher->fresh());

    return $entry->fresh();
}

it('gives an editor of a page the open button and the builder, and refuses one who only views', function (): void {
    $editor = User::factory()->create();
    $viewer = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor, $viewer): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        grantRole($viewer, 'viewer', ['entries.view']);
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Chào']]]);

        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->assertSeeHtml('data-pb-open')
            ->assertSee(__('entries.pb.open'))
            ->assertSeeHtml('data-bs-lazy="bsBuilder"')
            ->assertSeeHtml('role="dialog" aria-modal="true" aria-labelledby="pb-h1"')
            ->assertSee(__('entries.pb.h1', ['site' => SeoFields::publicHost()]))
            ->assertSeeHtml('name="_token"')
            ->assertSeeHtml('<iframe name="pb-frame-a"')
            ->assertSeeHtml('<iframe name="pb-frame-b"');

        Livewire::actingAs($viewer->fresh())->test(Editor::class, ['ulid' => $page->ulid])->assertForbidden();
    });
});

it('saves a new page before it opens, hands back its preview address, and asks for a title first', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);

        $c = Livewire::actingAs($editor->fresh())->test(Editor::class)
            ->call('openBuilder')
            ->assertReturned(null)
            ->assertHasErrors(['title'])
            ->assertSee(__('entries.pb.needs_title'));
        expect(Entry::query()->count())->toBe(0);

        $c->set('title', 'Dịch vụ')->call('openBuilder')->assertHasNoErrors();
        $page = Entry::query()->sole();
        $c->assertReturned(route('admin.entries.builder-preview', ['ulid' => $page->ulid]))
            ->assertSet('ulid', $page->ulid)
            ->assertViewHas('builder', fn (array $b): bool => $b['preview'] === route('admin.entries.builder-preview', ['ulid' => $page->ulid]));

        // a saved page opens on the address it has: no second row
        $c->call('openBuilder')->assertReturned(route('admin.entries.builder-preview', ['ulid' => $page->ulid]));
        expect(Entry::query()->count())->toBe(1);
    });
});

it('refuses to open the builder for a member whose edit right is gone', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor);
        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid]);

        grantRole($editor, 'editor', ['entries.view']);
        app(TeamContext::class)->forget();
        $c->call('openBuilder')->assertForbidden();
    });
});

it('saves with what the leave dialog runs and says in its bar what a save does to the website', function (): void {
    $editor = User::factory()->create();
    $writer = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor, $writer): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']);
        grantRole($writer, 'writer', ['entries.view', 'entries.edit.any']);
        $same = fn (array $b, array $leave): bool => $b['save'] === $leave['method'];

        // a draft: saved as a draft, nothing on the website changes
        $draft = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Nháp']]], slug: 'nhap');
        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $draft->ulid])
            ->assertViewHas('builder', fn (array $b): bool => $b['save'] === 'save' && $b['note'] === null && $b['live'] === false)
            ->assertViewHas('leave', fn (array $l): bool => $l['method'] === 'save')
            ->assertSeeHtml('data-pb-save="save"')
            ->assertSeeHtml('data-pb-live="0"');

        // live, by a member who may publish: the save updates the website
        $live = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Đang đăng']]], live: true, slug: 'dang-dang');
        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $live->ulid])
            ->assertViewHas('builder', fn (array $b): bool => $b['save'] === 'publish' && $b['live'] === true
                && $b['note'] === __('entries.pb.note_live', ['unit' => 'trang']))
            ->assertSeeHtml('data-pb-save="publish"')
            ->assertSeeHtml('data-pb-live="1"')
            ->assertSee(__('entries.pb.note_live', ['unit' => 'trang']));

        // live, by a member who may not publish: the save waits in a change for a publisher
        $c = Livewire::actingAs($writer->fresh())->test(Editor::class, ['ulid' => $live->ulid]);
        $c->assertViewHas('builder', fn (array $b): bool => $b['save'] === 'save' && $b['note'] === __('entries.pb.note_review'));
        expect($same($c->viewData('builder'), $c->viewData('leave')))->toBeTrue();
    });
});

it('says a save goes for review on live content a workflow governs', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit', 'entries.review', 'entries.approve', 'entries.publish']);
        $post = pbLivePost($editor);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $post->ulid])
            ->assertViewHas('builder', fn (array $b): bool => $b['live'] === true && $b['note'] === __('entries.pb.note_review'));
        expect($c->viewData('builder')['save'])->toBe($c->viewData('leave')['method']);
    });
});

it('counts the page in «Trang này» from the form in hand and says when it is past what a save accepts', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $blocks = [['type' => 'hero', 'props' => ['heading' => 'Một']], ['type' => 'cta', 'props' => ['heading' => 'Hai']]];
        $page = pbPage($editor, $blocks);
        $bytes = strlen((string) json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->assertViewHas('builder', fn (array $b): bool => $b['count'] === 2 && $b['kb'] === (int) ceil($bytes / 1024) && $b['over'] === false
                && $b['maxBlocks'] === ValidPageJson::MAX_BLOCKS && $b['maxKb'] === 256)
            ->assertSeeHtml('data-pb-count="2"')
            ->assertSee('2 / 100')
            ->assertDontSee(__('entries.pb.page_over', ['blocks' => 100, 'kb' => 256]));

        // what is typed counts before it is saved
        $c->call('addBlock', 'hero')->assertViewHas('builder', fn (array $b): bool => $b['count'] === 3)->assertSee('3 / 100');

        $c->set('blocks', array_fill(0, ValidPageJson::MAX_BLOCKS + 1, ['type' => 'hero', 'props' => ['heading' => 'x']]))
            ->assertViewHas('builder', fn (array $b): bool => $b['over'] === true)
            ->assertSee(__('entries.pb.page_over', ['blocks' => 100, 'kb' => 256]));

        $c->set('blocks', [])->assertViewHas('builder', fn (array $b): bool => $b['count'] === 0 && $b['kb'] === 0);
    });
});

it('shows the website-look card only to a member who may change the website’s settings', function (): void {
    $editor = User::factory()->create();
    $admin = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor, $admin): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        grantRole($admin, 'site-admin', ['entries.view', 'entries.create', 'entries.edit.any', 'settings.manage']);
        $page = pbPage($editor);

        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->assertViewHas('builder', fn (array $b): bool => $b['theme'] === null)
            ->assertDontSee(__('entries.pb.theme_open'));
        app(TeamContext::class)->forget();
        Livewire::actingAs($admin->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->assertViewHas('builder', fn (array $b): bool => $b['theme'] === route('admin.settings.appearance'))
            ->assertSee(__('entries.pb.theme_open'))
            ->assertSeeHtml('href="'.route('admin.settings.appearance').'"');
    });
});

it('asks «Xóa khối?» before a block of «Bố cục» goes, and moves blocks with the editor’s own methods', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Một']], ['type' => 'cta', 'props' => ['heading' => 'Hai']]]);

        $html = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])->html();
        $rail = substr($html, (int) strpos($html, 'id="pb-pane-outline"'));
        $rail = substr($rail, 0, (int) strpos($rail, 'class="pb-center"'));

        // the question first, the removal only on its yes (Hủy sends nothing)
        expect($rail)->toContain('$bsConfirm({ icon: &#039;trash-danger&#039;, title: '.e(Js::from(__('entries.ed.del_title'))->toHtml()))
            ->and($rail)->toContain('.then(ok => ok && remove(0))')
            ->and($rail)->toContain('.then(ok => ok && remove(1))')
            ->and($rail)->not->toContain('wire:click="removeBlock')
            ->and($rail)->toContain('x-on:click="move(0, 1)"')
            ->and($rail)->toContain('x-on:click="move(1, -1)"');
        // the first row cannot go up, the last cannot go down
        expect(preg_match('~data-pb-move="0:-1"[^>]*disabled~', $rail))->toBe(1)
            ->and(preg_match('~data-pb-move="1:1"[^>]*disabled~', $rail))->toBe(1)
            ->and(preg_match('~data-pb-move="0:1"[^>]*disabled~', $rail))->toBe(0);
    });
});

it('draws each block’s form a second time for the builder with ids of its own', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Một']]]);

        $html = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])->html();
        preg_match_all('~\sid="([^"]+)"~', $html, $ids);
        $twice = array_keys(array_filter(array_count_values($ids[1]), fn (int $n): bool => $n > 1));

        expect($twice)->toBe([])
            ->and($html)->toContain('id="pb-look-0-')
            ->and($html)->toContain('id="look-0-')
            // the builder's copy has no «Lên trên» / «Xuống dưới»: its rows move blocks
            ->and(substr_count($html, 'wire:click="moveUp(0)"'))->toBe(1);
    });
});

it('has every word of the builder in the four languages, with the same placeholders', function (): void {
    $load = fn (string $l): array => json_decode((string) file_get_contents(lang_path($l.'.json')), true);
    $vi = array_filter($load('vi'), fn (string $k): bool => str_starts_with($k, 'entries.pb.') || str_starts_with($k, 'entries.block_desc.'), ARRAY_FILTER_USE_KEY);
    $holes = function (string $s): array {
        preg_match_all('/:([a-z_]+)/', $s, $m);
        sort($m[1]);

        return $m[1];
    };

    expect(count($vi))->toBeGreaterThan(90);
    foreach (['en', 'ja', 'zh'] as $lang) {
        $words = $load($lang);
        foreach ($vi as $key => $text) {
            expect($words[$key] ?? '')->not->toBe('', "$lang: $key")
                ->and($holes($words[$key]))->toBe($holes($text), "$lang: $key");
        }
    }
});
