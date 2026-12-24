<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Support\Categories\CategorySections;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The post editor's «Chuyển sang mục khác…» dialog (board 07): the ⋮ item, the choices it lists, the lines
 * that follow the picked section, the locked «Chuyển bài» while text is not saved, the refusal in the same
 * dialog and the move itself. The move's own rules are in EntryEditorMoveToSectionTest.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

function emdCategory(string $slug, ?Taxonomy $parent = null): Taxonomy
{
    return app(Tenancy::class)->enter(1, function () use ($slug, $parent): Taxonomy {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $parent?->id]);
        $category->translations()->create(['locale' => 'vi', 'name' => Str::headline($slug), 'slug' => $slug]);
        app(TaxonomyPaths::class)->refreshBranch($category->id);

        return $category->fresh() ?? $category;
    });
}

function emdSection(string $key, int $order = 1, string $pattern = 'category'): Taxonomy
{
    $root = emdCategory($key);
    app(Tenancy::class)->enter(1, function () use ($key, $order, $root, $pattern): void {
        ContentSection::query()->create([
            'key' => $key, 'label' => Str::headline($key), 'entry_type' => 'post', 'taxonomy_id' => $root->id,
            'permission_prefix' => 'entries', 'sort_order' => $order,
        ]);
        SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => $key, 'value' => ['pattern' => $pattern]]);
    });

    return $root;
}

function emdMember(string ...$rights): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'emd-'.substr(md5(implode(',', $rights)), 0, 10), $rights));

    return $user->fresh() ?? $user;
}

function emdPost(Taxonomy $category): Entry
{
    return app(Tenancy::class)->enter(1, function () use ($category): Entry {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Máy tiện mới', 'slug' => 'may-tien-moi', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $post->assignCategories([$category->id]);

        return $post->fresh() ?? $post;
    });
}

/** @return list<int> */
function emdCategories(Entry $post): array
{
    return app(Tenancy::class)->enter(1, fn (): array => array_map('intval', DB::table('entry_taxonomies')
        ->where('entry_id', $post->id)->where('position', '<', Entry::FACET_POSITION_BASE)->orderBy('position')->pluck('taxonomy_id')->all()));
}

function emdRights(): array
{
    return ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish'];
}

it('offers «Chuyển sang mục khác…» in the ⋮ of a saved post when the website has another post section', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->assertSeeHtml('data-move-ask')
            ->assertSee(__('entries.move.item'))
            // the dialog's choices are read only once it is asked for
            ->assertDontSeeHtml('entry-move-section');
    });
});

it('offers nothing to move on a website with one post section, on a new post and on a page', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->assertDontSeeHtml('data-move-ask');
    });

    emdSection('du-an', 2);
    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member)->test(Editor::class)->assertDontSeeHtml('data-move-ask');
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => []]]);
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $page->ulid])->assertDontSeeHtml('data-move-ask');
    });
});

it('offers nothing to move when the only other section has no root category or is the legacy products row', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    $member = emdMember(...emdRights());
    $post = emdPost($events);
    app(Tenancy::class)->enter(1, function (): void {
        ContentSection::query()->create(['key' => 'ghi-chu', 'label' => 'Ghi chú', 'entry_type' => 'post', 'taxonomy_id' => null, 'permission_prefix' => 'entries', 'sort_order' => 2]);
    });
    $products = emdCategory('san-pham-goc');
    app(Tenancy::class)->enter(1, function () use ($products): void {
        ContentSection::query()->create(['key' => 'products', 'label' => 'Sản phẩm', 'entry_type' => 'post', 'taxonomy_id' => $products->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);
    });

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->assertDontSeeHtml('data-move-ask');
    });

    emdSection('du-an', 4);
    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->assertSeeHtml('data-move-ask');
    });
});

