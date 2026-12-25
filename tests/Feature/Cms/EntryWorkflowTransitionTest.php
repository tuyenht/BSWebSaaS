<?php

use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Exceptions\WorkflowGovernedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Exceptions\InvalidTransitionException;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * Cms as the workflow engine's first consumer (design.md §15.4 tier-2). The engine decides IF a
 * move is legal; this action decides what the move MEANS for an entry — its workflow_state, its
 * public status, its route. Tier-1 straight-through publishing stays untouched wherever no
 * workflow is active, which is every site by default.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** A `tin-tuc` post section + one draft post filed under it (written by $author, or by nobody); returns the entry. */
function newsPost(?User $author = null, string $slug = 'ban-tin'): Entry
{
    $category = Taxonomy::query()->firstOrCreate(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->firstOrCreate(['locale' => 'vi'], ['name' => 'Tin tức', 'slug' => 'tin-tuc']);

    ContentSection::query()->firstOrCreate(
        ['key' => 'tin-tuc'],
        ['label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id],
    );

    // Posts route under their category, as An Vinh's do.
    SiteSetting::query()->updateOrCreate(
        ['group_name' => 'permalinks', 'key' => 'tin-tuc'],
        ['value' => ['pattern' => 'category']],
    );

    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $author?->id]);
    $entry->translations()->create([
        'locale' => 'vi', 'title' => 'Bản tin', 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []],
    ]);
    $entry->assignCategories([$category->id]);

    return $entry->fresh();
}

/**
 * An active editorial workflow over `tin-tuc`: draft → pending → published, with `reject` back
 * from review and `retract` back from live.
 *
 * `published` is deliberately NOT terminal: a stage with no outgoing edge can never be left, so
 * marking the live stage terminal would make published content permanent — the engine would (and
 * did) refuse every attempt to pull it down. Terminal is for a real end of the line (e.g.
 * archived), not for "currently live".
 */
function activeNewsWorkflow(): Workflow
{
    $workflow = Workflow::query()->create([
        'key' => 'editorial', 'name' => 'Quy trình biên tập',
        'applies_to_type' => 'tin-tuc', 'template' => 'editorial', 'is_active' => true,
    ]);

    foreach ([
        ['key' => 'draft', 'label' => 'Bản nháp', 'is_initial' => true],
        ['key' => 'pending', 'label' => 'Chờ duyệt'],
        ['key' => 'published', 'label' => 'Đã đăng', 'is_published' => true],
    ] as $state) {
        $workflow->states()->create($state);
    }

    foreach ([
        ['key' => 'submit', 'label' => 'Gửi duyệt', 'from_state' => 'draft', 'to_state' => 'pending', 'required_permission' => 'entries.submit'],
        ['key' => 'approve', 'label' => 'Duyệt đăng', 'from_state' => 'pending', 'to_state' => 'published', 'required_permission' => 'entries.approve'],
        ['key' => 'reject', 'label' => 'Trả lại', 'from_state' => 'pending', 'to_state' => 'draft', 'required_permission' => 'entries.review', 'requires_note' => true],
        ['key' => 'retract', 'label' => 'Gỡ bài', 'from_state' => 'published', 'to_state' => 'draft', 'required_permission' => 'entries.review', 'requires_note' => true],
    ] as $transition) {
        $workflow->transitions()->create($transition);
    }

    return $workflow;
}

it('leaves tier-1 publishing untouched when no workflow is active', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish', 'entries.submit']);
        $entry = newsPost();

        // The whole point of default-OFF: existing sites keep publishing exactly as before.
        expect(app(PublishEntry::class)->handle($entry, 'vi', $editor->fresh()))->toBe('published');
        expect($entry->fresh()->status)->toBe('published');
        expect(SiteRoute::query()->where('path', '/tin-tuc/ban-tin')->exists())->toBeTrue();
    });
});

