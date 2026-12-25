<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Builder\FieldGroups;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\ComponentRegistry;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The builder's panel for what a list block narrows, orders and skips: switches that say what the page does,
 * only the choices that do something for the block's source, and a line when the filters leave nothing.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @param  array<string, mixed>  $props */
function blfBuilder(string $type, array $props): Testable
{
    $user = User::factory()->create();
    grantRole($user, 'blf-editor', ['entries.create', 'entries.edit.any', 'entries.view']);

    return Livewire::actingAs($user->fresh())->test(Editor::class)
        ->set('title', 'Trang lọc '.Str::lower(Str::random(8)))
        ->call('openBuilder')
        ->set('blocks', [['type' => $type, 'props' => $props]]);
}

function blfCommerce(): void
{
    SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => 'commerce']]);
}

function blfCategory(): string
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin', 'slug' => 'tin']);

    return (string) $category->refresh()->ulid;
}

/** The switch of one choice on the panel, or '' when it is not drawn. */
function blfSwitch(Testable $c, string $prop): string
{
    return preg_match('/<button[^>]*id="pb-lf-0-'.$prop.'"[^>]*>/', $c->html(), $found) === 1 ? $found[0] : '';
}

it('offers a product block the choices its source uses', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        blfCommerce();
        $c = blfBuilder('product_grid', []);
        expect(blfSwitch($c, 'featured_only'))->toContain('role="switch"')->toContain('aria-checked="false"')
            ->and(blfSwitch($c, 'on_sale_only'))->not->toBe('');
        $c->assertSee('Giá thấp → cao')->assertSee('Bỏ qua mấy sản phẩm đầu')
            ->call('setListFilter', 0, 'featured_only', true)
            ->assertSet('blocks.0.props.featured_only', true)
            ->call('stepListOffset', 0, 1)
            ->assertSet('blocks.0.props.offset', 1)
            ->assertSee('Bỏ qua 1 sản phẩm đầu');
        expect(blfSwitch($c, 'featured_only'))->toContain('aria-checked="true"');

        $c->set('blocks.0.props.source', 'picked');
        expect(blfSwitch($c, 'featured_only'))->toBe('')->and(blfSwitch($c, 'on_sale_only'))->toBe('');
        $c->assertDontSee('Bỏ qua mấy sản phẩm đầu')
            ->call('setListFilter', 0, 'on_sale_only', true)
            ->call('stepListOffset', 0, 1);
        expect($c->get('blocks.0.props'))->not->toHaveKey('on_sale_only')->toHaveKey('featured_only', true)->toHaveKey('offset', 1);
    });
});

it('offers no sale and no price order on a website that shows no price, but lets a saved one be turned off', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = blfBuilder('product_grid', []);
        expect(blfSwitch($c, 'on_sale_only'))->toBe('')->and(blfSwitch($c, 'featured_only'))->not->toBe('');
        $c->assertDontSee('Giá thấp → cao');

        $c = blfBuilder('product_grid', ['on_sale_only' => true, 'sort' => 'price_asc']);
        expect(blfSwitch($c, 'on_sale_only'))->toContain('aria-checked="true"');
        $c->assertSee('Giá thấp → cao')->assertDontSee('Giá cao → thấp')
            ->call('setListFilter', 0, 'on_sale_only', false);
        // the switch pressed is gone: the focus is on the one before it
        expect(blfSwitch($c, 'on_sale_only'))->toBe('')
            ->and((string) json_encode($c->effects['xjs'] ?? []))->toContain('pb-lf-0-featured_only');
        $c->call('setListFilter', 0, 'featured_only', true);
        expect((string) json_encode($c->effects['xjs'] ?? []))->not->toContain('pb-lf-0-featured_only');
    });
});

it('offers an article block the choices its source uses', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = blfBuilder('entry_grid', []);
        expect(blfSwitch($c, 'include_children'))->toBe('')->and(blfSwitch($c, 'has_cover'))->toContain('aria-checked="false"');

        // saved without the choice: the switch says what the page draws
        $c->set('blocks.0.props.taxonomy_key', blfCategory());
        expect(blfSwitch($c, 'include_children'))->toContain('aria-checked="false"');
        $c->set('blocks.0.props.variant', 'job');
        expect(blfSwitch($c, 'include_children'))->toContain('aria-checked="true"');

        $c->call('setListFilter', 0, 'include_children', false)->assertSet('blocks.0.props.include_children', false)
            ->set('blocks.0.props.sort', 'oldest')->assertSee(__('entries.pb.src_hint_posts_category_oldest'))
            ->set('blocks.0.props.source', 'picked');
        foreach (['include_children', 'has_cover'] as $prop) {
            expect(blfSwitch($c, $prop))->toBe('');
        }
    });
});

