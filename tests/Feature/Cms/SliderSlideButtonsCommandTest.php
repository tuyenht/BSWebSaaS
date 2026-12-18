<?php

use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * cms:slider-slide-buttons: every «Băng chuyển ảnh» (hero_slider) block saved with one pair of buttons
 * for the whole band gives each slide that holds none of its own a copy of them and drops the band's,
 * in page and post bodies, in pending changes (each language's body), in reusable blocks, in the saved
 * versions of a page, and in the site's and a category's block slots (each slot's languages). Other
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
        ContentBlock::query()->whereKey($block->id)->update(['updated_at' => now()->subDay()]);
        $stamp = EntryTranslation::query()->where('entry_id', $page->id)->value('updated_at');

        return [$page, $draft, $block->fresh(), $stamp];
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
            ->and(ContentBlockTranslation::query()->where('content_block_id', $block->id)->firstOrFail()->body['blocks'][0]['props'])->toEqual(ssbMovedProps())
            // the reusable block its translation belongs to is not touched either
            ->and((string) ContentBlock::query()->whereKey($block->id)->value('updated_at'))->toBe((string) $block->updated_at);
    });

    // a second run finds nothing left
    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 0 slider(s) in 0 row(s)')
        ->assertSuccessful();
});

it('finds and moves a slider in a body whose blocks were kept as an object keyed by place, in each table', function (): void {
    // written as stored by an older save: {"blocks": {"1": {...}}}
    $object = ['blocks' => ['1' => ssbOldSlider()]];
    [$page, $draft, $block] = app(Tenancy::class)->enter(1, function () use ($object): array {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang-'.strtolower((string) Str::ulid()), 'status' => 'draft', 'body' => ['blocks' => []]]);
        DB::table('entry_translations')->where('entry_id', $page->id)->update(['body' => json_encode($object)]);
        $draft = EntryDraft::query()->create(['entry_id' => $page->id, 'content' => ['v' => 1, 'shared' => [], 'locales' => ['vi' => ['title' => 'Trang', 'body' => ['blocks' => []]]]]]);
        DB::table('entry_drafts')->where('id', $draft->id)->update(['content' => json_encode(['v' => 1, 'shared' => [], 'locales' => ['vi' => ['title' => 'Trang', 'body' => $object]]])]);
        $block = ContentBlock::query()->create(['key' => 'khoi-'.strtolower((string) Str::ulid()), 'name' => 'Băng', 'region' => 'inline', 'status' => ContentBlock::PUBLISHED]);
        $translation = ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => []]]);
        DB::table('content_block_translations')->where('id', $translation->id)->update(['body' => json_encode($object)]);

        return [$page, $draft, $block];
    });
    expect(json_decode((string) app(Tenancy::class)->enter(1, fn () => DB::table('entry_translations')->where('entry_id', $page->id)->value('body'))))->blocks->toBeObject();

    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 3 slider(s) in 3 row(s)')
        ->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($page, $draft, $block): void {
        $first = static fn (array $blocks): array => array_values($blocks)[0]['props'];
        expect($first(EntryTranslation::query()->where('entry_id', $page->id)->firstOrFail()->body['blocks']))->toEqual(ssbMovedProps())
            ->and($first(EntryDraft::query()->findOrFail($draft->id)->content['locales']['vi']['body']['blocks']))->toEqual(ssbMovedProps())
            ->and($first(ContentBlockTranslation::query()->where('content_block_id', $block->id)->firstOrFail()->body['blocks']))->toEqual(ssbMovedProps());
    });
});

/** A page holding an old slider in each of $locales, its headings naming $mark (the site). */
function ssbPage(string $mark, array $locales = ['vi'], string $title = 'Trang'): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
    foreach ($locales as $locale) {
        $slider = ssbOldSlider();
        $slider['props']['slides'][0]['heading'] = $mark.' '.$locale;
        $page->translations()->create(['locale' => $locale, 'title' => $title, 'slug' => 'trang-'.strtolower((string) Str::ulid()), 'status' => 'draft', 'body' => ['blocks' => [$slider]]]);
    }

    return $page;
}

