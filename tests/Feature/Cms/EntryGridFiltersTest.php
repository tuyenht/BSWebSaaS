<?php

use App\Modules\Admin\Support\Builder\ListCount;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * What an article block can take in and narrow: the posts of the categories below its own, only posts with a
 * cover, the oldest first. A block saved without these choices draws the posts it drew before.
 */

beforeEach(function (): void {
    seedTenancy();
    app()->setLocale('vi');
});

function egfCategory(string $slug, ?Taxonomy $parent = null, int $position = 0): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $parent?->id, 'position' => $position]);
    $category->translations()->create(['locale' => 'vi', 'name' => Str::headline($slug), 'slug' => $slug]);
    app(TaxonomyPaths::class)->refreshBranch($category->id);

    return $category->refresh();
}

/** @param  array<string, mixed>  $values */
function egfPost(int $n, Taxonomy $category, array $values = [], string $locale = 'vi'): Entry
{
    $entry = Entry::query()->create($values + ['type' => 'post', 'status' => 'published', 'published_at' => sprintf('2026-03-%02d 08:00:00', $n), 'meta' => []]);
    $entry->translations()->create(['locale' => $locale, 'title' => "Bài {$n}", 'slug' => "egf-{$n}", 'status' => 'published', 'body' => ['blocks' => []]]);
    SiteRoute::query()->create(['locale' => $locale, 'path' => "/egf-{$n}", 'entry_id' => $entry->id]);
    $entry->assignCategories([$category->id]);

    return $entry->fresh();
}

function egfMedia(string $slug): Media
{
    return Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', $slug), 'storage_key' => "a/library/{$slug}.png", 'disk' => 'r2',
        'original_filename' => "{$slug}.png", 'mime' => 'image/png', 'size' => 10, 'width' => 800, 'height' => 600,
    ]);
}

/**
 * @param  array<string, mixed>  $props
 * @return list<int> the numbers of the posts drawn, in order
 */
function egfDrawn(array $props): array
{
    return array_map(static fn (array $item): int => (int) Str::after($item['title'], ' '), app(EntryGridComponent::class)->data($props + ['limit' => 10, 'locale' => 'vi'])['items']);
}

/** Root (posts 1, 6) > Con (2, 5) > Chau (3); Ben is another root (4). @return array<string, Taxonomy> */
function egfTree(): array
{
    $root = egfCategory('goc');
    $child = egfCategory('con', $root);
    $deep = egfCategory('chau', $child);
    $other = egfCategory('ben');
    foreach ([1 => $root, 2 => $child, 3 => $deep, 4 => $other, 5 => $child, 6 => $root] as $n => $category) {
        egfPost($n, $category);
    }

    return ['root' => $root, 'child' => $child, 'deep' => $deep, 'other' => $other];
}

it('takes in the posts of every category below its own when asked', function (string $variant): void {
    app(Tenancy::class)->enter(1, function () use ($variant): void {
        $tree = egfTree();
        $block = ['taxonomy_key' => $tree['root']->ulid, 'variant' => $variant];
        $grid = app(EntryGridComponent::class);

        expect(egfDrawn($block))->toBe([6, 1])
            ->and(egfDrawn($block + ['include_children' => false]))->toBe([6, 1])
            ->and(egfDrawn($block + ['include_children' => 'yes']))->toBe([6, 1])
            ->and(egfDrawn($block + ['include_children' => true]))->toBe([6, 5, 3, 2, 1])
            ->and(egfDrawn($block + ['include_children' => true, 'sort' => 'oldest']))->toBe([1, 2, 3, 5, 6])
            ->and(egfDrawn($block + ['include_children' => true, 'offset' => 1, 'limit' => 2]))->toBe([5, 3])
            ->and(egfDrawn(['taxonomy_key' => $tree['deep']->ulid, 'variant' => $variant, 'include_children' => true]))->toBe([3])
            ->and($grid->countIn($tree['root']->id, 'vi', 10, 0, ['include_children' => true]))->toBe(5)
            ->and($grid->countIn($tree['root']->id, 'vi', 10, 2, ['include_children' => true]))->toBe(3)
            ->and($grid->countIn($tree['root']->id, 'vi', 10))->toBe(2);
    });
})->with(['list', 'news-cards', 'zigzag']);

