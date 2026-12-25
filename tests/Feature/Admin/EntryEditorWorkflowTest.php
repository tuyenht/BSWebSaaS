<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowLog;
use App\Modules\Workflow\Models\WorkflowTransition;
use App\Modules\Workflow\Services\WorkflowEngine;
use Livewire\Livewire;

/*
 * The editor's "Trạng thái duyệt" block (design_handoff_workflow screen 2). Where an active
 * workflow governs a post's section, the tier-1 Publish button gives way to a stepper over the
 * flow's DATA-defined stages, an action bar holding exactly the transitions the engine allows
 * this user, a mandatory-note modal with hand-off, and the trail read from the engine's label
 * snapshots. Sections without a workflow — every section by default — keep tier-1 untouched.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** A `posts` collection (post_cat category + bound section, category permalinks); returns the category id. */
function wfEditorCollection(): int
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);

    ContentSection::query()->create([
        'key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id,
        'permission_prefix' => 'entries', 'sort_order' => 1,
    ]);
    SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => 'posts', 'value' => ['pattern' => 'category']]);

    return $category->id;
}

/** A draft post filed under the collection, authored by $author. */
function wfEditorPost(int $categoryId, User $author, string $slug = 'bai-1'): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $author->id]);
    $entry->translations()->create([
        'locale' => 'vi', 'title' => 'Quy trình mới cho xưởng', 'slug' => $slug, 'status' => 'draft',
        'body' => ['blocks' => [['type' => 'richtext', 'props' => ['body' => 'Nội dung']]]],
    ]);
    $entry->assignCategories([$categoryId]);

    return $entry->fresh();
}

it('replaces the tier-1 publish button with the approval block on a governed post', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        Livewire::actingAs($author->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->assertDontSeeHtml('wire:click="publish"')
            ->assertSee(__('admin.wfb.title'))
            // Every stage of the flow, in its data order — nothing hard-coded.
            ->assertSeeInOrder(['Bản nháp', 'Chờ duyệt', 'Đã đăng', 'Lưu trữ'])
            // Only the transition THIS role may apply from the current stage.
            ->assertSee('Gửi duyệt')
            ->assertDontSee('Duyệt đăng')
            ->assertDontSee('Trả lại');
    });
});

it('never lists a submit move the person could not apply', function (): void {
    $sender = User::factory()->create();
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($sender, $author): void {
        // May start a post and holds the send permission, but may edit nothing — not even their own.
        grantRole($sender, 'sender', ['entries.view', 'entries.create', 'entries.submit']);
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit']);
        wfEditorCollection();
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        // The button list and the guard read one rule: a button here would only ever be refused.
        Livewire::actingAs($sender->fresh())
            ->test(Editor::class, ['section' => 'posts'])
            ->assertSee(__('admin.wfb.title'))
            ->assertDontSeeHtml('wf-action-submit');

        Livewire::actingAs($author->fresh())
            ->test(Editor::class, ['section' => 'posts'])
            ->assertSeeHtml('wf-action-submit');
    });
});

it('keeps tier-1 publishing untouched where no workflow is active', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        // Configured but switched off: the opt-in is what counts.
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: false);

        Livewire::actingAs($author->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->assertSeeHtml('wire:click="publish"')
            ->assertDontSee(__('admin.wfb.title'));
    });
});

it('submits from the block: the post enters the flow and the trail shows the move', function (): void {
    $author = User::factory()->create(['name' => 'Trần Văn Nam']);

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        Livewire::actingAs($author->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->call('applyTransition', 'submit')
            ->assertHasNoErrors()
            ->assertSet('status', 'pending')
            // The trail row renders the actor + the snapshotted labels (action lower-cased, as
            // designed), and the author now has nothing to press: the ball is with a reviewer.
            ->assertSee('Trần Văn Nam')
            ->assertSee('gửi duyệt')
            ->assertSee('Bản nháp → Chờ duyệt')
            ->assertSee(__('admin.wfb.wait_line'));

        $post->refresh();
        expect($post->workflow_state)->toBe('pending')
            ->and($post->status)->toBe('pending')
            ->and(SiteRoute::query()->where('entry_id', $post->id)->exists())->toBeFalse();
    });
});

