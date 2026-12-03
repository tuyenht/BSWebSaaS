<?php

use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * cms:block-category-keys: every «Danh sách bài viết» (entry_grid) block saved with only its category's
 * slug gets the category's key (ulid) instead — in page and post bodies, in pending changes (each
 * language's body) and in reusable blocks. The slug is read in the row's own language. A slug that names
 * no category is left as it is and reported; so is one whose category has no key yet (cms:fill-ulids
 * first). Site by site in each site's tenant context; a second run changes nothing; --dry-run writes
 * nothing. Revisions are history and are left alone.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
});

function bckCategory(array $names): Taxonomy
{
    $cat = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
    foreach ($names as $locale => $slug) {
        $cat->translations()->create(['locale' => $locale, 'name' => ucfirst($slug), 'slug' => $slug]);
    }

    return $cat->fresh() ?? $cat;
}

function bckGrid(array $props): array
{
    return ['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'limit' => 3] + $props];
}

/** A page with a VI and an EN body, each with a slug grid; returns the entry. */
function bckPage(string $vi, string $en): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang-'.strtolower((string) Str::ulid()), 'status' => 'draft', 'body' => ['blocks' => [
        ['type' => 'cta', 'props' => ['heading' => 'Giữ nguyên']],
        bckGrid(['taxonomy_slug' => $vi]),
    ]]]);
    $entry->translations()->create(['locale' => 'en', 'title' => 'Page', 'slug' => 'page-'.strtolower((string) Str::ulid()), 'status' => 'draft', 'body' => ['blocks' => [bckGrid(['taxonomy_slug' => $en])]]]);

    return $entry->fresh() ?? $entry;
}

/** @return array<string, mixed> */
function bckBlockProps(Entry $entry, string $locale, int $index = 0): array
{
    $body = EntryTranslation::query()->where('entry_id', $entry->id)->where('locale', $locale)->firstOrFail()->body;

    return $body['blocks'][$index]['props'];
}

it('changes nothing on a dry run, then converts every slug grid by its own language', function (): void {
    [$page, $draft, $block, $key] = app(Tenancy::class)->enter(1, function (): array {
        $cat = bckCategory(['vi' => 'tin-tuc', 'en' => 'news']);
        $page = bckPage('tin-tuc', 'news');

        $draft = EntryDraft::query()->create(['entry_id' => $page->id, 'content' => ['v' => 1, 'shared' => [], 'locales' => [
            'vi' => ['title' => 'Trang', 'body' => ['blocks' => [bckGrid(['taxonomy_slug' => 'tin-tuc'])]]],
            'en' => ['title' => 'Page', 'body' => ['blocks' => [bckGrid(['taxonomy_slug' => 'news'])]]],
        ]]]);

        $block = ContentBlock::query()->create(['key' => 'khoi-tin-'.strtolower((string) Str::ulid()), 'name' => 'Khối tin', 'region' => 'inline', 'status' => ContentBlock::PUBLISHED]);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'en', 'body' => ['blocks' => [bckGrid(['taxonomy_slug' => 'news'])]]]);

        return [$page, $draft, $block, $cat->ulid];
    });

    $this->artisan('cms:block-category-keys', ['--dry-run' => true])->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($page): void {
        expect(bckBlockProps($page, 'vi', 1))->toMatchArray(['taxonomy_slug' => 'tin-tuc'])
            ->and(bckBlockProps($page, 'vi', 1))->not->toHaveKey('taxonomy_key');
    });

    $this->artisan('cms:block-category-keys')
        ->expectsOutputToContain('converted 5 block(s)')
        ->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($page, $draft, $block, $key): void {
        foreach ([['vi', 1], ['en', 0]] as [$locale, $index]) {
            $props = bckBlockProps($page, $locale, $index);
            expect($props)->toMatchArray(['taxonomy_key' => $key, 'heading' => 'Tin', 'limit' => 3])
                ->and($props)->not->toHaveKey('taxonomy_slug');
        }
        expect(bckBlockProps($page, 'vi', 0))->toMatchArray(['heading' => 'Giữ nguyên']);

        $content = EntryDraft::query()->findOrFail($draft->id)->content;
        foreach (['vi', 'en'] as $locale) {
            expect($content['locales'][$locale]['body']['blocks'][0]['props'])->toMatchArray(['taxonomy_key' => $key])
                ->and($content['locales'][$locale]['body']['blocks'][0]['props'])->not->toHaveKey('taxonomy_slug');
        }

        $blockProps = ContentBlockTranslation::query()->where('content_block_id', $block->id)->firstOrFail()->body['blocks'][0]['props'];
        expect($blockProps)->toMatchArray(['taxonomy_key' => $key])->and($blockProps)->not->toHaveKey('taxonomy_slug');
    });

    // a second run finds nothing left
    $this->artisan('cms:block-category-keys')
        ->expectsOutputToContain('converted 0 block(s)')
        ->assertSuccessful();
});

