<?php

use const Dom\HTML_NO_DEFAULT_NS;

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\BoundSources;
use App\Modules\Admin\Support\Builder\PageTexts;
use App\Modules\Admin\Support\Builder\WordMarks;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Rendering\BlockRenderer;
use Dom\HTMLDocument;
use Dom\XPath;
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

/**
 * What a visitor reads in $html, as the builder's frame does (sf-builder-bridge.js): each text that names
 * the field it was drawn from, by that field, and the words the page says by itself.
 *
 * @return array{fields: array<string, string>, own: list<string>}
 */
function typeOnPageWords(string $html): array
{
    $page = HTMLDocument::createFromString('<!doctype html><body>'.$html, LIBXML_NOERROR | HTML_NO_DEFAULT_NS);
    $fields = [];
    $own = [];
    foreach ((new XPath($page))->query('//body//text()[not(ancestor::script or ancestor::style or ancestor::noscript)]') as $node) {
        $text = (string) $node->textContent;
        $words = trim((string) preg_replace('/\x{2063}[\x{FE00}-\x{FE0F}]+\x{2063}/u', '', $text));
        if ($words === '') {
            continue;
        }
        if (preg_match('/\x{2063}([\x{FE00}-\x{FE0F}]+)\x{2063}/u', $text, $mark) === 1) {
            $half = array_map(fn (string $c): string => dechex(mb_ord($c, 'UTF-8') - 0xFE00), mb_str_split($mark[1], 1, 'UTF-8'));
            $fields[(string) hex2bin(implode('', $half))] = $words;
        } else {
            $own[] = $words;
        }
    }

    return ['fields' => $fields, 'own' => $own];
}

/**
 * Blocks whose page says something by itself, each with a field that holds the same words and is not drawn:
 * the block, the words the theme says, the fields the page does draw.
 *
 * @return array<string, array{0: array{type: string, props: array<string, mixed>}, 1: list<string>, 2: list<string>}>
 */
function typeOnPageOwnWords(): array
{
    $t = fn (string $key): string => trim((string) __('storefront.'.$key));
    $plan = ['name' => 'Gói A', 'cta_label' => $t('pricing_contact')];
    $map = 'https://www.google.com/maps/embed?pb=1';

    return [
        'a plan with no price' => [
            ['type' => 'pricing', 'props' => ['heading' => 'Giá', 'plans' => [$plan, ['name' => 'Gói B', 'price' => 1000, 'unit' => 'tháng']]]],
            [$t('pricing_contact')], ['heading', 'plans.0.name', 'plans.1.name', 'plans.1.unit'],
        ],
        'contact cards with no labels of their own' => [
            ['type' => 'contact', 'props' => ['variant' => 'cards', 'phone' => '0900000000', 'zalo' => '0900000000', 'email' => 'a@example.test', 'address' => 'Số 1', 'map_embed' => $map, 'note' => $t('contact_phone')]],
            [$t('contact_info'), $t('contact_phone'), $t('contact_zalo_cta'), 'Zalo', $t('contact_email'), $t('contact_address'), $t('new_tab'), $t('map_show'), $t('map_loads_on_click'), $t('map_open_google'), '0900000000', 'a@example.test'],
            ['address'],
        ],
        'a contact list with no Zalo label' => [
            ['type' => 'contact', 'props' => ['zalo' => '0900000000', 'zalo_label' => ' ', 'hours' => 'Zalo']], ['Zalo', $t('new_tab')], [],
        ],
        'the link of a card' => [
            ['type' => 'features', 'props' => ['variant' => 'icon-cards', 'items' => [['title' => 'Phay', 'text' => 'Nhanh', 'url' => '/phay']]]],
            [$t('view_detail')], ['items.0.title', 'items.0.text'],
        ],
        'a button with no link' => [
            ['type' => 'hero', 'props' => ['heading' => 'Chào', 'cta_label' => 'Gọi ngay', 'cta2_label' => 'Xem', 'cta2_url' => '/xem']], [], ['heading', 'cta2_label'],
        ],
        'the button of a call to action that opens a new tab' => [
            ['type' => 'cta', 'props' => ['heading' => 'Chào', 'button_label' => 'Mở', 'button_url' => 'https://example.test/x']], [], ['heading', 'button_label'],
        ],
        'the first letter of a name' => [
            ['type' => 'team', 'props' => ['heading' => 'A', 'members' => [['name' => 'An', 'role' => 'Thợ']]]], ['A'], ['heading', 'members.0.name', 'members.0.role'],
        ],
        'the first letter of who said it' => [
            ['type' => 'testimonial', 'props' => ['heading' => 'B', 'items' => [['quote' => 'Tốt', 'name' => 'Bình']]]], ['B'], ['heading', 'items.0.quote', 'items.0.name'],
        ],
        'steps numbered by the style sheet' => [
            ['type' => 'process', 'props' => ['heading' => 'Các bước', 'steps' => [['title' => '1', 'text' => 'Gửi'], ['title' => 'Hai', 'text' => 'Nhận'], ['title' => 'Ba', 'text' => 'Xong']]]], [],
            ['heading', 'steps.0.title', 'steps.0.text', 'steps.1.title', 'steps.1.text', 'steps.2.title', 'steps.2.text'],
        ],
        'several lines drawn as a list' => [
            ['type' => 'pricing', 'props' => ['plans' => [['name' => 'A', 'price' => 1, 'features' => "Một\nHai"], ['name' => 'B', 'price' => 2, 'features' => 'Ba']]]], ['Một'], ['plans.0.name', 'plans.0.features', 'plans.1.name', 'plans.1.features'],
        ],
        'a list of posts with no post' => [
            ['type' => 'entry_grid', 'props' => ['heading' => 'Bài', 'variant' => 'news-cards', 'view_all_label' => $t('no_content')]], [$t('no_content')], ['heading'],
        ],
        'a list of jobs with no job' => [
            ['type' => 'entry_grid', 'props' => ['heading' => 'Việc', 'variant' => 'job', 'link_label' => $t('no_jobs')]], [$t('no_jobs')], ['heading'],
        ],
        'a list of jobs with its own words for none' => [
            ['type' => 'entry_grid', 'props' => ['variant' => 'job', 'empty_text' => 'Chưa tuyển', 'view_all_label' => 'Chưa tuyển']], [], ['empty_text'],
        ],
        'a page title' => [
            ['type' => 'page_header', 'props' => ['title' => 'Giới thiệu', 'subtitle' => 'Từ 1999']], [], ['title', 'subtitle'],
        ],
    ];
}