it('counts and shows on job cards the levels the block asks for', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $tree = egfTree();
        $second = egfCategory('hai', $tree['root'], 1);
        egfPost(7, $second);
        $block = ['taxonomy_key' => $tree['root']->ulid, 'variant' => 'job', 'tabs' => 'filter', 'count_label' => '{n} tin'];
        $jobs = static fn (array $props): array => app(EntryGridComponent::class)->data($block + $props + ['limit' => 10, 'locale' => 'vi'])['jobs'];

        // saved without the choice: its direct sub-categories, as before
        expect(egfDrawn($block))->toBe([7, 6, 5, 2, 1])
            ->and($jobs([])['count'])->toBe('5 tin')
            ->and(egfDrawn($block + ['include_children' => true]))->toBe([7, 6, 5, 3, 2, 1])
            ->and($jobs(['include_children' => true])['count'])->toBe('6 tin')
            ->and(array_column($jobs(['include_children' => true])['chips'], 'name'))->toBe(['Con', 'Hai'])
            ->and(egfDrawn($block + ['include_children' => false]))->toBe([6, 1])
            ->and($jobs(['include_children' => false]))->toMatchArray(['count' => '2 tin', 'chips' => []]);

        // a post two levels down answers to the button of the sub-category it is under
        $items = array_column(app(EntryGridComponent::class)->data($block + ['include_children' => true, 'limit' => 10, 'locale' => 'vi'])['items'], 'group', 'title');
        expect($items['Bài 3'])->toBe($items['Bài 2'])->not->toBe($items['Bài 7']);
    });
});

it('keeps the posts of every sub-category on job cards, and a button for the first twelve', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $root = egfCategory('goc');
        foreach (range(1, 14) as $n) {
            egfPost($n, egfCategory("nhanh-{$n}", $root, $n));
        }
        $block = ['taxonomy_key' => $root->ulid, 'variant' => 'job', 'tabs' => 'filter'];
        $grid = app(EntryGridComponent::class);
        $names = array_map(static fn (int $n): string => "Nhanh {$n}", range(1, 12));
        $drawn = static fn (array $props): array => $grid->data($block + $props + ['limit' => 50, 'locale' => 'vi']);

        $every = $drawn(['include_children' => true]);
        expect($every['items'])->toHaveCount(14)
            ->and($every['jobs']['total'])->toBe('14')
            ->and(array_column($every['jobs']['chips'], 'name'))->toBe($names)
            // saved without the choice: the first twelve, as before
            ->and($drawn([])['items'])->toHaveCount(12)
            ->and(array_column($drawn([])['jobs']['chips'], 'name'))->toBe($names)
            ->and($grid->countIn($root->id, 'vi', 50, 0, $block))->toBe(12)
            ->and($grid->countIn($root->id, 'vi', 50, 0, $block + ['include_children' => true]))->toBe(14);
    });
});

it('counts on the panel the levels the job cards draw', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $tree = egfTree();
        egfPost(7, $tree['deep'], ['meta' => ['image_url' => 'https://a.test/x.jpg']]);
        $block = ['taxonomy_key' => $tree['root']->ulid, 'variant' => 'job', 'limit' => 10];
        $counts = app(ListCount::class);

        // the one post with a cover is two levels down
        foreach ([[], ['has_cover' => true], ['include_children' => true], ['include_children' => true, 'has_cover' => true], ['include_children' => false]] as $props) {
            expect($counts->of('entry_grid', $block + $props, 'vi'))->toBe(count(egfDrawn($block + $props)));
        }
        expect(egfDrawn($block + ['has_cover' => true]))->toBe([])
            ->and(egfDrawn($block + ['has_cover' => true, 'include_children' => true]))->toBe([7]);
    });
});

