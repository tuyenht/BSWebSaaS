<?php

use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;

/*
 * «Danh sách bài viết» (entry_grid) names its category by the category's fixed key (`taxonomy_key`, the
 * ulid), not by its slug in one language: a body copied to another language, or a category whose slug
 * changes, keeps showing the same posts. The key is read with the body's own language, so a category
 * with no name in that language still shows an empty list there (as before). A block saved before the
 * key existed (only `taxonomy_slug`) still draws by its slug. A key that is not a key, or names another
 * site's category, draws an empty list — never "every post".
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
});

/**
 * A «Tin tức» / «News» category with two published posts in VI and EN; returns the category.
 *
 * @param  bool  $english  whether the category has an English name
 */
function egkSeed(bool $english = true): Taxonomy
{
    $cat = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
    $cat->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    if ($english) {
        $cat->translations()->create(['locale' => 'en', 'name' => 'News', 'slug' => 'news']);
    }

    foreach ([1, 2] as $i) {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => "2026-03-0{$i} 08:00:00", 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => "Bài {$i}", 'slug' => "bai-{$i}", 'status' => 'published', 'body' => ['blocks' => []]]);
        $entry->translations()->create(['locale' => 'en', 'title' => "Post {$i}", 'slug' => "post-{$i}", 'status' => 'published', 'body' => ['blocks' => []]]);
        $entry->assignCategories([$cat->id]);
        app(RouteSync::class)->sync($entry, 'vi', "bai-{$i}");
        app(RouteSync::class)->sync($entry, 'en', "post-{$i}");
    }

    return $cat->fresh() ?? $cat;
}

/** @return list<string> the card titles the grid draws */
function egkTitles(array $props): array
{
    return array_column(app(EntryGridComponent::class)->data($props)['items'], 'title');
}

it('offers the category key in the block schema and keeps the old slug prop', function (): void {
    $schema = app(EntryGridComponent::class)->schema();

    expect($schema)->toHaveKey('taxonomy_key')
        ->and($schema['taxonomy_key']['pattern'] ?? null)->toBeString()
        ->and($schema)->toHaveKey('taxonomy_slug');
});

it('draws the same category by its key in every language, with no slug', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $key = egkSeed()->ulid;
        expect($key)->toBeString();

        expect(egkTitles(['taxonomy_key' => $key, 'locale' => 'vi']))->toBe(['Bài 2', 'Bài 1'])
            ->and(egkTitles(['taxonomy_key' => $key, 'locale' => 'en']))->toBe(['Post 2', 'Post 1'])
            // a key in lower case is the same key
            ->and(egkTitles(['taxonomy_key' => strtolower((string) $key), 'locale' => 'en']))->toBe(['Post 2', 'Post 1']);
    });
});

it('prefers the key over a slug of another language left in a copied body', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $key = egkSeed()->ulid;

        // a VI body copied to EN: `tin-tuc` names nothing in EN, the key still finds the category
        expect(egkTitles(['taxonomy_key' => $key, 'taxonomy_slug' => 'tin-tuc', 'locale' => 'en']))->toBe(['Post 2', 'Post 1'])
            // the slug alone in the wrong language shows nothing (today's behaviour of an old block)
            ->and(egkTitles(['taxonomy_slug' => 'tin-tuc', 'locale' => 'en']))->toBe([]);
    });
});

it('keeps drawing a category whose slug changed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $cat = egkSeed();
        $cat->translations()->where('locale', 'vi')->firstOrFail()->update(['slug' => 'ban-tin']);

        expect(egkTitles(['taxonomy_key' => $cat->ulid, 'locale' => 'vi']))->toBe(['Bài 2', 'Bài 1']);
    });
});

it('draws an empty list in a language the category has no name in', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $key = egkSeed(english: false)->ulid;

        expect(egkTitles(['taxonomy_key' => $key, 'locale' => 'vi']))->toBe(['Bài 2', 'Bài 1'])
            ->and(egkTitles(['taxonomy_key' => $key, 'locale' => 'en']))->toBe([]);
    });
});

it('still draws a block saved with only the slug', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        egkSeed();

        expect(egkTitles(['taxonomy_slug' => 'tin-tuc', 'locale' => 'vi']))->toBe(['Bài 2', 'Bài 1'])
            ->and(egkTitles(['taxonomy_key' => '', 'taxonomy_slug' => 'news', 'locale' => 'en']))->toBe(['Post 2', 'Post 1']);
    });
});

it('draws an empty list for a key that is not a key, never every post', function (mixed $key): void {
    app(Tenancy::class)->enter(1, function () use ($key): void {
        egkSeed();

        expect(egkTitles(['taxonomy_key' => $key, 'locale' => 'vi']))->toBe([])
            // with an unknown slug beside it, still nothing
            ->and(egkTitles(['taxonomy_key' => $key, 'locale' => 'vi', 'taxonomy_slug' => 'khong-co']))->toBe([]);
    });
})->with([
    'too short' => ['01ABC'],
    'not crockford' => ['01ARZ3NDEKTSV4RRFFQ69G5FAU'],
    'trailing newline' => ["01ARZ3NDEKTSV4RRFFQ69G5FAV\n"],
    'sql-ish' => ["' or 1=1 --"],
    'array' => [['01ARZ3NDEKTSV4RRFFQ69G5FAV']],
    'number' => [123],
    'unknown key' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV'],
]);

it('draws nothing for another site\'s category key (RLS)', function (): void {
    $keyOfB = app(Tenancy::class)->enter(2, fn (): ?string => egkSeed()->ulid);
    expect($keyOfB)->toBeString();

    app(Tenancy::class)->enter(1, function () use ($keyOfB): void {
        egkSeed();

        expect(egkTitles(['taxonomy_key' => $keyOfB, 'locale' => 'vi']))->toBe([]);
    });
});

it('reads a category by its key in the same number of queries as by its slug', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $key = egkSeed()->ulid;
        $component = app(EntryGridComponent::class);
        $component->data(['taxonomy_slug' => 'tin-tuc', 'locale' => 'vi']); // warm up

        $bySlug = countQueries(fn () => $component->data(['taxonomy_slug' => 'tin-tuc', 'locale' => 'vi']));
        $byKey = countQueries(fn () => $component->data(['taxonomy_key' => $key, 'locale' => 'vi']));

        expect($byKey)->toBe($bySlug);
    });
});
