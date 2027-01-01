<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Storefront\Search\SearchGroup;
use App\Modules\Storefront\Search\SearchHit;
use App\Modules\Storefront\Search\SearchPage;
use App\Modules\Storefront\Search\SearchResult;
use App\Modules\Storefront\Search\SearchText;
use App\Modules\Storefront\Search\SiteSearch;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The storefront search query (SiteSearch): what it finds from the words typed (folded like the word
 * tables, every word, the last as a prefix), in which group and order, only what a visitor may open,
 * only in the page's language and only on the site that asks, with every count bounded.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** A published post (or page) of the current site, in Vietnamese unless told otherwise. */
function searchEntry(string $title, ?string $excerpt = null, array $categories = [], string $type = 'post', array $attributes = [], string $locale = 'vi', string $translationStatus = 'published'): Entry
{
    $entry = Entry::query()->create($attributes + ['type' => $type, 'status' => 'published', 'published_at' => now()->subMinute(), 'meta' => []]);
    $entry->translations()->create(['locale' => $locale, 'title' => $title, 'slug' => 'muc-'.$entry->id, 'status' => $translationStatus, 'excerpt' => $excerpt]);
    if ($categories !== []) {
        $entry->assignCategories($categories);
    }

    return $entry;
}

/** A published product of the current site. */
function searchProduct(string $name, ?string $sku = null, ?string $summary = null, array $categories = [], array $attributes = []): Product
{
    $product = Product::query()->create($attributes + ['status' => 'published', 'sku' => $sku, 'published_at' => now()->subMinute()]);
    $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'sp-'.$product->id, 'summary' => $summary]);
    foreach (array_values($categories) as $position => $id) {
        $product->taxonomies()->attach($id, ['site_id' => $product->site_id, 'position' => $position]);
    }

    return $product;
}

/** A category of the current site, with its ltree path written. */
function searchCategory(string $name, ?int $parent = null, string $vocabulary = 'post_cat', ?string $listTemplate = null): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => $vocabulary, 'parent_id' => $parent, 'position' => 0, 'list_template' => $listTemplate]);
    $category->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => Str::slug($name).'-'.$category->id]);
    app(TaxonomyPaths::class)->refreshBranch($category->id);

    return $category->refresh();
}

/** The search of the current site: group key → the ids found, in order. */
function searchIds(string $typed, string $locale = 'vi'): array
{
    return searchGroups(app(SiteSearch::class)->overview(SearchText::from($typed), $locale));
}

/** @return array<string, list<int>> */
function searchGroups(SearchResult $result): array
{
    $out = [];
    foreach ($result->groups as $group) {
        $out[$group->key] = array_map(static fn (SearchHit $hit): int => $hit->id, $group->hits);
    }

    return $out;
}

it('finds a title whatever accents and case are typed, every word required, the last as a prefix', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $mould = searchEntry('Khuôn mẫu ép nhựa');
        $other = searchEntry('Khuôn dập nguội');

        foreach (['khuon mau', 'Khuôn Mẫu', 'KHUON MAU', 'khuôn mẫ', 'mau khuon'] as $typed) {
            expect(searchIds($typed))->toBe([SiteSearch::OTHER => [$mould->id]], $typed);
        }
        // every word must be there; only the last one may be the start of a word
        expect(searchIds('khuon'))->toBe([SiteSearch::OTHER => [$other->id, $mould->id]])
            ->and(searchIds('khuo mau'))->toBe([])
            ->and(searchIds('khuon go'))->toBe([]);
    });
});

it('finds a product by its code, ranks a title above a short description, and accents typed first', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $bySummary = searchProduct('Bàn kẹp', 'BK-1', 'Dùng cho đồ gá hàn', attributes: ['published_at' => now()->subMinute()]);
        $byTitle = searchProduct('Đồ gá hàn', 'DG-1', null, attributes: ['published_at' => now()->subDays(3)]);
        $plain = searchProduct('Do ga khoan', 'DG-2', null, attributes: ['published_at' => now()->subDays(2)]);

        expect(searchIds('AB270'))->toBe([])
            ->and(searchIds('dg-1'))->toBe([SiteSearch::PRODUCTS => [$byTitle->id]])
            ->and(searchIds('dg1'))->toBe([SiteSearch::PRODUCTS => [$byTitle->id]])
            // no accents typed: title before summary, then newest
            ->and(searchIds('do ga'))->toBe([SiteSearch::PRODUCTS => [$plain->id, $byTitle->id, $bySummary->id]])
            // accents typed: the title that holds them first
            ->and(searchIds('đồ gá'))->toBe([SiteSearch::PRODUCTS => [$byTitle->id, $plain->id, $bySummary->id]]);
    });
});

