<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The category of «Danh sách bài viết» (entry_grid) and «Lưới sản phẩm» (product_grid) is chosen from
 * a list of the site's categories in the builder's block form, never typed as a slug or a key. The
 * list holds this site's categories of the block's kind (post categories / product categories), named
 * in the language being edited (a category with no name there reads its main-language name and says
 * so). A block saved before the key existed (only `taxonomy_slug`) opens with its category chosen and
 * is saved with the key. A category with no name in the language being edited is said under the field
 * (board 27 «catWarn»): visitors of that language see an empty list.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        ['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

/** A member of site 1 who may edit pages; call inside site 1's tenancy. */
function bcpMember(): User
{
    $user = User::factory()->create();
    grantRole($user, 'bcp-editor', ['entries.view', 'entries.create', 'entries.edit.any']);

    return $user->fresh() ?? $user;
}

/** A category of $vocabulary with names by language (slug = name in lower case, dashed). */
function bcpCategory(string $vocabulary, array $names, int $position = 1): Taxonomy
{
    $cat = Taxonomy::query()->create(['vocabulary' => $vocabulary, 'position' => $position]);
    foreach ($names as $locale => $name) {
        $cat->translations()->create(['locale' => $locale, 'name' => $name, 'slug' => str($name)->slug()->value()]);
    }

    return $cat->fresh() ?? $cat;
}

/**
 * A draft page of site 1 whose body (in each given language) is $blocks.
 *
 * @param  list<string>  $locales
 */
function bcpPage(User $by, array $blocks, array $locales = ['vi']): Entry
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $by->id, 'meta' => []]);
    foreach ($locales as $locale) {
        $entry->translations()->create(['locale' => $locale, 'title' => "Trang {$locale}", 'slug' => "trang-{$locale}", 'status' => 'draft', 'body' => ['blocks' => $blocks]]);
    }

    return $entry->fresh() ?? $entry;
}

function bcpOpen(User $member, Entry $page, string $locale = 'vi'): Testable
{
    // the full-screen builder draws every block's form (one shown at a time)
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => $locale])->call('openBuilder')->assertSet('builderOpen', true);
}

/** @return array<string, mixed> the stored props of the page's first block in $locale */
function bcpStoredProps(Entry $page, string $locale = 'vi'): array
{
    $body = EntryTranslation::query()->where('entry_id', $page->id)->where('locale', $locale)->firstOrFail()->body;

    return $body['blocks'][0]['props'] ?? [];
}

it('lists only this site\'s categories of the block\'s kind, named in the language edited', function (): void {
    $otherSite = app(Tenancy::class)->enter(2, fn (): Taxonomy => bcpCategory('post_cat', ['vi' => 'Tin site B']));

    app(Tenancy::class)->enter(1, function () use ($otherSite): void {
        $member = bcpMember();
        $news = bcpCategory('post_cat', ['vi' => 'Tin tức', 'en' => 'News']);
        $jobs = bcpCategory('post_cat', ['vi' => 'Tuyển dụng'], 2);
        $products = bcpCategory('product_cat', ['vi' => 'Máy bơm']);

        $page = bcpPage($member, [['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'taxonomy_key' => $news->ulid]]], ['vi', 'en']);

        bcpOpen($member, $page)
            ->assertSeeHtml('wire:model.live="blocks.0.props.taxonomy_key"')
            ->assertSeeHtml('value="'.$news->ulid.'"')
            ->assertSeeHtml('value="'.$jobs->ulid.'"')
            ->assertSee('Tin tức')
            ->assertDontSeeHtml('value="'.$products->ulid.'"')
            ->assertDontSeeHtml('value="'.$otherSite->ulid.'"')
            ->assertDontSee('Tin site B')
            // the old slug field is not drawn
            ->assertDontSeeHtml('blocks.0.props.taxonomy_slug');

        // in English: the English name, and the main-language name with a note where there is none
        bcpOpen($member, $page, 'en')
            ->assertSee('News')
            ->assertSee('Tuyển dụng '.__('entries.cat_pick_no_name', ['lang' => 'Tiếng Anh']));
    });
});

it('lists product categories for a product grid', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bcpMember();
        $news = bcpCategory('post_cat', ['vi' => 'Tin tức']);
        $pumps = bcpCategory('product_cat', ['vi' => 'Máy bơm']);

        $page = bcpPage($member, [['type' => 'product_grid', 'props' => ['heading' => 'SP', 'source' => 'category', 'taxonomy_key' => '']]]);

        bcpOpen($member, $page)
            ->assertSeeHtml('value="'.$pumps->ulid.'"')
            ->assertDontSeeHtml('value="'.$news->ulid.'"');
    });
});

