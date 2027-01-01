<?php

use App\Modules\Admin\Livewire\Blocks\Editor as BlockEditor;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\FieldGroups;
use App\Modules\Admin\Support\Builder\LookRows;
use App\Modules\Admin\Support\Builder\PreflightPanel;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\ListDisplay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\StorefrontCards;

/*
 * The page builder's panel: a block's form in two tabs, «Nội dung» and «Trình bày» (its layout as
 * buttons, its kind's own choices, how its list is laid out), a list's items as rows opened one at a
 * time, a picture and a phone or email field of their own. The form under a block's row has none of it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @param  list<array{type: string, props: array<string, mixed>}>  $blocks */
function bptOpen(array $blocks, bool $open = true): Testable
{
    $user = User::factory()->create();
    grantRole($user, 'bpt-editor', ['entries.view', 'entries.create', 'entries.edit.any']);
    $user = $user->fresh() ?? $user;
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $user->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft', 'body' => ['blocks' => $blocks]]);
    $c = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $entry->ulid, 'locale' => 'vi']);

    return $open ? $c->call('openBuilder')->assertSet('builderOpen', true) : $c;
}

/** The part of block 0's panel from «Trình bày» on, or before it. */
function bptTab(Testable $c, string $tab): string
{
    $html = $c->html();
    $from = strpos($html, 'id="pb-ipane-content-0"');
    $look = strpos($html, 'id="pb-ipane-look-0"');
    expect($from)->toBeInt()->and($look)->toBeInt()->toBeGreaterThan($from);

    return $tab === 'content' ? substr($html, (int) $from, (int) $look - (int) $from) : substr($html, (int) $look, (int) strpos($html, 'id="pb-pane-', (int) $look) ?: null);
}

/** @return list<string> */
function bptProps(array $rows): array
{
    return array_column($rows, 'prop');
}

/** How many columns the page draws a team or a testimonial list in on a wide screen. */
function bptColumns(string $type, array $props): int
{
    $html = View::make('theme::sections.'.$type, ['props' => $props])->render();
    $cards = count($props[$type === 'team' ? 'members' : 'items']);
    if (preg_match('/<ul class="sf-(?:team|quotes)__list [^"]*--n(\d)"/', $html, $old) === 1) {
        return (int) $old[1];
    }
    expect(preg_match('/<ul class="sf-rail__list sf-rail__list--grid sf-rail__list--c(\d) /', $html, $new))->toBe(1);

    return min($cards, (int) $new[1]);
}

/** @return list<array<string, string>> */
function bptCards(string $type, int $n): array
{
    return array_map(static fn (int $i): array => $type === 'team' ? ['name' => "Thợ {$i}"] : ['quote' => "Tốt {$i}", 'name' => "Khách {$i}"], range(1, $n));
}