it('groups by the main category\'s level-1 post category and brings the items of a matched category and its subcategories', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $projects = searchCategory('Dự án', listTemplate: 'grid-project');
        $news = searchCategory('Tin tức');
        $robots = searchCategory('Robot hàn', $projects->id);
        $inSub = searchEntry('Dây chuyền khung xe', null, [$robots->id]);
        $inProjects = searchEntry('Đồ gá hàn robot', null, [$projects->id]);
        $inNews = searchEntry('Tin đồ gá', null, [$news->id]);
        $page = searchEntry('Giới thiệu đồ gá', null, [], 'page');
        $shelf = searchCategory('Đồ gá', vocabulary: 'product_cat');
        $filed = searchProduct('Bàn kẹp', null, null, [$shelf->id]);

        $found = searchIds('do ga');
        expect($found)->toHaveKeys([SiteSearch::PRODUCTS, 'c'.$projects->id, 'c'.$news->id, SiteSearch::OTHER])
            ->and($found[SiteSearch::PRODUCTS])->toBe([$filed->id])
            ->and($found['c'.$projects->id])->toBe([$inProjects->id])
            ->and($found['c'.$news->id])->toBe([$inNews->id])
            ->and($found[SiteSearch::OTHER])->toBe([$page->id]);

        // the category's own words bring its items, those of its subcategories too, below a title match
        $sameWord = searchEntry('Dự án mới', null, [$news->id]);
        $found = searchIds('du an');
        expect($found['c'.$projects->id])->toBe([$inProjects->id, $inSub->id])
            ->and($found['c'.$news->id])->toBe([$sameWord->id]);
    });
});

it('shows only what a visitor may open, in the language of the page', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $shown = searchEntry('Khuôn hiện');
        searchEntry('Khuôn nháp', attributes: ['status' => 'draft']);
        searchEntry('Khuôn hẹn giờ', attributes: ['status' => 'scheduled', 'published_at' => now()->addDay()]);
        searchEntry('Khuôn tương lai', attributes: ['published_at' => now()->addDay()]);
        searchEntry('Khuôn dịch nháp', translationStatus: 'draft');
        searchEntry('Khuôn english', locale: 'en');
        searchEntry('Khuôn thùng rác')->delete();
        $thanks = searchEntry('Khuôn cảm ơn', type: 'page');
        DB::table('forms')->insert(['site_id' => 1, 'ulid' => (string) Str::ulid(), 'key' => 'lien-he', 'name' => json_encode(['vi' => 'Liên hệ']), 'settings' => json_encode(['redirect_entry' => $thanks->ulid]), 'created_at' => now(), 'updated_at' => now()]);
        searchProduct('Khuôn bán', attributes: []);
        searchProduct('Khuôn nháp sp', attributes: ['status' => 'draft']);
        searchProduct('Khuôn xoá sp')->delete();

        $found = searchIds('khuon');
        expect($found[SiteSearch::OTHER])->toBe([$shown->id])
            ->and($found[SiteSearch::PRODUCTS])->toHaveCount(1)
            ->and(searchIds('khuon', 'en'))->toHaveKey(SiteSearch::OTHER)
            ->and(searchIds('khuon', 'en')[SiteSearch::OTHER])->toHaveCount(1)
            ->and(searchIds('khuon', 'en'))->not->toHaveKey(SiteSearch::PRODUCTS);
    });
});

it('sees only its own site, even with the scope off', function (): void {
    $theirs = app(Tenancy::class)->enter(2, fn (): int => searchEntry('Khuôn mẫu bên kia')->id);
    app(Tenancy::class)->enter(1, function () use ($theirs): void {
        $ours = searchEntry('Khuôn mẫu bên này');
        expect(searchIds('khuon mau'))->toBe([SiteSearch::OTHER => [$ours->id]]);

        // RLS alone: the other site's words and items are not readable either
        expect(DB::table('entry_search_words')->where('entry_id', $theirs)->count())->toBe(0)
            ->and(Entry::query()->withoutGlobalScopes()->whereKey($theirs)->count())->toBe(0);
    });
});

it('counts every group, shows three rows of each and continues one group by its cursor', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $ids = [];
        foreach (range(1, 14) as $n) {
            $ids[] = searchEntry("Bản tin số {$n}", attributes: ['published_at' => now()->subMinutes($n)])->id;
        }
        $search = app(SiteSearch::class);
        $first = $search->overview(SearchText::from('ban tin'), 'vi');
        $group = $first->groups[0];
        expect($group)->toBeInstanceOf(SearchGroup::class)
            ->and($group->count)->toBe(14)
            ->and($group->capped)->toBeFalse()
            ->and($group->more)->toBeTrue()
            ->and(array_map(fn (SearchHit $hit): int => $hit->id, $group->hits))->toBe(array_slice($ids, 0, 3));

        $next = $search->more(SearchText::from('ban tin'), 'vi', SiteSearch::OTHER, $group->hits[2]->ulid)->groups[0];
        expect(array_map(fn (SearchHit $hit): int => $hit->id, $next->hits))->toBe(array_slice($ids, 3, 10))
            ->and($next->more)->toBeTrue();
        $last = $search->more(SearchText::from('ban tin'), 'vi', SiteSearch::OTHER, $next->hits[9]->ulid)->groups[0];
        expect(array_map(fn (SearchHit $hit): int => $hit->id, $last->hits))->toBe([$ids[13]])
            ->and($last->more)->toBeFalse()
            // a group key that is not one, or a category of no row, finds nothing
            ->and($search->more(SearchText::from('ban tin'), 'vi', 'c0', null)->groups)->toBe([])
            ->and($search->more(SearchText::from('ban tin'), 'vi', 'x', null)->groups)->toBe([]);
    });
});

