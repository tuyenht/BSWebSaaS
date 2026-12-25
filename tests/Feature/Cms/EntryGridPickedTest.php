<?php

use App\Modules\Admin\Support\Builder\ListCount;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Queries\PublishChecklist;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Theme\Components\ListDisplay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/*
 * «Danh sách bài viết» with posts picked by hand (`source: picked`, `entry_keys`) or a category list that
 * skips its first posts (`offset`).
 */

beforeEach(function (): void {
    seedTenancy();
    app()->setLocale('vi');
});

function egpCategory(string $slug, ?Taxonomy $parent = null, int $position = 0): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $parent?->id, 'position' => $position]);
    $category->translations()->create(['locale' => 'vi', 'name' => Str::headline($slug), 'slug' => $slug]);

    return $category->refresh();
}

/** Post $n is published on day $n of March: a higher number is newer. */
function egpPost(int $n, array $categories = [], string $status = 'published'): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'published_at' => sprintf('2026-03-%02d 08:00:00', $n), 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => "Bài {$n}", 'slug' => "egp-{$n}-".Str::lower(Str::random(5)), 'status' => 'published', 'body' => ['blocks' => []]]);
    if ($categories !== []) {
        $entry->assignCategories(array_map(static fn (Taxonomy $category): int => $category->id, $categories));
    }
    app(RouteSync::class)->sync($entry, 'vi', "egp-{$n}-".Str::lower(Str::random(5)));

    return $entry->fresh();
}

/** @param  array<string, mixed>  $props */
function egpData(array $props): array
{
    return app(EntryGridComponent::class)->data($props + ['locale' => 'vi']);
}

/** @return list<string> */
function egpTitles(array $props): array
{
    return array_column(egpData($props)['items'], 'title');
}

/** @return list<string> the statements the read of the block ran */
function egpQueries(array $props): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    egpData($props);
    $log = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $log;
}

it('draws a block without the new keys as before, with the same reads', function (string $variant): void {
    app(Tenancy::class)->enter(1, function () use ($variant): void {
        $category = egpCategory('tin');
        foreach ([1, 2, 3] as $n) {
            egpPost($n, [$category]);
        }
        $old = ['taxonomy_key' => $category->ulid, 'limit' => 2, 'variant' => $variant];
        $new = $old + ['source' => 'category', 'offset' => 0, 'entry_keys' => []];

        // the first draw of a request also reads what is then kept for the rest of it
        egpData($old);
        $bare = egpQueries($old);
        expect(egpQueries($new))->toBe($bare)
            ->and(implode("\n", $bare))->not->toContain(' offset ')
            ->and(egpData($new)['items'])->toBe(egpData($old)['items']);
    });
})->with(['list', 'news-cards', 'zigzag', 'job']);

it('draws the picked posts in their order in every look, without what is gone', function (string $variant): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => (string) egpPost(9)->ulid);
    app(Tenancy::class)->enter(1, function () use ($variant, $foreign): void {
        $category = egpCategory('tin');
        $one = egpPost(1, [$category]);
        $two = egpPost(2);
        $three = egpPost(3, [$category]);
        $draft = egpPost(4, [$category], 'draft');
        $gone = egpPost(5);
        $gone->delete();
        $keys = [$one->ulid, $foreign, $three->ulid, $draft->ulid, 'not-a-key', $gone->ulid, strtolower($one->ulid), $two->ulid];

        expect(egpTitles(['source' => 'picked', 'entry_keys' => $keys, 'variant' => $variant, 'limit' => 1, 'offset' => 2, 'taxonomy_key' => $category->ulid]))
            ->toBe(['Bài 1', 'Bài 3', 'Bài 2']);
    });
})->with(['list', 'icon-cards', 'project-cards', 'news-cards', 'zigzag', 'job']);

it('drops a post of a section the website\'s plan hides', function (): void {
    [$keys, $hidden] = app(Tenancy::class)->enter(1, function (): array {
        $documents = egpCategory('van-ban');
        ContentSection::query()->create(['key' => 'legal_documents', 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $documents->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

        return [[egpPost(1)->ulid, egpPost(2, [$documents])->ulid], $documents->ulid];
    });
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'egp-'.uniqid(), 'name' => 'Gói', 'is_active' => true, 'is_free' => false, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'sections.legal_documents', 'value' => 'false']);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
    app()->forgetScopedInstances();

    app(Tenancy::class)->enter(1, function () use ($keys, $hidden): void {
        expect(egpTitles(['source' => 'picked', 'entry_keys' => $keys]))->toBe(['Bài 1'])
            ->and(egpTitles(['taxonomy_key' => $hidden]))->toBe([]);
    });
});