it('refuses a return without a reason and leaves the post where it was', function (): void {
    $author = User::factory()->create();
    $reviewer = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $reviewer): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        grantRole($reviewer, 'reviewer', ['entries.view', 'entries.edit.any', 'entries.review']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $author->fresh(), 'submit');

        Livewire::actingAs($reviewer->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->set('transitionNote', '   ')
            ->call('applyTransition', 'reject')
            ->assertHasErrors('transitionNote');

        expect($post->fresh()->workflow_state)->toBe('pending');
    });
});

it('returns the post with a reason and hands it to a chosen member', function (): void {
    $author = User::factory()->create(['name' => 'Người viết Alpha']);
    $reviewer = User::factory()->create(['name' => 'Biên tập Beta']);
    $viewer = User::factory()->create(['name' => 'Chỉ xem Gamma']);
    $stranger = User::factory()->create(['name' => 'Site khác Delta']);

    app(Tenancy::class)->enter(2, function () use ($stranger): void {
        grantRole($stranger, 'author', ['entries.submit']);   // may submit — on ANOTHER site
    });

    app(Tenancy::class)->enter(1, function () use ($author, $reviewer, $viewer): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        grantRole($reviewer, 'reviewer', ['entries.view', 'entries.edit.any', 'entries.review']);
        grantRole($viewer, 'viewer', ['entries.view']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $author->fresh(), 'submit');

        $component = Livewire::actingAs($reviewer->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            // The hand-off list = members who can act at the DESTINATION stage (draft → submit),
            // on this site only.
            ->assertSeeHtml('<option value="'.$author->id.'">Người viết Alpha</option>')
            ->assertDontSee('Chỉ xem Gamma')
            ->assertDontSee('Site khác Delta')
            ->set('transitionNote', 'Thiếu ảnh máy CNC')
            ->set('assignTo', $author->id)
            ->call('applyTransition', 'reject')
            ->assertHasNoErrors()
            ->assertSet('status', 'draft')
            ->assertSee('Thiếu ảnh máy CNC')
            ->assertSee(__('admin.wfb.assigned_to', ['name' => 'Người viết Alpha']));

        $post->refresh();
        expect($post->workflow_state)->toBe('draft')
            ->and($post->assigned_to)->toBe($author->id);

        // The form is clean again for the next move.
        $component->assertSet('transitionNote', '')->assertSet('assignTo', null);
    });
});

it('rejects a forged hand-off target and ignores a stale one on a plain move', function (): void {
    $author = User::factory()->create();
    $reviewer = User::factory()->create();
    $stranger = User::factory()->create();

    app(Tenancy::class)->enter(2, function () use ($stranger): void {
        grantRole($stranger, 'author', ['entries.submit']);   // the right permission, the wrong site
    });

    app(Tenancy::class)->enter(1, function () use ($author, $reviewer, $stranger): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        grantRole($reviewer, 'reviewer', ['entries.view', 'entries.edit.any', 'entries.review']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $author->fresh(), 'submit');

        // A users.id typed into the wire payload that is not in the offered list: refused, and
        // the post has not moved.
        Livewire::actingAs($reviewer->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->set('transitionNote', 'Thiếu ảnh')
            ->set('assignTo', $stranger->id)
            ->call('applyTransition', 'reject')
            ->assertHasErrors('assignTo');

        $post->refresh();
        expect($post->workflow_state)->toBe('pending')->and($post->assigned_to)->toBeNull();

        // Back with the author: a value left behind by a cancelled modal must not ride along on
        // a plain "submit" (which has no hand-off in the design).
        app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $reviewer->fresh(), 'reject', 'Thiếu ảnh');

        Livewire::actingAs($author->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->set('assignTo', $reviewer->id)
            ->call('applyTransition', 'submit')
            ->assertHasNoErrors();

        $post->refresh();
        expect($post->workflow_state)->toBe('pending')->and($post->assigned_to)->toBeNull();
    });
});