it('walks the newest items when even the rarest word is more common than the gather cap', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $rows = [];
        foreach (range(1, SiteSearch::GATHER + 5) as $n) {
            $rows[] = ['site_id' => 1, 'ulid' => (string) Str::ulid(), 'type' => 'post', 'status' => 'published', 'published_at' => now()->subMinutes($n), 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('entries')->insert($chunk);
        }
        $ids = DB::table('entries')->where('site_id', 1)->orderByDesc('published_at')->pluck('id')->all();
        DB::table('entry_translations')->insert(array_map(fn (int $id): array => ['site_id' => 1, 'entry_id' => $id, 'locale' => 'vi', 'title' => 'Tin chung', 'slug' => 'tin-'.$id, 'status' => 'published', 'body' => '{}', 'created_at' => now(), 'updated_at' => now()], $ids));
        DB::table('entry_search_words')->insert(array_merge(...array_map(fn (int $id): array => [
            ['site_id' => 1, 'locale' => 'vi', 'word' => 'tin', 'entry_id' => $id, 'weight' => 1],
            ['site_id' => 1, 'locale' => 'vi', 'word' => 'chung', 'entry_id' => $id, 'weight' => 1],
        ], $ids)));

        $group = app(SiteSearch::class)->overview(SearchText::from('tin chung'), 'vi')->groups[0];
        expect($group->capped)->toBeTrue()
            ->and($group->count)->toBe(min(SiteSearch::GATHER + 5, SiteSearch::EXAMINE))   // the walk counts what it examined: "at least"
            ->and(array_map(fn (SearchHit $hit): int => $hit->id, $group->hits))->toBe(array_slice($ids, 0, 3));
        $next = app(SiteSearch::class)->more(SearchText::from('tin chung'), 'vi', SiteSearch::OTHER, $group->hits[2]->ulid)->groups[0];
        expect(array_map(fn (SearchHit $hit): int => $hit->id, $next->hits))->toBe(array_slice($ids, 3, 10));
    });
});

/**
 * Bulk-insert entries of site 1 (type, status, publish time each), with a published 'vi' title when one is
 * given and the stored words $words for those with a title; returns their ids in the order given.
 *
 * @param  list<array{0: string, 1: string, 2: CarbonInterface, 3: ?string}>  $rows  type, status, publish time, title
 * @param  list<string>  $words
 * @return list<int>
 */
function searchBulkEntries(array $rows, array $words = []): array
{
    $ids = [];
    foreach (array_chunk($rows, 500) as $chunk) {
        foreach ($chunk as [$type, $status, $at, $title]) {
            $ids[] = (int) DB::table('entries')->insertGetId(['site_id' => 1, 'ulid' => (string) Str::ulid(), 'type' => $type, 'status' => $status, 'published_at' => $at, 'meta' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }
    }
    $translations = [];
    $wordRows = [];
    foreach ($rows as $i => [, , , $title]) {
        if ($title === null) {
            continue;
        }
        $translations[] = ['site_id' => 1, 'entry_id' => $ids[$i], 'locale' => 'vi', 'title' => $title, 'slug' => 'muc-'.$ids[$i], 'status' => 'published', 'body' => '{}', 'created_at' => now(), 'updated_at' => now()];
        foreach ($words as $word) {
            $wordRows[] = ['site_id' => 1, 'locale' => 'vi', 'word' => $word, 'entry_id' => $ids[$i], 'weight' => 1];
        }
    }
    foreach (array_chunk($translations, 500) as $chunk) {
        DB::table('entry_translations')->insert($chunk);
    }
    foreach (array_chunk($wordRows, 1000) as $chunk) {
        DB::table('entry_search_words')->insert($chunk);
    }

    return $ids;
}

it('counts each word in the order of the word table’s key, the exact word and the prefix alike', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $post = searchEntry('Khuôn mẫu');
        $product = searchProduct('Khuôn mẫu');
        $sent = [];
        DB::listen(function (QueryExecuted $query) use (&$sent): void {
            $sent[] = $query->sql;
        });

        expect(searchIds('khuon ma'))->toBe([SiteSearch::PRODUCTS => [$product->id], SiteSearch::OTHER => [$post->id]]);

        // one count per word in each table; a plan on a test-sized table says nothing about a big one: check the SQL
        $sql = implode("\n", $sent);
        foreach (['entry_search_words' => 'entry_id', 'product_site_words' => 'product_id'] as $table => $item) {
            expect(substr_count($sql, "from (select 1 from {$table} where"))->toBe(2)
                ->and(preg_match_all("/from \(select 1 from {$table} where [^()]*order by word, {$item} limit \?\) as bounded/", $sql))->toBe(2);
        }
    });
});

