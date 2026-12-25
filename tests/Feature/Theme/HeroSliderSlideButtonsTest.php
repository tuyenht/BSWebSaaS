<?php

use App\Modules\Admin\Support\Builder\LayoutForStorage;
use App\Modules\Shared\Support\BuilderPreview;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\SlideButtons;
use Illuminate\Support\Facades\View;

/*
 * Each slide of the home slider («Băng chuyển ảnh») holds its own two buttons; a blank label is no
 * button on that slide. The page reads no button of the band: SlideButtons::move, which every road
 * that writes an older block (one pair of buttons for the whole band) runs, gives each slide without
 * its own a copy and drops the band's. In the
 * page builder's preview nothing turns by itself, each slide names its place in the block's list and
 * an empty slide is drawn too (a visitor's page skips it).
 */

/**
 * @param  list<array<string, mixed>>  $slides
 * @param  array<string, mixed>  $props
 */
function ownButtonsSlider(array $slides, array $props = []): string
{
    app()->setLocale('vi');

    return View::make('theme::sections.hero_slider', ['props' => ['slides' => $slides] + $props, 'srcsets' => []])->render();
}

/** @return list<string> the buttons of each slide, in order («label → href», a slide's buttons joined by « | ») */
function slideButtonsOf(string $html): array
{
    preg_match_all('#<div class="sf-slide[ "].*?(?=<div class="sf-slide[ "]|</section>)#s', $html, $slides);

    return array_map(static function (string $slide): string {
        preg_match_all('#<a class="sf-slide__cta[^"]*" href="([^"]*)"[^>]*>([^<]*)#', $slide, $m, PREG_SET_ORDER);

        return implode(' | ', array_map(static fn (array $a): string => $a[2].' → '.$a[1], $m));
    }, $slides[0]);
}

it('draws each slide with its own buttons, and none where its label is blank', function (): void {
    $html = ownButtonsSlider([
        ['heading' => 'Một', 'cta_label' => 'Liên hệ', 'cta_url' => '/lien-he'],
        ['heading' => 'Hai', 'cta_label' => 'Xem mẫu khuôn', 'cta_url' => '/khuon', 'cta2_label' => 'Nút phụ', 'cta2_url' => '/lien-he'],
        ['heading' => 'Ba', 'cta_label' => '', 'cta_url' => '/bo-qua'],
    ]);

    expect(slideButtonsOf($html))->toBe([
        'Liên hệ → /lien-he',
        'Xem mẫu khuôn → /khuon | Nút phụ → /lien-he',
        '',
    ]);
});

it('reads no band button, and draws an older body moved with them on each slide', function (): void {
    $old = [
        'slides' => [
            ['heading' => 'Một'],
            ['heading' => 'Hai', 'cta_label' => 'Riêng', 'cta_url' => '/rieng'],
        ],
        'cta_label' => 'Báo giá', 'cta_url' => '/lien-he',
        'cta2_label' => 'Tin tức', 'cta2_url' => '/tin-tuc',
    ];
    $moved = SlideButtons::move($old);

    expect(slideButtonsOf(ownButtonsSlider($old['slides'], array_diff_key($old, ['slides' => true]))))->toBe([
        '',
        'Riêng → /rieng',
    ])->and(slideButtonsOf(ownButtonsSlider($moved['slides'], array_diff_key($moved, ['slides' => true]))))->toBe([
        'Báo giá → /lien-he | Tin tức → /tin-tuc',
        'Riêng → /rieng | Tin tức → /tin-tuc',
    ]);
});

it('draws the buttons of a band-shaped slider saved from the page, shared block or category band screen', function (): void {
    $stored = app(LayoutForStorage::class)->blocks([['type' => 'hero_slider', 'props' => [
        'slides' => [['heading' => 'Một'], ['heading' => 'Hai', 'cta_label' => '', 'cta_url' => '/bo-qua']],
        'cta_label' => 'Báo giá', 'cta_url' => '/lien-he',
    ]]]);
    $props = $stored[0]['props'];

    expect(slideButtonsOf(ownButtonsSlider($props['slides'], array_diff_key($props, ['slides' => true]))))->toBe(['Báo giá → /lien-he', '']);
});

it('offers no band button in the schema', function (): void {
    $schema = app(ComponentRegistry::class)->schemaFor('hero_slider');

    expect($schema)->not->toHaveKeys(['cta_label', 'cta_url', 'cta2_label', 'cta2_url'])
        ->and($schema['slides']['of'])->toHaveKeys(['cta_label', 'cta_url', 'cta2_label', 'cta2_url']);
});

it('moves the band buttons onto each slide that holds none of its own, a link with its typed value', function (): void {
    $do = ['k' => 'url', 'url' => 'https://ví-dụ.vn', 'blank' => true];
    $props = [
        'slides' => [
            ['heading' => 'Một'],
            ['heading' => 'Hai', 'cta_label' => '', 'cta_url' => '/rieng'],
            ['heading' => 'Ba', 'cta_url_do' => ['k' => 'anchor', 'anchor' => 'lien-he']],
        ],
        'cta_label' => 'Báo giá', 'cta_url' => '/lien-he', 'cta_url_do' => $do,
        'cta2_label' => 'Tin tức', 'cta2_url' => '/tin-tuc',
        'autoplay' => 6,
    ];

    $moved = SlideButtons::move($props);

    expect($moved)->not->toHaveKeys(['cta_label', 'cta_url', 'cta_url_do', 'cta2_label', 'cta2_url'])
        ->and($moved['autoplay'])->toBe(6)
        ->and($moved['slides'][0])->toBe(['heading' => 'Một', 'cta_label' => 'Báo giá', 'cta_url' => '/lien-he', 'cta_url_do' => $do, 'cta2_label' => 'Tin tức', 'cta2_url' => '/tin-tuc'])
        // a blank label is the slide's own choice (no button); its own link stays
        ->and($moved['slides'][1])->toBe(['heading' => 'Hai', 'cta_label' => '', 'cta_url' => '/rieng', 'cta2_label' => 'Tin tức', 'cta2_url' => '/tin-tuc'])
        // a slide holding only the typed value keeps its link whole (no band address mixed in)
        ->and($moved['slides'][2])->toBe(['heading' => 'Ba', 'cta_url_do' => ['k' => 'anchor', 'anchor' => 'lien-he'], 'cta_label' => 'Báo giá', 'cta2_label' => 'Tin tức', 'cta2_url' => '/tin-tuc'])
        ->and(SlideButtons::move($moved))->toBe($moved)
        ->and(SlideButtons::hasBand($moved))->toBeFalse();
});

