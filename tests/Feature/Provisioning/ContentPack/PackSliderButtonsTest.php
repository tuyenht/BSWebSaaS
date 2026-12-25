<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Provisioning\ContentPack\CanonicalHash;
use App\Modules\Provisioning\ContentPack\Ledger;
use App\Modules\Tenancy\Models\SiteSetting;
use Tests\Fixtures\ContentPacks;
use Tests\Fixtures\StorefrontCards;

/*
 * A content pack that still writes a «Băng chuyển ảnh» (hero_slider) block with one pair of buttons
 * for the whole band is loaded as the editor stores it: each slide holds its own buttons (SlideButtons),
 * in a page body, in the site's block slots and in a category's. The plan compares in that shape, so
 * the next run plans the item unchanged.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->folder = ContentPacks::use();
    $this->siteId = ContentPacks::site();
});

afterEach(fn () => ContentPacks::cleanup());

/** @return array{type: string, props: array<string, mixed>} */
function psbBandSlider(): array
{
    return ['type' => 'hero_slider', 'props' => [
        'slides' => [['heading' => 'Một'], ['heading' => 'Hai', 'cta_label' => 'Riêng', 'cta_url' => '/rieng']],
        'cta_label' => 'Báo giá', 'cta_url' => '/lien-he',
    ]];
}

/** @return array{type: string, props: array<string, mixed>} */
function psbSlideSlider(): array
{
    return ['type' => 'hero_slider', 'props' => [
        'slides' => [['heading' => 'Một', 'cta_label' => 'Báo giá', 'cta_url' => '/lien-he'], ['heading' => 'Hai', 'cta_label' => 'Riêng', 'cta_url' => '/rieng']],
    ]];
}

it('loads a page, the site\'s slots and a category\'s slots with each slide holding its own buttons, then plans them unchanged', function (): void {
    ContentPacks::item($this->folder, 'pages.json', 'page:/', fn (array $item): array => ['body' => ['vi' => [psbBandSlider()]]] + $item);
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => ['layout_blocks' => ['after_list' => ['vi' => ['blocks' => [psbBandSlider()]]]]] + $item);
    ContentPacks::edit($this->folder, 'settings.json', fn (array $data): array => ['items' => [...$data['items'], [
        'key' => 'setting:storefront.layout_blocks', 'value' => ['before_list' => ['vi' => ['blocks' => [psbBandSlider()]]]],
    ]]]);

    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);

    ContentPacks::in($this->siteId, function (): void {
        $home = EntryTranslation::query()->whereIn('entry_id', Entry::query()->select('id'))->where('title', 'Trang chủ')->sole();
        $category = Taxonomy::query()->findOrFail(TaxonomyTranslation::query()->where('slug', 'tin-tuc')->value('taxonomy_id'));
        $slots = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'layout_blocks')->value('value');
        expect($home->body['blocks'][0])->toEqual(psbSlideSlider())
            ->and($category->meta['layout_blocks']['after_list']['vi']['blocks'][0])->toEqual(psbSlideSlider())
            ->and($slots['before_list']['vi']['blocks'][0])->toEqual(psbSlideSlider());
    });

    [, $again] = ContentPacks::run();
    expect(ContentPacks::verdict($again, 'page:/'))->toBe('unchanged')
        ->and(ContentPacks::verdict($again, 'tax:post_cat/tin-tuc'))->toBe('unchanged')
        ->and(ContentPacks::verdict($again, 'setting:storefront.layout_blocks'))->toBe('unchanged');
});

it('refuses an unsafe band address in a page or a slot, checked as the slide button it becomes', function (): void {
    $unsafe = psbBandSlider();
    $unsafe['props']['cta_url'] = 'javascript:alert(1)';
    ContentPacks::item($this->folder, 'pages.json', 'page:/', fn (array $item): array => ['body' => ['vi' => [$unsafe]]] + $item);
    ContentPacks::item($this->folder, 'taxonomies.json', 'tax:post_cat/tin-tuc', fn (array $item): array => ['layout_blocks' => ['after_list' => ['vi' => ['blocks' => [$unsafe]]]]] + $item);

    [$exit, $output] = ContentPacks::run();

    expect($exit)->not->toBe(0, $output)
        ->and($output)->toContain('page:/: body (vi):')
        ->and($output)->toContain("'after_list' (vi):");
});

