<?php

use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Components\LatestPostsComponent;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Storefront\Support\PostDetail;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\StorefrontCards;

/*
 * The newest posts of a website or of one category (the page blocks, a post's previous, next, related
 * and recent posts) are read in the order the posts list index keeps, so a website with very many posts
 * reads a few rows from one end of the index and never sorts them all. The planner is asked with the
 * other ways of reading ruled out, since the test tables are too small for it to need an index.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::site();
});

/**
 * How each ordered read of posts that $read makes is planned: the times it walks the posts list index
 * and whether it sorts.
 *
 * @return list<array{walks: int, sorts: bool}>
 */
function newestPostPlans(Closure $read): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $read();
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    foreach (['seqscan', 'bitmapscan', 'hashjoin', 'mergejoin', 'sort'] as $way) {
        DB::statement("SET LOCAL enable_{$way} = off");
    }
    $plans = [];
    foreach ($log as $query) {
        if (! str_contains((string) $query['query'], 'published_at') || ! str_contains((string) $query['query'], ' limit ')) {
            continue;
        }
        $plan = (string) array_values((array) DB::selectOne('EXPLAIN (FORMAT JSON) '.$query['query'], $query['bindings']))[0];
        $plans[] = ['walks' => substr_count($plan, '"entries_post_published_idx"'), 'sorts' => str_contains($plan, 'Sort Key')];
    }

    return $plans;
}

/**
 * A category with six published posts, a minute apart, the oldest first, and one without a time, which
 * comes after all of them.
 *
 * @return array{0: Taxonomy, 1: list<Entry>}
 */
function newestPostSet(?int $parentId = null): array
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $parentId, 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin', 'slug' => 'tin']);
    $posts = [];
    foreach (range(1, 6) as $n) {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subMinutes(10 - $n)]);
        $post->translations()->create(['locale' => 'vi', 'title' => "Bài {$n}", 'slug' => "bai-{$n}", 'status' => 'published']);
        $post->assignCategories([$category->id]);
        $posts[] = $post;
    }
    $undated = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => null]);
    $undated->translations()->create(['locale' => 'vi', 'title' => 'Bài không ngày', 'slug' => 'bai-khong-ngay', 'status' => 'published']);
    $undated->assignCategories([$category->id]);

    return [$category, $posts];
}

it('reads the newest posts of a website from the end of the posts list index', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        newestPostSet();
        $component = app(LatestPostsComponent::class);

        expect(array_column($component->data(['limit' => 3])['posts'], 'title'))->toBe(['Bài 6', 'Bài 5', 'Bài 4'])
            ->and(newestPostPlans(fn () => $component->data(['limit' => 3])))->toBe([['walks' => 1, 'sorts' => false]]);
    });
});

it('reads the newest posts of a category from the same index, as cards and as jobs', function (string $variant): void {
    app(Tenancy::class)->enter(1, function () use ($variant): void {
        newestPostSet();
        $component = app(EntryGridComponent::class);
        $props = ['taxonomy_slug' => 'tin', 'limit' => 3, 'variant' => $variant];

        $plans = newestPostPlans(fn () => $component->data($props));
        expect($plans)->not->toBeEmpty()
            ->and($plans[0])->toBe(['walks' => 1, 'sorts' => false])
            ->and(array_column($component->data($props)['items'], 'title'))->toBe(['Bài 6', 'Bài 5', 'Bài 4']);
    });
})->with(['news-cards', 'job']);

it('reads a post\'s related, previous, next and recent posts from the same index', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$category, $posts] = newestPostSet();
        $detail = app(PostDetail::class);
        $read = fn (): array => $detail->siblings($posts[2]->fresh(), $category, 'vi', false, true);

        $found = $read();
        expect($found['previous']['title'] ?? null)->toBe('Bài 2')
            ->and($found['next']['title'] ?? null)->toBe('Bài 4')
            ->and(newestPostPlans($read))->toBe([['walks' => 4, 'sorts' => false]]);
    });
});

it('ends a tab of the grid with the post without a time, as the plain list does', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $parent = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $parent->translations()->create(['locale' => 'vi', 'name' => 'Tất cả', 'slug' => 'tat-ca']);
        $second = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1, 'parent_id' => $parent->id]);
        $second->translations()->create(['locale' => 'vi', 'name' => 'Khác', 'slug' => 'khac']);
        newestPostSet($parent->id);
        $other = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()]);
        $other->translations()->create(['locale' => 'vi', 'title' => 'Bài khác', 'slug' => 'bai-khac', 'status' => 'published']);
        $other->assignCategories([$second->id]);

        $tabs = app(EntryGridComponent::class)->data(['taxonomy_slug' => 'tat-ca', 'limit' => 7, 'locale' => 'vi', 'variant' => 'news-cards', 'tabs' => 'auto'])['tabs'];
        expect(array_column($tabs[0]['items'], 'title'))
            ->toBe(['Bài 6', 'Bài 5', 'Bài 4', 'Bài 3', 'Bài 2', 'Bài 1', 'Bài không ngày']);
    });
});
