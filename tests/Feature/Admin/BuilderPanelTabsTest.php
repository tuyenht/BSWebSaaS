<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\FieldGroups;
use App\Modules\Admin\Support\Builder\LookRows;
use App\Modules\Admin\Support\Builder\PreflightPanel;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ComponentRegistry;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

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
        $content = array_merge(...array_column(FieldGroups::build(['type' => $type, 'props' => []], $schema, 'vi'), 'props'), ...[[]]);
        // the states that offer every choice of the kind
        $look = [];
        foreach (['icon-cards', 'card', 'zigzag', null] as $variant) {
            $props = array_filter(['variant' => $variant, 'layout' => 'slider', 'button2_label' => 'Gọi']);
            $layout = LookRows::layout($type, $schema, $props);
            $rows = [...($layout !== null ? [$layout] : []), ...LookRows::choices($type, $schema, $props), ...LookRows::display($type, $schema, $props)];
            expect(bptProps($rows))->toBe(array_values(array_unique(bptProps($rows))), $type);
            $look = [...$look, ...bptProps($rows)];
        }
        $look = array_values(array_unique($look));

        expect(array_intersect($content, $look))->toBe([], $type);
        foreach ($schema as $prop => $spec) {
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
            foreach (['icon-cards', 'card', null] as $variant) {
                $props = array_filter(['variant' => $variant, 'layout' => 'slider', 'button2_label' => 'Gọi']);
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
    $of = fn (string $type, array $props): array => bptProps(LookRows::display($type, $schema($type), $props));

    expect($of('team', ['layout' => 'grid']))->toBe(['layout', 'columns', 'mobile'])
        ->and($of('team', ['layout' => 'slider']))->toBe(['layout', 'columns', 'mobile', 'autoplay', 'arrows', 'advance', 'loop'])
        // a grid on a wide screen never runs by itself; the logos do on a phone
        ->and($of('team', ['layout' => 'slider_small']))->toBe(['layout', 'columns', 'mobile', 'arrows', 'advance', 'loop'])
        ->and($of('partners', ['layout' => 'slider_small']))->toContain('autoplay')
        ->and($of('partners', ['layout' => 'slider_small', 'mobile' => 'swipe']))->not->toContain('autoplay')
        ->and($of('product_grid', ['layout' => 'grid']))->toBe(['layout', 'columns', 'mobile', 'view_all'])
        ->and($of('features', ['variant' => 'default', 'layout' => 'slider']))->toBe([])
        ->and($of('entry_grid', ['variant' => 'list', 'layout' => 'slider']))->toBe([])
        ->and($of('entry_grid', ['variant' => 'zigzag', 'layout' => 'slider']))->toBe(['view_all'])
        ->and($of('hero', []))->toBe([])
        ->and(bptProps(LookRows::choices('cta', $schema('cta'), ['variant' => 'card'])))->toBe([])
        ->and(bptProps(LookRows::choices('cta', $schema('cta'), ['variant' => 'card', 'button2_label' => 'Gọi'])))->toBe(['button2_tone']);
});

it('shows the choice in force: none on a block saved before the list settings, one card a move without `advance`', function (): void {
    $schema = app(ComponentRegistry::class)->schemaFor('team');
    $now = fn (array $props): array => array_column(LookRows::display('team', $schema, $props), 'now', 'prop');

    expect(array_filter($now([])))->toBe([])
        ->and($now(['layout' => 'slider']))->toMatchArray(['layout' => 'slider', 'columns' => 'auto', 'advance' => 'item'])
        ->and($now(['layout' => 'slider', 'advance' => 'view']))->toMatchArray(['advance' => 'view'])
        ->and($now(['layout' => 'bogus'])['layout'])->toBe('auto');
});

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
    app(Tenancy::class)->enter(1, function (): void {
        $c = bptOpen([['type' => 'features', 'props' => ['heading' => 'Vì sao', 'variant' => 'default', 'items' => [['title' => 'Một', 'text' => 'A']]]]], false);

        $c->set('openBlock', 0)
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

        // the choice already saved is no change either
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
        expect($c->get('blocks.0.props'))->toMatchArray(['layout' => 'auto', 'columns' => '3'])->not->toHaveKey('mobile');
        $c->call('setBlockChoice', 0, 'layout', 'slider');
        expect($c->get('blocks.0.props'))->toMatchArray(['layout' => 'slider', 'columns' => '3']);
        $c->assertSeeHtml("setBlockChoice(0, 'autoplay', '5')");
    });
});

it('asks the policy again: an author whose page is no longer theirs is refused a choice', function (): void {
    $author = User::factory()->create();
    grantRole($author, 'bpt-author', ['entries.view', 'entries.create', 'entries.edit.own']);
    $author = $author->fresh() ?? $author;

    app(Tenancy::class)->enter(1, function () use ($author): void {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $author->id, 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft', 'body' => ['blocks' => [['type' => 'team', 'props' => ['members' => []]]]]]);
        $c = Livewire::actingAs($author)->test(Editor::class, ['ulid' => $page->ulid]);
        $page->update(['author_id' => null]);

        $c->call('setBlockChoice', 0, 'variant', 'grid-4')->assertForbidden();
    });
});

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
            ->toContain('wire:model="blocks.0.props.paragraphs.0"')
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
            ->toMatch('/<input type="url" wire:model="blocks\.0\.props\.map_embed"/')
            ->toContain(Cast::string(__('entries.pb.bad_phone')));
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
        expect($count(12))->toBe($count(2));
    });
});