it('takes in no document of a section the website does not have, nor of a category below it', function (string $variant): void {
    $root = app(Tenancy::class)->enter(1, function (): string {
        $root = egfCategory('goc');
        $documents = egfCategory('van-ban', $root);
        ContentSection::query()->create(['key' => LegalDocumentSection::KEY, 'label' => 'Văn bản', 'entry_type' => 'post', 'taxonomy_id' => $documents->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
        egfPost(1, $root);
        egfPost(2, $documents);
        egfPost(3, egfCategory('quyet-dinh', $documents));
        egfPost(4, egfCategory('tin', $root, 1));

        return (string) $root->ulid;
    });
    $drawn = function (bool $on) use ($root, $variant): array {
        DB::connection('pgsql_admin')->table('site_features')->upsert(
            [['site_id' => 1, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]],
            ['site_id', 'feature_key'], ['value', 'updated_at'],
        );
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, fn (): array => egfDrawn(['taxonomy_key' => $root, 'variant' => $variant, 'include_children' => true]));
    };

    expect($drawn(true))->toBe([4, 3, 2, 1])
        ->and($drawn(false))->toBe([4, 1]);
})->with(['news-cards', 'job']);

it('holds only posts whose cover is drawn', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = egfCategory('tin');
        $live = egfMedia('song');
        $gone = egfMedia('mat');
        egfPost(1, $category, ['cover_media_id' => $live->id]);
        egfPost(2, $category, ['cover_media_id' => $gone->id, 'meta' => ['image_url' => 'https://a.test/x.jpg']]);
        egfPost(3, $category, ['meta' => ['image_url' => 'https://a.test/x.jpg']]);
        egfPost(4, $category, ['meta' => ['image_url' => 'ri-star']]);
        egfPost(5, $category, ['meta' => ['image_url' => '']]);
        egfPost(6, $category, ['meta' => ['image_url' => 12]]);
        egfPost(7, $category, ['meta' => ['subtitle' => 'x']]);
        egfPost(8, $category);
        // written past the model: a storage key in the meta names no file
        DB::table('entries')->where('id', egfPost(9, $category)->id)->update(['meta' => json_encode(['image_url' => $live->storage_key])]);
        $gone->delete();

        $entries = Entry::query()->where('type', 'post')->orderBy('published_at')->get();
        $refs = EntryCover::refs($entries);
        $covered = $entries->filter(fn (Entry $entry): bool => EntryCover::value($entry, $refs) !== '')->pluck('published_at')->map(fn ($at): int => (int) $at->format('d'))->values()->all();

        expect(egfDrawn(['taxonomy_key' => $category->ulid, 'has_cover' => true, 'sort' => 'oldest']))->toBe($covered)->toBe([1, 3, 4])
            ->and(egfDrawn(['taxonomy_key' => $category->ulid, 'has_cover' => true, 'offset' => 1, 'limit' => 1]))->toBe([3])
            ->and(egfDrawn(['taxonomy_key' => $category->ulid, 'has_cover' => 1]))->toHaveCount(9)
            ->and(app(EntryGridComponent::class)->countIn($category->id, 'vi', 10, 0, ['has_cover' => true]))->toBe(3);
    });
});

it('makes its tabs of the posts the filter leaves, in the block\'s order', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $root = egfCategory('tin');
        [$a, $b] = [egfCategory('mot', $root), egfCategory('hai', $root, 1)];
        $picture = ['meta' => ['image_url' => 'https://a.test/x.jpg']];
        egfPost(1, $a, $picture);
        egfPost(2, $a);
        egfPost(3, $a, $picture);
        egfPost(4, $b);
        $block = ['taxonomy_key' => $root->ulid, 'variant' => 'news-cards', 'tabs' => 'auto'];
        $grid = app(EntryGridComponent::class);
        $tab = static fn (array $props): array => array_column($grid->data($block + $props + ['limit' => 5, 'locale' => 'vi'])['tabs'][0]['items'] ?? [], 'title');

        expect($tab([]))->toBe(['Bài 3', 'Bài 2', 'Bài 1'])
            ->and($tab(['sort' => 'oldest']))->toBe(['Bài 1', 'Bài 2', 'Bài 3'])
            ->and($grid->drawsTabs($block, 'vi'))->toBeTrue()
            // the second sub-category has no post with a cover: no tabs, a plain list
            ->and($grid->drawsTabs($block + ['has_cover' => true], 'vi'))->toBeFalse()
            ->and(egfDrawn($block + ['has_cover' => true, 'include_children' => true]))->toBe([3, 1]);
        egfPost(5, $b, $picture);
        expect($grid->drawsTabs($block + ['has_cover' => true], 'vi'))->toBeTrue()
            ->and($tab(['has_cover' => true]))->toBe(['Bài 3', 'Bài 1']);
    });
});

