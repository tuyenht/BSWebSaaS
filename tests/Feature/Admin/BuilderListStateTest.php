<?php

use App\Modules\Admin\Support\Builder\ListCount;
use App\Modules\Admin\Support\Builder\LookRows;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\ComponentRegistry;
use Illuminate\Support\Facades\Blade;

/*
 * What the page builder says about a block beside its choices: what a list is now (a slider, a grid, logos
 * that slide on a phone only) with the settings of a row that scrolls only where it is one, the logo sizes,
 * what a grid's source puts in it, and that a block is hidden from visitors.
 */

beforeEach(function (): void {
    seedTenancy();
    app()->setLocale('vi');
});

/**
 * @param  array<string, mixed>  $props
 * @return array<string, array{label: string, options: list<mixed>, note: string}> the rows by prop
 */
function blsRows(string $type, array $props, ?int $count = null): array
{
    $schema = app(ComponentRegistry::class)->schemaFor($type);
    $items = $type === 'partners' ? 'logos' : 'members';
    $count ??= count($props[$items] ?? []);

    return array_column(LookRows::display($type, $schema, $props, false, static fn (): int => $count), null, 'prop');
}

/** @return list<array<string, string>> */
function blsLogos(int $n): array
{
    return array_map(static fn (int $i): array => ['name' => "Hãng {$i}"], range(1, $n));
}

const BLS_SCROLL = ['autoplay', 'arrows', 'advance', 'loop'];

it('says a list on «Tự động» slides, with the real numbers and the four settings', function (): void {
    $rows = blsRows('partners', ['layout' => 'auto', 'logos' => blsLogos(8)]);

    expect($rows['state']['label'])->toBe('Đang trượt ngang')
        ->and($rows['state']['note'])->toContain('khối có 8 mục')->toContain('còn 6 mục trở xuống')
        ->and(array_keys($rows))->toBe(['layout', 'columns', 'mobile', 'state', ...BLS_SCROLL]);
});

it('says logos that are a grid on a computer slide on a phone only', function (string $layout): void {
    $rows = blsRows('partners', ['layout' => $layout, 'logos' => blsLogos(5)]);

    expect($rows['state']['label'])->toBe('Chỉ trên điện thoại')
        ->and(array_keys($rows))->toBe(['layout', 'columns', 'mobile', 'state', ...BLS_SCROLL]);
})->with(['auto', 'grid']);

it('gives a grid one line and none of the settings of a row that scrolls', function (string $type, array $props, bool $swiped): void {
    $rows = blsRows($type, $props);

    expect($rows['state']['label'])->toBe('Cài đặt trượt')
        ->and($rows['state']['options'])->toBe([])
        ->and(str_contains($rows['state']['note'], 'vuốt ngang'))->toBe($swiped)
        ->and(array_intersect(array_keys($rows), BLS_SCROLL))->toBe([]);
})->with([
    'three logos' => ['partners', ['layout' => 'auto', 'logos' => blsLogos(3)], false],
    'a team swiped on a phone' => ['team', ['layout' => 'auto', 'members' => blsLogos(3)], true],
    'a team of two' => ['team', ['layout' => 'grid', 'members' => blsLogos(2)], false],
]);

it('says nothing about a chosen slider or a block saved before the settings', function (array $props): void {
    expect(blsRows('partners', $props + ['logos' => blsLogos(8)]))->not->toHaveKey('state');
})->with([[['layout' => 'slider']], [['layout' => 'slider_small']], [[]]]);

it('counts the posts and products the page draws, up to the limit', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin', 'slug' => 'tin']);
        foreach (['published', 'published', 'published', 'draft'] as $i => $status) {
            $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'published_at' => $status === 'published' ? now()->subMinute() : null, 'meta' => []]);
            $entry->translations()->create(['locale' => 'vi', 'title' => "Bài {$i}", 'slug' => "bai-{$i}", 'status' => $status, 'body' => ['blocks' => []]]);
            $entry->assignCategories([$category->id]);
        }
        foreach (['published', 'published', 'draft'] as $status) {
            Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now()->subMinute() : null]);
        }

        $posts = ['taxonomy_slug' => 'tin', 'variant' => 'project-cards', 'layout' => 'auto'];
        expect(ListCount::of('entry_grid', $posts + ['limit' => 10], 'vi'))->toBe(3)
            ->and(ListCount::of('entry_grid', $posts + ['limit' => 2], 'vi'))->toBe(2)
            ->and(ListCount::of('entry_grid', ['layout' => 'auto'], 'vi'))->toBe(0)
            ->and(ListCount::of('product_grid', ['source' => 'latest', 'limit' => 10], 'vi'))->toBe(2)
            ->and(ListCount::of('product_grid', ['source' => 'latest', 'limit' => 1], 'vi'))->toBe(1)
            ->and(ListCount::of('partners', ['logos' => [...blsLogos(2), ['name' => '']]], 'vi'))->toBe(2);
    });
});

it('reads the count only when a row needs it', function (): void {
    $schema = app(ComponentRegistry::class)->schemaFor('team');
    $never = static function (): int {
        throw new LogicException('counted');
    };

    expect(LookRows::display('team', $schema, ['layout' => 'slider', 'members' => []], false, $never))->not->toBe([])
        ->and(LookRows::display('team', $schema, ['members' => []], false, $never))->not->toBe([]);
});

it('draws partner logos in the block’s columns, three on a tablet, two on a phone, the last row centred', function (): void {
    $css = (string) file_get_contents(resource_path('css/sf-rail.css'));

    expect($css)->not->toContain('grid-template-columns: repeat(5')
        ->not->toContain('grid-template-columns: repeat(4')
        ->toContain('.partners .sf-rail__list { --sf-c: 3; }')
        ->toContain('.partners .sf-rail__list--m-slider { --sf-c: 2; }')
        ->and(preg_match('/\.partners \.sf-rail__list--(grid|slider_small) \{[^}]*display: grid/', $css))->toBe(0);
});

it('keeps the two messages about typing on the page until they are closed', function (): void {
    $html = Blade::render('<x-bs-admin::toast state="toast" dismiss="toastOff" />');

    expect($html)->toContain("s.tone !== 'error' && ! s.sticky");
});

it('says on a hidden block’s row that visitors do not get it', function (): void {
    $rows = fn (bool $disabled): string => view('admin::livewire.entries.partials.block-rows', [
        'blocks' => [['type' => 'cta', 'props' => $disabled ? ['disabled' => true] : []]],
        'kinds' => [], 'schemas' => [], 'looks' => [], 'blockImageUrls' => [], 'openBlock' => null, 'rowButton' => '', 'askDelete' => fn (): string => 'ask()',
        'error' => '', 'localeLabel' => 'Tiếng Việt', 'unit' => 'Trang', 'opensBuilder' => true,
    ])->render();

    expect($rows(true))->toContain('data-block-hidden')->toContain('border-dashed')->toContain('Đã ẩn — khách không thấy khối này')
        ->and($rows(false))->not->toContain('data-block-hidden')->not->toContain('Đã ẩn');
});