it('lists only the sections the member may move into, each with its own categories, and the picked section\'s lines', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    $projects = emdSection('du-an', 2);
    $factories = emdCategory('nha-may', $projects);
    emdSection('tuyen-dung', 3);
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true));
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $projects, $factories): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveOpen', true)
            ->assertSet('moveSection', 'du-an')
            ->assertSet('moveCategory', $projects->ulid)
            ->assertSeeHtml('<option value="du-an">Du An</option>')
            ->assertDontSeeHtml('value="tuyen-dung"')
            ->assertDontSeeHtml('value="tin-tuc"')
            ->assertSeeHtml('<option value="'.$factories->ulid.'">Nha May</option>')
            ->assertSee(__('entries.move.dlg_title'))
            ->assertSee(__('entries.move.lab_section'))
            ->assertSee(__('entries.move.lab_category'))
            // both sections put the category in the address: it changes
            ->assertSee(__('entries.move.line_addr_changes', ['section' => 'Du An']))
            ->assertSee(__('entries.move.line_category', ['section' => 'Tin Tuc']))
            ->assertSee(__('entries.move.btn_go'));
        expect($editor->html())->not->toContain(__('entries.move.line_addr_same'));
    });
});

it('says the address stays when both sections build addresses the same way', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc', 1, 'flat'));
    emdSection('du-an', 2, 'flat');
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSee(__('entries.move.line_addr_same'));
    });
});

it('puts the category on the first one of the section picked', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    $jobs = emdSection('tuyen-dung', 3);
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $jobs): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->set('moveSection', 'tuyen-dung')
            ->assertSet('moveCategory', $jobs->ulid)
            ->assertSeeHtml('<option value="'.$jobs->ulid.'">Tuyen Dung</option>');
    });
});

it('locks «Chuyển bài» with aria-disabled while the form holds text that is not saved, and says why', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertDontSeeHtml('aria-disabled="true" data-move-go')
            ->assertSeeHtml('wire:click="confirmMove"');

        $editor->set('excerpt', 'Typed, not saved yet')
            ->assertSee(__('entries.move.err_unsaved'))
            ->assertSeeHtml('data-move-go')
            ->assertDontSeeHtml('wire:click="confirmMove"')
            // the refusal's toast carries the board's save mark, not the success check
            ->assertSee(__('entries.move.save_first'));
        expect($editor->html())->toMatch('/<button[^>]*aria-disabled="true"[^>]*data-move-go|<button[^>]*data-move-go[^>]*aria-disabled="true"/s');
        // the save mark sits in this button's own toast payload (the draft's «Lưu nháp» draws the same icon elsewhere on the page)
        preg_match('/<button(?=[^>]*data-move-go)[^>]*>/s', $editor->html(), $button);
        preg_match('/x-on:click="([^"]*)"/s', $button[0] ?? '', $click);
        expect(html_entity_decode($click[1] ?? ''))->toContain('M18 19H19V6.82843L17.1716 5H16V9H7V5H5V19H6V12H18V19Z');

        // the server refuses it too, whatever the page does
        $editor->call('confirmMove')->assertHasErrors(['move'])->assertSet('moveWhy', __('entries.move.err_unsaved'));
    });

    expect(emdCategories($post))->toBe([$events->id]);
});

it('turns the dialog into «Chưa chuyển được» with the exact sentence when the post may not move', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tin-tuc', active: true));
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveOpen', true);
        $sentence = __('entries.move.err_source_governed', ['section' => 'Tin Tuc']);

        $editor->assertSet('moveWhy', $sentence)
            ->assertSee(__('entries.move.err_title'))
            ->assertSee($sentence)
            ->assertSeeHtml('data-move-refusal')
            ->assertSeeHtml('data-move-close')
            ->assertDontSeeHtml('data-move-go');
    });
});