it('moves each site\'s sliders inside that site, every language of a page and of a pending change', function (): void {
    $made = fn (string $mark): array => (function () use ($mark): array {
        $page = ssbPage($mark, ['vi', 'en']);
        $locales = [];
        foreach (['vi', 'en'] as $locale) {
            $slider = ssbOldSlider();
            $slider['props']['slides'][0]['heading'] = $mark.' nháp '.$locale;
            $locales[$locale] = ['title' => 'Trang', 'body' => ['blocks' => [$slider]]];
        }
        $draft = EntryDraft::query()->create(['entry_id' => $page->id, 'content' => ['v' => 1, 'shared' => [], 'locales' => $locales]]);

        return [$page->id, $draft->id];
    })();
    [$pageA, $draftA] = app(Tenancy::class)->enter(1, fn (): array => $made('A'));
    [$pageB, $draftB] = app(Tenancy::class)->enter(2, fn (): array => $made('B'));

    // two sites × (two languages of a page + one pending change holding two languages)
    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('Checked 2 site(s); moved the buttons of 8 slider(s) in 6 row(s)')
        ->assertSuccessful();

    $expected = function (string $heading): array {
        $props = ssbMovedProps();
        $props['slides'][0]['heading'] = $heading;

        return $props;
    };
    foreach ([[1, 'A', $pageA, $draftA, $pageB], [2, 'B', $pageB, $draftB, $pageA]] as [$site, $mark, $page, $draft, $other]) {
        app(Tenancy::class)->enter($site, function () use ($expected, $mark, $page, $draft, $other): void {
            foreach (['vi', 'en'] as $locale) {
                expect(EntryTranslation::query()->where('entry_id', $page)->where('locale', $locale)->firstOrFail()->body['blocks'][0]['props'])
                    ->toEqual($expected($mark.' '.$locale))
                    ->and(EntryDraft::query()->findOrFail($draft)->content['locales'][$locale]['body']['blocks'][0]['props'])
                    ->toEqual($expected($mark.' nháp '.$locale));
            }
            // the other site's rows stay out of reach (RLS and the site scope)
            expect(EntryTranslation::query()->where('entry_id', $other)->count())->toBe(0);
        });
    }
});

it('moves every row past the first chunk of 200', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        for ($n = 0; $n < 205; $n++) {
            $block = ContentBlock::query()->create(['key' => 'khoi-'.strtolower((string) Str::ulid()), 'name' => 'Băng '.$n, 'region' => 'inline', 'status' => ContentBlock::PUBLISHED]);
            ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [ssbOldSlider()]]]);
        }
    });

    $this->artisan('cms:slider-slide-buttons', ['--dry-run' => true])
        ->expectsOutputToContain('would have moved the buttons of 205 slider(s) in 205 row(s)')
        ->assertSuccessful();
    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 205 slider(s) in 205 row(s)')
        ->assertSuccessful();

    app(Tenancy::class)->enter(1, function (): void {
        $bodies = ContentBlockTranslation::query()->orderBy('id')->pluck('body');
        expect($bodies)->toHaveCount(205);
        foreach ($bodies as $body) {
            expect($body['blocks'][0]['props'])->toEqual(ssbMovedProps());
        }
    });
    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 0 slider(s) in 0 row(s)')
        ->assertSuccessful();
});

it('finds a band that holds only a button\'s typed link, and a slide holding only its own keeps it', function (): void {
    $band = ['k' => 'anchor', 'anchor' => 'lien-he'];
    $own = ['k' => 'anchor', 'anchor' => 'bao-gia'];
    $page = app(Tenancy::class)->enter(1, function () use ($band, $own): Entry {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang-'.strtolower((string) Str::ulid()), 'status' => 'draft', 'body' => ['blocks' => [
            ['type' => 'hero_slider', 'props' => ['slides' => [['heading' => 'Một'], ['heading' => 'Hai', 'cta_url_do' => $own]], 'cta_url_do' => $band]],
        ]]]);

        return $page;
    });

    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 1 slider(s) in 1 row(s)')
        ->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($page, $band, $own): void {
        expect(EntryTranslation::query()->where('entry_id', $page->id)->firstOrFail()->body['blocks'][0]['props'])
            ->toEqual(['slides' => [['heading' => 'Một', 'cta_url_do' => $band], ['heading' => 'Hai', 'cta_url_do' => $own]]]);
    });
});