it('reads at most twelve keys, and nothing for an empty list', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $keys = [];
        foreach (range(1, 13) as $n) {
            $keys[] = egpPost($n)->ulid;
        }

        expect(egpTitles(['source' => 'picked', 'entry_keys' => $keys]))->toHaveCount(12)->not->toContain('Bài 13')
            ->and(egpTitles(['source' => 'picked']))->toBe([])
            ->and(egpQueries(['source' => 'picked', 'entry_keys' => []]))->toBe([]);
    });
});

it('costs a picked list no more reads than a category list, however long it is', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = egpCategory('tin');
        $keys = [];
        foreach (range(1, 6) as $n) {
            $keys[] = egpPost($n, [$category])->ulid;
        }
        egpData(['taxonomy_key' => $category->ulid]);
        $listed = count(egpQueries(['taxonomy_key' => $category->ulid, 'variant' => 'news-cards']));

        expect(count(egpQueries(['source' => 'picked', 'entry_keys' => $keys, 'variant' => 'news-cards'])))->toBeLessThanOrEqual($listed)
            ->and(count(egpQueries(['source' => 'picked', 'entry_keys' => $keys, 'variant' => 'news-cards'])))
            ->toBe(count(egpQueries(['source' => 'picked', 'entry_keys' => [$keys[0]], 'variant' => 'news-cards'])));
    });
});

it('draws no tabs for a picked list and counts the list itself', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $parent = egpCategory('tin');
        $a = egpCategory('a', $parent, 0);
        $b = egpCategory('b', $parent, 1);
        $keys = [egpPost(1, [$a])->ulid, egpPost(2, [$b])->ulid, egpPost(3, [$b])->ulid];
        $props = ['source' => 'picked', 'entry_keys' => $keys, 'taxonomy_key' => $parent->ulid, 'variant' => 'news-cards', 'tabs' => 'auto', 'layout' => 'grid', 'limit' => 1];

        $data = egpData($props);
        expect($data)->not->toHaveKey('tabs')
            ->and($data['items'])->toHaveCount(3)
            ->and($data['display']['view_all'])->toBeFalse()
            ->and(app(EntryGridComponent::class)->drawsTabs($props, 'vi'))->toBeFalse()
            ->and(app(EntryGridComponent::class)->listCategory($props, 'vi'))->toBeNull()
            ->and(app(EntryGridComponent::class)->countPicked($keys, 'vi'))->toBe(3)
            ->and(ListDisplay::most('entry_grid', $props))->toBe(3);
    });
});

it('draws a picked post only in a language it has a published version in', function (string $variant): void {
    app(Tenancy::class)->enter(1, function () use ($variant): void {
        $none = egpPost(1);
        $draft = egpPost(2);
        $draft->translations()->create(['locale' => 'en', 'title' => 'Draft words', 'slug' => 'draft-words', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $both = egpPost(3);
        $both->translations()->create(['locale' => 'en', 'title' => 'Live words', 'slug' => 'live-words', 'status' => 'published', 'body' => ['blocks' => []]]);
        $keys = [$none->ulid, $draft->ulid, $both->ulid];
        $props = ['source' => 'picked', 'entry_keys' => $keys, 'variant' => $variant];

        expect(array_column(egpData(['locale' => 'en'] + $props)['items'], 'title'))->toBe(['Live words'])
            ->and(egpTitles($props))->toBe(['Bài 1', 'Bài 2', 'Bài 3'])
            ->and(app(EntryGridComponent::class)->countPicked($keys, 'en'))->toBe(1)
            ->and(app(EntryGridComponent::class)->countPicked($keys, 'vi'))->toBe(3);
    });
})->with(['list', 'news-cards', 'job']);

it('drops a picked post of the legal documents section while the website may not use it', function (): void {
    [$keys] = app(Tenancy::class)->enter(1, function (): array {
        $documents = egpCategory('van-ban');
        ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $documents->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

        return [[egpPost(1)->ulid, egpPost(2, [$documents])->ulid]];
    });
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => 'false', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'],
        ['value', 'updated_at'],
    );
    app()->forgetScopedInstances();

    app(Tenancy::class)->enter(1, function () use ($keys): void {
        expect(egpTitles(['source' => 'picked', 'entry_keys' => $keys]))->toBe(['Bài 1']);
    });
});

it('counts on the job line only the posts after those skipped', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = egpCategory('tin');
        foreach (range(1, 6) as $n) {
            egpPost($n, [$category]);
        }
        $props = ['taxonomy_key' => $category->ulid, 'variant' => 'job', 'count_label' => '{n} vị trí', 'limit' => 10];

        expect(egpData($props)['jobs']['count'])->toBe('6 vị trí')
            ->and(egpData($props + ['offset' => 2])['jobs']['count'])->toBe('4 vị trí')
            ->and(egpData($props + ['offset' => 20])['jobs']['count'])->toBe('');
    });
});