it('offers a returned post only to people who could move it on — the same answer the policy gives', function (): void {
    $writer = User::factory()->create(['name' => 'Tác giả bài']);
    $colleague = User::factory()->create(['name' => 'Đồng nghiệp']);
    $senior = User::factory()->create(['name' => 'Biên tập chính']);
    $sender = User::factory()->create(['name' => 'Chỉ gửi']);
    $approver = User::factory()->create(['name' => 'Người duyệt']);
    $reviewer = User::factory()->create(['name' => 'Người phản biện']);

    app(Tenancy::class)->enter(1, function () use ($writer, $colleague, $senior, $sender, $approver, $reviewer): void {
        // One role per person: grantRole() syncs a role's permissions by name.
        grantRole($writer, 'own-writer', ['entries.edit.own', 'entries.submit']);
        grantRole($colleague, 'own-writer-2', ['entries.edit.own', 'entries.submit']);
        grantRole($senior, 'any-writer', ['entries.edit.any', 'entries.submit']);
        grantRole($sender, 'sender', ['entries.submit']);
        grantRole($approver, 'fast-approver', ['entries.approve']);
        grantRole($reviewer, 'reviewer', ['entries.view', 'entries.edit.any', 'entries.review']);
        $post = wfEditorPost(wfEditorCollection(), $writer);

        // Two ways out of the draft stage: send (entries.submit) and a fast track that needs a
        // different permission, so membership through a non-submit move is measured too.
        $workflow = Workflow::query()->create([
            'key' => 'fast', 'name' => 'Quy trình nhanh', 'applies_to_type' => 'posts', 'is_active' => true,
        ]);
        foreach ([
            ['key' => 'draft', 'label' => 'Bản nháp', 'is_initial' => true, 'sort_order' => 1],
            ['key' => 'pending', 'label' => 'Chờ duyệt', 'sort_order' => 2],
            ['key' => 'published', 'label' => 'Đã đăng', 'is_published' => true, 'sort_order' => 3],
        ] as $state) {
            $workflow->states()->create($state);
        }
        foreach ([
            ['key' => 'submit', 'label' => 'Gửi duyệt', 'from_state' => 'draft', 'to_state' => 'pending', 'required_permission' => 'entries.submit'],
            ['key' => 'fast_track', 'label' => 'Đăng nhanh', 'from_state' => 'draft', 'to_state' => 'published', 'required_permission' => 'entries.approve'],
            ['key' => 'approve', 'label' => 'Duyệt đăng', 'from_state' => 'pending', 'to_state' => 'published', 'required_permission' => 'entries.approve'],
            ['key' => 'reject', 'label' => 'Trả lại', 'from_state' => 'pending', 'to_state' => 'draft', 'required_permission' => 'entries.review', 'requires_note' => true],
        ] as $transition) {
            $workflow->transitions()->create($transition);
        }
        app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $writer->fresh(), 'submit');

        $members = [$writer, $colleague, $senior, $sender, $approver, $reviewer];

        // Who the policy says could act on THIS post once it is back at the draft stage: the
        // engine's permission check plus EntryWorkflowResolver::mayApply, user by user.
        $policyAnswer = function (Entry $entry) use ($workflow, $members): array {
            $engine = app(WorkflowEngine::class);
            $resolver = app(EntryWorkflowResolver::class);

            return collect($members)
                ->filter(fn (User $member): bool => $engine->allowedTransitions($workflow, 'draft', $member->fresh())
                    ->contains(fn (WorkflowTransition $move): bool => $resolver->mayApply($move, $entry, $member->fresh())))
                ->map(fn (User $member): string => $member->name)
                ->values()
                ->all();
        };
        $offered = function (Entry $entry) use ($reviewer, $members): array {
            $html = Livewire::actingAs($reviewer->fresh())->test(Editor::class, ['ulid' => $entry->ulid])->html();

            return collect($members)
                ->filter(fn (User $member): bool => str_contains($html, '<option value="'.$member->id.'">'))
                ->map(fn (User $member): string => $member->name)
                ->values()
                ->all();
        };

        // The author with edit.own on their own post, anyone with edit.any, and anyone who
        // leaves the stage by another move. Not a colleague with edit.own, not submit alone.
        $post = $post->fresh();
        expect($offered($post))->toBe(['Tác giả bài', 'Biên tập chính', 'Người duyệt'])
            ->and($offered($post))->toBe($policyAnswer($post));

        // A post with no author: edit.own no longer reaches it, edit.any still does.
        Entry::query()->whereKey($post->id)->update(['author_id' => null]);
        $orphan = $post->fresh();
        expect($offered($orphan))->toBe(['Biên tập chính', 'Người duyệt'])
            ->and($offered($orphan))->toBe($policyAnswer($orphan));

        // The hand-off check reads the same list: a member who holds entries.submit but could
        // not send this post is refused, and the post stays where it was.
        $component = Livewire::actingAs($reviewer->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->set('transitionNote', 'Thiếu ảnh')
            ->set('assignTo', $colleague->id)
            ->call('applyTransition', 'reject')
            ->assertHasErrors('assignTo');
        expect($post->fresh()->workflow_state)->toBe('pending');

        $component->set('assignTo', $senior->id)
            ->call('applyTransition', 'reject')
            ->assertHasNoErrors();
        expect($post->fresh())
            ->workflow_state->toBe('draft')
            ->assigned_to->toBe($senior->id);
    });
});