it('names the field of every text drawn from one, and none for what the theme says by itself', function (): void {
    $marks = app(WordMarks::class);
    $renderer = app(BlockRenderer::class);

    app(Tenancy::class)->enter(1, function () use ($marks, $renderer): void {
        foreach (typeOnPageOwnWords() as $case => [$block, $own, $fields]) {
            $marked = $renderer->render(['blocks' => $marks->put([$block])]);
            $words = typeOnPageWords($marked);
            $shown = array_keys($words['fields']);
            sort($shown);
            sort($fields);

            expect($shown)->toBe($fields, $case);
            foreach ($own as $text) {
                expect($words['own'])->toContain($text);
            }
            // a text says its field's value, or only the last line of a value drawn line by line (which the
            // builder then does not take for the field)
            foreach ($words['fields'] as $path => $text) {
                expect((string) data_get($block['props'], $path))->toEndWith($text);
            }
            expect(typeOnPageWords($renderer->render(['blocks' => [$block]]))['fields'])->toBe([], $case);
        }
    });
});

it('draws every block with the classes it has on the website, however long its named texts are', function (): void {
    $partner = fn (string $name, string $variant): array => ['type' => 'partners', 'props' => ['variant' => $variant, 'logos' => [['name' => $name], ['name' => 'An Vinh']]]];
    $long = str_repeat('a', 25);
    $blocks = array_column(typeOnPageOwnWords(), 0);
    foreach (['grid', 'slider'] as $variant) {
        array_push($blocks, $partner('An Vinh', $variant), $partner($long, $variant));
    }
    $classes = static function (string $html): array {
        preg_match_all('/ class="([^"]*)"/', $html, $found);

        return $found[1];
    };

    app(Tenancy::class)->enter(1, function () use ($blocks, $partner, $long, $classes): void {
        $marks = app(WordMarks::class);
        $renderer = app(BlockRenderer::class);
        foreach ($blocks as $block) {
            expect($classes($renderer->render(['blocks' => $marks->put([$block])])))->toBe($classes($renderer->render(['blocks' => [$block]])), $block['type']);
        }
        expect($renderer->render(['blocks' => [$partner($long, 'grid')]]))->toContain('partners__name--long')
            ->and($renderer->render(['blocks' => [$partner('An Vinh', 'grid')]]))->not->toContain('partners__name--long');
    });
});

it('draws the same lines of a price with its fields named, and never takes a member’s own unseen characters for a name', function (): void {
    $plan = fn (string $features): array => ['type' => 'pricing', 'props' => ['heading' => 'Giá', 'plans' => [['name' => 'Gói A', 'price' => 1000, 'features' => $features], ['name' => 'Gói B', 'price' => 2000]]]];
    $foreign = WordMarks::of('cta_label');
    // a field that is no plain text ends in another field's whole mark, a heading in an open one
    $crafted = [
        ['type' => 'contact', 'props' => ['variant' => 'cards', 'phone' => '0900000000'.$foreign]],
        ['type' => 'hero', 'props' => ['heading' => 'Chào'.mb_substr($foreign, 0, -1), 'cta_label' => 'Chào']],
    ];

    app(Tenancy::class)->enter(1, function () use ($plan, $crafted): void {
        $marks = app(WordMarks::class);
        $renderer = app(BlockRenderer::class);
        foreach (["Một\nHai\n", "Một\nHai", "\nMột\n\nHai\n \n"] as $features) {
            $lines = fn (array $block): int => substr_count($renderer->render(['blocks' => [$block]]), '<li>');
            expect($lines($plan($features)))->toBe(2)
                ->and($lines($marks->put([$plan($features)])[0]))->toBe(2);
        }

        $phone = typeOnPageWords($renderer->render(['blocks' => $marks->put([$crafted[0]])]));
        expect($phone['fields'])->toBe([])
            ->and(implode(' ', $phone['own']))->toContain('0900000000')
            ->and(array_keys(typeOnPageWords($renderer->render(['blocks' => $marks->put([$crafted[1]])]))['fields']))->toBe(['heading']);
    });
});