it('warns, without stopping publishing, about a hand-picked list that draws nothing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $live = egpPost(1)->ulid;
        $draft = egpPost(2, [], 'draft')->ulid;
        $blocks = [
            ['type' => 'entry_grid', 'props' => ['source' => 'picked', 'entry_keys' => [$draft]]],
            ['type' => 'entry_grid', 'props' => ['source' => 'picked', 'entry_keys' => [$live]]],
            ['type' => 'product_grid', 'props' => ['source' => 'picked']],
        ];
        $items = app(PublishChecklist::class)->check(['vi' => $blocks]);
        $of = static fn (string $key): array => array_column(array_filter($items, static fn (array $item): bool => str_contains($item['text'], Str::after(__($key, ['block' => '|']), '|'))), 'index');

        expect($of('entries.pf.picked_posts_empty'))->toBe([0])
            ->and($of('entries.pf.picked_products_empty'))->toBe([2])
            ->and(app(PublishChecklist::class)->errors(['vi' => $blocks]))->toBe([]);
    });
});

it('skips the first posts of the category, and offers view all only when more follow', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = egpCategory('tin');
        foreach (range(1, 6) as $n) {
            egpPost($n, [$category]);
        }
        $props = ['taxonomy_key' => $category->ulid, 'limit' => 2, 'variant' => 'news-cards', 'layout' => 'grid'];

        expect(egpTitles($props + ['offset' => 2]))->toBe(['Bài 4', 'Bài 3'])
            ->and(egpData($props + ['offset' => 2])['display']['view_all'])->toBeTrue()
            ->and(egpData($props + ['offset' => 4])['display']['view_all'])->toBeFalse()
            ->and(egpTitles($props + ['offset' => '5']))->toBe(['Bài 1'])
            ->and(egpTitles($props + ['offset' => 20]))->toBe([])
            ->and(egpTitles(['offset' => 1, 'variant' => 'job'] + $props))->toBe(['Bài 5', 'Bài 4'])
            ->and(app(EntryGridComponent::class)->countIn($category->id, 'vi', 6, 4))->toBe(2);
    });
});

it('skips the first posts of each tab, and gives no tab to a sub-category with none left', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $parent = egpCategory('tin');
        $a = egpCategory('a', $parent, 0);
        $b = egpCategory('b', $parent, 1);
        $c = egpCategory('c', $parent, 2);
        foreach ([[1, $a], [2, $a], [3, $b], [4, $b], [5, $c]] as [$n, $in]) {
            egpPost($n, [$in, $parent]);
        }
        $data = egpData(['taxonomy_key' => $parent->ulid, 'variant' => 'news-cards', 'tabs' => 'auto', 'offset' => 1]);

        expect(array_column($data['tabs'], 'name'))->toBe(['A', 'B'])
            ->and(array_column($data['tabs'][0]['items'], 'title'))->toBe(['Bài 1'])
            ->and(array_column($data['tabs'][1]['items'], 'title'))->toBe(['Bài 3']);
    });
});