it('approves into the public stage: status, route and the live chip', function (): void {
    $author = User::factory()->create();
    $approver = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $approver): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        grantRole($approver, 'approver', ['entries.view', 'entries.edit.any', 'entries.approve']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $author->fresh(), 'submit');

        Livewire::actingAs($approver->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->assertDontSee(__('admin.wfb.live_chip'))
            ->call('applyTransition', 'approve')
            ->assertHasNoErrors()
            ->assertSet('status', 'published')
            ->assertSee(__('admin.wfb.live_chip'));

        $post->refresh();
        expect($post->workflow_state)->toBe('published')
            ->and($post->status)->toBe('published')
            ->and(SiteRoute::query()->where('entry_id', $post->id)->value('path'))->toBe('/tin-tuc/bai-1');
    });

    $this->get('http://a.test/tin-tuc/bai-1')->assertOk();
});

it('shows a live pre-workflow post at the public stage — no submit button that would hide it', function (): void {
    $author = User::factory()->create();
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $editor): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish', 'entries.review', 'entries.approve']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(PublishEntry::class)->handle($post, 'vi', $editor->fresh());   // live under tier-1
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        // The author: no move of the post itself (submit does not exist from the published stage);
        // their edits go into a pending change they send for review, visitors keep the live version.
        Livewire::actingAs($author->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->assertSee(__('admin.wfb.live_chip'))
            ->assertSee(__('admin.wfb.step_of', ['n' => 3, 'total' => 4, 'label' => 'Đã đăng']))
            ->assertDontSee(__('admin.wfb.pre_workflow'))
            ->assertDontSeeHtml('wf-action-submit')
            ->assertSeeHtml('wire:click="submitChange"')
            ->assertSee(__('entries.chg.head_editing', ['noun' => __('entries.chg.noun_post')]))
            ->assertSee(__('admin.wfb.wait_line_live'));

        // The editor: only the moves that exist from the published stage.
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->assertSee('Gỡ bài')
            ->assertSee('Lưu trữ')
            ->assertDontSee('Gửi duyệt')
            ->assertDontSee('Duyệt đăng')
            ->assertSee(__('entries.chg.head_editing', ['noun' => __('entries.chg.noun_post')]));

        expect($post->fresh()->status)->toBe('published');
    });

    $this->get('http://a.test/tin-tuc/bai-1')->assertOk();
});

it('turns a direct publish on a governed post into a plain-language error, not a 500', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']);
        $post = wfEditorPost(wfEditorCollection(), $editor);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        // A stale tab still holding the tier-1 button (the flow was switched on after it loaded).
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->call('publish')
            ->assertHasErrors('workflow')
            ->assertSet('status', 'draft');

        expect($post->fresh()->status)->toBe('draft')
            ->and(SiteRoute::query()->count())->toBe(0);
    });
});

it('creates and submits an unsaved post in one move — the picked category decides the flow', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        wfEditorCollection();
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        Livewire::actingAs($author->fresh())
            ->test(Editor::class, ['section' => 'posts'])
            ->assertDontSeeHtml('wire:click="publish"')
            ->assertSee('Gửi duyệt')
            ->set('title', 'Bài mới')
            ->set('slug', 'bai-moi')
            ->call('addBlock', 'richtext')
            ->call('applyTransition', 'submit')
            ->assertHasNoErrors()
            ->assertSet('status', 'pending');

        $entry = Entry::query()->where('type', 'post')->first();
        expect($entry)->not->toBeNull()
            ->and($entry->workflow_state)->toBe('pending')
            ->and($entry->translationFor('vi')->slug)->toBe('bai-moi');
    });
});

it('refuses a stale move once someone else has already advanced the post', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        $component = Livewire::actingAs($author->fresh())->test(Editor::class, ['ulid' => $post->ulid]);

        // Another tab submits first…
        app(ApplyEntryWorkflowTransition::class)->handle($post->fresh(), 'vi', $author->fresh(), 'submit');

        // …so this one's "submit" no longer matches the post's stage: refused, nothing written.
        $component->call('applyTransition', 'submit')
            ->assertHasErrors('workflow')
            ->assertSet('status', 'pending');

        expect($post->fresh()->workflow_state)->toBe('pending');
    });
});