it('reaches every prop of every kind in exactly one place', function (): void {
    $registry = app(ComponentRegistry::class);
    // chosen by another control (`bg` by the colour set and the photo), or kept as saved with no control yet
    $shared = ['scheme', 'bg_image', 'overlay', 'spacing_top', 'spacing_bottom', 'width', 'align', 'corner', 'shadow', 'hide_on', 'anchor_id', 'motion', 'heading_decor', 'heading_align'];
    $none = ['bg', 'extra_style'];
    foreach ($registry->types() as $type) {
        if ($type === BlockReference::TYPE) {
            continue; // a shared block draws its own card, with no tabs
        }
        $schema = $registry->schemaFor($type);
        $content = array_merge(...array_column(FieldGroups::build(['type' => $type, 'props' => ['variant' => 'news-cards', 'cat_from' => 'menu']], $schema, 'vi'), 'places'), ...[[]]);
        // the picture's box, under the picture on the same tab
        $content = [...$content, ...bptProps(LookRows::frame($type, $schema, []))];
        expect($content)->toBe(array_values(array_unique($content)), $type);
        // the states that offer every choice of the kind
        $look = [];
        foreach ([['icon-cards', 'slider'], ['card', 'slider'], ['zigzag', 'slider'], [null, 'slider'], [null, null]] as [$variant, $list]) {
            $props = array_filter(['variant' => $variant, 'layout' => $list, 'button2_label' => 'Gọi', 'view_all_label' => 'Xem tất cả', 'view_all_url' => '/tin-tuc', 'cat_from' => 'cats']);
            $layout = LookRows::layout($type, $schema, $props);
            $rows = [...($layout !== null ? [$layout] : []), ...LookRows::choices($type, $schema, $props), ...LookRows::display($type, $schema, $props)];
            expect(bptProps($rows))->toBe(array_values(array_unique(bptProps($rows))), $type);
            $look = [...$look, ...bptProps($rows)];
        }
        $look = array_values(array_unique($look));

        expect(array_intersect($content, $look))->toBe([], $type);
        foreach ($schema as $prop => $spec) {
            // the block's place in the contents bar: set in the page's «Khung trang» card, never in the block's own form
            if (($spec['group'] ?? null) === 'frame') {
                expect(in_array($prop, ['nav_label', 'nav_hide'], true))->toBeTrue("{$type}.{$prop}")
                    ->and(in_array($prop, [...$content, ...$look], true))->toBeFalse("{$type}.{$prop}");

                continue;
            }
            if (($spec['group'] ?? null) === 'style' || ($spec['group'] ?? null) === 'heading') {
                expect(in_array($prop, [...$shared, ...$none], true))->toBeTrue("{$type}.{$prop}")
                    ->and(in_array($prop, [...$content, ...$look], true))->toBeFalse("{$type}.{$prop}");

                continue;
            }
            $drawn = ($spec['type'] ?? null) !== 'video' && ! ($type === GridCategoryKey::TYPE && $prop === 'taxonomy_slug');
            expect((int) in_array($prop, $content, true) + (int) in_array($prop, $look, true))->toBe($drawn ? 1 : 0, "{$type}.{$prop}");
        }
    }
});

it('names every choice of «Trình bày» in every language', function (): void {
    $registry = app(ComponentRegistry::class);
    foreach (['vi', 'en', 'ja', 'zh'] as $lang) {
        app()->setLocale($lang);
        foreach ($registry->types() as $type) {
            $schema = $registry->schemaFor($type);
            foreach ([['icon-cards', 'slider'], ['card', 'slider'], [null, 'slider'], [null, null], ['không có', 'không có']] as [$variant, $list]) {
                $props = array_filter(['variant' => $variant, 'layout' => $list, 'button2_label' => 'Gọi', 'view_all_label' => 'Xem tất cả', 'view_all_url' => '/tin-tuc']);
                foreach ([LookRows::layout($type, $schema, $props), ...LookRows::choices($type, $schema, $props), ...LookRows::display($type, $schema, $props)] as $row) {
                    if ($row !== null) {
                        expect(implode('|', [$row['label'], $row['note'], ...array_column($row['options'], 'label')]))->not->toContain('entries.');
                    }
                }
            }
        }
    }
});

