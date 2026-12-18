<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * The post editor's «Chuyển sang mục khác…»: what it offers is read only when the dialog asks
 * (drawing the editor costs the same however many sections the website has), the move is judged on
 * the server whatever the page sends, and a form left open in another tab cannot file the post
 * back where it was.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function emsCategory(string $slug, ?Taxonomy $parent = null, int $site = 1): Taxonomy
{
    return app(Tenancy::class)->enter($site, function () use ($slug, $parent): Taxonomy {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $parent?->id]);
        $category->translations()->create(['locale' => 'vi', 'name' => Str::headline($slug), 'slug' => $slug]);
        app(TaxonomyPaths::class)->refreshBranch($category->id);

        return $category->fresh() ?? $category;
    });
}

function emsSection(string $key, int $order = 1, int $site = 1): Taxonomy
{
    $root = emsCategory($key, null, $site);
    app(Tenancy::class)->enter($site, function () use ($key, $order, $root): void {
        ContentSection::query()->create([
            'key' => $key, 'label' => Str::headline($key), 'entry_type' => 'post', 'taxonomy_id' => $root->id,
            'permission_prefix' => 'entries', 'sort_order' => $order,
        ]);
        SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => $key, 'value' => ['pattern' => 'category']]);
    });

    return $root;
}

function emsMember(string ...$rights): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'ems-'.substr(md5(implode(',', $rights)), 0, 10), $rights));

    return $user->fresh() ?? $user;
}

function emsPost(Taxonomy $category): Entry
{
    return app(Tenancy::class)->enter(1, function () use ($category): Entry {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Máy tiện mới', 'slug' => 'may-tien-moi', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $post->assignCategories([$category->id]);

        return $post->fresh() ?? $post;
    });
}

/** @return list<int> */
function emsCategories(Entry $post): array
{
    return app(Tenancy::class)->enter(1, fn (): array => array_map('intval', DB::table('entry_taxonomies')
        ->where('entry_id', $post->id)->where('position', '<', Entry::FACET_POSITION_BASE)->orderBy('position')->pluck('taxonomy_id')->all()));
}

function emsEditorQueries(User $member, Entry $post): int
{
    app()->forgetScopedInstances();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return app(Tenancy::class)->enter(1, fn (): int => countQueries(fn () => Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])));
}

it('draws the editor with the same queries however many sections there are, and reads the move targets only when asked', function (): void {
    $news = emsSection('tin-tuc');
    $events = emsCategory('su-kien', $news);
    $projects = emsSection('du-an', 2);
    $factories = emsCategory('nha-may', $projects);
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($events);

    emsEditorQueries($member, $post);   // the first draw also fills what every later one reuses
    $few = emsEditorQueries($member, $post);
    foreach (['dich-vu', 'tuyen-dung', 'van-hoa'] as $i => $key) {
        emsCategory($key.'-con', emsSection($key, 3 + $i));
    }
    expect(emsEditorQueries($member, $post))->toBe($few);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $projects, $factories): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid]);
        $targets = $editor->instance()->moveChoices();

        expect(array_column($targets, 'key'))->toBe(['du-an', 'dich-vu', 'tuyen-dung', 'van-hoa'])
            ->and($targets[0]['categories'])->toBe([
                ['id' => $projects->id, 'label' => 'Du An', 'root' => true],
                ['id' => $factories->id, 'label' => 'Nha May', 'root' => false],
            ]);
    });
});

it('moves the post and opens its editor again, saying where it went', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $factories = emsCategory('nha-may', emsSection('du-an', 2));
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $factories): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('moveToSection', 'du-an', $factories->id)
            ->assertHasNoErrors();

        // a draft has no address yet, so the toast says only where it went
        $editor->assertJs('window.bsLeaveTo('.Js::encode(route('admin.entries.edit', ['ulid' => $post->ulid])).', '
            .Js::encode(['text' => __('entries.move.done', ['section' => 'Du An', 'category' => 'Nha May'])]).')');
    });

    expect(emsCategories($post))->toBe([$factories->id]);
});

it('judges the move on the server: no edit right, another website\'s category, a section the member may not send into', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $factories = emsCategory('nha-may', emsSection('du-an', 2));
    $jobs = emsCategory('ky-thuat', emsSection('tuyen-dung', 3));
    $theirs = emsCategory('khach-b', emsSection('chi-b', 1, 2), 2);
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true));
    $editor = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $viewer = emsMember('entries.view');
    $post = emsPost($events);

    app(Tenancy::class)->enter(1, function () use ($editor, $viewer, $post, $factories, $jobs, $theirs): void {
        $open = Livewire::actingAs($editor)->test(Editor::class, ['ulid' => $post->ulid]);

        $this->actingAs($viewer);
        $open->call('moveToSection', 'du-an', $factories->id)->assertForbidden();

        $this->actingAs($editor);
        Livewire::actingAs($editor)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('moveToSection', 'du-an', $theirs->id)
            ->assertHasErrors(['move'])
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(__('entries.move.err_category_invalid')));

        Livewire::actingAs($editor)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('moveToSection', 'tuyen-dung', $jobs->id)
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(__('entries.move.err_target_forbidden', ['section' => 'Tuyen Dung'])));
    });

    expect(emsCategories($post))->toBe([$events->id]);
});

it('keeps a form left open before the move from filing the post back where it was', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $factories = emsCategory('nha-may', emsSection('du-an', 2));
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $factories): void {
        $old = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid]);
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('moveToSection', 'du-an', $factories->id)->assertHasNoErrors();

        // the old tab saves: asked first (the main category changed), then «Giữ bản của tôi» is refused
        $old->set('title', 'Máy tiện mới nhất')->call('save');
        expect($old->get('stale'))->not->toBeNull();
        $old->call('keepMine');
        expect($old->errors()->first('categoryId'))->toBe(__('entries.move.err_moved_elsewhere'));
    });

    expect(emsCategories($post))->toBe([$factories->id]);
});
