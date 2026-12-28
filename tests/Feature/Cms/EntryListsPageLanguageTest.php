<?php

use App\Modules\Admin\Support\Builder\ListCount;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Components\LatestPostsComponent;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\PostsInLanguage;
use App\Modules\Cms\Support\ReusableBlockExpander;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Rendering\BlockRenderer;
use Illuminate\Support\Facades\DB;

/*
 * A list of posts on a public page holds only the posts with a version published in the page's language,
 * each with its title and its address in that language: the newest posts, a category's posts in every look,
 * their tabs, what a list skips, counts and says about more. The posts are found in one of two ways (from the
 * newest post on, or from the language's versions when those are few), which must never differ.
 */

beforeEach(function (): void {
    seedTenancy();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('site_locales')->insert(array_map(static fn (int $site): array => [
        'site_id' => $site, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ], [1, 2]));
});

const EPL_LOOKS = ['list', 'icon-cards', 'project-cards', 'news-cards', 'zigzag', 'job'];

function eplCategory(string $slug, ?Taxonomy $parent = null, int $position = 0): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $parent?->id, 'position' => $position]);
    $category->translations()->create(['locale' => 'vi', 'name' => "Mục {$slug}", 'slug' => $slug]);
    $category->translations()->create(['locale' => 'en', 'name' => "Section {$slug}", 'slug' => "{$slug}-en"]);

    return $category->refresh();
}

/**
 * Post $n is published on day $n of March (a higher number is newer), with the versions given: language => status.
 *
 * @param  list<Taxonomy>  $categories
 * @param  array<string, string>  $versions
 */
function eplPost(int $n, array $categories, array $versions, string $status = 'published'): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'published_at' => sprintf('2026-03-%02d 08:00:00', $n), 'meta' => []]);
    foreach ($versions as $locale => $version) {
        $title = $locale === 'vi' ? "Bài {$n}" : "Post {$n}";
        $slug = ($locale === 'vi' ? 'bai-' : 'post-').$n;
        $entry->translations()->create(['locale' => $locale, 'title' => $title, 'slug' => $slug, 'status' => $version, 'body' => ['blocks' => []]]);
        if ($version === 'published') {
            app(RouteSync::class)->sync($entry, $locale, $slug);
        }
    }
    $entry->assignCategories(array_map(static fn (Taxonomy $category): int => $category->id, $categories));

    return $entry;
}

/** Nine posts: 1 and 4 in both languages, 7 in English alone, the English of the others missing, not published, or not yet live. */
function eplSeed(Taxonomy ...$in): void
{
    $both = ['vi' => 'published', 'en' => 'published'];
    eplPost(1, $in, $both);
    eplPost(2, $in, ['vi' => 'published']);
    eplPost(3, $in, ['vi' => 'published', 'en' => 'draft']);
    eplPost(4, $in, $both);
    eplPost(5, $in, ['vi' => 'published', 'en' => 'pending']);
    eplPost(6, $in, $both, 'scheduled');
    eplPost(7, $in, ['en' => 'published']);
    // newer than all: one in the Trash, one whose versions are no longer public
    eplPost(8, $in, $both)->delete();
    eplPost(9, $in, ['vi' => 'archived', 'en' => 'archived']);
}

/** Which way the posts are found, whatever the few rows of a test would choose. */
function eplWay(bool $few): void
{
    foreach (['vi', 'en'] as $locale) {
        app(PostsInLanguage::class)->learn($locale, $few);
    }
}

/** @return list<string> "title|address" of each card */
function eplCards(array $rows): array
{
    return array_map(static fn (array $row): string => $row['title'].'|'.$row['url'], $rows);
}

/** @param  array<string, mixed>  $props */
function eplGrid(array $props): array
{
    return app(EntryGridComponent::class)->data($props);
}

/** @return list<string> the statements $read runs */
function eplQueries(Closure $read): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $read();
    $log = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $log;
}

it('lists a category\'s posts in the page\'s language in every look', function (string $look, bool $few): void {
    app(Tenancy::class)->enter(1, function () use ($look, $few): void {
        $category = eplCategory('tin');
        eplSeed($category);
        eplWay($few);
        $props = ['taxonomy_key' => $category->ulid, 'variant' => $look, 'limit' => 6];

        expect(eplCards(eplGrid($props + ['locale' => 'en'])['items']))->toBe(['Post 7|/en/post-7', 'Post 4|/en/post-4', 'Post 1|/en/post-1'])
            ->and(eplCards(eplGrid($props + ['locale' => 'vi'])['items']))->toBe(['Bài 5|/bai-5', 'Bài 4|/bai-4', 'Bài 3|/bai-3', 'Bài 2|/bai-2', 'Bài 1|/bai-1']);
    });
})->with(EPL_LOOKS)->with(['from the newest post' => false, 'from the versions' => true]);

