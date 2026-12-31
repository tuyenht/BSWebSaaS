<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\BuilderFrameError;
use App\Modules\Admin\Support\SeoFields;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Js;
use Illuminate\Support\Number;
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

it('says why a new page cannot open the builder when it lies outside the member’s category limits, saving nothing', function (): void {
    $limited = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($limited): void {
        grantRole($limited, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $cat = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        MemberCategoryScope::query()->create(['user_id' => $limited->id, 'taxonomy_id' => $cat->id]);
        app(CategoryScopes::class)->forget();
        $why = app(CategoryScopes::class)->refusal($limited->fresh());

        // a member limited to some categories writes no page: the reason shows above the form, the builder stays shut
        Livewire::actingAs($limited->fresh())->test(Editor::class)
            ->set('title', 'Dịch vụ')
            ->call('openBuilder')
            ->assertReturned(null)
            ->assertHasErrors(['workflow'])
            ->assertSee($why)
            ->assertSet('builderOpen', false);
        expect($why)->not->toBe('')
            ->and(Entry::query()->count())->toBe(0);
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

it('refuses to close the builder for a member whose edit right is gone', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor);
        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])->call('openBuilder')->assertSet('builderOpen', true);

        grantRole($editor, 'editor', ['entries.view']);
        app(TeamContext::class)->forget();
        $c->call('closeBuilder')->assertForbidden();
    });
});

it('keeps the builder shut for a page not saved yet, from ?builder=1 or an open that stops early', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);

        $c = Livewire::withQueryParams(['builder' => '1'])->actingAs($editor->fresh())->test(Editor::class)
            ->assertSet('builderOpen', false);
        expect($c->html())->toContain('data-pb-forms="0"');

        // an open that stops before the save (no title yet) leaves no block form drawn
        $c->call('openBuilder')->assertReturned(null)->assertHasErrors(['title'])
            ->assertSet('builderOpen', false);
        expect($c->html())->toContain('data-pb-forms="0"')
            ->and(Entry::query()->count())->toBe(0);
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

        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid]);
        // the size is the form's own, which gives each block its key as it opens
        $bytes = strlen((string) json_encode($c->get('blocks'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $c->assertViewHas('builder', fn (array $b): bool => $b['count'] === 2 && $b['kb'] === (string) Number::format($bytes / 1024, precision: 1, locale: app()->getLocale()) && $b['over'] === false
                && $b['maxBlocks'] === ValidPageJson::MAX_BLOCKS && $b['maxKb'] === 256)
            ->assertSeeHtml('data-pb-count="2"')
            ->assertSee('2 / 100')
            ->assertDontSee(__('entries.pb.page_over'));

        // what is typed counts before it is saved
        $c->call('addBlock', 'hero')->assertViewHas('builder', fn (array $b): bool => $b['count'] === 3)->assertSee('3 / 100');

        $c->set('blocks', array_fill(0, ValidPageJson::MAX_BLOCKS + 1, ['type' => 'hero', 'props' => ['heading' => 'x']]))
            ->assertViewHas('builder', fn (array $b): bool => $b['over'] === true)
            ->assertSee(__('entries.pb.page_over'));

        $c->set('blocks', [])->assertViewHas('builder', fn (array $b): bool => $b['count'] === 0 && $b['pct'] === 0);
    });
});

it('draws how full the page is, amber from 80 % and red past what a save accepts', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor);
        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid]);
        $filled = fn (float $share): array => [['type' => 'hero', 'props' => ['heading' => str_repeat('a', (int) (ValidPageJson::MAX_BYTES * $share))]]];

        $c->set('blocks', $filled(0.79))
            ->assertViewHas('builder', fn (array $b): bool => $b['pct'] === 79)
            ->assertSee('Đã dùng 79%')
            ->assertSeeHtml('aria-valuenow="79"')
            ->assertSeeHtml('rounded-full bg-primary-text')
            ->assertDontSeeHtml('rounded-full bg-warning-text');

        $c->set('blocks', $filled(0.80))
            ->assertSee('Đã dùng 80%')
            ->assertSeeHtml('rounded-full bg-warning-text')
            ->assertDontSee('Trang đã quá dài');

        // nearly full is not full: 100 % is said only with the bar red
        $c->set('blocks', $filled(0.997))
            ->assertSee('Đã dùng 99%')
            ->assertSeeHtml('rounded-full bg-warning-text');

        // too many blocks: red, whatever share of the bytes they take
        $c->set('blocks', array_fill(0, ValidPageJson::MAX_BLOCKS + 1, ['type' => 'cta', 'props' => []]))
            ->assertViewHas('builder', fn (array $b): bool => $b['over'] === true && $b['pct'] < 80)
            ->assertSeeHtml('rounded-full bg-danger-text');

        $c->set('blocks', $filled(1.01))
            ->assertSee('Đã dùng 100%')
            ->assertSeeHtml('rounded-full bg-danger-text')
            ->assertSee('Trang đã quá dài nên chưa lưu được. Bớt vài khối hoặc rút ngắn chữ.');
    });
});