it('offers only the list settings that work with the present choice', function (): void {
    $schema = fn (string $type): array => app(ComponentRegistry::class)->schemaFor($type);
    $button = ['view_all_label' => 'Xem tất cả', 'view_all_url' => '/tin-tuc'];
    $of = fn (string $type, array $props, bool $tabs = false): array => bptProps(LookRows::display($type, $schema($type), $props + $button, $tabs));

    expect($of('team', ['layout' => 'grid']))->toBe(['layout', 'columns', 'mobile'])
        ->and($of('team', ['layout' => 'slider']))->toBe(['layout', 'columns', 'mobile', 'autoplay', 'arrows', 'advance', 'loop'])
        // the logos run by themselves on a phone, a grid of anything else nowhere
        ->and($of('team', ['layout' => 'slider_small']))->toBe(['layout', 'columns', 'mobile', 'arrows', 'advance', 'loop'])
        ->and($of('partners', ['layout' => 'slider_small']))->toContain('autoplay')
        ->and($of('partners', ['layout' => 'slider_small', 'mobile' => 'swipe']))->not->toContain('autoplay')
        ->and($of('product_grid', ['layout' => 'grid', 'mobile' => 'two']))->toBe(['layout', 'columns', 'mobile', 'view_all'])
        // six products are swiped on a phone, with arrows there
        ->and($of('product_grid', ['layout' => 'grid', 'limit' => 6]))->toBe(['layout', 'columns', 'mobile', 'arrows', 'loop', 'view_all'])
        ->and($of('features', ['variant' => 'default', 'layout' => 'slider']))->toBe([])
        ->and($of('entry_grid', ['variant' => 'list', 'layout' => 'slider']))->toBe([])
        ->and($of('entry_grid', ['variant' => 'zigzag', 'layout' => 'slider']))->toBe(['view_all'])
        ->and($of('hero', []))->toBe([])
        ->and($of('partners', []))->toBe(['layout'])
        // logos in a grid follow the columns and the phone's choice, and slide on a phone from three on
        ->and($of('partners', ['layout' => 'grid']))->toBe(['layout', 'columns', 'mobile'])
        ->and($of('partners', ['layout' => 'grid', 'logos' => array_fill(0, 3, ['name' => 'Hãng'])]))->toBe(['layout', 'columns', 'mobile', 'autoplay', 'arrows', 'advance', 'loop'])
        // every tab is a grid; where the page draws none, the list has its own layout
        ->and($of('entry_grid', ['variant' => 'news-cards', 'layout' => 'slider', 'tabs' => 'auto', 'limit' => 2], true))->toBe(['columns', 'mobile', 'view_all'])
        ->and($of('entry_grid', ['variant' => 'news-cards', 'layout' => 'slider', 'tabs' => 'auto', 'limit' => 2]))->toBe(['layout', 'columns', 'mobile', 'arrows', 'advance', 'loop', 'view_all'])
        // without its words the button is not drawn, whatever is chosen
        ->and(bptProps(LookRows::display('entry_grid', $schema('entry_grid'), ['variant' => 'zigzag'])))->toBe([])
        ->and(bptProps(LookRows::choices('cta', $schema('cta'), ['variant' => 'card'])))->toBe([])
        ->and(bptProps(LookRows::choices('cta', $schema('cta'), ['variant' => 'card', 'button2_label' => 'Gọi'])))->toBe(['button2_tone'])
        // the pattern is drawn on a plain title band only
        ->and(bptProps(LookRows::choices('page_header', $schema('page_header'), [])))->toBe(['overlay', 'pattern', 'mark'])
        ->and(bptProps(LookRows::choices('page_header', $schema('page_header'), ['image_url' => 5])))->toBe(['overlay', 'mark'])
        ->and(bptProps(LookRows::choices('page_header', $schema('page_header'), ['image_url' => 5, 'pattern' => 'on'])))->toBe(['overlay', 'pattern', 'mark']);
});

it('shows the choice in force: what the page draws on a block saved before the list settings, one card a move without `advance`', function (): void {
    $schema = app(ComponentRegistry::class)->schemaFor('team');
    $now = fn (array $props): array => array_column(LookRows::display('team', $schema, $props), 'now', 'prop');

    expect($now([]))->toBe(['layout' => 'grid', 'columns' => '3', 'mobile' => 'one'])
        ->and($now(['layout' => 'slider']))->toMatchArray(['layout' => 'slider', 'columns' => 'auto', 'advance' => 'item'])
        ->and($now(['layout' => 'slider', 'advance' => 'view']))->toMatchArray(['advance' => 'view'])
        ->and($now(['layout' => 'bogus'])['layout'])->toBeNull();
});

it('shows a saved choice that is no longer listed as none chosen, and says what to do', function (): void {
    $schema = app(ComponentRegistry::class)->schemaFor('team');
    $note = Cast::string(__('entries.pb.choice_unlisted'));
    $layout = LookRows::layout('team', $schema, ['variant' => 'grid-9']);
    $rows = array_column(LookRows::display('team', $schema, ['layout' => 'grid', 'autoplay' => '99', 'members' => []]), null, 'prop');

    expect($layout['now'] ?? null)->toBeNull()->and($layout['note'] ?? '')->toBe($note)
        ->and(LookRows::layout('team', $schema, ['variant' => 'grid-9', 'layout' => 'grid'])['note'] ?? '')->toBe($note)
        // offered although a grid never runs by itself: the save asks for another choice
        ->and($rows['autoplay']['now'] ?? null)->toBeNull()->and($rows['autoplay']['note'] ?? '')->toBe($note)
        ->and($rows['layout']['note'])->toBe('');
});