it('lists the newest posts in the page\'s language', function (bool $few): void {
    app(Tenancy::class)->enter(1, function () use ($few): void {
        eplSeed(eplCategory('tin'));
        eplWay($few);
        $latest = app(LatestPostsComponent::class);

        expect(eplCards($latest->data(['limit' => 5, 'locale' => 'en'])['posts']))->toBe(['Post 7|/en/post-7', 'Post 4|/en/post-4', 'Post 1|/en/post-1'])
            ->and(eplCards($latest->data(['limit' => 2, 'locale' => 'vi'])['posts']))->toBe(['Bài 5|/bai-5', 'Bài 4|/bai-4']);
    });
})->with(['from the newest post' => false, 'from the versions' => true]);

it('draws the blocks of a page in the language of the page', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = eplCategory('tin');
        eplSeed($category);
        $body = ['blocks' => [
            ['type' => 'latest_posts', 'props' => ['limit' => 5]],
            ['type' => 'entry_grid', 'props' => ['taxonomy_key' => $category->ulid, 'variant' => 'news-cards']],
            ['type' => 'entry_grid', 'props' => ['source' => 'picked', 'entry_keys' => Entry::query()->pluck('ulid')->all()]],
        ]];

        app()->setLocale('en');
        $english = app(BlockRenderer::class)->render($body);
        expect(substr_count($english, 'href="/en/post-4"'))->toBeGreaterThanOrEqual(3)
            ->and($english)->not->toContain('Bài ')->not->toContain('href="/post-');

        app()->setLocale('vi');
        expect(app(BlockRenderer::class)->render($body))->toContain('href="/bai-4"')->not->toContain('Post ')->not->toContain('/en/');

        // a language the website does not have: its default
        app()->setLocale('ja');
        expect(app(BlockRenderer::class)->render($body))->toContain('href="/bai-4"')->not->toContain('Post ');
    });
});

it('leaves a page in one language as it was when posts in another are written', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $parent = eplCategory('tin');
        $a = eplCategory('a', $parent, 0);
        $b = eplCategory('b', $parent, 1);
        foreach ([1 => $a, 2 => $b, 3 => $a, 4 => $b] as $n => $in) {
            eplPost($n, [$in, $parent], ['vi' => 'published']);
        }
        $blocks = [['type' => 'latest_posts', 'props' => ['limit' => 5]]];
        foreach (EPL_LOOKS as $look) {
            $blocks[] = ['type' => 'entry_grid', 'props' => ['taxonomy_key' => $parent->ulid, 'variant' => $look, 'layout' => 'grid', 'limit' => 4, 'count_label' => '{n} bài', 'view_all_label' => 'Xem tất cả', 'view_all_url' => '/tin']];
        }
        $blocks[] = ['type' => 'entry_grid', 'props' => ['taxonomy_key' => $parent->ulid, 'variant' => 'news-cards', 'tabs' => 'auto', 'offset' => 1]];
        $draw = static function () use ($blocks): string {
            request()->attributes->remove('sf_zigzag_ids');   // each drawing is a page of its own

            return app(BlockRenderer::class)->render(['blocks' => $blocks]);
        };
        $before = $draw();
        expect($before)->toContain('Bài 4')->toContain('4 bài');

        foreach ([5, 6, 7] as $n) {
            eplPost($n, [$n % 2 === 0 ? $a : $b, $parent], ['en' => 'published']);
        }
        expect($draw())->toBe($before);
    });
});

it('counts, skips and offers more over the posts of the page\'s language', function (bool $few): void {
    app(Tenancy::class)->enter(1, function () use ($few): void {
        $category = eplCategory('tin');
        eplSeed($category);
        eplWay($few);
        $props = ['taxonomy_key' => $category->ulid, 'locale' => 'en', 'variant' => 'news-cards', 'layout' => 'grid'];
        $grid = app(EntryGridComponent::class);

        // three English posts: full at three, more behind two
        expect(eplGrid(['limit' => 3] + $props)['display']['view_all'])->toBeFalse()
            ->and(eplGrid(['limit' => 2] + $props)['display']['view_all'])->toBeTrue()
            ->and(array_column(eplGrid(['limit' => 6, 'offset' => 1] + $props)['items'], 'title'))->toBe(['Post 4', 'Post 1'])
            ->and(eplGrid(['limit' => 6, 'offset' => 3] + $props)['items'])->toBe([])
            ->and($grid->countIn($category->id, 'en', 6))->toBe(3)
            ->and($grid->countIn($category->id, 'en', 6, 2))->toBe(1)
            ->and($grid->countIn($category->id, 'vi', 6))->toBe(5)
            ->and(app(ListCount::class)->of('entry_grid', $props, 'en'))->toBe(3)
            ->and(app(ListCount::class)->of('entry_grid', $props, 'vi'))->toBe(5);

        $jobs = ['variant' => 'job', 'count_label' => '{n} jobs'] + $props;
        expect(eplGrid($jobs)['jobs']['count'])->toBe('3 jobs')
            ->and(eplGrid(['offset' => 1] + $jobs)['jobs']['count'])->toBe('2 jobs')
            ->and(array_column(eplGrid(['offset' => 1] + $jobs)['items'], 'title'))->toBe(['Post 4', 'Post 1']);
    });
})->with(['from the newest post' => false, 'from the versions' => true]);