it('keeps to the page\'s language and website', function (): void {
    app(Tenancy::class)->enter(2, function (): void {
        $root = egfCategory('goc');
        egfPost(8, egfCategory('con', $root), ['meta' => ['image_url' => 'https://b.test/x.jpg']]);
    });
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function (): void {
        $tree = egfTree();
        egfPost(9, $tree['child'], locale: 'en');

        expect(egfDrawn(['taxonomy_key' => $tree['root']->ulid, 'include_children' => true]))->toBe([6, 5, 3, 2, 1])
            ->and(egfDrawn(['taxonomy_key' => $tree['root']->ulid, 'include_children' => true, 'has_cover' => true]))->toBe([]);
    });
});

it('reads the categories below in one statement and nothing more', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $tree = egfTree();
        $count = static function (array $props) use ($tree): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(EntryGridComponent::class)->data($props + ['taxonomy_key' => $tree['root']->ulid, 'variant' => 'news-cards', 'limit' => 6, 'locale' => 'vi']);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count([]);
        $plain = $count([]);

        expect($count(['has_cover' => false, 'sort' => 'oldest', 'offset' => 1]))->toBe($plain)
            ->and($count(['include_children' => true]))->toBe($plain + 1);
    });
});

it('goes by title in the page\'s language and the Vietnamese alphabet, one after the other for the same title', function (): void {
    $category = app(Tenancy::class)->enter(1, function (): Taxonomy {
        ['root' => $root] = egfTree();
        $titles = [1 => 'Đa 1', 2 => 'Da 2', 3 => 'Ưng 3', 5 => 'Ân 5', 6 => 'Ăn 6'];
        foreach ($titles as $n => $title) {
            EntryTranslation::query()->where('slug', "egf-{$n}")->update(['title' => $title]);
        }
        egfPost(7, $root)->translations()->update(['title' => 'Da']);
        egfPost(8, $root)->translations()->update(['title' => 'Da']);
        egfPost(9, $root, locale: 'en');
        egfPost(10, $root)->translations()->update(['title' => 'A', 'status' => 'draft']);

        return $root;
    });
    app(Tenancy::class)->enter(1, function () use ($category): void {
        $all = ['taxonomy_key' => $category->ulid, 'include_children' => true, 'sort' => 'title'];
        $slugs = static fn (array $props, string $variant): array => array_map(
            static fn (array $item): int => (int) Str::afterLast($item['url'], '-'),
            app(EntryGridComponent::class)->data($props + ['variant' => $variant, 'limit' => 10, 'locale' => 'vi'])['items'],
        );
        foreach (['list', 'news-cards', 'job'] as $variant) {
            expect($slugs($all, $variant))->toBe([6, 5, 7, 8, 2, 1, 3])
                ->and($slugs(['offset' => 2, 'limit' => 3] + $all, $variant))->toBe([7, 8, 2]);
        }
        expect(app(ListCount::class)->of('entry_grid', $all + ['limit' => 10], 'vi'))->toBe(7);
    });
});

it('orders the posts of each tab by title', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $root = egfCategory('goc');
        foreach (['mot' => [1 => 'Đa', 2 => 'Da', 3 => 'Ăn'], 'hai' => [4 => 'B', 5 => 'A']] as $slug => $posts) {
            $child = egfCategory($slug, $root, $slug === 'mot' ? 0 : 1);
            foreach ($posts as $n => $title) {
                egfPost($n, $child)->translations()->update(['title' => $title]);
            }
        }
        $tabs = app(EntryGridComponent::class)->data(['taxonomy_key' => $root->ulid, 'variant' => 'news-cards', 'tabs' => 'auto', 'sort' => 'title', 'limit' => 2, 'locale' => 'vi'])['tabs'];

        expect(array_map(static fn (array $tab): array => array_column($tab['items'], 'title'), $tabs))->toBe([['Ăn', 'Da'], ['A', 'B']]);
    });
});