it('walks the posts and pages as one stream, so continuing never passes over an item not yet examined', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        // drafts carry the words too: the rarest word is more common than the gather cap, so the newest are walked
        searchBulkEntries(array_fill(0, SiteSearch::GATHER + 1, ['post', 'draft', now()->subYear(), 'Tin chung nháp']), ['tin', 'chung']);
        // the newest EXAMINE posts of the last month: four match (the three newest, one near the end), the rest do not
        $posts = [];
        foreach (range(1, SiteSearch::EXAMINE + 5) as $n) {
            $matches = in_array($n, [1, 2, 3, SiteSearch::EXAMINE - 5], true) || $n > SiteSearch::EXAMINE;
            $posts[] = ['post', 'published', now()->subMinutes(40 * $n), $matches ? "Tin chung số {$n}" : null];
        }
        $postIds = searchBulkEntries($posts, ['tin', 'chung']);
        // older pages that match
        $pageIds = searchBulkEntries(array_map(fn (int $n): array => ['page', 'published', now()->subDays(100 + $n), "Tin chung trang {$n}"], range(1, 12)), ['tin', 'chung']);
        $matching = [...array_values(array_filter($postIds, fn (int $id, int $i): bool => $posts[$i][3] !== null, ARRAY_FILTER_USE_BOTH)), ...$pageIds];

        $search = app(SiteSearch::class);
        $q = SearchText::from('tin chung');
        $first = $search->overview($q, 'vi')->groups[0];
        $shown = array_map(fn (SearchHit $hit): int => $hit->id, $first->hits);
        // "Xem thêm" goes on from the cursor the group gives, else from its last row shown
        $onward = fn (SearchGroup $group): ?string => $group->more ? ($group->cursor ?? $group->hits[count($group->hits) - 1]->ulid) : null;
        $cursor = $onward($first);
        $pages = 0;
        for (; $cursor !== null && $pages < 10; $pages++) {
            $next = $search->more($q, 'vi', SiteSearch::OTHER, $cursor)->groups[0] ?? null;
            $shown = [...$shown, ...array_map(fn (SearchHit $hit): int => $hit->id, $next === null ? [] : $next->hits)];
            $cursor = $next === null ? null : $onward($next);
        }

        expect($first->capped)->toBeTrue()
            ->and(array_slice($shown, 0, 3))->toBe(array_slice($postIds, 0, 3))
            // every matching item is reached, newest first, exactly once: a window holding few matches
            // (the second one: four) still goes on to the older posts and the pages, and the end says so
            ->and($shown)->toBe($matching)
            ->and($cursor)->toBeNull()
            ->and($pages)->toBe(3);
    });
});

it('goes on past a full window that held none of a group\'s items, and the page still offers its next one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        searchBulkEntries(array_fill(0, SiteSearch::GATHER + 1, ['post', 'draft', now()->subYear(), 'Tin chung nháp']), ['tin', 'chung']);
        // the three newest match, then two windows' worth that do not (no title in the language), then two that do
        $posts = [];
        foreach (range(1, 2 * SiteSearch::EXAMINE + 5) as $n) {
            $posts[] = ['post', 'published', now()->subMinutes(10 * $n), $n <= 3 || $n > 2 * SiteSearch::EXAMINE + 3 ? "Tin chung số {$n}" : null];
        }
        $ids = searchBulkEntries($posts, ['tin', 'chung']);

        $search = app(SiteSearch::class);
        $q = SearchText::from('tin chung');
        $first = $search->overview($q, 'vi')->groups[0];
        $second = $search->more($q, 'vi', SiteSearch::OTHER, $first->cursor)->groups[0];
        $page = app(SearchPage::class)->build($q, 'vi', '/tim-kiem', SiteSearch::OTHER, $first->cursor);
        $third = $search->more($q, 'vi', SiteSearch::OTHER, $second->cursor)->groups[0];

        expect(array_map(fn (SearchHit $hit): int => $hit->id, $first->hits))->toBe(array_slice($ids, 0, 3))
            // every match of the first window shown, but the window was full: go on from its last item
            ->and($first->more)->toBeTrue()
            ->and($first->cursor)->toBe(DB::table('entries')->where('id', $ids[SiteSearch::EXAMINE - 1])->value('ulid'))
            ->and($second->hits)->toBe([])
            ->and($second->more)->toBeTrue()
            ->and($second->cursor)->toBe(DB::table('entries')->where('id', $ids[2 * SiteSearch::EXAMINE - 1])->value('ulid'))
            ->and($page['groups'][0]['rows'])->toBe([])
            ->and($page['groups'][0]['more']['url'] ?? '')->toContain('sau='.$second->cursor)
            ->and(array_map(fn (SearchHit $hit): int => $hit->id, $third->hits))->toBe(array_slice($ids, -2))
            ->and($third->more)->toBeFalse();
    });
});

