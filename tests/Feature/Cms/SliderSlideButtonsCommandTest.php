<?php

use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Str;

/*
 * cms:slider-slide-buttons: every «Băng chuyển ảnh» (hero_slider) block saved with one pair of buttons
 * for the whole band gives each slide that holds none of its own a copy of them and drops the band's,
 * in page and post bodies, in pending changes (each language's body) and in reusable blocks. Other
 * blocks and sliders already in the new shape are left as they are; the page's updated_at does not
 * move. --dry-run writes nothing; a second run moves nothing.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** @return array{type: string, props: array<string, mixed>} */
function ssbOldSlider(): array
{
    return ['type' => 'hero_slider', 'props' => [
        'slides' => [['heading' => 'Một'], ['heading' => 'Hai', 'cta_label' => 'Riêng', 'cta_url' => '/rieng']],
        'cta_label' => 'Báo giá', 'cta_url' => '/lien-he',
        'cta2_label' => 'Tin tức', 'cta2_url' => '/tin-tuc',
        'autoplay' => 6,
    ]];
}

/** @return array<string, mixed> */
function ssbMovedProps(): array
{
    return [
        'slides' => [
            ['heading' => 'Một', 'cta_label' => 'Báo giá', 'cta_url' => '/lien-he', 'cta2_label' => 'Tin tức', 'cta2_url' => '/tin-tuc'],
            ['heading' => 'Hai', 'cta_label' => 'Riêng', 'cta_url' => '/rieng', 'cta2_label' => 'Tin tức', 'cta2_url' => '/tin-tuc'],
        ],
        'autoplay' => 6,
    ];
}

it('changes nothing on a dry run, then gives each slide its own buttons everywhere', function (): void {
    $kept = ['type' => 'hero', 'props' => ['heading' => 'Giữ', 'cta_label' => 'Giữ nút', 'cta_url' => '/giu']];
    $new = ['type' => 'hero_slider', 'props' => ssbMovedProps()];

    [$page, $draft, $block, $stamp] = app(Tenancy::class)->enter(1, function () use ($kept, $new): array {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang-'.strtolower((string) Str::ulid()), 'status' => 'draft', 'body' => ['blocks' => [$kept, ssbOldSlider(), $new]]]);
        $draft = EntryDraft::query()->create(['entry_id' => $page->id, 'content' => ['v' => 1, 'shared' => [], 'locales' => [
            'vi' => ['title' => 'Trang', 'body' => ['blocks' => [ssbOldSlider()]]],
        ]]]);
        $block = ContentBlock::query()->create(['key' => 'khoi-'.strtolower((string) Str::ulid()), 'name' => 'Băng', 'region' => 'inline', 'status' => ContentBlock::PUBLISHED]);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [ssbOldSlider()]]]);
        EntryTranslation::query()->where('entry_id', $page->id)->update(['updated_at' => now()->subDay()]);
        $stamp = EntryTranslation::query()->where('entry_id', $page->id)->value('updated_at');

        return [$page, $draft, $block, $stamp];
    });

    // read inside site 1's tenant context (never a context entered inside another)
    $body = fn (): array => EntryTranslation::query()->where('entry_id', $page->id)->firstOrFail()->body['blocks'];

    $this->artisan('cms:slider-slide-buttons', ['--dry-run' => true])
        ->expectsOutputToContain('would have moved the buttons of 3 slider(s) in 3 row(s)')
        ->assertSuccessful();
    expect(app(Tenancy::class)->enter(1, $body)[1])->toEqual(ssbOldSlider());

    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 3 slider(s) in 3 row(s)')
        ->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($body, $kept, $new, $page, $draft, $block, $stamp): void {
        expect($body())->toEqual([$kept, ['type' => 'hero_slider', 'props' => ssbMovedProps()], $new])
            ->and((string) EntryTranslation::query()->where('entry_id', $page->id)->value('updated_at'))->toBe((string) $stamp)
            ->and(EntryDraft::query()->findOrFail($draft->id)->content['locales']['vi']['body']['blocks'][0]['props'])->toEqual(ssbMovedProps())
            ->and(ContentBlockTranslation::query()->where('content_block_id', $block->id)->firstOrFail()->body['blocks'][0]['props'])->toEqual(ssbMovedProps());
    });

    // a second run finds nothing left
    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 0 slider(s) in 0 row(s)')
        ->assertSuccessful();
});