it('leaves a slider with no band button as it is, and moves only sliders in a block list', function (): void {
    $new = ['slides' => [['heading' => 'Một', 'cta_label' => 'A', 'cta_url' => '/a']], 'overlay' => 60];
    $blocks = [
        ['type' => 'hero', 'props' => ['heading' => 'X', 'cta_label' => 'Giữ', 'cta_url' => '/giu']],
        ['type' => 'hero_slider', 'props' => $new],
        ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Hai']], 'cta_label' => 'B', 'cta_url' => '/b']],
    ];

    $result = SlideButtons::moveAll($blocks);

    expect(SlideButtons::move($new))->toBe($new)
        ->and($result['moved'])->toBe(1)
        ->and($result['blocks'][0])->toBe($blocks[0])
        ->and($result['blocks'][1])->toBe($blocks[1])
        ->and($result['blocks'][2]['props'])->toBe(['slides' => [['heading' => 'Hai', 'cta_label' => 'B', 'cta_url' => '/b']]]);
});

it('never turns in the builder preview and names each slide by its place in the list', function (): void {
    BuilderPreview::enable(request(), str_repeat('a', 32));
    $html = ownButtonsSlider([
        ['heading' => 'Một'],
        ['heading' => ''],
        ['heading' => 'Ba'],
    ], ['autoplay' => 6]);

    expect($html)->toContain('data-sf-slider data-interval="0"')
        // every slide of the list, the empty second one too (board 27 counts the list's slides), each at its own place
        ->and($html)->toContain('data-pb-slide="0"')
        ->and($html)->toContain('data-pb-slide="1"')
        ->and($html)->toContain('data-pb-slide="2"')
        ->and(substr_count($html, 'data-sf-dot='))->toBe(3);
});

it('draws nothing in the builder preview for a list with nothing in any slide, and skips an empty slide for a visitor', function (): void {
    $visitor = ownButtonsSlider([['heading' => 'Một'], ['heading' => ''], ['heading' => 'Ba']]);
    expect(substr_count($visitor, 'data-sf-dot='))->toBe(2);

    BuilderPreview::enable(request(), str_repeat('a', 32));
    expect(trim(ownButtonsSlider([['heading' => ''], ['heading' => '', 'subheading' => 'Dòng']])))->toBe('');
});

it('shows in the builder the same five slides a visitor sees, with the empty ones among them', function (): void {
    $slides = [['heading' => 'A'], ['heading' => ''], ['heading' => 'C'], ['heading' => 'D'], ['heading' => 'E'], ['heading' => 'F']];
    expect(substr_count(ownButtonsSlider($slides), 'data-sf-dot='))->toBe(5);

    BuilderPreview::enable(request(), str_repeat('a', 32));
    $html = ownButtonsSlider($slides);
    // the sixth slide is the visitor's fifth, so the builder draws it too, with the empty second one
    expect($html)->toContain('data-pb-slide="1"')
        ->and($html)->toContain('data-pb-slide="5"')
        ->and(substr_count($html, 'data-sf-dot='))->toBe(6);

    // five empty slides before the one that holds something: still a slider, not nothing
    $late = ownButtonsSlider([['heading' => ''], ['heading' => ''], ['heading' => ''], ['heading' => ''], ['heading' => ''], ['heading' => 'F']]);
    expect($late)->toContain('data-pb-slide="5"')->and(substr_count($late, 'data-sf-dot='))->toBe(6);
});

it('keeps turning on a visitor page, with no builder marks', function (): void {
    $html = ownButtonsSlider([['heading' => 'Một'], ['heading' => 'Hai']], ['autoplay' => 6]);

    expect($html)->toContain('data-interval="6000"')->and($html)->not->toContain('data-pb-slide');
});

it('stores no band button in the page templates, block presets or the content pack', function (string $file): void {
    $found = [];
    $walk = function (mixed $node) use (&$walk, &$found): void {
        if (! is_array($node)) {
            return;
        }
        if (($node['type'] ?? null) === 'hero_slider' && is_array($node['props'] ?? null)) {
            $found[] = SlideButtons::hasBand($node['props']);
            foreach ((array) ($node['props']['slides'] ?? []) as $slide) {
                expect($slide)->toHaveKey('cta_label');
            }
        }
        foreach ($node as $child) {
            $walk($child);
        }
    };
    $walk(json_decode((string) file_get_contents(base_path($file)), true, 512, JSON_THROW_ON_ERROR));

    expect($found)->not->toBeEmpty()->and(array_filter($found))->toBe([]);
})->with(['database/page-templates/templates.json', 'database/page-templates/block-presets.json', 'database/content-packs/an-vinh/pages.json']);