it('shows the refusal of the move itself in the same dialog, and nothing moves', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            // a key the page was never given, sent with the press of the button
            ->update(calls: [['method' => 'confirmMove', 'params' => [], 'path' => '']], updates: ['moveCategory' => 'not-a-category-key'])
            ->assertSet('moveWhy', __('entries.move.err_category_invalid'))
            ->assertSee(__('entries.move.err_category_invalid'))
            ->assertSeeHtml('data-move-refusal');
    });

    expect(emdCategories($post))->toBe([$events->id]);
});

it('moves the saved post from the dialog and opens its editor again, saying where it went', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    $factories = emdCategory('nha-may', emdSection('du-an', 2));
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $factories): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->set('moveCategory', $factories->ulid)
            ->call('confirmMove')
            ->assertSet('moveWhy', '')
            ->assertJs('window.bsLeaveTo('.Js::encode(route('admin.entries.edit', ['ulid' => $post->ulid])).', '
                .Js::encode(['text' => __('entries.move.done', ['section' => 'Du An', 'category' => 'Nha May'])]).')');
    });

    expect(emdCategories($post))->toBe([$factories->id]);
});

/** The words on the dialog's «move» button: its resting label, without the one shown while the move runs. */
function emdGoLabel(string $html): string
{
    expect(preg_match('/<button(?=[^>]*data-move-go)[^>]*>(.*?)<\/button>/s', $html, $button))->toBe(1);
    $resting = (string) preg_replace('/<span[^>]*wire:loading(?=[\s>=])[^>]*>.*?<\/span>/s', '', $button[1]);

    return trim(html_entity_decode(strip_tags($resting)));
}

function emdGovernedSetup(string $status): array
{
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    $jobs = emdSection('tuyen-dung', 2);
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true));
    $member = emdMember(...emdRights(), ...['entries.submit']);
    $post = emdPost($events);
    app(Tenancy::class)->enter(1, fn () => Entry::query()->whereKey($post->id)->update(['status' => $status]));

    return [$member, $post, $jobs];
}

it('says what a move into a section with an approval workflow does by the post\'s stored status', function (string $status, string $line, string $button): void {
    [$member, $post] = emdGovernedSetup($status);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $line, $button): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveSection', 'tuyen-dung')
            ->assertSee(__('entries.move.'.$line, ['section' => 'Tuyen Dung']));
        expect(emdGoLabel($editor->html()))->toBe(__('entries.move.'.$button));
        foreach (['line_review_public', 'line_review_scheduled', 'line_review_pending', 'line_review_draft', 'line_review_archived', 'line_review_private'] as $other) {
            if ($other !== $line) {
                expect($editor->html())->not->toContain(__('entries.move.'.$other, ['section' => 'Tuyen Dung']));
            }
        }
    });
})->with([
    'a draft is sent for review' => ['draft', 'line_review_draft', 'btn_go_review'],
    'a published post is sent for review and taken off the website' => ['published', 'line_review_public', 'btn_go_review'],
    'a scheduled post loses its time and is sent for review' => ['scheduled', 'line_review_scheduled', 'btn_go_review'],
    'a waiting post is sent for review again' => ['pending', 'line_review_pending', 'btn_go_review'],
    'an archived post stays archived' => ['archived', 'line_review_archived', 'btn_go_archived'],
    'a post left private stays private' => ['private', 'line_review_private', 'btn_go_archived'],
]);

it('says nothing about a review, whatever the post\'s status, when the section picked runs no approval workflow', function (string $status): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    $member = emdMember(...emdRights());
    $post = emdPost($events);
    app(Tenancy::class)->enter(1, fn () => Entry::query()->whereKey($post->id)->update(['status' => $status]));

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveSection', 'du-an');
        foreach (['line_review_public', 'line_review_scheduled', 'line_review_pending', 'line_review_draft', 'line_review_archived', 'line_review_private'] as $line) {
            $editor->assertDontSee(__('entries.move.'.$line, ['section' => 'Du An']));
        }
        expect(emdGoLabel($editor->html()))->toBe(__('entries.move.btn_go'));
    });
})->with(['scheduled', 'pending', 'private']);