it('offers a layout that is only a number of columns until the list has its own «Số cột»', function (string $type): void {
    $schema = app(ComponentRegistry::class)->schemaFor($type);

    expect(LookRows::layout($type, $schema, [])['prop'] ?? null)->toBe('variant')
        ->and(LookRows::layout($type, $schema, ['layout' => 'grid', 'variant' => 'grid-3']))->toBeNull();
})->with(['team', 'testimonial']);

it('draws an older list in as many columns after its first list setting as before it', function (string $type, ?string $variant, int $cards): void {
    $props = array_filter(['variant' => $variant, $type === 'team' ? 'members' : 'items' => bptCards($type, $cards)]);
    $after = ['mobile' => 'swipe'] + ListDisplay::begin($type, $props);

    expect(bptColumns($type, $after))->toBe(bptColumns($type, $props))
        ->and($after['variant'] ?? null)->toBe($variant);
})->with([
    'team, no layout saved' => ['team', null, 7],
    'team in 3' => ['team', 'grid-3', 7],
    'team in 4' => ['team', 'grid-4', 7],
    'team of 2' => ['team', 'grid-3', 2],
    'quotes, no layout saved' => ['testimonial', null, 5],
    'quotes in 2' => ['testimonial', 'grid-2', 5],
    'quotes in 3' => ['testimonial', 'grid-3', 5],
]);

it('writes the columns of an older list with the first setting pressed, as one change', function (string $type, string $variant, string $columns): void {
    app(Tenancy::class)->enter(1, function () use ($type, $variant, $columns): void {
        $list = $type === 'team' ? 'members' : 'items';
        $c = bptOpen([['type' => $type, 'props' => ['variant' => $variant, $list => bptCards($type, 5)]]]);
        $before = bptColumns($type, $c->get('blocks.0.props'));
        $version = $c->get('layoutVersion');
        $c->call('setBlockChoice', 0, 'mobile', 'swipe');

        expect($c->get('blocks.0.props'))->toMatchArray(['variant' => $variant, 'layout' => 'grid', 'columns' => $columns, 'mobile' => 'swipe'])
            ->and($c->get('layoutVersion'))->toBe($version + 1)
            ->and(bptColumns($type, $c->get('blocks.0.props')))->toBe($before);
    });
})->with([['team', 'grid-3', '3'], ['team', 'grid-4', '4'], ['testimonial', 'grid-2', '2'], ['testimonial', 'grid-3', '3']]);

it('ticks what a news card shows as the page draws it, and keeps the older look when the first tick is pressed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = bptOpen([['type' => 'entry_grid', 'props' => ['variant' => 'news-cards', 'heading' => 'Tin']]]);
        $ticks = fn (): array => preg_match_all('/role="checkbox" class="pb-ck" aria-checked="(true|false)" wire:click="setBlockTick\(0, \'(\w+)\', (true|false)\)"/', bptTab($c, 'content'), $m) > 0 ? array_combine($m[2], $m[1]) : [];
        expect($ticks())->toBe(['show_image' => 'true', 'show_category' => 'true', 'show_date' => 'true', 'show_excerpt' => 'true', 'show_more' => 'true'])
            ->and(bptTab($c, 'content'))->toContain('Hiện trên mỗi thẻ')->toContain('Ảnh, Chuyên mục, Ngày đăng, Đoạn tóm tắt, Nút «Xem thêm»');

        $before = $c->get('blocks.0.props');
        $c->call('setBlockTick', 0, 'show_excerpt', true);
        expect($c->get('blocks.0.props'))->toBe($before, 'drawn already');

        $c->call('setBlockTick', 0, 'show_excerpt', false);
        expect($c->get('blocks.0.props'))->toMatchArray(['layout' => 'grid', 'columns' => '4', 'mobile' => 'one', 'view_all' => 'show', 'show_category' => true, 'show_excerpt' => false])
            ->and($ticks())->toBe(['show_image' => 'true', 'show_category' => 'true', 'show_date' => 'true', 'show_excerpt' => 'false', 'show_more' => 'true']);

        // another prop, or a look with no such part: nothing
        $now = $c->get('blocks.0.props');
        $c->call('setBlockTick', 0, 'heading', true)->call('setBlockTick', 3, 'show_excerpt', true);
        expect($c->get('blocks.0.props'))->toBe($now);
        // icon cards have an excerpt and a button, the alternating rows none of the parts
        $c->set('blocks.0.props.variant', 'icon-cards');
        expect($ticks())->toBe(['show_excerpt' => 'false', 'show_more' => 'true']);
        $c->set('blocks.0.props.variant', 'zigzag')->call('setBlockTick', 0, 'show_excerpt', true);
        expect($c->get('blocks.0.props.show_excerpt'))->toBeFalse()->and($ticks())->toBe([]);
    });
});

