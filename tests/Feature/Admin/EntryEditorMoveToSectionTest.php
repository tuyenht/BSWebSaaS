<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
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

function emsSection(string $key, int $order = 1, int $site = 1, ?string $type = 'post'): Taxonomy
{
    $root = emsCategory($key, null, $site);
    app(Tenancy::class)->enter($site, function () use ($key, $order, $root, $type): void {
        ContentSection::query()->create([
            'key' => $key, 'label' => Str::headline($key), 'entry_type' => $type, 'taxonomy_id' => $root->id,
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

function emsPost(Taxonomy $category, string $slug = 'may-tien-moi'): Entry
{
    return app(Tenancy::class)->enter(1, function () use ($category, $slug): Entry {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Máy tiện mới', 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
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
        $targets = $editor->instance()->moveChoices()['targets'];

        expect(array_column($targets, 'key'))->toBe(['du-an', 'dich-vu', 'tuyen-dung', 'van-hoa'])
            ->and($targets[0]['categories'])->toBe([
                ['ulid' => $projects->ulid, 'label' => 'Du An', 'root' => true],
                ['ulid' => $factories->ulid, 'label' => 'Nha May', 'root' => false],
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
            ->call('moveToSection', 'du-an', $factories->ulid)
            ->assertHasNoErrors();

        // a draft has no address yet, so the toast says only where it went
        $editor->assertJs('window.bsLeaveTo('.Js::encode(route('admin.entries.edit', ['ulid' => $post->ulid])).', '
            .Js::encode(['text' => __('entries.move.done', ['section' => 'Du An', 'category' => 'Nha May'])]).')');
    });

    expect(emsCategories($post))->toBe([$factories->id]);
});

it('refuses to move while the builder holds block text that is not saved', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $factories = emsCategory('nha-may', emsSection('du-an', 2));
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $factories): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            // the block text and the move arrive in one request, as the builder's deferred fields send them
            ->update(
                calls: [['method' => 'moveToSection', 'params' => ['du-an', $factories->ulid], 'path' => '']],
                updates: ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Typed in a block, not saved yet']]]],
            )
            ->assertHasErrors(['move']);
    });

    expect(emsCategories($post))->toBe([$events->id]);
});

it('refuses to move while the form holds text that is not saved, and moves once it is saved', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $factories = emsCategory('nha-may', emsSection('du-an', 2));
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($events);

    $editor = null;
    app(Tenancy::class)->enter(1, function () use ($member, $post, $factories, &$editor): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('excerpt', 'Typed, not saved yet')
            ->call('moveToSection', 'du-an', $factories->ulid)
            ->assertHasErrors(['move'])
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(__('entries.move.err_unsaved')));
    });

    expect(emsCategories($post))->toBe([$events->id]);

    app(Tenancy::class)->enter(1, function () use ($editor, $factories): void {
        $editor->call('save')->call('moveToSection', 'du-an', $factories->ulid)->assertHasNoErrors();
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
        $open->call('moveToSection', 'du-an', $factories->ulid)->assertForbidden();

        $this->actingAs($editor);
        Livewire::actingAs($editor)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('moveToSection', 'du-an', $theirs->ulid)
            ->assertHasErrors(['move'])
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(__('entries.move.err_category_invalid')));

        Livewire::actingAs($editor)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('moveToSection', 'tuyen-dung', $jobs->ulid)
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
            ->call('moveToSection', 'du-an', $factories->ulid)->assertHasNoErrors();

        // the old tab saves: asked first (the main category changed), then «Giữ bản của tôi» is refused
        $old->set('title', 'Máy tiện mới nhất')->call('save');
        expect($old->get('stale'))->not->toBeNull();
        $old->call('keepMine');
        expect($old->errors()->first('categoryId'))->toBe(__('entries.move.err_moved_elsewhere'));
    });

    expect(emsCategories($post))->toBe([$factories->id]);
});