it('gives a tab or a filter button only to a sub-category with a post in the page\'s language', function (bool $few): void {
    app(Tenancy::class)->enter(1, function () use ($few): void {
        $parent = eplCategory('tin');
        [$a, $b, $c] = [eplCategory('a', $parent, 0), eplCategory('b', $parent, 1), eplCategory('c', $parent, 2)];
        $both = ['vi' => 'published', 'en' => 'published'];
        eplPost(1, [$a], $both);
        eplPost(2, [$a], ['vi' => 'published', 'en' => 'draft']);
        eplPost(3, [$b], $both);
        eplPost(4, [$b], ['en' => 'published']);
        eplPost(5, [$c], ['vi' => 'published']);
        eplWay($few);
        $props = ['taxonomy_key' => $parent->ulid, 'variant' => 'news-cards', 'tabs' => 'auto'];
        $tabs = static fn (array $data): array => array_map(static fn (array $tab): array => [$tab['name'], ...array_column($tab['items'], 'title')], $data['tabs'] ?? []);
        $grid = app(EntryGridComponent::class);

        expect($tabs(eplGrid($props + ['locale' => 'en'])))->toBe([['Section a', 'Post 1'], ['Section b', 'Post 4', 'Post 3']])
            ->and($tabs(eplGrid($props + ['locale' => 'vi'])))->toBe([['Mục a', 'Bài 2', 'Bài 1'], ['Mục b', 'Bài 3'], ['Mục c', 'Bài 5']])
            // one English post skipped in each: only «b» has one left, so no tabs
            ->and($tabs(eplGrid($props + ['locale' => 'en', 'offset' => 1])))->toBe([])
            ->and($grid->tabsIn($parent->id, 'en'))->toBeTrue()
            ->and($grid->drawsTabs($props + ['offset' => 1], 'en'))->toBeFalse();

        $chips = eplGrid(['variant' => 'job', 'tabs' => 'filter', 'locale' => 'en'] + $props)['jobs']['chips'];
        expect(array_column($chips, 'name'))->toBe(['Section a', 'Section b']);
    });
})->with(['from the newest post' => false, 'from the versions' => true]);

it('keeps each website to its own posts and its own choice of how to find them', function (): void {
    $tenancy = app(Tenancy::class);
    $props = ['taxonomy_slug' => 'tin-en', 'locale' => 'en', 'limit' => 6];
    $tenancy->enter(2, function (): void {
        $category = eplCategory('tin');
        foreach ([21, 22, 23] as $n) {
            eplPost($n, [$category], ['en' => 'published']);
        }
    });
    $tenancy->enter(1, function (): void {
        $category = eplCategory('tin');
        eplPost(1, [$category], ['vi' => 'published', 'en' => 'published']);
        foreach (range(2, 6) as $n) {
            eplPost($n, [$category], ['vi' => 'published']);
        }
    });
    $read = static fn (): array => [
        array_column(eplGrid($props)['items'], 'title'),
        array_column(app(LatestPostsComponent::class)->data(['locale' => 'en', 'limit' => 6])['posts'], 'title'),
    ];

    foreach ([1, 2, 1] as $site) {
        $own = $site === 1 ? ['Post 1'] : ['Post 23', 'Post 22', 'Post 21'];
        expect($tenancy->enter($site, $read))->toBe([$own, $own]);
    }
    // one version among six posts is read from the versions on one website, three among three from the posts on the other
    $fromVersions = static fn (): bool => str_contains(implode("\n", eplQueries($read)), 'entries.id = any (array(');
    expect($tenancy->enter(1, $fromVersions))->toBeTrue()
        ->and($tenancy->enter(2, $fromVersions))->toBeFalse();
});