it('adds an article list with its category and its excerpt ticked, as the board draws it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $props = bptOpen([])->call('addBlock', 'entry_grid')->get('blocks.0.props');

        expect($props)->toHaveKey('layout')->toMatchArray(['show_category' => true, 'show_excerpt' => true])
            ->and(array_column(LookRows::ticks('entry_grid', app(ComponentRegistry::class)->schemaFor('entry_grid'), ['variant' => 'news-cards'] + $props), 'on'))->toBe([true, true, true, true, true]);
    });
});

it('writes only its own key for a tick that no other setting depends on', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = bptOpen([['type' => 'product_grid', 'props' => ['heading' => 'Sản phẩm']], ['type' => 'entry_grid', 'props' => ['variant' => 'news-cards']]]);
        $before = [$c->get('blocks.0.props'), $c->get('blocks.1.props')];

        $c->call('setBlockTick', 0, 'show_badge', false)->call('setBlockTick', 0, 'show_price', true)->call('setBlockTick', 1, 'show_date', true);
        expect([$c->get('blocks.0.props'), $c->get('blocks.1.props')])->toBe($before, 'drawn already');

        $c->call('setBlockTick', 0, 'show_badge', true)->call('setBlockTick', 1, 'show_date', false);
        expect($c->get('blocks.0.props'))->toBe($before[0] + ['show_badge' => true])
            ->and($c->get('blocks.1.props'))->toBe($before[1] + ['show_date' => false]);
    });
});

it('follows the tabs only where the page draws them', function (bool $posts): void {
    app(Tenancy::class)->enter(1, function () use ($posts): void {
        $news = StorefrontCards::category('Tin tức', 'tin-tuc');
        foreach (['mot', 'hai'] as $n => $slug) {
            $child = StorefrontCards::category("Nhóm {$slug}", $slug, $news, position: $n);
            if ($posts) {
                StorefrontCards::post($child, "Bài {$slug}", "bai-{$slug}", excerpt: 'Tóm tắt');
            }
        }
        $c = bptOpen([['type' => 'entry_grid', 'props' => ['variant' => 'news-cards', 'tabs' => 'auto', 'taxonomy_key' => $news->ulid]]]);
        $layout = "setBlockChoice(0, 'layout', 'slider')";
        expect(str_contains(bptTab($c, 'look'), $layout))->toBe(! $posts);

        $c->call('setBlockChoice', 0, 'mobile', 'swipe');
        expect($c->get('blocks.0.props'))->toMatchArray(['layout' => 'grid', 'columns' => $posts ? 'auto' : '4', 'mobile' => 'swipe', 'show_category' => true, 'show_excerpt' => true])
            ->and(str_contains(bptTab($c, 'look'), $layout))->toBe(! $posts);
    });
})->with(['two sub-categories with posts' => [true], 'sub-categories with none' => [false]]);

it('draws the two tabs with their panels, and each choice on its own tab', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = bptOpen([['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'variant' => 'letter']]]);
        $html = $c->html();
        expect($html)->toContain('id="pb-itab-content-0" aria-controls="pb-ipane-content-0"')
            ->toContain('id="pb-itab-look-0" aria-controls="pb-ipane-look-0"')
            ->toContain('aria-labelledby="pb-itab-look-0"');

        $content = bptTab($c, 'content');
        $look = bptTab($c, 'look');
        expect($content)->toContain('wire:model="blocks.0.props.heading"')->not->toContain('blocks.0.props.variant')->not->toContain('blocks.0.props.image_focus')
            ->and($look)->toContain("setBlockChoice(0, 'variant', 'showcase')")->toContain("setBlockChoice(0, 'image_focus', 'top')")
            ->and($look)->toMatch('/setBlockChoice\(0, \'variant\', \'letter\'\)" aria-pressed="true"/')
            // the layout is the first thing on the tab
            ->and(strpos($look, "setBlockChoice(0, 'variant'"))->toBeLessThan(strpos($look, "setLook(0, 'scheme'"));
    });
});