it('leaves a slug that names no category in its language as it is, and says where it is', function (): void {
    $page = app(Tenancy::class)->enter(1, function (): Entry {
        bckCategory(['vi' => 'tin-tuc']);

        // EN has no `tin-tuc` (a VI body copied to EN)
        return bckPage('tin-tuc', 'tin-tuc');
    });

    $this->artisan('cms:block-category-keys')
        ->expectsOutputToContain('converted 1 block(s)')
        ->expectsOutputToContain('«tin-tuc» (en)')
        ->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($page): void {
        expect(bckBlockProps($page, 'en'))->toMatchArray(['taxonomy_slug' => 'tin-tuc'])
            ->and(bckBlockProps($page, 'en'))->not->toHaveKey('taxonomy_key')
            ->and(bckBlockProps($page, 'vi', 1))->toHaveKey('taxonomy_key');
    });
});

it('leaves a grid whose category has no key yet and says to fill the keys first', function (): void {
    $page = app(Tenancy::class)->enter(1, function (): Entry {
        $cat = bckCategory(['vi' => 'tin-tuc', 'en' => 'news']);
        DB::connection('pgsql_admin')->table('taxonomies')->where('id', $cat->id)->update(['ulid' => null]);

        return bckPage('tin-tuc', 'news');
    });

    $this->artisan('cms:block-category-keys')
        ->expectsOutputToContain('converted 0 block(s)')
        ->expectsOutputToContain('cms:fill-ulids')
        ->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($page): void {
        expect(bckBlockProps($page, 'vi', 1))->toMatchArray(['taxonomy_slug' => 'tin-tuc'])
            ->and(bckBlockProps($page, 'vi', 1))->not->toHaveKey('taxonomy_key');
    });
});

it('converts each site\'s grids with that site\'s own categories', function (): void {
    [$pageA, $keyA] = app(Tenancy::class)->enter(1, fn (): array => [bckPage('tin-tuc', 'news'), bckCategory(['vi' => 'tin-tuc', 'en' => 'news'])->ulid]);
    // site B has a grid with the same slug and no such category: never converted with site A's
    [$pageB, $keyB] = app(Tenancy::class)->enter(2, fn (): array => [bckPage('tin-tuc', 'du-an'), bckCategory(['vi' => 'du-an'])->ulid]);

    $this->artisan('cms:block-category-keys')->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($pageA, $keyA): void {
        expect(bckBlockProps($pageA, 'vi', 1))->toMatchArray(['taxonomy_key' => $keyA]);
    });
    app(Tenancy::class)->enter(2, function () use ($pageB, $keyA, $keyB): void {
        expect(bckBlockProps($pageB, 'vi', 1))->toMatchArray(['taxonomy_slug' => 'tin-tuc'])
            ->and(bckBlockProps($pageB, 'vi', 1))->not->toHaveKey('taxonomy_key')
            // EN of site B names `du-an`, which site B has only in VI: left as it is
            ->and(bckBlockProps($pageB, 'en'))->not->toHaveKey('taxonomy_key')
            ->and($keyB)->not->toBe($keyA);
    });
});
