<?php

use App\Modules\Admin\Support\BlockKinds;
use App\Modules\Admin\Support\Builder\PageTexts;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\ItemFields;
use App\Modules\Theme\Components\SectionProps;
use App\Modules\Theme\Rendering\BlockRenderer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Tests\Fixtures\StorefrontCards;

/*
 * The columns block: two to four columns side by side, filled from one flat list of small parts that
 * each name their column. A part past the last column is drawn in the last one; a part with nothing to
 * show draws nothing, and so does a block without parts.
 */

/**
 * @param  array<string, mixed>  $props
 * @param  array<string, string>  $alts
 */
function columnsDraw(array $props, array $alts = []): string
{
    app()->setLocale('vi');

    return View::make('theme::sections.columns', ['props' => $props, 'srcsets' => [], 'alts' => $alts])->render();
}

/**
 * @param  array<string, mixed>  $props
 * @return list<string>
 */
function columnsErrors(array $props): array
{
    app()->setLocale('vi');

    return array_values(Validator::make(['blocks' => [['type' => 'columns', 'props' => $props]]], ['blocks' => [app(ValidPageJson::class)]])->errors()->get('blocks'));
}

/** @return list<list<string>> the words of each drawn column, in source order */
function columnsWords(string $html): array
{
    $parts = preg_split('~<div class="sf-cols__col(?: sf-cols__col--empty)?">~', $html) ?: [];
    array_shift($parts);

    return array_map(static fn (string $part): array => array_values(array_filter(array_map(trim(...), preg_split('~<[^>]*>~', $part) ?: []), static fn (string $word): bool => $word !== '')), $parts);
}

/** @return list<array<string, string>> one text part for each of the four columns */
function columnsFour(): array
{
    return array_map(static fn (string $col): array => ['kind' => 'text', 'col' => $col, 'text' => 'Cột '.$col], ['1', '2', '3', '4']);
}

it('draws two, three or four columns, the first column first in the source', function (string $cols): void {
    $html = columnsDraw(['cols' => $cols, 'items' => array_reverse(columnsFour())]);
    $words = columnsWords($html);

    expect($html)->toContain('sf-cols__grid--'.$cols)
        ->and($words)->toHaveCount((int) $cols)
        ->and($words[0])->toBe(['Cột 1'])
        ->and($words[1][0])->toBe('Cột 2');
})->with(['2', '3', '4']);

it('draws a part of a column that is not there at the end of the last column, and in its place again with more columns', function (): void {
    $items = [
        ['col' => '4', 'text' => 'Bốn'],
        ['col' => '1', 'text' => 'Một'],
        ['col' => '2', 'text' => 'Hai'],
        ['col' => '3', 'text' => 'Ba'],
    ];

    expect(columnsWords(columnsDraw(['cols' => '2', 'items' => $items])))->toBe([['Một'], ['Hai', 'Bốn', 'Ba']])
        ->and(columnsWords(columnsDraw(['cols' => '4', 'items' => $items])))->toBe([['Một'], ['Hai'], ['Ba'], ['Bốn']]);
});

it('draws each kind of part', function (): void {
    $html = columnsDraw(['items' => [
        ['kind' => 'heading', 'text' => 'Tiêu đề', 'level' => 'h2'],
        ['kind' => 'heading', 'text' => 'Mặc định'],
        ['kind' => 'text', 'text' => "**Đậm** thường\nDòng hai"],
        ['kind' => 'button', 'label' => 'Gọi', 'url_do' => ['k' => 'tel', 'phone' => '0915668383']],
        ['kind' => 'button', 'label' => 'Xem', 'url_do' => ['k' => 'url', 'url' => 'https://example.test/x'], 'style' => 'outline'],
        ['kind' => 'image', 'col' => '2', 'image' => 'https://files.test/a.webp', 'alt' => 'Máy <phay>'],
        ['kind' => 'icon_box', 'col' => '2', 'icon' => 'shield', 'title' => 'Bảo hành', 'text' => 'Một năm'],
        ['kind' => 'divider', 'col' => '2'],
        ['kind' => 'spacer', 'col' => '2', 'size' => 'l'],
        ['kind' => 'spacer', 'col' => '2'],
    ]], ['https://files.test/a.webp' => 'Máy <phay>']);

    expect($html)->toContain('<h2 class="sf-cols__heading sf-cols__heading--h2">Tiêu đề</h2>')
        ->toContain('<h3 class="sf-cols__heading sf-cols__heading--h3">Mặc định</h3>')
        ->toContain('<p class="sf-cols__text"><strong>Đậm</strong> thường<br>Dòng hai</p>')
        ->toContain('<a class="sf-cols__button sf-cols__button--solid" href="tel:0915668383">Gọi</a>')
        ->toContain('<a class="sf-cols__button sf-cols__button--outline" href="https://example.test/x" target="_blank" rel="noopener">Xem<span class="sr-only">')
        ->toContain('class="sf-cols__image" src="https://files.test/a.webp" alt="Máy &lt;phay&gt;"')
        ->toContain('<span class="sf-cols__icon">')
        ->toContain('<p class="sf-cols__title">Bảo hành</p>')
        ->toContain('<hr class="sf-cols__divider" aria-hidden="true">')
        ->toContain('<div class="sf-cols__spacer sf-cols__spacer--l" aria-hidden="true"></div>')
        ->toContain('<div class="sf-cols__spacer sf-cols__spacer--m" aria-hidden="true"></div>')
        ->not->toContain('<h1');
});