it('refuses a straight-through publish once a workflow governs the content', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.publish', 'entries.approve']);
        $entry = newsPost();
        activeNewsWorkflow();

        // Even entries.publish must not skip the stages the site configured — that hole would
        // make the approval gate decorative.
        expect(fn () => app(PublishEntry::class)->handle($entry, 'vi', $editor->fresh()))
            ->toThrow(WorkflowGovernedException::class);

        expect($entry->fresh()->status)->toBe('draft');
        expect(SiteRoute::query()->count())->toBe(0);
    });
});

it('walks a post draft → pending → published, going live only at the published stage', function (): void {
    $author = User::factory()->create();
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $editor): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        grantRole($editor, 'editor', ['entries.approve']);
        $entry = newsPost($author);
        activeNewsWorkflow();
        $action = app(ApplyEntryWorkflowTransition::class);

        // Submit: in the pipeline, not public — and no route yet.
        expect($action->handle($entry, 'vi', $author->fresh(), 'submit'))->toBe('pending');
        $entry->refresh();
        expect($entry->workflow_state)->toBe('pending');
        expect($entry->status)->toBe('pending');
        expect(SiteRoute::query()->count())->toBe(0);

        // Approve: the is_published stage is what puts it live + routes it.
        expect($action->handle($entry, 'vi', $editor->fresh(), 'approve'))->toBe('published');
        $entry->refresh();
        expect($entry->workflow_state)->toBe('published');
        expect($entry->status)->toBe('published');
        expect($entry->published_at)->not->toBeNull();
        expect($entry->translationFor('vi')->status)->toBe('published');
        expect(SiteRoute::query()->where('path', '/tin-tuc/ban-tin')->exists())->toBeTrue();
    });

    // End-to-end: the approved post actually serves.
    $this->get('http://a.test/tin-tuc/ban-tin')->assertOk();
});

it('publishes the language it approves though a save took it back to a draft while the approval waited for the row', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.approve']);
        $entry = newsPost();
        activeNewsWorkflow();
        $entry->update(['status' => 'pending', 'workflow_state' => 'pending']);
        $entry->translations()->update(['status' => 'published']);   // the text that was on the website
        $saved = false;
        DB::listen(function (QueryExecuted $query) use ($entry, &$saved): void {
            if (! $saved && str_contains($query->sql, 'for update') && str_contains($query->sql, '"entries"')) {
                $saved = true;
                DB::table('entry_translations')->where('entry_id', $entry->id)->update(['status' => 'draft']);
            }
        });

        expect(app(ApplyEntryWorkflowTransition::class)->handle($entry, 'vi', $editor->fresh(), 'approve'))->toBe('published')
            ->and($saved)->toBeTrue()
            ->and($entry->fresh()->translationFor('vi')->status)->toBe('published');
    });
});

it('takes live content back offline when it is retracted', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.submit', 'entries.approve', 'entries.review']);
        $entry = newsPost();
        activeNewsWorkflow();
        $action = app(ApplyEntryWorkflowTransition::class);

        $action->handle($entry, 'vi', $editor->fresh(), 'submit');
        $action->handle($entry, 'vi', $editor->fresh(), 'approve');
        expect($entry->fresh()->status)->toBe('published');

        // An approval gate that cannot pull content back is not a gate.
        $action->handle($entry->fresh(), 'vi', $editor->fresh(), 'retract', 'Sai số liệu');
        $entry->refresh();
        expect($entry->workflow_state)->toBe('draft');
        expect($entry->status)->toBe('draft');
    });

    $this->get('http://a.test/tin-tuc/ban-tin')->assertNotFound();
});

it('enforces the engine guard through the action — no permission, no move', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);   // cannot approve
        $entry = newsPost($author);
        activeNewsWorkflow();
        $action = app(ApplyEntryWorkflowTransition::class);

        $action->handle($entry, 'vi', $author->fresh(), 'submit');

        expect(fn () => $action->handle($entry->fresh(), 'vi', $author->fresh(), 'approve'))
            ->toThrow(AuthorizationException::class);

        // The refused move left nothing behind — status and state both stand still.
        expect($entry->fresh()->status)->toBe('pending');
        expect($entry->fresh()->workflow_state)->toBe('pending');
    });
});