it('changes only a filter the block has', function (string $type, string $prop): void {
    app(Tenancy::class)->enter(1, function () use ($type, $prop): void {
        blfCommerce();
        $c = blfBuilder($type, ['heading' => 'X'])->call('setListFilter', 0, $prop, true)->call('setListFilter', 7, $prop, true);
        expect($c->get('blocks.0.props'))->toBe(['heading' => 'X']);
    });
})->with([
    'a tick of the cards' => ['product_grid', 'show_price'],
    'another block\'s' => ['product_grid', 'has_cover'],
    'no such prop' => ['entry_grid', 'locale'],
    'a text' => ['entry_grid', 'heading'],
    'a block without filters' => ['faq', 'featured_only'],
]);

it('says when the filters leave nothing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $note = __('entries.disp_state_empty_note');
        $key = blfCategory();

        blfBuilder('product_grid', [])->assertDontSee($note);
        blfBuilder('product_grid', ['featured_only' => true])->assertSee($note);
        blfBuilder('product_grid', ['featured_only' => true, 'source' => 'picked'])->assertDontSee($note);
        blfBuilder('entry_grid', ['has_cover' => true, 'taxonomy_key' => $key])->assertSee($note);
        // job cards saved without the choice draw one level; the only post with a cover is two levels down
        $top = Taxonomy::query()->where('ulid', $key)->firstOrFail();
        app(TaxonomyPaths::class)->refreshBranch($top->id);
        $parent = $top;
        foreach (['mot', 'hai'] as $slug) {
            $parent = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $parent->id, 'position' => 0]);
            app(TaxonomyPaths::class)->refreshBranch($parent->id);
        }
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subHour(), 'meta' => ['image_url' => 'https://a.test/x.jpg']]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Bài', 'slug' => 'bai-blf', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/bai-blf', 'entry_id' => $post->id]);
        $post->assignCategories([$parent->id]);
        $job = ['has_cover' => true, 'taxonomy_key' => $key, 'variant' => 'job'];
        blfBuilder('entry_grid', $job)->assertSee($note);
        blfBuilder('entry_grid', $job + ['include_children' => true])->assertDontSee($note);
        // without a category the filter is not why
        blfBuilder('entry_grid', ['has_cover' => true])->assertDontSee($note);
    });
});

it('starts a new article block with the categories below, and saves the filters off until they are chosen', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $blocks = blfBuilder('entry_grid', [])->set('blocks', [])->call('addBlock', 'entry_grid')->call('addBlock', 'product_grid')->get('blocks');

        expect($blocks[0]['props'])->toHaveKey('include_children', true)->toHaveKey('sort', 'newest')->not->toHaveKey('has_cover')
            ->and($blocks[1]['props'])->toHaveKey('offset', 0)->not->toHaveKeys(['featured_only', 'on_sale_only']);
    });
});

it('saves the new values and refuses forged ones', function (string $type, array $props, bool $saved): void {
    app(Tenancy::class)->enter(1, function () use ($type, $props, $saved): void {
        expect(Validator::make(['blocks' => [['type' => $type, 'props' => $props]]], ['blocks' => [app(ValidPageJson::class)]])->passes())->toBe($saved);
    });
})->with([
    ['product_grid', ['featured_only' => true, 'on_sale_only' => false, 'sort' => 'price_desc', 'offset' => 20], true],
    ['entry_grid', ['include_children' => true, 'has_cover' => true, 'sort' => 'oldest'], true],
    ['product_grid', ['featured_only' => 'yes'], false],
    ['product_grid', ['offset' => 21], false],
    ['entry_grid', ['sort' => 'price_asc'], false],
    ['entry_grid', ['include_children' => 1], false],
]);

it('keeps the source fields of both blocks in the order the panel asks them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $registry = app(ComponentRegistry::class);
        $src = static fn (string $type): array => array_column(FieldGroups::build(['type' => $type, 'props' => []], $registry->schemaFor($type), 'vi'), 'places', 'key')['src'];

        expect($src('product_grid'))->toBe(['source', 'taxonomy_key', 'product_keys', 'featured_only', 'on_sale_only', 'sort', 'limit', 'offset'])
            ->and($src('entry_grid'))->toBe(['source', 'entry_keys', 'taxonomy_key', 'include_children', 'has_cover', 'sort', 'limit', 'offset']);
    });
});