/** The post published in Vietnamese and in English. */
function emdPublishInTwoLanguages(Entry $post): void
{
    app(Tenancy::class)->enter(1, function () use ($post): void {
        $post->translations()->create(['locale' => 'en', 'title' => 'New lathe', 'slug' => 'new-lathe', 'status' => 'published', 'body' => ['blocks' => []]]);
        $post->translations()->update(['status' => 'published']);
        Entry::query()->whereKey($post->id)->update(['status' => 'published']);
    });
}

it('gives the move\'s own reason, naming the first section it is about, when a second published language is all that closes the other sections', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    $jobs = emdSection('tuyen-dung', 2);
    emdSection('du-an', 3);
    app(Tenancy::class)->enter(1, function (): void {
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'du-an', active: true);
    });
    // the website owner: no right is missing
    $owner = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($owner, 'owner', PermissionRegistry::TENANT_PERMISSIONS));
    $post = emdPost($events);
    emdPublishInTwoLanguages($post);

    app(Tenancy::class)->enter(1, function () use ($owner, $post, $jobs): void {
        $sentence = __('entries.move.err_languages_live', ['section' => 'Tuyen Dung']);
        $editor = Livewire::actingAs($owner->fresh() ?? $owner)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveWhy', $sentence)
            ->assertSee($sentence)
            ->assertSeeHtml('data-move-refusal')
            ->assertDontSeeHtml('data-move-go');

        // the sentence the move itself refuses with
        $editor->call('moveToSection', 'tuyen-dung', $jobs->ulid)
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe($sentence));
    });
});

it('offers the section that takes the post, with no reason, when only another one refuses its second published language', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('tuyen-dung', 2);
    emdSection('du-an', 3);
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true));
    $member = emdMember(...emdRights(), ...['entries.submit']);
    $post = emdPost($events);
    emdPublishInTwoLanguages($post);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveWhy', '')
            ->assertSet('moveSection', 'du-an');
        expect(array_column($editor->get('moveOffer')['targets'], 'key'))->toBe(['du-an']);
    });
});

it('names no section to a member who may choose no category of it', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('tuyen-dung', 2);
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true));
    $member = emdMember(...emdRights(), ...['entries.submit']);
    $post = emdPost($events);
    emdPublishInTwoLanguages($post);
    app(Tenancy::class)->enter(1, function () use ($member, $events): void {
        MemberCategoryScope::query()->create(['user_id' => $member->id, 'taxonomy_id' => $events->id]);
        app(CategoryScopes::class)->forget();
    });

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveWhy', __('entries.move.err_no_target'))
            ->assertDontSee(__('entries.move.err_languages_live', ['section' => 'Tuyen Dung']));
    });
});

it('says why a member who may send for review but not publish cannot move a scheduled or waiting post', function (string $status, string $why): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    $jobs = emdSection('tuyen-dung', 2);
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true));
    $member = emdMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.submit');
    $post = emdPost($events);
    app(Tenancy::class)->enter(1, fn () => Entry::query()->whereKey($post->id)->update(['status' => $status]));

    app(Tenancy::class)->enter(1, function () use ($member, $post, $jobs, $why): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveWhy', __($why))
            ->assertSeeHtml('data-move-refusal')
            ->assertDontSeeHtml('data-move-go')
            // the sentence the move itself refuses with
            ->call('moveToSection', 'tuyen-dung', $jobs->ulid)
            ->tap(fn ($c) => expect($c->errors()->first('move'))->toBe(__($why)));
    });
})->with([
    'scheduled: until its schedule is cancelled' => ['scheduled', 'entries.err_scheduled_later'],
    'waiting: the right to publish is missing' => ['pending', 'entries.move.err_forbidden'],
]);