it('keeps a live post that predates the workflow at the published stage — joining the flow never hides it', function (): void {
    $author = User::factory()->create();
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $editor): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish', 'entries.review']);
        $entry = newsPost($author);
        app(PublishEntry::class)->handle($entry, 'vi', $editor->fresh());   // live under tier-1
        activeNewsWorkflow();                                               // switched on afterwards
        $action = app(ApplyEntryWorkflowTransition::class);

        expect($entry->fresh()->workflow_state)->toBeNull();

        // "Submit" is an edge out of draft; live content stands at the published stage, so the
        // engine refuses it — the visitors' page is not pulled down by an author's click.
        expect(fn () => $action->handle($entry->fresh(), 'vi', $author->fresh(), 'submit'))
            ->toThrow(InvalidTransitionException::class);
        expect($entry->fresh()->status)->toBe('published');

        // The moves that DO exist from the published stage work, with the usual guards.
        expect($action->handle($entry->fresh(), 'vi', $editor->fresh(), 'retract', 'Sai số liệu'))->toBe('draft');
        expect($entry->fresh()->status)->toBe('draft');
    });

    $this->get('http://a.test/tin-tuc/ban-tin')->assertNotFound();
});

it('re-derives the stage when the stored pointer is not one this workflow defines', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        $entry = newsPost($author);
        activeNewsWorkflow();

        // A stage key from another flow (template swapped, or the post re-filed): no transition
        // starts there, so trusting it would leave the author with a stepper and no buttons.
        $entry->update(['workflow_state' => 'copyedit']);

        expect(app(ApplyEntryWorkflowTransition::class)->handle($entry->fresh(), 'vi', $author->fresh(), 'submit'))
            ->toBe('pending');
        expect($entry->fresh()->workflow_state)->toBe('pending');
    });
});

it('starts an entry that predates the workflow at the initial stage', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        $entry = newsPost($author);   // created with workflow_state = null
        activeNewsWorkflow();        // switched on afterwards

        expect($entry->workflow_state)->toBeNull();

        // Content that existed before the gate must not be stranded outside the machine.
        expect(app(ApplyEntryWorkflowTransition::class)->handle($entry, 'vi', $author->fresh(), 'submit'))
            ->toBe('pending');
    });
});

it('refuses a submit move on a draft the actor may not edit', function (): void {
    $author = User::factory()->create();
    $colleague = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $colleague): void {
        grantRole($author, 'author', ['entries.view', 'entries.edit.own', 'entries.submit']);
        $theirs = newsPost($colleague);
        activeNewsWorkflow();

        // The engine only knows the permission; sending someone else's draft along is still not
        // this author's move to make.
        expect(fn () => app(ApplyEntryWorkflowTransition::class)->handle($theirs, 'vi', $author->fresh(), 'submit'))
            ->toThrow(AuthorizationException::class);

        expect(WorkflowLog::query()->count())->toBe(0)
            ->and($theirs->fresh()->status)->toBe('draft')
            ->and($theirs->fresh()->workflow_state)->toBeNull();

        // The same author sends their own post as before.
        expect(app(ApplyEntryWorkflowTransition::class)->handle(newsPost($author, 'ban-tin-2'), 'vi', $author->fresh(), 'submit'))
            ->toBe('pending');
    });
});

it('never moves an entry that sits in the Trash, even one the screen loaded before it was deleted', function (): void {
    $author = User::factory()->create();
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $editor): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        grantRole($editor, 'editor', ['entries.approve']);
        $entry = newsPost($author);
        activeNewsWorkflow();
        $action = app(ApplyEntryWorkflowTransition::class);
        expect($action->handle($entry, 'vi', $author->fresh(), 'submit'))->toBe('pending');

        // The reviewer's screen still holds the entry; meanwhile someone moves it to the Trash.
        $stale = Entry::query()->find($entry->id);
        Entry::query()->find($entry->id)->delete();

        expect(fn () => $action->handle($stale, 'vi', $editor->fresh(), 'approve'))
            ->toThrow(AuthorizationException::class);

        $row = Entry::withTrashed()->find($entry->id);
        expect($row->status)->toBe('pending')
            ->and($row->workflow_state)->toBe('pending')
            ->and(SiteRoute::query()->count())->toBe(0);
    });
});