it('names a row it cannot move, moves the others and ends as failed', function (): void {
    [$broken, $fine] = app(Tenancy::class)->enter(1, fn (): array => [ssbPage('A', ['vi'], 'Hỏng')->id, ssbPage('A')->id]);
    $admin = DB::connection('pgsql_admin');
    // a write of the first page's body fails, as a real error would (a lock timeout, a bad row)
    $admin->unprepared(<<<'SQL'
        create or replace function test_ssb_fail() returns trigger language plpgsql as $fn$
        begin
            raise exception 'the body of this row cannot be written';
        end
        $fn$;
        drop trigger if exists test_ssb_fail on entry_translations;
        create trigger test_ssb_fail before update on entry_translations
            for each row when (new.title = 'Hỏng') execute function test_ssb_fail();
        SQL);

    try {
        $row = app(Tenancy::class)->enter(1, fn (): int => (int) EntryTranslation::query()->where('entry_id', $broken)->value('id'));
        $this->artisan('cms:slider-slide-buttons')
            ->expectsOutputToContain("Site 1: entry_translations row {$row} could not be moved: database error (SQLSTATE P0001)")
            ->doesntExpectOutputToContain('cannot be written')
            ->expectsOutputToContain('moved the buttons of 1 slider(s) in 1 row(s)')
            ->expectsOutputToContain('1 row(s) could not be moved (listed above); the others were.')
            ->assertFailed();
    } finally {
        $admin->unprepared('drop trigger if exists test_ssb_fail on entry_translations; drop function if exists test_ssb_fail();');
    }

    app(Tenancy::class)->enter(1, function () use ($broken, $fine): void {
        $props = fn (int $page): array => EntryTranslation::query()->where('entry_id', $page)->firstOrFail()->body['blocks'][0]['props'];
        $moved = ssbMovedProps();
        $moved['slides'][0]['heading'] = 'A vi';
        expect($props($broken))->toHaveKey('cta_label', 'Báo giá')
            ->and($props($fine))->toEqual($moved);
    });
});

/**
 * A page with one saved version (entry_revisions) whose body holds $blocks, the site's slots
 * (storefront.layout_blocks) and a category's own slots (meta.layout_blocks, next to another key and a
 * slot hidden with "none"), each holding $blocks in two languages. Made in the current site.
 *
 * @param  array<array-key, mixed>  $blocks
 * @return array{revision: int, setting: int, category: int}
 */
function ssbStores(array $blocks, string $mark = 'A'): array
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
    $revision = EntryRevision::query()->create(['entry_id' => $page->id, 'locale' => 'vi', 'kind' => RevisionKind::Edit, 'snapshot' => [
        'v' => 1, 'title' => 'Trang '.$mark, 'slug' => 'trang', 'body' => ['blocks' => $blocks], 'meta' => [],
    ]]);
    $slots = ['after_list' => ['vi' => ['blocks' => $blocks], 'en' => ['blocks' => $blocks]], 'post_aside' => ['vi' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => $mark]]]]]];
    $setting = SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => $slots]);
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'meta' => ['keep_me' => $mark, 'layout_blocks' => $slots + ['after_post' => 'none']]]);

    return ['revision' => $revision->id, 'setting' => $setting->id, 'category' => $category->id];
}