it('pages the trail by keyset — "Xem thêm" appends the older moves', function (): void {
    $author = User::factory()->create();
    $reviewer = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $reviewer): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        grantRole($reviewer, 'reviewer', ['entries.review']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $action = app(ApplyEntryWorkflowTransition::class);

        // 5 moves: submit / reject ×2, then a final submit.
        foreach (['Lần một', 'Lần hai'] as $note) {
            $action->handle($post->fresh(), 'vi', $author->fresh(), 'submit');
            $action->handle($post->fresh(), 'vi', $reviewer->fresh(), 'reject', $note);
        }
        $action->handle($post->fresh(), 'vi', $author->fresh(), 'submit');

        Livewire::actingAs($author->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->assertSee(__('admin.wfb.trail_count', ['count' => 5]))
            ->assertSee(__('admin.wfb.trail_more', ['count' => 2]))
            ->assertSee('Lần hai')
            ->assertDontSee('Lần một')          // the oldest reject sits on page 2
            ->call('loadMoreTrail')
            ->assertSee('Lần một')
            ->assertDontSee(__('admin.wfb.trail_more', ['count' => 2]));
    });
});

it('marks each move in the trail with the last word\'s first letter, a letter typed with its marks kept whole (board 17)', function (): void {
    // «Nguyễn Ánh» typed decomposed (base letters plus combining marks), as some keyboards send it
    $author = User::factory()->create(['name' => "Nguy\u{0065}\u{0302}\u{0303}n \u{0041}\u{0301}nh"]);

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($post->fresh(), 'vi', $author->fresh(), 'submit');

        $html = Livewire::actingAs($author->fresh())->test(Editor::class, ['ulid' => $post->ulid])->html();

        expect($html)->toContain('text-primary-text">Á</span>')
            ->not->toContain('text-primary-text">A</span>');
    });
});

it('renders the governed editor on a flat query budget regardless of trail length or team size', function (): void {
    $author = User::factory()->create();
    $reviewer = User::factory()->create();

    $post = app(Tenancy::class)->enter(1, function () use ($author, $reviewer): Entry {
        grantRole($author, 'author', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        grantRole($reviewer, 'reviewer', ['entries.view', 'entries.edit.any', 'entries.review']);
        $post = wfEditorPost(wfEditorCollection(), $author);
        app(InstantiateWorkflow::class)->handle('editorial', 'posts', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $author->fresh(), 'submit');

        return $post->fresh();
    });

    $url = "http://a.test/admin/content/{$post->ulid}/edit";
    // Warm the per-process caches (permission registrar etc.) so both measurements see the
    // same baseline and only the page's own queries differ.
    $this->actingAs($reviewer)->get($url)->assertOk();
    $lean = countQueries(fn () => $this->actingAs($reviewer)->get($url)->assertOk());

    $team = app(Tenancy::class)->enter(1, function () use ($post, $author, $reviewer): array {
        // Eight more moves on the trail + six more members who could be handed the post.
        $action = app(ApplyEntryWorkflowTransition::class);
        foreach (range(1, 4) as $i) {
            $action->handle($post->fresh(), 'vi', $reviewer->fresh(), 'send_back', "Sửa {$i}");
            $action->handle($post->fresh(), 'vi', $author->fresh(), 'submit');
        }
        // They can edit, so they really can take a returned post on: the hand-off list leaves out
        // anyone who holds entries.submit but could not send THIS post. Their own role, because
        // grantRole() syncs a role's permissions by name and would rewrite the author's.
        $team = [];
        foreach (range(1, 6) as $i) {
            grantRole($team[] = User::factory()->create(), 'co-author', ['entries.edit.any', 'entries.submit']);
        }

        return $team;
    });

    // Granting roles flushes the permission cache; warm it again so the second measurement is
    // not charged for reloading it. The warm-up also proves the measured page lists the whole team.
    $page = $this->actingAs($reviewer)->get($url)->assertOk();
    foreach ([$author, ...$team] as $member) {
        $page->assertSee('<option value="'.$member->id.'">', false);
    }
    $loaded = countQueries(fn () => $this->actingAs($reviewer)->get($url)->assertOk());

    expect($loaded)->toBe($lean);
});

it('toasts instead of erroring when the list tries to publish a governed post directly', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $post = wfEditorPost(wfEditorCollection(), $editor);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        Livewire::actingAs($editor->fresh())
            ->test(Index::class, ['section' => 'posts'])
            ->call('changeStatus', $post->ulid, 'published')
            ->assertDispatched('bs-toast', text: __('entries.workflow_governed'));

        expect($post->fresh()->status)->toBe('draft');
    });
});