it('leaves the form under a block\'s row as it was: no tabs, the layout a list, every item open', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        'site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Tenancy::class)->enter(1, function (): void {
        $user = User::factory()->create();
        grantRole($user, 'bpt-library', ['entries.view', 'blocks.manage']);
        $block = ContentBlock::query()->create(['key' => 'vi-sao', 'name' => 'Vì sao', 'region' => 'inline', 'status' => 'draft']);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [
            ['type' => 'features', 'props' => ['heading' => 'Vì sao', 'variant' => 'default', 'items' => [['title' => 'Một', 'text' => 'A']]]],
        ]]]);

        Livewire::actingAs($user->fresh() ?? $user)->test(BlockEditor::class, ['ulid' => $block->ulid])->assertOk()
            ->assertSeeHtml('wire:model="blocks.0.props.variant"')
            ->assertSeeHtml('wire:model="blocks.0.props.items.0.title"')
            ->assertSeeHtml('moveItemUp(0, ')
            ->assertDontSeeHtml('role="tab" class="pb-itab"')
            ->assertDontSeeHtml('setBlockChoice(')
            ->assertDontSeeHtml('itemOpen(');
    });
});

it('changes nothing in the page while nothing is chosen', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $blocks = [
            ['type' => 'team', 'props' => ['heading' => 'Đội ngũ', 'members' => [['name' => 'An', 'role' => 'Thợ', 'photo' => null]]]],
            ['type' => 'contact', 'props' => ['heading' => 'Liên hệ', 'phone' => '0901 234 567', 'email' => 'a@b.vn']],
        ];
        $closed = bptOpen($blocks, false);
        $before = json_encode($closed->get('blocks'));
        $c = $closed->call('openBuilder');
        expect(json_encode($c->get('blocks')))->toBe($before);

        // the choice already shown is no change either, saved or not
        $c->call('setBlockChoice', 0, 'variant', 'grid-3');
        expect(json_encode($c->get('blocks')))->toBe($before);
        $c->call('setBlockChoice', 0, 'variant', 'grid-4');
        $chosen = json_encode($c->get('blocks'));
        $c->call('setBlockChoice', 0, 'variant', 'grid-4');
        expect(json_encode($c->get('blocks')))->toBe($chosen)->not->toBe($before);
    });
});

it('keeps only a listed value, on a prop chosen there, and turns the list settings on with the first', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = bptOpen([
            ['type' => 'team', 'props' => ['heading' => 'Đội ngũ', 'members' => []]],
            ['type' => 'category_list', 'props' => ['heading' => 'Mục']],
        ]);
        $before = json_encode($c->get('blocks'));
        $c->call('setBlockChoice', 0, 'variant', 'grid-9')
            ->call('setBlockChoice', 0, 'heading', 'Khác')
            ->call('setBlockChoice', 0, 'scheme', 'dark')
            ->call('setBlockChoice', 0, 'khong_co', 'auto')
            ->call('setBlockChoice', 7, 'variant', 'grid-4');
        expect(json_encode($c->get('blocks')))->toBe($before);

        $c->call('setBlockChoice', 0, 'columns', '3');
        expect($c->get('blocks.0.props'))->toMatchArray(['layout' => 'grid', 'columns' => '3'])->not->toHaveKey('autoplay');
        $c->call('setBlockChoice', 0, 'layout', 'slider');
        expect($c->get('blocks.0.props'))->toMatchArray(['layout' => 'slider', 'columns' => '3']);
        $c->assertSeeHtml("setBlockChoice(0, 'autoplay', '5')");
    });
});

it('asks the policy again: an author whose page is no longer theirs is refused a choice', function (string $method, array $press): void {
    app(Tenancy::class)->enter(1, function () use ($method, $press): void {
        $author = User::factory()->create();
        grantRole($author, 'bpt-author', ['entries.view', 'entries.create', 'entries.edit.own']);
        $author = $author->fresh() ?? $author;
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $author->id, 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'team', 'props' => ['members' => []]], ['type' => 'entry_grid', 'props' => ['variant' => 'news-cards']]]]]);
        $c = Livewire::actingAs($author)->test(Editor::class, ['ulid' => $page->ulid])->assertOk();
        $page->update(['author_id' => null]);

        $c->call($method, ...$press)->assertForbidden();
    });
})->with([['setBlockChoice', [0, 'variant', 'grid-4']], ['setBlockTick', [1, 'show_excerpt', false]]]);