it('names the fields in the builder’s frame only: not in the plain preview, a visitor’s page or what is saved', function (): void {
    $editor = User::factory()->create();
    $blocks = [['type' => 'hero', 'props' => ['heading' => 'Chào bạn', 'subheading' => 'Giao đúng hẹn']]];
    $ulid = app(Tenancy::class)->enter(1, function () use ($editor, $blocks): string {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()->subDay(), 'author_id' => $editor->id, 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'published', 'body' => ['blocks' => $blocks]]);

        return $entry->ulid;
    });
    app(TeamContext::class)->forget();

    $frame = (string) $this->actingAs($editor->fresh())->post("http://a.test/admin/content/{$ulid}/builder-preview", [
        'locale' => 'vi', 'title' => 'Giới thiệu', 'blocks' => json_encode($blocks, JSON_THROW_ON_ERROR), 'nonce' => str_repeat('0', 32),
    ])->assertOk()->getContent();

    expect($frame)->toContain('Chào bạn'.WordMarks::of('heading'), 'Giao đúng hẹn'.WordMarks::of('subheading'));

    app()->forgetScopedInstances();
    app(TeamContext::class)->forget();
    $public = (string) $this->get('http://a.test/gioi-thieu')->getContent();
    $saved = app(Tenancy::class)->enter(1, fn (): string => json_encode(Entry::query()->where('ulid', $ulid)->firstOrFail()->translations()->firstOrFail()->body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

    expect($public)->not->toContain("\u{2063}")
        ->and($saved)->toContain('Chào bạn')->not->toContain("\u{2063}");
});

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
            ['type' => 'entry_grid', 'props' => ['heading' => 'x']],
            ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'tin-tuc']],
            ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'khong-co']],
        ], 'vi');

        // a grid with no category, or one that is gone, shows no card: there is nothing to say of it
        expect(array_keys($of))->toBe([1, 2, 3, 4, 7])
            // the newest posts have no source to change
            ->and(array_column($of, 'field'))->toBe([null, 'taxonomy_key', 'taxonomy_key', 'taxonomy_key', 'taxonomy_key'])
            // an older grid names its category by its slug
            ->and($of[7]['src'])->toContain('chuyên mục «Tin tức»')
            ->and($of[1]['src'])->toContain('các bài mới nhất của website')
            ->and($of[1]['edit'])->toBe('Sửa bài trong Bài viết')
            ->and($of[1]['url'])->toBe(route('admin.entries.index', ['section' => 'posts']))
            ->and($of[2]['src'])->toContain('chuyên mục «Tuyển dụng»')
            ->and($of[2]['edit'])->toBe('Sửa bài trong «Tuyển dụng»')
            ->and($of[2]['url'])->toBe(route('admin.entries.index', ['section' => 'posts', 'cat' => [$jobs->ulid]]))
            ->and($of[3]['url'])->toBe(route('admin.entries.index', ['section' => 'posts']))
            // a category of no section has no posts list to open
            ->and($of[4]['url'])->toBeNull();
    });
});

it('says what a product grid shows, by its own source', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any']);
        $this->actingAs($editor->fresh());
        $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Trục vít', 'slug' => 'truc-vit']);
        $key = $category->fresh()?->ulid;
        $said = [
            ['các sản phẩm mới nhất của website', []],
            // a category kept from before the source was changed is not what the grid shows
            ['các sản phẩm mới nhất của website', ['source' => 'latest', 'taxonomy_key' => $key]],
            ['danh sách sản phẩm của website', ['sort' => 'oldest']],
            ['danh mục «Trục vít»', ['source' => 'category', 'taxonomy_key' => $key]],
            ['các sản phẩm đã chọn tay', ['source' => 'picked', 'product_keys' => [str_repeat('0', 26)]]],
        ];
        $grids = array_map(fn (array $row): array => ['type' => 'product_grid', 'props' => $row[1]], $said);
        $grids[] = ['type' => 'product_grid', 'props' => ['source' => 'category']];
        $of = app(BoundSources::class)->of($grids, 'vi');

        expect(array_keys($of))->toBe([0, 1, 2, 3, 4])
            ->and(array_unique(array_column($of, 'field')))->toBe(['source']);
        foreach ($said as $i => [$words]) {
            expect($of[$i]['src'])->toContain($words);
        }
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
            ->and($of[1]['src'])->toContain('các sản phẩm mới nhất của website');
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
            ->and($of)->toBe([]);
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