it('escapes every text of a part', function (): void {
    $html = columnsDraw(['items' => [
        ['kind' => 'heading', 'text' => '<b>h</b>'],
        ['kind' => 'text', 'text' => '**<i>t</i>**'],
        ['kind' => 'button', 'label' => '<u>l</u>', 'url' => '/x'],
        ['kind' => 'icon_box', 'title' => '<s>i</s>', 'text' => '<em>e</em>'],
    ]]);

    expect($html)->not->toMatch('~<(b|i|u|s|em)>~')
        ->toContain('&lt;b&gt;h&lt;/b&gt;', '<strong>&lt;i&gt;t&lt;/i&gt;</strong>', '&lt;u&gt;l&lt;/u&gt;', '&lt;s&gt;i&lt;/s&gt;', '&lt;em&gt;e&lt;/em&gt;');
});

it('draws nothing for a part with nothing to show', function (array $item): void {
    $html = columnsDraw(['items' => [$item, ['col' => '2', 'text' => 'Còn lại']]]);

    expect(columnsWords($html))->toBe([[], ['Còn lại']])
        ->and($html)->toContain('<div class="sf-cols__col sf-cols__col--empty">')
        ->not->toMatch('~sf-cols__(heading|button|image|box)|javascript~');
})->with([
    'blank heading' => [['kind' => 'heading', 'text' => "  \n "]],
    'blank text' => [['kind' => 'text']],
    'button without words' => [['kind' => 'button', 'url' => '/x']],
    'button without link' => [['kind' => 'button', 'label' => 'Gọi']],
    'button with a script address' => [['kind' => 'button', 'label' => 'Gọi', 'url' => 'javascript:alert(1)']],
    'picture unset' => [['kind' => 'image', 'image' => null]],
    'empty icon box' => [['kind' => 'icon_box', 'icon' => 'khong-co']],
]);

it('prints nothing for a block with nothing to draw', function (array $props): void {
    expect(trim(columnsDraw($props)))->toBe('');
})->with([
    'no parts' => [[]],
    'only empty parts' => [['cols' => '3', 'items' => [['kind' => 'text'], ['kind' => 'image'], 'rác']]],
]);

it('falls back to the default for a stored value outside its list', function (): void {
    $html = columnsDraw(['cols' => '9', 'bg' => 'neon', 'items' => [
        ['kind' => 'bogus', 'col' => '7', 'text' => 'Chữ'],
        ['kind' => 'heading', 'col' => '2', 'level' => 'h1', 'text' => 'Tiêu đề'],
        ['kind' => 'button', 'col' => '2', 'style' => 'neon', 'label' => 'Xem', 'url' => '/x'],
        ['kind' => 'spacer', 'col' => '2', 'size' => 'xxl'],
    ]]);

    expect($html)->toContain('sf-cols__grid--2', 'sf-band--none', '<p class="sf-cols__text">Chữ</p>', '<h3 ', 'sf-cols__button--solid', 'sf-cols__spacer--m')
        ->and(columnsWords($html))->toBe([['Chữ'], ['Tiêu đề', 'Xem']]);
});

it('draws at most forty-eight parts', function (): void {
    $items = array_fill(0, SectionProps::COLUMNS_MAX_ITEMS + 2, ['text' => 'x']);

    expect(substr_count(columnsDraw(['items' => $items]), 'sf-cols__text'))->toBe(48);
});

it('accepts a well formed block', function (): void {
    expect(columnsErrors(['cols' => '4', 'items' => [
        ['kind' => 'icon_box', 'col' => '4', 'icon' => 'shield', 'title' => 'A'],
        ['kind' => 'button', 'level' => 'h2', 'size' => 's', 'style' => 'outline', 'label' => 'B', 'url' => '/b', 'image' => 5],
    ]]))->toBe([])
        ->and(columnsErrors(['cols' => '2', 'ratio' => '2-1', 'items' => array_merge(...array_map(static fn (string $col): array => array_fill(0, 12, ['col' => $col, 'text' => 'x']), ['1', '2', '3', '4']))]))->toBe([]);
});