it('hands the panel the list item a check before publishing is about', function (): void {
    $item = ['level' => 'warn', 'locale' => 'vi', 'index' => 3, 'text' => 'Thư viện ảnh · ảnh 3', 'at' => 'images.2'];
    $of = fn (array $item, string $locale): array => PreflightPanel::view([$item], $locale, ['vi' => '/vi'])['items'][0];

    expect($of($item, 'vi'))->toMatchArray(['pick' => 3, 'at' => 'images.2'])
        ->and($of($item, 'en'))->toMatchArray(['pick' => null, 'at' => null])
        ->and($of(array_diff_key($item, ['at' => 0]), 'vi')['at'])->toBeNull();
});

it('shows a list\'s items as rows with their whole name, their fields folded, and draws no row for plain words', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $long = 'Gia công chi tiết máy theo bản vẽ cho nhà máy sản xuất linh kiện ô tô';
        $c = bptOpen([['type' => 'about', 'props' => ['paragraphs' => ['Đoạn một'], 'links' => [['icon' => 'link', 'label' => $long, 'url' => '/a'], ['icon' => 'link', 'label' => '', 'url' => '']]]]]);
        $content = bptTab($c, 'content');

        expect($content)->toContain('<span class="pb-it__n">'.$long.'</span>')
            ->toContain('<span class="pb-it__n">Mục 2</span>')
            ->toContain("itemOpen(0, 'links', 1)")->toContain("itemMove(0, 'links', 1, -1)")->toContain("itemDrop(0, 'links', 0)")->toContain("itemAdd(0, 'links')")
            ->toContain('id="pb-it-0-links-0"')
            ->toContain('wire:model="blocks.0.props.links.0.label"')
            // the text is one writing area, holding the block's old paragraphs formatted
            ->toContain('wire:model="blocks.0.props.html"', 'data-pv-now="&lt;p&gt;Đoạn một&lt;/p&gt;"')
            ->not->toContain('props.paragraphs')
            ->not->toContain("itemOpen(0, 'paragraphs'");
    });
});

it('draws the picture with its own buttons, and a phone and an email with their own keyboard', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $picture = bptTab(bptOpen([['type' => 'about', 'props' => ['image_url' => null]]]), 'content');
        expect($picture)->toContain('class="pb-pic"')->toContain('Chọn ảnh')->toContain('Chưa có ảnh')->not->toContain('Bỏ ảnh')->not->toContain('class="image-prop');

        $contact = bptTab(bptOpen([['type' => 'contact', 'props' => ['phone' => '0901 234 567', 'email' => 'a@b.vn', 'map_embed' => '']]]), 'content');
        expect($contact)->toMatch('/<input type="tel" inputmode="tel"[^>]*wire:model="blocks\.0\.props\.phone"/')
            ->toMatch('/<input type="email" inputmode="email"[^>]*wire:model="blocks\.0\.props\.email"/')
            ->toMatch('/<input type="url" wire:model\.live\.blur="blocks\.0\.props\.map_embed"/')
            ->toContain(Cast::string(__('entries.pb.bad_phone')))
            // told, never a mistake the save waits for
            ->not->toContain('aria-invalid');
    });
});

it('marks an anchor that cannot be used, so the focus finds it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $look = bptTab(bptOpen([['type' => 'about', 'props' => ['heading' => 'Về chúng tôi']]])->set('blocks.0.props.anchor_id', 'お問い合わせ'), 'look');

        expect($look)->toMatch('/<input type="text" wire:model\.blur\.live\.blur="blocks\.0\.props\.anchor_id"[^>]*aria-invalid="true" aria-describedby="pb-look-0-anchor-e"/')
            ->toContain('id="pb-look-0-anchor-e"');
    });
});

it('asks the database nothing more for a page of many blocks with lists', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $block = ['type' => 'team', 'props' => ['heading' => 'Đội ngũ', 'layout' => 'slider', 'members' => [['name' => 'An', 'role' => 'Thợ', 'photo' => null]]]];
        $count = function (int $n) use ($block): int {
            $c = bptOpen(array_fill(0, $n, $block));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $c->call('setBlockChoice', 0, 'mobile', 'two');
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $count(1); // what is read once and kept is read here
        expect($count(12))->toBe($count(2));
    });
});