it('moves the sliders of saved versions and of the site\'s and a category\'s slots, leaving their dates and other keys', function (array $blocks): void {
    $made = app(Tenancy::class)->enter(1, function () use ($blocks): array {
        $made = ssbStores($blocks);
        SiteSetting::query()->whereKey($made['setting'])->update(['updated_at' => now()->subDay()]);
        Taxonomy::query()->whereKey($made['category'])->update(['updated_at' => now()->subDay()]);

        return $made;
    });
    $stamps = fn (): array => app(Tenancy::class)->enter(1, fn (): array => [
        (string) SiteSetting::query()->whereKey($made['setting'])->value('updated_at'),
        (string) Taxonomy::query()->whereKey($made['category'])->value('updated_at'),
    ]);
    $before = $stamps();

    // one version + two languages of the site's slot + two of the category's
    $this->artisan('cms:slider-slide-buttons', ['--dry-run' => true])
        ->expectsOutputToContain('would have moved the buttons of 5 slider(s) in 3 row(s)')
        ->assertSuccessful();
    expect(app(Tenancy::class)->enter(1, fn () => array_values(EntryRevision::query()->findOrFail($made['revision'])->snapshot['body']['blocks'])[0]))->toEqual(ssbOldSlider());

    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 5 slider(s) in 3 row(s)')
        ->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($made): void {
        $first = static fn (mixed $blocks): array => array_values($blocks)[0]['props'];
        $revision = EntryRevision::query()->findOrFail($made['revision']);
        $setting = SiteSetting::query()->findOrFail($made['setting'])->value;
        $meta = Taxonomy::query()->findOrFail($made['category'])->meta;
        expect($first($revision->snapshot['body']['blocks']))->toEqual(ssbMovedProps())
            ->and($revision->snapshot['title'])->toBe('Trang A')
            ->and($first($setting['after_list']['vi']['blocks']))->toEqual(ssbMovedProps())
            ->and($first($setting['after_list']['en']['blocks']))->toEqual(ssbMovedProps())
            ->and($setting['post_aside']['vi']['blocks'][0])->toBe(['type' => 'cta', 'props' => ['heading' => 'A']])
            ->and($first($meta['layout_blocks']['after_list']['vi']['blocks']))->toEqual(ssbMovedProps())
            ->and($first($meta['layout_blocks']['after_list']['en']['blocks']))->toEqual(ssbMovedProps())
            ->and($meta['layout_blocks']['after_post'])->toBe('none')
            ->and($meta['keep_me'])->toBe('A');
    });
    expect($stamps())->toBe($before);

    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 0 slider(s) in 0 row(s)')
        ->assertSuccessful();
})->with([
    'blocks kept as a list' => [[ssbOldSlider()]],
    'blocks kept as an object keyed by place' => [['1' => ssbOldSlider()]],
]);

it('moves the versions and slots of each site inside that site', function (): void {
    $slider = function (string $mark): array {
        $slider = ssbOldSlider();
        $slider['props']['slides'][0]['heading'] = $mark;

        return [$slider];
    };
    $a = app(Tenancy::class)->enter(1, fn (): array => ssbStores($slider('A'), 'A'));
    $b = app(Tenancy::class)->enter(2, fn (): array => ssbStores($slider('B'), 'B'));

    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('Checked 2 site(s); moved the buttons of 10 slider(s) in 6 row(s)')
        ->assertSuccessful();

    foreach ([[1, 'A', $a, $b], [2, 'B', $b, $a]] as [$site, $mark, $own, $other]) {
        app(Tenancy::class)->enter($site, function () use ($mark, $own, $other): void {
            $expected = ssbMovedProps();
            $expected['slides'][0]['heading'] = $mark;
            expect(EntryRevision::query()->findOrFail($own['revision'])->snapshot['body']['blocks'][0]['props'])->toEqual($expected)
                ->and(SiteSetting::query()->findOrFail($own['setting'])->value['after_list']['vi']['blocks'][0]['props'])->toEqual($expected)
                ->and(Taxonomy::query()->findOrFail($own['category'])->meta['layout_blocks']['after_list']['en']['blocks'][0]['props'])->toEqual($expected)
                // the other site's rows stay out of reach (RLS and the site scope)
                ->and(EntryRevision::query()->whereKey($other['revision'])->exists())->toBeFalse()
                ->and(SiteSetting::query()->whereKey($other['setting'])->exists())->toBeFalse()
                ->and(Taxonomy::query()->whereKey($other['category'])->exists())->toBeFalse();
        });
    }
});

it('leaves settings other than the slots alone, even one shaped like them', function (): void {
    $id = app(Tenancy::class)->enter(1, fn (): int => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'not_slots', 'value' => [
        'after_list' => ['vi' => ['blocks' => [ssbOldSlider()]]],
    ]])->id);

    $this->artisan('cms:slider-slide-buttons')
        ->expectsOutputToContain('moved the buttons of 0 slider(s) in 0 row(s)')
        ->assertSuccessful();
    expect(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->findOrFail($id)->value['after_list']['vi']['blocks'][0]))->toEqual(ssbOldSlider());
});