it('gathers the same rows of a big matched category on every page, so two pages never repeat or skip one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $robots = searchCategory('Robot hàn');
        $ids = searchBulkEntries(array_map(fn (int $n): array => ['post', 'published', now()->subDays(3000)->addMinutes($n), "Bài số {$n}"], range(1, SiteSearch::GATHER + 5)));
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table('entry_taxonomies')->insert(array_map(fn (int $id): array => ['site_id' => 1, 'entry_id' => $id, 'taxonomy_id' => $robots->id, 'position' => 0, 'created_at' => now(), 'updated_at' => now()], $chunk));
        }
        $newest = array_reverse($ids);

        $search = app(SiteSearch::class);
        $q = SearchText::from('robot han');
        $first = $search->overview($q, 'vi')->groups[0];
        $next = $search->more($q, 'vi', 'c'.$robots->id, $first->hits[2]->ulid)->groups[0];

        expect($first->key)->toBe('c'.$robots->id)
            ->and(array_map(fn (SearchHit $hit): int => $hit->id, $first->hits))->toBe(array_slice($newest, 0, 3))
            ->and(array_map(fn (SearchHit $hit): int => $hit->id, $next->hits))->toBe(array_slice($newest, 3, SiteSearch::PAGE));
    });
});

it('searches at most eight words and nothing shorter than two characters', function (): void {
    $eight = SearchText::from('một hai ba bốn năm sáu bảy tám chín mười');
    expect($eight->words)->toBe(['mot', 'hai', 'ba', 'bon', 'nam', 'sau', 'bay', 'tam'])
        ->and($eight->accented)->toBe(['một', 'bốn', 'năm', 'sáu', 'bảy', 'tám'])
        ->and(SearchText::from('a')->searchable())->toBeFalse()
        ->and(SearchText::from('  ')->searchable())->toBeFalse()
        ->and(SearchText::from('%%')->searchable())->toBeFalse()
        ->and(SearchText::from(['x'])->searchable())->toBeFalse()
        ->and(SearchText::from(str_repeat('a', 150))->text)->toHaveLength(SearchText::MAX_LENGTH)
        ->and(SearchText::from('ab')->words)->toBe(['ab']);

    app(Tenancy::class)->enter(1, function (): void {
        searchEntry('A');
        expect(app(SiteSearch::class)->overview(SearchText::from('a'), 'vi')->groups)->toBe([])
            ->and(countQueries(fn () => app(SiteSearch::class)->overview(SearchText::from('a'), 'vi')))->toBe(0);
    });
});

/** The products found within a category: [ids in order, count, capped, more]; null when there is no group. */
function searchWithin(string $typed, int $category, ?string $after = null, bool $next = false): ?array
{
    $search = app(SiteSearch::class);
    $q = SearchText::from($typed);
    $result = $next ? $search->more($q, 'vi', SiteSearch::PRODUCTS, $after, $category) : $search->overview($q, 'vi', $category);
    expect(array_diff(array_column($result->groups, 'key'), [SiteSearch::PRODUCTS]))->toBe([]);
    $group = $result->groups[0] ?? null;

    return $group === null ? null : [array_map(static fn (SearchHit $hit): int => $hit->id, $group->hits), $group->count, $group->capped, $group->more, $group->cursor ?? array_last($group->hits)?->ulid];
}

/**
 * $count published products of site 1, one minute apart, the newest $minutes minutes old, each with the words
 * $words and filed under every one of $categories; their ids newest first.
 *
 * @param  list<string>  $words
 * @param  list<int>  $categories
 * @return list<int>
 */
function searchBulkProducts(int $count, int $minutes, array $words, array $categories): array
{
    $ids = array_map(intval(...), array_column(DB::select(
        "insert into products (site_id, ulid, status, published_at, meta, created_at, updated_at)
         select 1, upper(substr(md5(random()::text || n), 1, 26)), 'published', now() - (? + n) * interval '1 minute', '{}', now(), now() from generate_series(1, ?) n returning id",
        [$minutes - 1, $count],
    ), 'id'));
    $list = '{'.implode(',', $ids).'}';
    if ($words !== []) {
        DB::statement("insert into product_translations (site_id, product_id, locale, name, slug, created_at, updated_at) select 1, i, 'vi', 'Hàng', 'hang-' || i, now(), now() from unnest(?::bigint[]) i", [$list]);
        DB::statement("insert into product_site_words (site_id, locale, word, product_id, weight) select 1, 'vi', w, i, 1 from unnest(?::bigint[]) i cross join unnest(?::text[]) w", [$list, '{'.implode(',', $words).'}']);
    }
    if ($categories !== []) {
        DB::statement('insert into product_taxonomies (site_id, product_id, taxonomy_id, position, created_at, updated_at) select 1, i, c.id, c.n - 1, now(), now() from unnest(?::bigint[]) i cross join unnest(?::bigint[]) with ordinality c(id, n)', [$list, '{'.implode(',', $categories).'}']);
    }

    return DB::table('products')->whereIn('id', $ids)->orderByDesc('published_at')->pluck('id')->map(intval(...))->all();
}