it('says under each colour set whether its heading, text and button are easy or hard to read', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        SiteSetting::create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['surface' => '#ffffff', 'ink' => '#111111', 'body' => '#cccccc']]);
        $page = pbPage($editor, [['type' => 'cta', 'props' => ['heading' => 'Một']]]);

        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->call('openBuilder')
            ->assertViewHas('schemeColours', fn (array $sets): bool => $sets['light']['readable'] === false && $sets['dark']['readable'] === true)
            ->assertSeeHtmlInOrder(['block-look__read text-text', 'text-warning-text', 'Khó đọc'])
            ->assertSeeHtmlInOrder(['data-pb-set="dark"', 'block-look__read text-success-text', 'Dễ đọc']);
    });
});

it('judges the light set on the page it is drawn on, not only on the white of a card', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        // 4.54:1 on the surface, 4.28:1 on the page behind it
        SiteSetting::create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['surface' => '#ffffff', 'ink' => '#111111', 'body' => '#767676']]);
        $page = pbPage($editor, [['type' => 'cta', 'props' => ['heading' => 'Một']]]);

        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->assertViewHas('schemeColours', fn (array $sets): bool => $sets['light']['readable'] === false);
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

it('takes a block of «Bố cục» away without asking (its message offers «Hoàn tác»), and moves blocks with the editor’s own methods', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Một']], ['type' => 'cta', 'props' => ['heading' => 'Hai']]]);

        $html = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])->html();
        $rail = substr($html, (int) strpos($html, 'id="pb-pane-outline"'));
        $rail = substr($rail, 0, (int) strpos($rail, 'class="pb-center"'));

        // no question in the builder (board 27, L13): the builder's own removal, then «Đã xóa khối “…”» + «Hoàn tác»
        expect($rail)->not->toContain(e(Js::from(__('entries.ed.del_title'))->toHtml()))
            ->and($rail)->toContain('x-on:click="remove(0)"')
            ->and($rail)->toContain('x-on:click="remove(1)"')
            ->and($rail)->not->toContain('wire:click="removeBlock')
            ->and($rail)->toContain('x-on:click="move(0, 1)"')
            ->and($rail)->toContain('x-on:click="move(1, -1)"');
        // the first row cannot go up, the last cannot go down; while a change is on its way none moves
        expect(preg_match('~data-pb-move="0:-1"[^>]*\sdisabled[\s>]~', $rail))->toBe(1)
            ->and(preg_match('~data-pb-move="1:1"[^>]*\sdisabled[\s>]~', $rail))->toBe(1)
            ->and(preg_match('~data-pb-move="0:1"[^>]*\sdisabled[\s>]~', $rail))->toBe(0)
            ->and($rail)->toContain('data-pb-move="0:-1" x-on:click="move(0, -1)" disabled x-bind:disabled="moveOff(0) || true"')
            ->and($rail)->toContain('data-pb-move="0:1" x-on:click="move(0, 1)" x-bind:disabled="moveOff(0) || false"');
    });
});

it('draws no block form for the builder while it is shut, and every one once it opens', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Một']], ['type' => 'cta', 'props' => ['heading' => 'Hai']]]);
        $forms = fn (string $html): int => substr_count($html, 'wire:key="pb-insp-');

        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])->assertSet('builderOpen', false);
        // nor under the editor's rows (board 07): «Sửa nội dung» opens the builder on that block
        expect($forms($c->html()))->toBe(0)
            ->and($c->html())->not->toContain('id="pb-look-0-')
            ->and($c->html())->not->toContain('id="look-0-')
            ->and($c->html())->toContain('data-pb-forms="0"', 'data-block-edit="0"', 'data-block-edit="1"');

        $c->call('openBuilder')->assertSet('builderOpen', true);
        expect($forms($c->html()))->toBe(2)->and($c->html())->toContain('data-pb-forms="1"', 'id="pb-look-1-');

        $c->call('closeBuilder')->assertSet('builderOpen', false);
        expect($forms($c->html()))->toBe(0);

        // an address with ?builder=1 opens the builder at once: its forms come with the first draw
        $open = Livewire::withQueryParams(['builder' => '1'])->actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid]);
        expect($open->get('builderOpen'))->toBeTrue()->and($forms($open->html()))->toBe(2);
    });
});

it('draws each block’s form once, in the builder, with ids of its own', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Một']]]);

        $html = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])->call('openBuilder')->html();
        preg_match_all('~\sid="([^"]+)"~', $html, $ids);
        $twice = array_keys(array_filter(array_count_values($ids[1]), fn (int $n): bool => $n > 1));

        expect($twice)->toBe([])
            ->and($html)->toContain('id="pb-look-0-')
            ->and($html)->not->toContain('id="look-0-')
            // the builder's form has no «Lên trên» / «Xuống dưới»: its rows and toolbar move blocks
            ->and(substr_count($html, 'wire:click="moveUp(0)"'))->toBe(0);
    });
});