it('sends the dialog category keys only, and refuses an id sent in place of a key, nothing moved', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $factories = emsCategory('nha-may', emsSection('du-an', 2));
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $factories): void {
        $targets = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->instance()->moveChoices()['targets'];
        foreach ($targets as $target) {
            foreach ($target['categories'] as $category) {
                expect(array_keys($category))->toBe(['ulid', 'label', 'root'])
                    ->and($category['ulid'])->toBeString()->not->toBeNumeric();
            }
        }
        expect($targets)->not->toBe([])->and(json_encode($targets))->not->toContain('"id"');

        foreach ([$factories->id, (string) $factories->id] as $id) {
            Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
                ->call('moveToSection', 'du-an', $id)
                ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(__('entries.move.err_category_invalid')));
        }
    });

    expect(emsCategories($post))->toBe([$events->id]);
});

it('offers only the sections the move takes a post into, and a limited member only the categories inside their limits', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $projects = emsSection('du-an', 2);
    $factories = emsCategory('nha-may', $projects);
    emsCategory('kho', $projects);
    emsCategory('ky-thuat', emsSection('tuyen-dung', 3));
    // a section with no entry type: the move never takes a post there
    emsCategory('mau', emsSection('tai-lieu', 4, type: null));
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $limited = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit');
    app(Tenancy::class)->enter(1, function () use ($limited, $events, $factories): void {
        foreach ([$events, $factories] as $inside) {
            MemberCategoryScope::query()->create(['user_id' => $limited->id, 'taxonomy_id' => $inside->id]);
        }
        app(CategoryScopes::class)->forget();
    });
    $post = emsPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $limited, $post, $factories): void {
        $all = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->instance()->moveChoices()['targets'];
        expect(array_column($all, 'key'))->toBe(['du-an', 'tuyen-dung']);

        $mine = Livewire::actingAs($limited)->test(Editor::class, ['ulid' => $post->ulid])->instance()->moveChoices()['targets'];
        expect($mine)->toBe([['key' => 'du-an', 'label' => 'Du An', 'categories' => [['ulid' => $factories->ulid, 'label' => 'Nha May', 'root' => false]]]]);

        // what it offers goes through
        Livewire::actingAs($limited)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('moveToSection', 'du-an', $factories->ulid)->assertHasNoErrors();
    });

    expect(emsCategories($post))->toBe([$factories->id]);
});

it('keeps a form opened on a post under no section from filing it back once it was moved into the section it is listed under', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $loose = emsCategory('rieng');
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($loose);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $events): void {
        $old = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid]);
        expect($old->get('looseHome'))->toBeTrue()->and($old->get('sectionKey'))->toBe('tin-tuc');
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('moveToSection', 'tin-tuc', $events->ulid)->assertHasNoErrors();

        $old->set('title', 'Máy tiện mới nhất')->call('save');
        expect($old->get('stale'))->not->toBeNull();
        $old->call('keepMine');
        expect($old->errors()->first('categoryId'))->toBe(__('entries.move.err_moved_elsewhere'));
    });

    expect(emsCategories($post))->toBe([$events->id]);
});

it('saves a post under no section again after the form filed it under the section it is listed under', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $loose = emsCategory('rieng');
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($loose);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $events): void {
        $form = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('toggleCategory', $events->ulid)
            ->call('setMainCategory', $events->ulid)
            ->call('save')
            ->assertHasNoErrors();
        expect($form->get('looseHome'))->toBeFalse();

        $form->set('title', 'Máy tiện mới nhất')->call('save')->assertHasNoErrors();
    });

    expect(emsCategories($post)[0])->toBe($events->id);
});

it('never refuses a save because of a section with no entry type: a post under one is filed into the listed section by its form', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    $sample = emsCategory('mau', emsSection('tai-lieu', 2, type: null));
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($sample);
    $other = emsPost($events, 'bai-khac');

    app(Tenancy::class)->enter(1, function () use ($member, $post, $other, $events): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $other->ulid])
            ->set('title', 'Bài khác')->call('save')->assertHasNoErrors();

        $form = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid]);
        expect($form->get('sectionKey'))->toBe('tin-tuc');
        $form->call('toggleCategory', $events->ulid)
            ->call('setMainCategory', $events->ulid)
            ->call('save')
            ->assertHasNoErrors();
    });

    expect(emsCategories($post)[0])->toBe($events->id);
});

