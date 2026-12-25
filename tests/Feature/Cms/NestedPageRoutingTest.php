<?php

use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;

/*
 * Page URL composition. By default a page is FLAT (`/slug`) even with a parent — `parent_id` is
 * admin tree-grouping only. When the site's `pages` permalink pattern is `nested`, a child page's
 * URL is prefixed by its parent's path (design §3a tree) and renaming a parent moves every published
 * descendant's route, leaving a 301 so old deep links keep resolving.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function publishNestedPage(User $editor, string $slug, string $title, ?int $parentId = null): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $editor->id, 'parent_id' => $parentId]);
    $page->translations()->create([
        'locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft',
        'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => $title]]]],
    ]);
    app(PublishEntry::class)->handle($page->fresh(), 'vi', $editor->fresh());

    return $page->fresh();
}

/** Opt the current site into nested page URLs (default is flat). Call inside the tenancy context. */
function enableNestedPages(): void
{
    SiteSetting::query()->updateOrCreate(
        ['group_name' => 'permalinks', 'key' => 'pages'],
        ['value' => ['pattern' => 'nested']],
    );
}

it('composes a nested page path from its parent chain', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        enableNestedPages();
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish']);
        $parent = publishNestedPage($editor, 'dich-vu', 'Dịch vụ');
        $child = publishNestedPage($editor, 'thiet-ke-web', 'Thiết kế web', $parent->id);

        expect(app(PathBuilder::class)->forEntry($child->fresh(), 'vi', 'thiet-ke-web'))->toBe('/dich-vu/thiet-ke-web')
            ->and(SiteRoute::query()->where('entry_id', $child->id)->value('path'))->toBe('/dich-vu/thiet-ke-web');
    });
});

it('resolves a nested page on the storefront', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        enableNestedPages();
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish']);
        $parent = publishNestedPage($editor, 'dich-vu', 'Dịch vụ');
        publishNestedPage($editor, 'thiet-ke-web', 'Thiết kế web', $parent->id);
    });

    $this->get('http://a.test/dich-vu/thiet-ke-web')->assertOk();
});

it('cascades a 301 to descendants when a parent slug changes', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        enableNestedPages();
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish']);
        $parent = publishNestedPage($editor, 'dich-vu', 'Dịch vụ');
        $child = publishNestedPage($editor, 'thiet-ke-web', 'Thiết kế web', $parent->id);

        $parent->translationFor('vi')->update(['slug' => 'dich-vu-moi']);
        app(RouteSync::class)->sync($parent->fresh(), 'vi', 'dich-vu-moi');
        app(RouteSync::class)->syncDescendants($parent->fresh(), 'vi');

        expect(SiteRoute::query()->where('entry_id', $child->id)->value('path'))->toBe('/dich-vu-moi/thiet-ke-web')
            ->and(Redirect::query()->where('from_path', '/dich-vu/thiet-ke-web')->where('to_path', '/dich-vu-moi/thiet-ke-web')->exists())->toBeTrue();
    });

    $this->get('http://a.test/dich-vu/thiet-ke-web')->assertRedirect('http://a.test/dich-vu-moi/thiet-ke-web');
    $this->get('http://a.test/dich-vu-moi/thiet-ke-web')->assertOk();
});

it('keeps a page flat by default even when it has a parent', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish']);
        $parent = publishNestedPage($editor, 'dich-vu', 'Dịch vụ');
        $child = publishNestedPage($editor, 'thiet-ke-web', 'Thiết kế web', $parent->id);

        expect(app(PathBuilder::class)->forEntry($child->fresh(), 'vi', 'thiet-ke-web'))->toBe('/thiet-ke-web')
            ->and(SiteRoute::query()->where('entry_id', $child->id)->value('path'))->toBe('/thiet-ke-web');
    });

    $this->get('http://a.test/thiet-ke-web')->assertOk();
});

it('composes the path of a page that is not saved yet without a deprecation', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        enableNestedPages();
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish']);
        $parent = publishNestedPage($editor, 'dich-vu', 'Dịch vụ');
        $this->withoutDeprecationHandling();

        expect(app(PathBuilder::class)->forEntry(new Entry(['type' => 'page']), 'vi', 'x'))->toBe('/x')
            ->and(app(PathBuilder::class)->forEntry(new Entry(['type' => 'page', 'parent_id' => $parent->id]), 'vi', 'x'))->toBe('/dich-vu/x');
    });
});

it('gives a live sub-page\'s unpublished text no address when its parent moves', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        enableNestedPages();
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish']);
        $parent = publishNestedPage($editor, 'dich-vu', 'Dịch vụ');
        $child = publishNestedPage($editor, 'thiet-ke-web', 'Thiết kế web', $parent->id);
        $child->translations()->create(['locale' => 'en', 'title' => 'Web design', 'slug' => 'web-design', 'status' => 'draft', 'body' => ['blocks' => []]]);

        app(RouteSync::class)->syncDescendants($parent->fresh(), 'en');
        expect(SiteRoute::query()->where('entry_id', $child->id)->pluck('locale')->all())->toBe(['vi']);

        // published, it follows its parent
        $child->translations()->where('locale', 'en')->update(['status' => 'published']);
        app(RouteSync::class)->syncDescendants($parent->fresh(), 'en');
        expect(SiteRoute::query()->where('entry_id', $child->id)->orderBy('locale')->pluck('locale')->all())->toBe(['en', 'vi']);

        // and still does once it has an address, rewritten or not
        $child->translations()->where('locale', 'vi')->update(['status' => 'draft']);
        $parent->translationFor('vi')->update(['slug' => 'dich-vu-moi']);
        app(RouteSync::class)->sync($parent->fresh(), 'vi', 'dich-vu-moi');
        app(RouteSync::class)->syncDescendants($parent->fresh(), 'vi');
        expect(SiteRoute::query()->where('entry_id', $child->id)->where('locale', 'vi')->value('path'))->toBe('/dich-vu-moi/thiet-ke-web');
    });
});