/** Rewrite the setting's ledger line as a load made while the stored body still held the band's buttons recorded it. */
function psbBandLedger(int $siteId, string $key, mixed $bandShaped): void
{
    ContentPacks::in($siteId, function () use ($key, $bandShaped): void {
        $ledger = Ledger::read('demo-co');
        $items = $ledger['items'];
        $items[$key]['hash'] = CanonicalHash::of($bandShaped);
        Ledger::write('demo-co', $ledger['pack_version'], $items, null);
    });
}

it('plans a newer pack version over a body moved by cms:slider-slide-buttons, and still skips one staff edited', function (): void {
    $key = 'setting:storefront.layout_blocks';
    $slots = fn (string $heading): array => ['before_list' => ['vi' => ['blocks' => [['type' => 'hero_slider', 'props' => [
        'slides' => [['heading' => $heading], ['heading' => 'Hai', 'cta_label' => 'Riêng', 'cta_url' => '/rieng']],
        'cta_label' => 'Báo giá', 'cta_url' => '/lien-he',
    ]]]]]];
    ContentPacks::edit($this->folder, 'settings.json', fn (array $data): array => ['items' => [...$data['items'], ['key' => $key, 'value' => $slots('Một')]]]);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);

    // the stored body was moved (slide shape) while the ledger line still holds the band-shaped hash
    psbBandLedger($this->siteId, $key, $slots('Một'));

    ContentPacks::edit($this->folder, 'settings.json', function (array $data) use ($key, $slots): array {
        foreach ($data['items'] as $i => $item) {
            if ($item['key'] === $key) {
                $data['items'][$i]['value'] = $slots('Mới');
            }
        }

        return $data;
    });
    [, $plan] = ContentPacks::run();
    expect(ContentPacks::verdict($plan, $key))->toBe('update');

    // a staff edit of the moved body is still kept
    ContentPacks::in($this->siteId, function (): void {
        $row = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'layout_blocks')->firstOrFail();
        $value = $row->value;
        $value['before_list']['vi']['blocks'][0]['props']['slides'][0]['cta_label'] = 'Nhân viên sửa';
        $row->value = $value;
        $row->save();
    });
    [, $edited] = ContentPacks::run();
    expect(ContentPacks::verdict($edited, $key))->toBe('skip:edited');
});

it('plans a newer pack version over a moved body whose own-buttons slide comes first, and still skips a staff edit', function (): void {
    $key = 'setting:storefront.layout_blocks';
    $slots = fn (string $heading): array => ['before_list' => ['vi' => ['blocks' => [['type' => 'hero_slider', 'props' => [
        'slides' => [['heading' => 'Hai', 'cta_label' => 'Riêng', 'cta_url' => '/rieng'], ['heading' => $heading]],
        'cta_label' => 'Báo giá', 'cta_url' => '/lien-he',
    ]]]]]];
    ContentPacks::edit($this->folder, 'settings.json', fn (array $data): array => ['items' => [...$data['items'], ['key' => $key, 'value' => $slots('Một')]]]);
    [$exit, $output] = ContentPacks::load();
    expect($exit)->toBe(0, $output);

    psbBandLedger($this->siteId, $key, $slots('Một'));

    ContentPacks::edit($this->folder, 'settings.json', function (array $data) use ($key, $slots): array {
        foreach ($data['items'] as $i => $item) {
            if ($item['key'] === $key) {
                $data['items'][$i]['value'] = $slots('Mới');
            }
        }

        return $data;
    });
    [, $plan] = ContentPacks::run();
    expect(ContentPacks::verdict($plan, $key))->toBe('update');

    ContentPacks::in($this->siteId, function (): void {
        $row = SiteSetting::query()->where('group_name', 'storefront')->where('key', 'layout_blocks')->firstOrFail();
        $value = $row->value;
        $value['before_list']['vi']['blocks'][0]['props']['slides'][1]['cta_label'] = 'Nhân viên sửa';
        $row->value = $value;
        $row->save();
    });
    [, $edited] = ContentPacks::run();
    expect(ContentPacks::verdict($edited, $key))->toBe('skip:edited');
});