it('saves the category picked as its key', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bcpMember();
        $news = bcpCategory('post_cat', ['vi' => 'Tin tức']);
        $page = bcpPage($member, [['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'taxonomy_key' => '']]]);

        bcpOpen($member, $page)
            ->set('blocks.0.props.taxonomy_key', $news->ulid)
            ->call('save')
            ->assertHasNoErrors();

        expect(bcpStoredProps($page))->toMatchArray(['taxonomy_key' => $news->ulid])
            ->and(bcpStoredProps($page))->not->toHaveKey('taxonomy_slug');
    });
});

it('opens an old block saved with a slug with its category chosen, and saves it by key', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bcpMember();
        $news = bcpCategory('post_cat', ['vi' => 'Tin tức']);
        $page = bcpPage($member, [['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'taxonomy_slug' => 'tin-tuc']]]);

        $c = bcpOpen($member, $page)->assertSet('blocks.0.props.taxonomy_key', $news->ulid);
        expect($c->get('blocks.0.props'))->not->toHaveKey('taxonomy_slug');

        $c->set('blocks.0.props.heading', 'Tin mới')->call('save')->assertHasNoErrors();

        expect(bcpStoredProps($page))->toMatchArray(['taxonomy_key' => $news->ulid, 'heading' => 'Tin mới'])
            ->and(bcpStoredProps($page))->not->toHaveKey('taxonomy_slug');
    });
});

it('keeps an old slug that names no category as it is', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bcpMember();
        bcpCategory('post_cat', ['vi' => 'Tin tức']);
        $page = bcpPage($member, [['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'taxonomy_slug' => 'khong-co']]]);

        $c = bcpOpen($member, $page);
        expect($c->get('blocks.0.props.taxonomy_slug'))->toBe('khong-co')
            ->and($c->get('blocks.0.props.taxonomy_key') ?? '')->toBe('');
    });
});

it('says under the field when the category chosen has no name in the language edited', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bcpMember();
        $jobs = bcpCategory('post_cat', ['vi' => 'Tuyển dụng']);
        $page = bcpPage($member, [['type' => 'entry_grid', 'props' => ['heading' => 'Việc', 'taxonomy_key' => $jobs->ulid]]], ['vi', 'en']);

        bcpOpen($member, $page, 'en')->assertSee(__('entries.cat_pick_warn', ['lang' => 'Tiếng Anh']));
        bcpOpen($member, $page)->assertDontSee(__('entries.cat_pick_warn', ['lang' => 'Tiếng Việt']));
    });
});

it('reads the categories once per kind however many grids the page holds', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bcpMember();
        $news = bcpCategory('post_cat', ['vi' => 'Tin tức']);
        $grid = ['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'taxonomy_key' => $news->ulid]];
        $one = bcpOpen($member, bcpPage($member, [$grid]));
        $five = bcpOpen($member, bcpPage($member, array_fill(0, 5, $grid)));

        $count = static function (Testable $c): int {
            return countQueries(fn () => $c->call('toggleBlock', 0)->call('toggleBlock', 0));
        };
        $count($one); // warm up
        $count($five);

        expect($count($five))->toBe($count($one));
    });
});

it('does not save a category picked by a member who lost the right to edit', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $member = bcpMember();
        $news = bcpCategory('post_cat', ['vi' => 'Tin tức']);
        $page = bcpPage($member, [['type' => 'entry_grid', 'props' => ['heading' => 'Tin', 'taxonomy_key' => '']]]);
        $c = bcpOpen($member, $page);

        $member->roles()->firstOrFail()->revokePermissionTo('entries.edit.any');

        try {
            $c->set('blocks.0.props.taxonomy_key', $news->ulid)->call('save');
        } catch (Throwable) {
            // refused: either way nothing is stored
        }

        expect(bcpStoredProps($page)['taxonomy_key'] ?? '')->toBe('');
    });
});