it('refuses a key that is none, a thirteenth key and too many posts skipped', function (array $props, bool $passes): void {
    app(Tenancy::class)->enter(1, function () use ($props, $passes): void {
        $blocks = [['type' => 'entry_grid', 'props' => $props]];

        expect(Validator::make(['blocks' => $blocks], ['blocks' => [app(ValidPageJson::class)]])->passes())->toBe($passes);
    });
})->with([
    'twelve keys and twenty skipped' => [['source' => 'picked', 'entry_keys' => array_fill(0, 12, '01HZX3Q9K7M2N4P6R8S0T2V4W6'), 'offset' => 20], true],
    'thirteen keys' => [['source' => 'picked', 'entry_keys' => array_fill(0, 13, '01HZX3Q9K7M2N4P6R8S0T2V4W6')], false],
    'not a key' => [['source' => 'picked', 'entry_keys' => ['12']], false],
    'twenty one skipped' => [['offset' => 21], false],
    'a negative skip' => [['offset' => -1], false],
    'a source that is none' => [['source' => 'latest'], false],
]);

it('keeps the picked keys and the skip when the layout is copied to another language', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = egpCategory('tin');
        $props = ['source' => 'picked', 'entry_keys' => [egpPost(1)->ulid], 'taxonomy_key' => $category->ulid, 'offset' => 3];
        $out = app(BlockLayoutTranslation::class)->build(['blocks' => [['type' => 'entry_grid', 'props' => $props]]], 'vi', 'en');

        expect($out['body']['blocks'][0]['props'])->toBe($props)
            ->and($out['report']['catMiss'] ?? [])->toBe([]);
    });
});

it('asks a picked block for no category before publishing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $gone = static fn (array $props): bool => collect(app(PublishChecklist::class)->check(['vi' => [['type' => 'entry_grid', 'props' => $props]]]))
            ->contains(fn (array $item): bool => $item['level'] === 'err');

        expect($gone([]))->toBeTrue()
            ->and($gone(['source' => 'picked']))->toBeFalse();
    });
});

it('counts a picked list for the panel by the language it is asked in', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $one = egpPost(1);
        $both = egpPost(2);
        $both->translations()->create(['locale' => 'en', 'title' => 'Live words', 'slug' => 'live-words', 'status' => 'published', 'body' => ['blocks' => []]]);
        $props = ['source' => 'picked', 'entry_keys' => [$one->ulid, $both->ulid]];

        expect(app(ListCount::class)->of('entry_grid', $props, 'vi'))->toBe(2)
            ->and(app(ListCount::class)->of('entry_grid', $props, 'en'))->toBe(1);
    });
});

it('checks picked lists in each language, with as many reads for many grids as for one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $posts = [egpPost(1)->ulid, egpPost(2)->ulid, egpPost(3)->ulid];
        $products = array_map(static function (int $n): string {
            $product = Product::query()->create(['status' => 'published', 'published_at' => now()->subMinute()]);
            foreach (['vi', 'en'] as $locale) {
                $product->translations()->create(['locale' => $locale, 'name' => "Hàng {$n} {$locale}", 'slug' => "hang-{$n}-{$locale}"]);
                SiteRoute::query()->create(['locale' => $locale, 'path' => "/hang-{$n}-{$locale}", 'product_id' => $product->id]);
            }

            return (string) $product->ulid;
        }, range(1, 3));
        $post = static fn (string $key): array => ['type' => 'entry_grid', 'props' => ['source' => 'picked', 'entry_keys' => [$key]]];
        $product = static fn (string $key): array => ['type' => 'product_grid', 'props' => ['source' => 'picked', 'product_keys' => [$key]]];
        $checklist = app(PublishChecklist::class);
        $reads = static function (array $bodies) use ($checklist): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $checklist->check($bodies);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $one = ['vi' => [$post($posts[0]), $product($products[0])]];
        $many = [...array_map($post, $posts), ...array_map($product, $products)];
        $checklist->check($one);   // what is read once and kept

        expect($reads(['vi' => $many, 'en' => $many]))->toBe($reads($one));

        // no post has an English version; the products are drawn in both
        $empty = Str::after(__('entries.pf.picked_posts_empty', ['block' => '|']), '|');
        $emptyProducts = Str::after(__('entries.pf.picked_products_empty', ['block' => '|']), '|');
        $items = $checklist->check(['vi' => $many, 'en' => $many]);
        $of = static fn (string $text): array => array_map(static fn (array $item): string => $item['locale'].$item['index'], array_values(array_filter($items, static fn (array $item): bool => str_contains($item['text'], $text))));

        expect($of($empty))->toBe(['en0', 'en1', 'en2'])
            ->and($of($emptyProducts))->toBe([]);
    });
});
