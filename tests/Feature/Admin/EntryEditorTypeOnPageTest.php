<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\BoundSources;
use App\Modules\Admin\Support\Builder\PageTexts;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Theme\Components\ComponentRegistry;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * What the builder is told so words can be typed on the page itself (board 27): which fields of a block
 * are plain words, and where the cards of a block the website fills by itself come from. The typing is
 * the browser's (admin-builder-type.js, sf-builder-type.js; tests/js/builder-type.test.mjs) and goes
 * through the fields' own inputs, so it brings no call of its own.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @return array<string, list<string>> */
function typeOnPageTexts(): array
{
    $registry = app(ComponentRegistry::class);
    $schemas = [];
    foreach ($registry->types() as $type) {
        $schemas[$type] = $registry->schemaFor($type);
    }

    return PageTexts::of($schemas);
}

/** The editor of a page of these blocks, the builder open. */
function typeOnPageEditor(User $user, array $blocks): Testable
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $user->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);

    return Livewire::actingAs($user->fresh() ?? $user)->test(Editor::class, ['ulid' => $entry->ulid])->call('openBuilder')->assertHasNoErrors();
}

/** The post category $name of a section with the key $section (null: of no section), under $parent. */
function typeOnPageCategory(string $name, string $slug, ?string $section = null, ?Taxonomy $parent = null): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $parent?->id]);
    $category->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => $slug]);
    if ($section !== null) {
        ContentSection::query()->create(['key' => $section, 'label' => $name, 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
    }

    return $category->fresh() ?? $category;
}

it('lists the plain words of each block, never a link, formatted text, a code, a number or its unit', function (): void {
    $texts = typeOnPageTexts();

    expect($texts['hero'])->toBe(['heading', 'subheading', 'cta_label', 'cta2_label'])
        ->and($texts['richtext'])->toBe(['heading', 'paragraphs.*'])
        ->and($texts['features'])->toContain('heading', 'items.*.title', 'items.*.text')->not->toContain('items.*.icon', 'items.*.url')
        ->and($texts['cta'])->toContain('side_items.*.label')->not->toContain('side_items.*.suffix', 'side_items.*.value', 'button_url')
        ->and($texts['contact'])->not->toContain('phone', 'email', 'map_embed')
        ->and($texts['entry_grid'])->toContain('heading')->not->toContain('taxonomy_key', 'taxonomy_slug')
        ->and($texts['product_grid'])->not->toContain('taxonomy_key', 'product_keys')
        ->and($texts['richtext_html'] ?? [])->not->toContain('html');
});

it('hands the builder those fields and the words of an emptied text', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);

        $html = typeOnPageEditor($editor, [['type' => 'hero', 'props' => ['heading' => 'Chào']]])->html();

        expect($html)->toContain('paragraphs.*', 'data-pb-bound="{}"', 'data-pb-pop-source')
            ->and(html_entity_decode($html))->toContain('wire:model="blocks.0.props.heading"');
    });
});

it('says where the cards of a list come from and links to the posts list of its category', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $news = typeOnPageCategory('Tin tức', 'tin-tuc', 'posts');
        $jobs = typeOnPageCategory('Tuyển dụng', 'tuyen-dung', null, $news);
        $loose = typeOnPageCategory('Lẻ', 'le');
        $this->actingAs($editor->fresh());

        $of = app(BoundSources::class)->of([
            ['type' => 'hero', 'props' => ['heading' => 'x']],
            ['type' => 'latest_posts', 'props' => []],
            ['type' => 'entry_grid', 'props' => ['taxonomy_key' => $jobs->ulid]],
            ['type' => 'entry_grid', 'props' => ['taxonomy_key' => $news->ulid]],
            ['type' => 'entry_grid', 'props' => ['taxonomy_key' => $loose->ulid]],
            ['type' => 'entry_grid', 'props' => ['taxonomy_key' => str_repeat('0', 26)]],
        ], 'vi');

        expect(array_keys($of))->toBe([1, 2, 3, 4, 5])
            ->and($of[1]['src'])->toContain('các bài mới nhất của website')
            ->and($of[1]['edit'])->toBe('Sửa bài trong Bài viết')
            ->and($of[1]['url'])->toBe(route('admin.entries.index', ['section' => 'posts']))
            ->and($of[2]['src'])->toContain('chuyên mục «Tuyển dụng»')
            ->and($of[2]['edit'])->toBe('Sửa bài trong «Tuyển dụng»')
            ->and($of[2]['url'])->toBe(route('admin.entries.index', ['section' => 'posts', 'cat' => [$jobs->ulid]]))
            ->and($of[3]['url'])->toBe(route('admin.entries.index', ['section' => 'posts']))
            // a category of no section has no posts list to open
            ->and($of[4]['url'])->toBeNull()
            // a category that is gone: the block's own default, never a name or a key
            ->and($of[5]['src'])->toContain('các bài mới nhất của website');
    });
});

it('gives no link to a list the member may not see', function (): void {
    $member = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        typeOnPageCategory('Tin tức', 'tin-tuc', 'posts');
        $this->actingAs($member->fresh());

        $of = app(BoundSources::class)->of([['type' => 'latest_posts', 'props' => []], ['type' => 'product_grid', 'props' => []]], 'vi');

        expect($of[0]['url'])->toBeNull()
            ->and($of[1]['url'])->toBeNull()
            ->and($of[1]['src'])->toContain('danh sách sản phẩm của website');
    });
});

it('never names another website’s category', function (): void {
    $editor = User::factory()->create();
    $theirs = app(Tenancy::class)->enter(2, fn (): Taxonomy => typeOnPageCategory('Bí mật', 'bi-mat', 'posts'));

    app(Tenancy::class)->enter(1, function () use ($editor, $theirs): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $this->actingAs($editor->fresh());

        $of = app(BoundSources::class)->of([['type' => 'entry_grid', 'props' => ['taxonomy_key' => $theirs->ulid]]], 'vi');

        expect(json_encode($of, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->not->toContain('Bí mật', $theirs->ulid)
            ->and($of[0]['url'])->toBeNull();
    });
});

it('reads nothing for a page with no such block, and the same however many there are', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $news = typeOnPageCategory('Tin tức', 'tin-tuc', 'posts');
        $this->actingAs($editor->fresh());
        $grid = ['type' => 'entry_grid', 'props' => ['taxonomy_key' => $news->ulid]];
        app(BoundSources::class)->of([$grid], 'vi');   // the member's permissions are read once

        expect(countQueries(fn () => app(BoundSources::class)->of([['type' => 'hero', 'props' => []]], 'vi')))->toBe(0)
            ->and(countQueries(fn () => app(BoundSources::class)->of(array_fill(0, 30, $grid), 'vi')))
            ->toBe(countQueries(fn () => app(BoundSources::class)->of([$grid], 'vi')));
    });
});