it('refuses at save a value outside its list, a script address, a typed picture address and too many parts', function (array $props): void {
    expect(columnsErrors($props))->toHaveCount(1);
})->with([
    'cols' => [['cols' => '5']],
    'kind' => [['items' => [['kind' => 'video']]]],
    'col' => [['items' => [['col' => '5']]]],
    'level' => [['items' => [['level' => 'h1']]]],
    'size' => [['items' => [['size' => 'xl']]]],
    'style' => [['items' => [['style' => 'ghost']]]],
    'script address' => [['items' => [['label' => 'A', 'url' => 'javascript:alert(1)']]]],
    'picture address' => [['items' => [['image' => 'https://evil.test/x.png']]]],
    'ratio' => [['ratio' => '1-3']],
    'too many in one column' => [['items' => array_fill(0, 13, ['col' => '2', 'text' => 'x'])]],
    'too many in the first column, named or not' => [['items' => [...array_fill(0, 7, ['text' => 'x']), ...array_fill(0, 6, ['col' => '1', 'text' => 'x'])]]],
]);

it('says which limit a block passes, by the name the builder shows', function (): void {
    $parts = static fn (int $n, string $col): array => array_fill(0, $n, ['col' => $col, 'text' => 'x']);

    expect(columnsErrors(['items' => $parts(13, '2')]))->toBe([__('entries.err_block_column_max', ['type' => __('entries.block.columns'), 'max' => 12])])
        ->and(columnsErrors(['items' => [...$parts(12, '1'), ...$parts(12, '2'), ...$parts(12, '3'), ...$parts(13, '4')]]))
        ->toBe([__('entries.err_block_list_max', ['type' => __('entries.block.columns'), 'max' => 48])])
        ->and(__('entries.block.columns'))->not->toBe('entries.block.columns');
});

it('reads a part of an unknown kind as text, and a list whose kinds are not told as before', function (): void {
    $list = app(ComponentRegistry::class)->schemaFor('columns')['items'];

    foreach ([[], ['kind' => 'video'], ['kind' => 7], ['kind' => null]] as $part) {
        expect(array_keys(ItemFields::of($list, $part)))->toBe(['kind', 'col', 'text']);
    }
    foreach ([[], ['kind'], ['kind' => []]] as $uses) {
        expect(ItemFields::of(['uses' => $uses] + $list, ['kind' => 'text']))->toBe($list['of']);
    }
});

it('knows the fields of every kind of part', function (): void {
    expect(array_keys(SectionProps::COLUMNS_FIELDS))->toBe(SectionProps::COLUMNS_KINDS)
        ->and(array_diff(array_merge(...array_values(SectionProps::COLUMNS_FIELDS)), array_keys(app(ComponentRegistry::class)->schemaFor('columns')['items']['of'])))->toBe([]);
});

it('gives one of two columns twice the width of the other, and shares three or four evenly', function (): void {
    $image = static fn (string $col): array => ['kind' => 'image', 'col' => $col, 'image' => '/anh-'.$col.'.jpg'];
    $draw = static fn (string $cols, string $ratio): string => View::make('theme::sections.columns', [
        'props' => ['cols' => $cols, 'ratio' => $ratio, 'items' => [$image('1'), $image('2')]],
        'srcsets' => ['/anh-1.jpg' => 'a 1w', '/anh-2.jpg' => 'b 1w'], 'alts' => [],
    ])->render();

    expect($draw('2', '1-2'))->toContain('sf-cols__grid--2 sf-cols__grid--1-2')->toMatch('~33vw, 100vw.*67vw, 100vw~s')
        ->and($draw('2', '2-1'))->toContain('sf-cols__grid--2 sf-cols__grid--2-1')->toMatch('~67vw, 100vw.*33vw, 100vw~s')
        ->and($draw('2', 'equal'))->toContain('sf-cols__grid--2">')->toMatch('~50vw, 100vw.*50vw, 100vw~s')
        ->and($draw('3', '1-2'))->toContain('sf-cols__grid--3">')->not->toContain('67vw')
        ->and($draw('4', 'equal'))->toContain('sizes="(min-width: 64rem) 25vw, (min-width: 48rem) 50vw, 100vw"');
});