it('offers no section for a post the move refuses whatever the target, with the reason: an open pending change, an approval workflow where it is, a category outside a limited member\'s limits', function (): void {
    $newsRoot = emsSection('tin-tuc');
    $events = emsCategory('su-kien', $newsRoot);
    $notices = emsCategory('thong-bao', $newsRoot);
    $factories = emsCategory('nha-may', emsSection('du-an', 2));
    $jobs = emsCategory('ky-thuat', emsSection('tuyen-dung', 3));
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true));
    $member = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit');
    $limited = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $changed = emsPost($events, 'co-ban-sua');
    $governed = emsPost($jobs, 'tuyen-tho');
    $outside = emsPost($events, 'hai-muc');
    app(Tenancy::class)->enter(1, function () use ($member, $limited, $changed, $outside, $events, $notices, $factories): void {
        app(PublishEntry::class)->handle($changed, 'vi', $member);
        EntryDraft::query()->create(['entry_id' => $changed->id, 'content' => ['v' => 1, 'locales' => ['vi' => ['title' => 'Bản sửa']]]]);
        // the main category inside the limits, a second one outside them
        $outside->assignCategories([$events->id, $notices->id]);
        foreach ([$events, $factories] as $inside) {
            MemberCategoryScope::query()->create(['user_id' => $limited->id, 'taxonomy_id' => $inside->id]);
        }
        app(CategoryScopes::class)->forget();
    });

    app(Tenancy::class)->enter(1, function () use ($member, $limited, $changed, $governed, $outside, $factories): void {
        foreach ([[$member, $changed, 'change_open', __('entries.move.err_change_open')],
            [$member, $governed, 'source_governed', __('entries.move.err_source_governed', ['section' => 'Tuyen Dung'])],
            [$limited, $outside, 'outside_limits', app(CategoryScopes::class)->refusal($limited)]] as [$who, $post, $reason, $why]) {
            expect(Livewire::actingAs($who)->test(Editor::class, ['ulid' => $post->ulid])->instance()->moveChoices())
                ->toBe(['refused' => $reason, 'why' => $why, 'targets' => []]);
        }

        // the move refuses them the same way
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $changed->ulid])->call('moveToSection', 'du-an', $factories->ulid)
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(__('entries.move.err_change_open')));
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $governed->ulid])->call('moveToSection', 'du-an', $factories->ulid)
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(__('entries.move.err_source_governed', ['section' => 'Tuyen Dung'])));
        Livewire::actingAs($limited)->test(Editor::class, ['ulid' => $outside->ulid])->call('moveToSection', 'du-an', $factories->ulid)
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(app(CategoryScopes::class)->refusal($limited)));
    });

    expect(emsCategories($changed))->toBe([$events->id])
        ->and(emsCategories($governed))->toBe([$jobs->id])
        ->and(emsCategories($outside))->toBe([$events->id, $notices->id]);
});

it('leaves out a section with an approval workflow the member may not send posts into for review', function (): void {
    $events = emsCategory('su-kien', emsSection('tin-tuc'));
    emsCategory('nha-may', emsSection('du-an', 2));
    $jobs = emsCategory('ky-thuat', emsSection('tuyen-dung', 3));
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true));
    $sender = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit');
    $noSend = emsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish');
    $post = emsPost($events);

    app(Tenancy::class)->enter(1, function () use ($sender, $noSend, $post, $jobs): void {
        $theirs = Livewire::actingAs($sender)->test(Editor::class, ['ulid' => $post->ulid])->instance()->moveChoices();
        $mine = Livewire::actingAs($noSend)->test(Editor::class, ['ulid' => $post->ulid])->instance()->moveChoices();

        expect(array_column($theirs['targets'], 'key'))->toBe(['du-an', 'tuyen-dung'])
            ->and($mine['refused'])->toBeNull()
            ->and(array_column($mine['targets'], 'key'))->toBe(['du-an']);

        // the one left out is the one the move refuses
        Livewire::actingAs($noSend)->test(Editor::class, ['ulid' => $post->ulid])->call('moveToSection', 'tuyen-dung', $jobs->ulid)
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(__('entries.move.err_target_forbidden', ['section' => 'Tuyen Dung'])));
    });

    expect(emsCategories($post))->toBe([$events->id]);
});