it('says no other section can take the post, not that the member may not move it, when only the targets are closed to them', function (): void {
    // no right to send for review: the only other section runs an approval workflow, so it takes nothing from this member
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('tuyen-dung', 2);
    app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true));
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->assertSeeHtml('data-move-ask')
            ->call('askMove')
            ->assertSet('moveWhy', __('entries.move.err_no_target'))
            ->assertSee(__('entries.move.err_no_target'))
            ->assertSeeHtml('data-move-close')
            ->assertDontSeeHtml('data-move-go')
            ->assertDontSeeHtml('entry-move-section');
    });
});

it('says the member may not move the post when the right itself is missing', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    // a post that is on the website moves only with the right to publish it
    $member = emdMember('entries.view', 'entries.create', 'entries.edit.any');
    $post = emdPost($events);
    app(Tenancy::class)->enter(1, fn () => Entry::query()->whereKey($post->id)->update(['status' => 'published']));

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveWhy', __('entries.move.err_forbidden'))
            ->assertSeeHtml('data-move-refusal');
    });
});

it('draws the dialog from what it read when it opened: a section change reads only the picked section\'s workflow, however many sections there are', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    emdSection('van-hoa', 3);
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    $measure = function () use ($member, $post): array {
        return app(Tenancy::class)->enter(1, function () use ($member, $post): array {
            $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid]);
            $open = countQueries(fn () => $editor->call('askMove'));
            $pick = countQueries(fn () => $editor->set('moveSection', 'van-hoa'));

            return [$open, $pick];
        });
    };
    $measure();   // the first run also fills what every later one reuses
    [$open, $pick] = $measure();
    foreach (['dich-vu', 'tuyen-dung', 'nhan-su'] as $i => $key) {
        emdCategory($key.'-con', emdSection($key, 4 + $i));
    }

    // opening reads one workflow per section (the move's own offer); a pick reads none of them again
    [$openMore, $pickMore] = $measure();
    expect($pickMore)->toBe($pick)
        ->and($openMore - $open)->toBeLessThanOrEqual(3);
});

it('forgets what the dialog read once it is closed, and reads it again when it opens', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        $editor = Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->call('askMove')
            ->assertSet('moveOpen', true);
        expect($editor->get('moveOffer'))->not->toBe([]);

        // the browser closes the dialog by itself; the server learns it with the next request
        $editor->set('moveOpen', false)
            ->assertSet('moveOffer', [])
            ->assertSet('moveSection', '')
            ->assertSet('moveCategory', '')
            ->assertSet('moveWhy', '');

        $editor->call('askMove');
        expect($editor->get('moveOffer'))->not->toBe([]);
    });
});

it('offers nothing to move when the only other section has no entry type, as the dialog lists post sections only', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    $member = emdMember(...emdRights());
    $post = emdPost($events);
    $root = emdCategory('ghi-chu');
    app(Tenancy::class)->enter(1, function () use ($root): void {
        ContentSection::query()->create(['key' => 'ghi-chu', 'label' => 'Ghi chú', 'entry_type' => null, 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
    });

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->assertDontSeeHtml('data-move-ask');
    });
});

it('offers nothing to move when the only other section is the legal documents one while its feature is off', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection(LegalDocumentSection::KEY, 2);
    $member = emdMember(...emdRights());
    $post = emdPost($events);

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        expect(app(LegalDocumentSection::class)->hides(LegalDocumentSection::KEY))->toBeTrue();
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->assertDontSeeHtml('data-move-ask');
    });
});

it('asks about the legal documents feature only when the answer could change the offer', function (): void {
    $events = emdCategory('su-kien', emdSection('tin-tuc'));
    emdSection('du-an', 2);
    emdSection(LegalDocumentSection::KEY, 3);
    $member = emdMember(...emdRights());
    $post = emdPost($events);
    $open = function () use ($member, $post): int {
        app()->forgetScopedInstances();

        return countQueries(fn () => app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->assertSeeHtml('data-move-ask')));
    };
    $open();
    $withLegal = $open();
    app(Tenancy::class)->enter(1, fn () => ContentSection::query()->where('key', LegalDocumentSection::KEY)->update(['key' => 'khac']));

    // three sections the dialog could offer: one is left whatever the feature says, so the plan is not read
    expect($withLegal)->toBe($open());
});