it('keeps the size the script gave the page’s column when the editor is drawn again, and heads the panel with two buttons', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Một']]]);

        $html = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])->call('openBuilder')->html();
        // its own attributes stay (the scale is written on it), what is in it still follows the editor
        expect($html)->toMatch('~<div class="pb-center"[^>]*\swire:ignore\.self[\s>]~');
        // the rows hear a press before their buttons do: the second one of a double-click is dropped there
        expect($html)->toMatch('~<ol class="pb-rows"[^>]*\sx-on:click\.capture="again\(\$event\)"~');

        $head = substr($html, (int) strpos($html, 'class="pb-sel"'));
        $head = substr($head, 0, (int) strpos($head, 'class="pb-form"'));
        preg_match_all('~<button[^>]*class="([^"]*)"[^>]*>(.*?)</button>~s', $head, $buttons);
        // the second one has its word for narrow screens, where the drawer's ✕ is the only ✕
        expect($buttons[1])->toBe(['pb-ib pb-ib--sq', 'pb-ib pb-ib--sq pb-desel'])
            ->and(array_map(fn (string $inside): string => trim(strip_tags($inside)), $buttons[2]))->toBe(['', __('entries.pb.deselect')])
            ->and($head)->toContain('title="'.e(__('entries.pb.copy')).'"', 'aria-label="'.e(__('entries.pb.copy_label')).'"')
            ->and($head)->toContain('title="'.e(__('entries.pb.deselect_tip')).'"', 'aria-label="'.e(__('entries.pb.deselect_label')).'"');
    });
});

it('shows nothing about language in the builder on a single-language site', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Chào']]]);

        $html = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])->call('openBuilder')->html();

        expect($html)->not->toContain('class="pb-lang"')->not->toContain('class="pb-seg__b" title="'.__('entries.language_vi'));
        expect(preg_match('~<nav class="pb-seg"~', $html))->toBe(0);
    });
});

it('names the version being built as a read-only tag on a multilingual site, with no language links in the builder', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Chào']]]);

        $html = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])->call('openBuilder')->html();
        $lang = __('entries.language_vi');
        $note = e(__('entries.pb.lang_note', ['lang' => $lang]));

        expect($html)->toContain('class="pb-lang" title="'.$note.'"')
            ->and($html)->toContain(e(__('entries.pb.lang_tag', ['lang' => $lang])))
            ->and($html)->toContain('<span class="sr-only"> · '.$note.'</span>')
            // beside «Đang sửa trang …», before the bar with the page's heading
            ->and(strpos($html, 'class="pb-lang"'))->toBeGreaterThan(strpos($html, 'class="pb-ctx__t'))
            ->and(strpos($html, 'class="pb-lang"'))->toBeLessThan(strpos($html, 'id="pb-h1"'))
            // not a control: no link, no button, not focusable, and the VI/EN/JA segmented control is gone
            ->and(preg_match('~<(a|button)[^>]*class="pb-lang"|class="pb-lang"[^>]*(tabindex|role=|href=)~', $html))->toBe(0)
            ->and($html)->not->toContain('class="pb-seg__b" title=')
            ->and($html)->not->toContain('builder=1" class="pb-seg__b"');
    });
});

it('has a text for every refusal the preview frame can name, and the builder believes each of them', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $page = pbPage($editor, [['type' => 'hero', 'props' => ['heading' => 'Chào']]]);
        $c = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid]);
        // the builder's words, as @js hands them to it: JSON.parse('<the JSON, written as a string>')
        preg_match('/x-data="bsBuilder\(JSON\.parse\(\'(.*?)\'\)\)" data-pb-host/s', $c->html(), $m);
        $say = json_decode((string) json_decode('"'.($m[1] ?? '').'"', flags: JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)['say'];
        preg_match('/export const CODES = \[([^\]]*)\]/', (string) file_get_contents(resource_path('js/admin-builder.js')), $js);

        expect(array_map('intval', explode(',', $js[1] ?? '')))->toBe(BuilderFrameError::CODES);
        foreach (BuilderFrameError::CODES as $code) {
            expect($say['err_'.$code] ?? '')->not->toBe('', (string) $code);
        }
        // a refused support session or lost rights, said plainly, naming what is edited
        expect($say['err_403'])->toBe(__('entries.pb.err_403', ['unit' => 'trang']))
            ->and($say['err_403'])->not->toContain(':unit', '403')
            // the right panel's forms not drawn for a reason with no text of its own (formsKeeper)
            ->and($say['forms_err'])->toBe(__('entries.pb.forms_err'));
    });
});

it('has every word of the builder in the four languages, with the same placeholders', function (): void {
    $load = fn (string $l): array => json_decode((string) file_get_contents(lang_path($l.'.json')), true);
    $vi = array_filter($load('vi'), fn (string $k): bool => str_starts_with($k, 'entries.pb.') || str_starts_with($k, 'entries.block_desc.'), ARRAY_FILTER_USE_KEY);
    $holes = function (string $s): array {
        // a counted text has a form for one and a form for many: each form must hold the same placeholders
        $forms = array_map(function (string $form): array {
            preg_match_all('/:([a-z_]+)/', $form, $m);
            sort($m[1]);

            return $m[1];
        }, explode('|', $s));

        return count(array_unique(array_map('serialize', $forms))) === 1 ? $forms[0] : ['the forms differ', $s];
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