it('cannot be walked around by switching the category picker to an ungoverned term', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']);
        $post = wfEditorPost(wfEditorCollection(), $editor);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        // A category no ContentSection binds — so nothing governs it.
        $loose = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $loose->translations()->create(['locale' => 'vi', 'name' => 'Linh tinh', 'slug' => 'linh-tinh']);

        // The gate must not be keyed on the category currently in the FORM: re-pointing it and
        // pressing Publish would otherwise take the post public with no approval and no trail.
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->set('categoryId', $loose->id)
            ->call('publish')
            ->assertHasErrors('categoryId');

        $post->refresh();
        expect($post->status)->toBe('draft')
            ->and($post->taxonomies()->first()?->id)->not->toBe($loose->id)   // the move itself is refused
            ->and(SiteRoute::query()->count())->toBe(0);
        expect(WorkflowLog::query()->count())->toBe(0);

        // Saving the same move is refused too — otherwise the same escape works in two steps.
        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->set('categoryId', $loose->id)
            ->call('save')
            ->assertHasErrors('categoryId');
    });
});

it('still allows moving a governed post between categories of the SAME governed section', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']);
        $rootId = wfEditorCollection();
        $post = wfEditorPost($rootId, $editor);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        // A sub-category of the section's own category still resolves to that section
        // (SectionResolver walks the ancestor chain), so ordinary filing must keep working.
        $child = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $rootId, 'position' => 1]);
        $child->translations()->create(['locale' => 'vi', 'name' => 'Tin nội bộ', 'slug' => 'tin-noi-bo']);

        Livewire::actingAs($editor->fresh())
            ->test(Editor::class, ['ulid' => $post->ulid])
            ->set('categoryId', $child->id)
            ->call('save')
            ->assertHasNoErrors();

        expect($post->fresh()->taxonomies()->first()?->id)->toBe($child->id);
    });
});

it('sums up a mixed bulk publish in one toast — governed posts counted, not published', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $governedPost = wfEditorPost(wfEditorCollection(), $editor);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        // A page carries no taxonomy, so no workflow can govern it: it publishes as always.
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $editor->id]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Liên hệ', 'slug' => 'lien-he', 'status' => 'draft', 'body' => ['blocks' => []]]);

        // A second toast would simply replace the first, so the two outcomes travel together.
        Livewire::actingAs($editor->fresh())
            ->test(Index::class)
            ->set('selected', [$page->ulid, $governedPost->ulid])
            ->call('bulkPublish')
            ->assertDispatched('bs-toast', text: __('entries.bulk_published', ['count' => 1]).' '.__('entries.bulk_governed', ['count' => 1]));

        expect($page->fresh()->status)->toBe('published')
            ->and($governedPost->fresh()->status)->toBe('draft');
    });
});

it('says that the default version went up with the one approved', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.submit', 'entries.review', 'entries.approve']);
        SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        $post = wfEditorPost(wfEditorCollection(), $editor);
        $post->translations()->create(['locale' => 'en', 'title' => 'News', 'slug' => 'news', 'status' => 'draft', 'body' => ['blocks' => []]]);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $also = __('entries.ed.toast_main_up', ['main' => __('entries.lang_inline', ['name' => __('entries.lang_short_vi')])]);
        $open = fn () => Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $post->ulid, 'locale' => 'en']);

        $open()->call('applyTransition', 'submit')->assertHasNoErrors()
            ->assertDispatched('bs-toast', fn (string $event, array $params): bool => ! str_contains($params['text'], $also));
        $open()->call('applyTransition', 'approve')->assertHasNoErrors()->assertSet('status', 'published')
            ->assertDispatched('bs-toast', fn (string $event, array $params): bool => str_contains($params['text'], $also));

        // off the website and approved again from English: the default version is back too, and said
        $post->fresh()->update(['status' => 'pending', 'workflow_state' => 'pending']);
        expect($post->translations()->where('locale', 'vi')->value('status'))->toBe('published');
        $open()->call('applyTransition', 'approve')->assertHasNoErrors()->assertSet('status', 'published')
            ->assertDispatched('bs-toast', fn (string $event, array $params): bool => str_contains($params['text'], $also));
    });
});