it('offers the move to a post that belongs to no section, on a website with one section', function (): void {
    emdSection('tin-tuc');
    $member = emdMember(...emdRights());
    $post = app(Tenancy::class)->enter(1, function (): Entry {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Bài chưa xếp', 'slug' => 'bai-chua-xep', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $post->fresh() ?? $post;
    });

    app(Tenancy::class)->enter(1, function () use ($member, $post): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])->assertSeeHtml('data-move-ask');
    });
});

it('reads a content section as a post section the same way in PHP and in SQL', function (): void {
    $shapes = [
        'normal' => ['entry_type' => 'post', 'root' => true, 'covered' => true],
        'no-root' => ['entry_type' => 'post', 'root' => false, 'covered' => false],
        'uncovered' => ['entry_type' => 'post', 'root' => true, 'covered' => false],
        'products' => ['entry_type' => 'post', 'root' => true, 'covered' => true],
        'a-page' => ['entry_type' => 'page', 'root' => true, 'covered' => true],
        'untyped' => ['entry_type' => null, 'root' => true, 'covered' => true],
    ];
    $order = 1;
    app(Tenancy::class)->enter(1, function () use ($shapes, &$order): void {
        foreach ($shapes as $key => $shape) {
            $root = $shape['root'] ? Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]) : null;
            $section = ContentSection::query()->create(['key' => $key, 'label' => $key, 'entry_type' => $shape['entry_type'], 'taxonomy_id' => $root?->id, 'permission_prefix' => 'entries', 'sort_order' => $order++]);
            if ($root !== null && ! $shape['covered']) {
                DB::table('content_section_categories')->where('content_section_id', $section->id)->delete();
            }
        }
    });

    app(Tenancy::class)->enter(1, function (): void {
        $viaSql = array_column(app(CategorySections::class)->postSections(), 'key');
        // the editor's own rows and rule; `untyped` (no entry type) is in the SQL list but is not a target
        $viaPhp = array_map(static fn (ContentSection $row): string => $row->key, Editor::offerableSections(Editor::nonPageSections()));

        expect($viaSql)->toBe(['normal', 'untyped'])->and($viaPhp)->toBe(['normal']);
    });
});

it('does not offer the move on a new post opened from the only post section, before or after its first save', function (): void {
    emdSection('tin-tuc');
    $member = emdMember(...emdRights());

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member)->test(Editor::class, ['section' => 'tin-tuc'])
            ->assertDontSeeHtml('data-move-ask')
            ->set('title', 'Hội thảo')->set('slug', 'hoi-thao')->call('save')->assertHasNoErrors()
            ->assertDontSeeHtml('data-move-ask');
    });
});

it('hides the move item once a save files a post under the only section, and keeps it hidden while it stays there', function (): void {
    $child = emdCategory('su-kien', emdSection('tin-tuc'));
    $loose = emdCategory('ngoai-muc');
    $member = emdMember(...emdRights());
    $post = emdPost($loose);

    app(Tenancy::class)->enter(1, function () use ($member, $post, $child): void {
        Livewire::actingAs($member)->test(Editor::class, ['ulid' => $post->ulid])
            ->assertSeeHtml('data-move-ask')
            ->call('toggleCategory', $child->ulid)->call('setMainCategory', $child->ulid)->call('save')->assertHasNoErrors()
            ->assertDontSeeHtml('data-move-ask')
            ->call('toggleCategory', $child->ulid)->call('save')->assertHasNoErrors()
            ->assertDontSeeHtml('data-move-ask');
    });
});