/** As autovacuum does soon after many rows came in: without it the planner knows nothing of them. Only committed rows are counted. */
function searchAnalyzeProducts(): void
{
    DB::connection('pgsql_admin')->statement('analyze products, product_translations, product_site_words, product_taxonomies, taxonomies');
}

it('keeps a search within a product group to its products and its sub-groups\' products, whatever else matches', function (): void {
    $theirs = app(Tenancy::class)->enter(2, function (): int {
        $group = searchCategory('Khuôn', vocabulary: 'product_cat');
        searchProduct('Khuôn bên kia', null, null, [$group->id]);

        return $group->id;
    });
    app(Tenancy::class)->enter(1, function () use ($theirs): void {
        $root = searchCategory('Sản phẩm', vocabulary: 'product_cat');
        $moulds = searchCategory('Dụng cụ', $root->id, 'product_cat');
        $deep = searchCategory('Dụng cụ nhỏ', $moulds->id, 'product_cat');
        $jigs = searchCategory('Đồ gá', $root->id, 'product_cat');
        $own = searchProduct('Khuôn ép', null, null, [$moulds->id], ['published_at' => now()->subMinutes(1)]);
        $below = searchProduct('Khuôn dập', null, null, [$deep->id], ['published_at' => now()->subMinutes(2)]);
        $also = searchProduct('Khuôn hàn', null, null, [$jigs->id, $deep->id], ['published_at' => now()->subMinutes(3)]);
        $other = searchProduct('Khuôn khoan', null, null, [$jigs->id], ['published_at' => now()->subMinutes(4)]);
        searchProduct('Khuôn lẻ');
        searchProduct('Khuôn nháp', null, null, [$moulds->id], ['status' => 'draft']);
        searchProduct('Khuôn hẹn giờ', null, null, [$moulds->id], ['published_at' => now()->addDay()]);
        searchEntry('Khuôn trong tin');

        expect(searchWithin('khuon', $moulds->id))->toBe([[$own->id, $below->id, $also->id], 3, false, false, $also->ulid])
            ->and(searchWithin('khuon', $deep->id)[0])->toBe([$below->id, $also->id])
            ->and(searchWithin('khuon', $jigs->id)[0])->toBe([$also->id, $other->id])
            ->and(searchWithin('khuon', $root->id)[1])->toBe(4)
            ->and(searchWithin('khoan', $moulds->id))->toBeNull()
            // a category matched by its own words brings only what is in the group too
            ->and(searchWithin('do ga', $moulds->id)[0])->toBe([$also->id])
            ->and(searchWithin('do ga', $jigs->id)[1])->toBe(2)
            // another website's category holds nothing here
            ->and(searchWithin('khuon', $theirs))->toBeNull();
    });
});

it('ranks a small group\'s own products when every word is common, with an exact count', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $group = searchCategory('Kệ', vocabulary: 'product_cat');
        $inside = searchBulkProducts(14, 5000, ['hang', 'chung'], [$group->id]);
        searchBulkProducts(SiteSearch::GATHER + 5, 1, ['hang', 'chung'], []);

        [$ids, $count, $capped, $more, $after] = searchWithin('hang chung', $group->id);
        expect([$ids, $count, $capped, $more])->toBe([array_slice($inside, 0, 3), 14, false, true]);
        [$ids, , , $more, $after] = searchWithin('hang chung', $group->id, $after, true);
        expect([$ids, $more])->toBe([array_slice($inside, 3, 10), true]);
        expect(array_slice(searchWithin('hang chung', $group->id, $after, true), 0, 4))->toBe([[$inside[13]], 14, false, false]);
    });
});

it('walks a large group\'s own products, past a window that held no match, and says nothing was found only at its end', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $group = searchCategory('Kệ', vocabulary: 'product_cat');
        searchBulkProducts(SiteSearch::GATHER + 5, 1, ['rong', 'le'], []);
        searchBulkProducts(SiteSearch::EXAMINE, 2000, ['hang'], [$group->id]);
        $oldest = searchBulkProducts(5, 9000, ['hang', 'rong'], [$group->id]);

        // the group's newest window holds none of the word's products, the next one does
        [$ids, $count, $capped, $more, $after] = searchWithin('rong', $group->id);
        expect([$ids, $count, $capped, $more])->toBe([array_slice($oldest, 0, 3), 5, true, true])
            ->and(array_slice(searchWithin('rong', $group->id, $after, true), 0, 4))->toBe([array_slice($oldest, 3), 2, true, false])
            // read to the end: none of the group's has the word
            ->and(searchWithin('le', $group->id))->toBeNull();
    });
});