it('asks how to find the posts in no read of its own, however many cards a list has', function (string $look): void {
    app(Tenancy::class)->enter(1, function () use ($look): void {
        $category = eplCategory('tin');
        eplPost(1, [$category], ['vi' => 'published', 'en' => 'published']);
        $props = ['taxonomy_key' => $category->ulid, 'variant' => $look, 'limit' => 12, 'locale' => 'en'];
        $reads = static function () use ($props): int {
            app()->forgetInstance(PostsInLanguage::class);

            return count(eplQueries(static fn () => eplGrid($props)));
        };
        eplGrid($props);   // what a page reads once anyway
        $known = count(eplQueries(static fn () => eplGrid($props)));
        $one = $reads();
        foreach (range(2, 9) as $n) {
            eplPost($n, [$category], ['vi' => 'published', 'en' => 'published']);
        }

        expect($one)->toBe($known)->and($reads())->toBe($one);
    });
})->with(['list', 'news-cards', 'job']);

it('reads the newest posts in at most the three reads it took', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        eplSeed(eplCategory('tin'));
        $draw = static fn (): array => app(LatestPostsComponent::class)->data(['limit' => 5, 'locale' => 'en']);
        $draw();
        app()->forgetInstance(PostsInLanguage::class);

        expect(count(eplQueries($draw)))->toBe(2)
            // a block after the first one has nothing left to ask
            ->and(count(eplQueries($draw)))->toBe(1);
    });
});

/** A published page of website 1 in both languages holding the newest posts; returns its ulid. */
function eplPage(): string
{
    return app(Tenancy::class)->enter(1, function (): string {
        eplSeed(eplCategory('tin'));
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()->subHour(), 'meta' => []]);
        foreach (['vi' => 'trang', 'en' => 'page'] as $locale => $slug) {
            $page->translations()->create(['locale' => $locale, 'title' => $slug, 'slug' => $slug, 'status' => 'published', 'body' => ['blocks' => [['type' => 'latest_posts', 'props' => ['limit' => 5]]]]]);
            SiteRoute::query()->create(['locale' => $locale, 'path' => '/'.$slug, 'entry_id' => $page->id]);
        }

        return $page->ulid;
    });
}

it('lists the posts of the language a visitor\'s page is in', function (): void {
    eplPage();
    app()->forgetScopedInstances();

    $html = (string) $this->get('http://a.test/en/page')->assertOk()->getContent();

    expect($html)->toContain('href="/en/post-7"')->toContain('Post 4')
        ->not->toContain('Bài ')->not->toContain('Post 8')->not->toContain('Post 9');
});

it('previews a page with the posts of its language, whatever language the member reads the admin in', function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $ulid = eplPage();
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'epl-editor', ['entries.view', 'entries.edit.any']));
    app(TeamContext::class)->forget();
    app()->forgetScopedInstances();

    $html = (string) $this->actingAs($member)->withSession(['locale' => 'en'])
        ->get("http://a.test/admin/content/{$ulid}/preview?locale=vi")->assertOk()->getContent();

    expect($html)->toContain('Bài 5')->toContain('Bài 2')->not->toContain('Post 7')->not->toContain('/en/post-');
});

it('finds the category a shared block names by slug when its words are only in the default language', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = eplCategory('tin');
        eplSeed($category);
        // another category whose English slug is the first one's Vietnamese slug
        $other = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $other->translations()->create(['locale' => 'vi', 'name' => 'Mục khác', 'slug' => 'khac']);
        $other->translations()->create(['locale' => 'en', 'name' => 'Other section', 'slug' => 'tin']);
        eplPost(10, [$other->refresh()], ['en' => 'published']);
        $grid = ['type' => 'entry_grid', 'props' => ['taxonomy_slug' => 'tin', 'variant' => 'news-cards']];
        $block = ContentBlock::query()->create(['key' => 'tin-moi', 'name' => 'Khối tin', 'region' => 'inline', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [$grid]]]);
        $ulid = strtoupper($block->ulid);
        $expander = app(ReusableBlockExpander::class);
        $draw = static function (string $locale, array $blocks): string {
            app()->setLocale($locale);

            return app(BlockRenderer::class)->render(['blocks' => $blocks]);
        };
        $placed = static fn (string $locale): array => $expander->expand(['blocks' => [['type' => BlockReference::TYPE, 'props' => [BlockReference::PROP => $block->ulid]]]], [], $locale)['body']['blocks'];

        expect($draw('en', $placed('en')))->toContain('href="/en/post-4"')->not->toContain('Bài ')->not->toContain('post-10')
            ->and($draw('en', $expander->panels([$ulid], 'en')[$ulid]))->toContain('href="/en/post-4"')->not->toContain('post-10')
            ->and($draw('vi', $placed('vi')))->toContain('href="/bai-4"')->not->toContain('Post ')
            // a page's own block names its category in the page's language
            ->and($draw('en', [$grid]))->toContain('href="/en/post-10"')->not->toContain('post-4');
    });
});