it('reads out a picture as its own words say, and names the link around one', function (array $item, string $alt): void {
    $html = columnsDraw(['items' => [['kind' => 'image', 'image' => '/a.jpg'] + $item]], ['/a.jpg' => 'Chữ trong thư viện']);

    expect($html)->toContain('alt="'.$alt.'"')
        ->and(substr_count($html, '<a class="sf-cols__picture" href="/lien-he">'))->toBe(isset($item['url']) ? 1 : 0)
        ->and(substr_count($html, '</a>'))->toBe(isset($item['url']) ? 1 : 0);
})->with([
    'its words' => [['alt' => 'Xưởng "A"'], 'Xưởng &quot;A&quot;'],
    'only decorates' => [[], ''],
    'linked, its words' => [['alt' => 'Xưởng', 'url' => '/lien-he'], 'Xưởng'],
    'linked, no words' => [['url' => '/lien-he'], 'Chữ trong thư viện'],
    'an address that is no link' => [['alt' => 'Xưởng', 'url_do' => ['k' => 'url', 'url' => 'javascript:alert(1)']], 'Xưởng'],
]);

it('gives a linked picture without any words a general name', function (): void {
    expect(columnsDraw(['items' => [['kind' => 'image', 'image' => '/a.jpg', 'url' => '/lien-he']]]))->toContain('alt="Xem chi tiết"');
});

it('is offered in the add list of the builder, after the quick links', function (): void {
    $listed = app(ComponentRegistry::class)->listedTypes();
    $basic = BlockKinds::groups($listed)[0]['types'];

    expect($listed)->toContain('columns')
        ->and($basic[array_search('quick_links', $basic, true) + 1])->toBe('columns');
});

it('offers only the words of its parts for translation and typing on the page', function (): void {
    $every = [
        'col' => '2', 'text' => 'Mô tả', 'level' => 'h2', 'title' => 'Tiêu đề', 'label' => 'Nút',
        'url' => '/lien-he', 'style' => 'outline', 'image' => 5, 'alt' => 'Ảnh xưởng', 'icon' => 'shield', 'size' => 'l',
    ];
    $props = ['cols' => '3', 'items' => [
        ['kind' => 'icon_box'] + $every, ['kind' => 'button'] + $every, ['kind' => 'image'] + $every, ['kind' => 'divider'] + $every, $every,
    ]];
    $segments = app(BlockLayoutTranslation::class)->segments(['blocks' => [['id' => 'b1', 'type' => 'columns', 'props' => $props]]]);

    expect(array_column($segments, 'id'))->toBe(['b1.items.0.text', 'b1.items.0.title', 'b1.items.1.label', 'b1.items.2.alt', 'b1.items.4.text'])
        ->and(PageTexts::of(['columns' => app(ComponentRegistry::class)->schemaFor('columns')])['columns'])
        ->toBe(['items.*.text', 'items.*.title', 'items.*.label']);
});

describe('on a page', function (): void {
    beforeEach(function (): void {
        StorefrontCards::reset();
        StorefrontCards::pinMediaConfig();
        $this->siteId = StorefrontCards::site();
    });

    it('resolves its pictures in the one media lookup of the page, a linked one with its library words, and a button to its page', function (): void {
        app(Tenancy::class)->enter($this->siteId, function (): void {
            $picture = function (string $slug): int {
                $media = StorefrontCards::media($slug);
                $media->forceFill(['alt' => ['vi' => 'Ảnh '.$slug]])->save();

                return $media->id;
            };
            $ulid = StorefrontCards::page('/bao-gia', 'Báo giá', [])->ulid;
            $block = fn (array $ids): array => ['type' => 'columns', 'props' => ['items' => [
                ...array_map(static fn (int $id): array => ['kind' => 'image', 'image' => $id, 'url' => '/lien-he'], $ids),
                ['kind' => 'button', 'col' => '2', 'label' => 'Xem', 'url_do' => ['k' => 'page', 'page' => $ulid]],
            ]]];
            $one = [$block([$picture('mot')])];
            $many = [$block(array_map(fn (int $n): int => $picture('nhieu-'.$n), range(1, 6))), $block([$picture('them')])];

            app()->setLocale('vi');
            $html = '';
            app(BlockRenderer::class)->render(['blocks' => $one]); // what the first page of a process reads once
            $few = countQueries(function () use ($one): void {
                app(BlockRenderer::class)->render(['blocks' => $one]);
            });
            $all = countQueries(function () use ($many, &$html): void {
                $html = app(BlockRenderer::class)->render(['blocks' => $many]);
            });

            expect($all)->toBe($few)
                ->and(substr_count($html, 'class="sf-cols__image"'))->toBe(7)
                ->and($html)->toContain('alt="Ảnh nhieu-1"', 'srcset=', 'href="/bao-gia">Xem</a>');
        });
    });
});