it('looks for a very large group\'s products among the site\'s newest, a bounded number per window, and passes none over', function (): void {
    [$root, $between, $inside] = app(Tenancy::class)->enter(1, function (): array {
        // a product filed under many of the group's categories counts once for each: a few products make it large
        $root = searchCategory('Kệ', vocabulary: 'product_cat');
        $shelves = array_map(fn (int $n): int => searchCategory('Ngăn '.$n, $root->id, 'product_cat')->id, range(1, 20));
        $between = searchBulkProducts(2, 1, ['hang'], $shelves);
        searchBulkProducts(SiteSearch::GROUP_READ, 10, [], []);

        return [$root, $between, [...$between, ...searchBulkProducts(SiteSearch::GATHER + 5, 30000, ['hang'], $shelves)]];
    });
    searchAnalyzeProducts();

    app(Tenancy::class)->enter(1, function () use ($root, $between, $inside): void {
        // two in the first window, then one of other products alone is passed
        [$ids, $count, $capped, $more, $after] = searchWithin('hang', $root->id);
        expect([$ids, $count, $capped, $more])->toBe([$between, 2, true, true]);
        $sent = countQueries(function () use ($root, $after, $inside): void {
            [$ids, , , $more] = searchWithin('hang', $root->id, $after, true);
            expect([$ids, $more])->toBe([array_slice($inside, 2, 10), true]);
        });
        expect($sent)->toBeLessThanOrEqual(5);

        $near = (string) DB::table('products')->where('id', $inside[SiteSearch::GATHER])->value('ulid');
        expect(array_slice(searchWithin('hang', $root->id, $near, true), 0, 4))->toBe([array_slice($inside, SiteSearch::GATHER + 1), 6, true, false]);
    });
});

/** Give these products of site 1 one more stored word. */
function searchGiveWord(array $ids, string $word): void
{
    DB::statement("insert into product_site_words (site_id, locale, word, product_id, weight) select 1, 'vi', ?, i, 1 from unnest(?::bigint[]) i", [$word, '{'.implode(',', $ids).'}']);
}

/** File these products of site 1 under one more category. */
function searchFileUnder(array $ids, int $category): void
{
    DB::statement('insert into product_taxonomies (site_id, product_id, taxonomy_id, position, created_at, updated_at) select 1, i, ?, 9, now(), now() from unnest(?::bigint[]) i', [$category, '{'.implode(',', $ids).'}']);
}

/**
 * Everything a search within a category lists, "Xem thêm" followed to its end.
 *
 * @return array{ids: list<int>, count: int|null, capped: bool|null, pages: int}
 */
function searchWithinToTheEnd(string $typed, int $category): array
{
    $page = searchWithin($typed, $category);
    $found = ['ids' => $page[0] ?? [], 'count' => $page[1] ?? null, 'capped' => $page[2] ?? null, 'pages' => 1];
    while (($page[3] ?? false) && $found['pages'] < 12) {
        $page = searchWithin($typed, $category, $page[4], true);
        $found['ids'] = [...$found['ids'], ...($page[0] ?? [])];
        $found['pages']++;
    }

    return $found;
}