it('takes a default-language text that was never on the website along at every stage', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.submit', 'entries.review', 'entries.approve']);
        SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        $entry = newsPost();
        $entry->translations()->create(['locale' => 'en', 'title' => 'News', 'slug' => 'news', 'status' => 'draft', 'body' => ['blocks' => []]]);
        $workflow = activeNewsWorkflow();
        $workflow->states()->create(['key' => 'checked', 'label' => 'Đã kiểm']);
        $workflow->transitions()->create(['key' => 'check', 'label' => 'Kiểm xong', 'from_state' => 'pending', 'to_state' => 'checked', 'required_permission' => 'entries.review']);
        $workflow->transitions()->create(['key' => 'release', 'label' => 'Duyệt đăng', 'from_state' => 'checked', 'to_state' => 'published', 'required_permission' => 'entries.approve']);
        $action = app(ApplyEntryWorkflowTransition::class);
        $statuses = fn (): array => $entry->translations()->orderBy('locale')->pluck('status', 'locale')->all();

        $action->handle($entry->fresh(), 'en', $editor->fresh(), 'submit');
        expect($statuses())->toBe(['en' => 'pending', 'vi' => 'pending']);

        // sent back together, and sent again
        $action->handle($entry->fresh(), 'en', $editor->fresh(), 'reject', 'Sửa lại');
        expect($statuses())->toBe(['en' => 'draft', 'vi' => 'draft']);
        $action->handle($entry->fresh(), 'en', $editor->fresh(), 'submit');

        // from one stage of review to the next
        $action->handle($entry->fresh(), 'en', $editor->fresh(), 'check');
        expect($statuses())->toBe(['en' => 'pending', 'vi' => 'pending']);

        $action->handle($entry->fresh(), 'en', $editor->fresh(), 'release');
        expect($statuses())->toBe(['en' => 'published', 'vi' => 'published'])
            ->and(SiteRoute::query()->where('entry_id', $entry->id)->orderBy('locale')->pluck('locale')->all())->toBe(['en', 'vi']);

        // it was on the website now: taking the post off and putting it back moves the asked language alone
        $action->handle($entry->fresh(), 'en', $editor->fresh(), 'retract', 'Gỡ để sửa');
        $entry->translations()->where('locale', 'vi')->update(['status' => 'draft']);
        foreach (['submit', 'approve'] as $key) {
            $action->handle($entry->fresh(), 'en', $editor->fresh(), $key);
        }
        expect($statuses())->toBe(['en' => 'published', 'vi' => 'draft']);
    });
});

it('changes neither language when an approval finds the default-language address taken', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.submit', 'entries.approve']);
        SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        activeNewsWorkflow();
        $action = app(ApplyEntryWorkflowTransition::class);
        $live = newsPost();
        $entry = newsPost(slug: 'ban-tin-moi');
        $entry->translations()->create(['locale' => 'en', 'title' => 'News', 'slug' => 'news', 'status' => 'draft', 'body' => ['blocks' => []]]);
        foreach ([[$live, 'vi'], [$entry, 'en']] as [$post, $locale]) {
            $action->handle($post->fresh(), $locale, $editor->fresh(), 'submit');
        }
        $action->handle($live->fresh(), 'vi', $editor->fresh(), 'approve');
        $entry->translations()->where('locale', 'vi')->update(['slug' => 'ban-tin']);

        expect(fn () => $action->handle($entry->fresh(), 'en', $editor->fresh(), 'approve'))->toThrow(RouteConflictException::class)
            ->and($entry->fresh()->status)->toBe('pending')
            ->and($entry->translations()->pluck('status')->unique()->all())->toBe(['pending'])
            ->and(SiteRoute::query()->where('entry_id', $entry->id)->count())->toBe(0);
    });
});