it('draws the picture\'s box under a chosen picture and writes its buttons', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = bptOpen([['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'image_url' => 1]]]);
        $content = bptTab($c, 'content');

        expect($content)->toContain('Tỉ lệ khung')->toContain('Bo góc ảnh')
            ->toContain('Alt ảnh lấy tự động từ thư viện media (theo ngôn ngữ).')
            ->not->toContain((string) __('entries.pb.pic_alt'))
            ->toMatch('/setBlockChoice\(0, \'image_ratio\', \'auto\'\)" aria-pressed="true">Tự động</')
            ->toMatch('/setBlockChoice\(0, \'image_ratio\', \'16:9\'\)" aria-pressed="false">16:9</')
            ->toMatch('/setBlockChoice\(0, \'image_corner\', \'soft\'\)" aria-pressed="true">Mềm</')
            ->not->toContain('wire:model="blocks.0.props.image_ratio"')
            ->and(bptTab($c, 'look'))->not->toContain('image_ratio')->not->toContain('image_corner');

        $c->call('setBlockChoice', 0, 'image_ratio', '1:1')->call('setBlockChoice', 0, 'image_corner', 'round')
            ->call('setBlockChoice', 0, 'image_corner', 'oval');

        expect($c->get('blocks.0.props'))->toMatchArray(['image_ratio' => '1:1', 'image_corner' => 'round'])
            ->and(bptTab($c, 'content'))->toMatch('/setBlockChoice\(0, \'image_ratio\', \'1:1\'\)" aria-pressed="true"/');
    });
});

it('says so when a saved shape is not one of the buttons', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = bptOpen([['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'image_url' => 1, 'image_ratio' => '21:9']]]);

        expect(bptTab($c, 'content'))->toContain((string) __('entries.pb.choice_unlisted'))
            ->not->toMatch('/image_ratio\', \'[^\']+\'\)" aria-pressed="true"/');
    });
});

it('hides the picture\'s box while no picture is chosen', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = bptOpen([['type' => 'about', 'props' => ['heading' => 'Về chúng tôi']]]);

        expect($c->html())->not->toContain('image_ratio')->not->toContain('image_corner');
    });
});

it('draws the picture\'s box in a shared block\'s form too', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        'site_id' => 1, 'module_key' => 'blocks', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Tenancy::class)->enter(1, function (): void {
        $user = User::factory()->create();
        grantRole($user, 'bpt-library', ['entries.view', 'blocks.manage']);
        $block = ContentBlock::query()->create(['key' => 'gioi-thieu', 'name' => 'Giới thiệu', 'region' => 'inline', 'status' => 'draft']);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [
            ['type' => 'about', 'props' => ['heading' => 'Về chúng tôi', 'image_url' => 1]],
        ]]]);

        Livewire::actingAs($user->fresh() ?? $user)->test(BlockEditor::class, ['ulid' => $block->ulid])->assertOk()
            ->assertSeeHtml("setBlockChoice(0, 'image_ratio', '4:3')")
            ->call('setBlockChoice', 0, 'image_ratio', '4:3')
            ->assertSet('blocks.0.props.image_ratio', '4:3');
    });
});

it('says under «Độ rộng nội dung» why the widths look alike in the desktop preview', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = bptOpen([['type' => 'about', 'props' => ['heading' => 'Một']]]);
        $note = __('entries.look_width_note');

        expect($note)->not->toBe('entries.look_width_note')
            ->and(bptTab($c, 'look'))->toContain('x-show="device === \'desktop\'">'.$note)
            ->and(substr_count($c->html(), $note))->toBe(1)
            // the number in the sentence is the width of that preview
            ->and($note)->toContain('1080px')
            ->and(file_get_contents(resource_path('js/admin-builder.js')))->toContain('WIDTHS = { desktop: 1080,')
            // not where «Tràn viền» changes nothing
            ->and(bptTab(bptOpen([['type' => 'cta', 'props' => ['heading' => 'Một']]]), 'look'))->not->toContain($note)
            // the form under a block's row has no preview, so no note
            ->and(bptOpen([['type' => 'about', 'props' => ['heading' => 'Hai']]], open: false)->html())->not->toContain($note);
    });
});