it('finds a big group\'s products by every road, each once and in order, and none a visitor may not see', function (int $filings): void {
    $all = SiteSearch::EXAMINE * SiteSearch::GROUP_WINDOWS;
    [$group, $few, $newer, $older] = app(Tenancy::class)->enter(1, function () use ($filings, $all): array {
        // the website keeps products that are out of stock off its lists
        foreach (['mode' => ['value' => 'commerce'], 'display' => ['out_of_stock' => 'hide']] as $key => $value) {
            SiteSetting::query()->create(['group_name' => 'catalog', 'key' => $key, 'value' => $value]);
        }
        $group = searchCategory('Kệ', vocabulary: 'product_cat');
        $shelves = array_map(fn (int $n): int => searchCategory('Ngăn '.$n, $group->id, 'product_cat')->id, range(1, $filings));
        $jigs = searchCategory('Đồ gá', vocabulary: 'product_cat')->id;
        $jigsInGroup = searchCategory('Đồ gá con', $group->id, 'product_cat')->id;
        $few = searchCategory('Lẻ', vocabulary: 'product_cat')->id;

        // newest first: one sold out (and three more nobody may see), as many as one page examines, other groups' products, twelve more
        $hidden = searchBulkProducts(4, 1, ['hang', 'rong', 'thua', 'hiem'], $shelves);
        DB::table('products')->where('id', $hidden[0])->update(['status' => 'draft']);
        DB::table('products')->where('id', $hidden[1])->update(['deleted_at' => now()]);
        DB::table('products')->where('id', $hidden[2])->update(['published_at' => now()->addDay()]);
        DB::table('products')->where('id', $hidden[3])->update(['stock' => 0]);
        $newer = searchBulkProducts($all, 100, ['hang'], $shelves);
        // four published at one moment, two on each side of the first window's end: the larger id comes first
        DB::table('products')->whereIn('id', array_slice($newer, 997, 4))->update(['published_at' => DB::table('products')->where('id', $newer[997])->value('published_at')]);
        $newer = DB::table('products')->whereIn('id', $newer)->orderByDesc('published_at')->orderByDesc('id')->pluck('id')->map(intval(...))->all();
        $others = searchBulkProducts(SiteSearch::GATHER + 5, $all + 200, ['hang', 'rong', 'thua', 'ngoai'], [$jigs]);
        $older = searchBulkProducts(12, $all + 5000, ['hang', 'rong', 'thua'], $shelves);

        $pick = fn (int ...$places): array => array_map(fn (int $place): int => $newer[$place], $places);
        searchGiveWord($pick(0, 998, 999, 2500, $all - 1), 'thua');
        searchGiveWord([...$pick(5, 3000), $others[0], $others[1]], 'hiem');
        searchFileUnder([...$pick(7, 4500), ...$hidden], $jigs);
        searchFileUnder([...$pick(20), ...$hidden], $jigsInGroup);
        searchFileUnder([...$pick(5, 3000), ...$hidden], $few);

        $filed = DB::table('product_taxonomies')->whereIn('taxonomy_id', [...$shelves, $jigsInGroup])->count();
        expect($filed > SiteSearch::GROUP_READ)->toBe($filings > 1);

        return [$group, $few, $newer, $older];
    });
    searchAnalyzeProducts();

    app(Tenancy::class)->enter(1, function () use ($filings, $all, $group, $few, $newer, $older): void {
        $pick = fn (int ...$places): array => array_map(fn (int $place): int => $newer[$place], $places);

        expect([
            'a few products: themselves' => searchWithinToTheEnd('hang', $few),
            'a rare word: its products' => searchWithinToTheEnd('hiem', $group->id),
            'a category\'s name: its products, from outside the group and inside' => searchWithinToTheEnd('do ga', $group->id),
            'a common word: the newest walked, a window at a time' => searchWithinToTheEnd('thua', $group->id),
            'none in all a page examines: goes on from there' => searchWithinToTheEnd('rong', $group->id),
        ])->toBe([
            'a few products: themselves' => ['ids' => $pick(5, 3000), 'count' => 2, 'capped' => false, 'pages' => 1],
            'a rare word: its products' => ['ids' => $pick(5, 3000), 'count' => 2, 'capped' => false, 'pages' => 1],
            'a category\'s name: its products, from outside the group and inside' => ['ids' => $pick(7, 20, 4500), 'count' => 3, 'capped' => false, 'pages' => 1],
            'a common word: the newest walked, a window at a time' => ['ids' => [...$pick(0, 998, 999, 2500, $all - 1), ...$older], 'count' => 2, 'capped' => true, 'pages' => 5],
            'none in all a page examines: goes on from there' => ['ids' => $older, 'count' => 0, 'capped' => true, 'pages' => 3],
        ]);

        // the page with no row: the first window, then one further pass over all the rest it may examine (the sold-out one took a place)
        $page = null;
        $sent = countQueries(function () use ($group, &$page): void {
            $page = searchWithin('rong', $group->id);
        });
        expect($page)->toBe([[], 0, true, true, DB::table('products')->where('id', $newer[$all - 2])->value('ulid')])
            ->and($sent)->toBe($filings > 1 ? 4 : 5);   // the words, the group, its newest products when it is read itself, the two passes

        // a further pass that read to the group's end, more than one window but less than it may: nothing follows
        $from = (string) DB::table('products')->where('id', $newer[1000])->value('ulid');
        expect(searchWithin('ngoai', $group->id, $from, true))->toBeNull();
    });
})->with(['read itself' => 1, 'looked for among the site\'s newest' => 5]);

it('walks a very large group when a matched category is too large to be asked whole, rather than say nothing was found', function (): void {
    [$group, $both] = app(Tenancy::class)->enter(1, function (): array {
        $make = function (string $name): array {
            $root = searchCategory($name, vocabulary: 'product_cat');

            return [$root->id, array_map(fn (int $n): int => searchCategory('Ngăn '.$n, $root->id, 'product_cat')->id, range(1, 20))];
        };
        [$group, $shelves] = $make('Kệ');
        [, $jigs] = $make('Đồ gá');
        $each = intdiv(SiteSearch::GROUP_READ, 20) + 5;
        // the only product in both was made first, and published before every other
        $both = searchBulkProducts(1, 90000, ['hang'], [$shelves[0], $jigs[0]]);
        searchBulkProducts($each, 60000, ['hang'], $shelves);
        searchBulkProducts($each, 50000, ['hang'], $jigs);

        return [$group, $both];
    });
    searchAnalyzeProducts();

    app(Tenancy::class)->enter(1, fn () => expect(array_slice(searchWithin('do ga', $group) ?? [], 0, 4))->toBe([$both, 1, true, false]));
});
