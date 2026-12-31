<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Actions\ApplyEntryDraft;
use App\Modules\Cms\Actions\ApplyEntryDraftTransition;
use App\Modules\Cms\Actions\DiscardEntryDraft;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\EntryDraftRejectedException;
use App\Modules\Cms\Exceptions\EntryNotGovernedException;
use App\Modules\Cms\Exceptions\PublishBlockedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\EntryDraftApplier;
use App\Modules\Cms\Support\EntryDraftAudit;
use App\Modules\Cms\Support\EntryDraftFolder;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Exceptions\InvalidTransitionException;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowLog;
use App\Modules\Workflow\Services\WorkflowEngine;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/*
 * Pending changes to live content (design.md §8): an edit of a live entry is held in its one
 * pending change and reaches visitors only when approved through the entry's workflow, or — with
 * no workflow — when someone with the publish right applies it. Nothing here is wired to a screen
 * yet, so the actions are exercised directly: what visitors see, what the trail and the revisions
 * record, who is told, and who is refused.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** The `tin-tuc` post category + its section; returns the category. */
function changeNewsCategory(): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->firstOrCreate(
        ['key' => 'tin-tuc'],
        ['label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id],
    );

    return $category;
}

/**
 * A live post under $category, written by $author, in each of $locales, with the revision its
 * publication recorded.
 *
 * @param  list<string>  $locales
 */
function changeLivePost(User $author, Taxonomy $category, array $locales = ['vi']): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now(), 'author_id' => $author->id, 'meta' => []]);
    foreach ($locales as $locale) {
        $entry->translations()->create([
            'locale' => $locale, 'title' => "Bản tin {$locale}", 'slug' => "ban-tin-{$locale}", 'status' => 'published',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => "Mở đầu {$locale}"]]]],
        ]);
    }
    $entry->assignCategories([$category->id]);
    $entry = $entry->fresh();
    foreach ($entry->translations as $translation) {
        app(RouteSync::class)->sync($entry, $translation->locale, $translation->slug);
    }
    app(RecordEntryRevision::class)->forAllLocales($entry, RevisionKind::Publish, $author);

    return $entry->fresh();
}

/** An active approval workflow over `tin-tuc`: draft → pending → published, returned with a note. */
function changeWorkflow(): Workflow
{
    $workflow = Workflow::query()->create([
        'key' => 'admin_approval', 'name' => 'Duyệt bài',
        'applies_to_type' => 'tin-tuc', 'template' => 'admin_approval', 'is_active' => true,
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
    ] as $transition) {
        $workflow->transitions()->create($transition);
    }

    return $workflow;
}

/** An author (edits own, submits) and a reviewer (edits any, approves, reviews, publishes), both on site 1. */
function changeCast(): array
{
    $author = User::factory()->create();
    $reviewer = User::factory()->create();
    grantRole($author, 'author', ['entries.view', 'entries.edit.own', 'entries.submit']);
    grantRole($reviewer, 'editor', ['entries.view', 'entries.edit.any', 'entries.submit', 'entries.approve', 'entries.review', 'entries.publish']);

    return [$author->fresh(), $reviewer->fresh()];
}

function changeOf(Entry $entry): ?EntryDraft
{
    return EntryDraft::query()->where('entry_id', $entry->id)->first();
}

function changeRejection(Closure $call): string
{
    try {
        $call();
    } catch (EntryDraftRejectedException $refused) {
        return $refused->reason;
    }

    throw new RuntimeException('Expected the pending change to be refused.');
}

it('holds a save on governed live content in the pending change, leaving visitors the old version', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $revisions = EntryRevision::query()->count();

        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', [
            'title' => 'Bản tin mới',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Mới'], 'id' => 'client-only']]],
            'not_a_field' => 'ignored',
        ]);

        $live = $entry->fresh();
        expect($live->translationFor('vi')->title)->toBe('Bản tin vi')
            ->and($live->status)->toBe('published')
            ->and($live->workflow_state)->toBeNull()
            ->and(EntryRevision::query()->count())->toBe($revisions)
            ->and($change->workflow_state)->toBeNull()
            ->and($change->created_by)->toBe($author->id)
            ->and($change->fresh()->content['locales']['vi'])->toMatchArray([
                'title' => 'Bản tin mới',
                'slug' => 'ban-tin-vi',   // the untouched field comes from what is live
                'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Mới']]]],
            ])
            ->and($change->fresh()->content['locales']['vi'])->not->toHaveKey('not_a_field')
            ->and($change->fresh()->content['shared'])->toMatchArray(['primary_category_id' => $live->primaryCategory()->id, 'meta' => []]);
    });

    $this->get('http://a.test/ban-tin-vi')->assertOk()->assertSee('Bản tin vi')->assertDontSee('Bản tin mới');
});

it('keeps one change per entry, merging each language and the shared fields into it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $save = app(SaveEntryDraft::class);

        $save->handle($entry, $author, 'vi', ['title' => 'Tiêu đề mới']);
        $save->handle($entry, $author, 'en', ['title' => 'New title', 'slug' => 'new-title'], ['meta' => ['subtitle' => 'Phụ đề']]);

        $content = changeOf($entry)->content;
        expect(EntryDraft::query()->count())->toBe(1)
            ->and($content['locales']['vi']['title'])->toBe('Tiêu đề mới')
            ->and($content['locales']['en'])->toMatchArray(['title' => 'New title', 'slug' => 'new-title', 'body' => ['blocks' => []]])
            ->and($content['shared']['meta'])->toBe(['subtitle' => 'Phụ đề'])
            // A language the live entry does not have yet is not public until the change is applied.
            ->and($entry->fresh()->translationFor('en'))->toBeNull();
    });
});

it('refuses a save it cannot hold', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author] = changeCast();
        $other = User::factory()->create();
        grantRole($other, 'author', ['entries.view', 'entries.edit.own', 'entries.submit']);
        $category = changeNewsCategory();
        $entry = changeLivePost($author, $category);
        changeWorkflow();
        $save = app(SaveEntryDraft::class);

        $offline = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $author->id, 'meta' => []]);
        $elsewhere = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);   // no section, so no workflow

        expect(changeRejection(fn () => $save->handle($offline, $author, 'vi', ['title' => 'x'])))->toBe('not_live')
            ->and(changeRejection(fn () => $save->handle($entry, $author, 'fr', ['title' => 'x'])))->toBe('locale_disabled')
            ->and(changeRejection(fn () => $save->handle($entry, $author, 'vi', ['slug' => 'Không Hợp Lệ'])))->toBe('content_invalid')
            ->and(changeRejection(fn () => $save->handle($entry, $author, 'vi', [], ['primary_category_id' => $elsewhere->id])))->toBe('category_governed')
            // A template names a layout: one the theme lacks would break the live page once applied.
            ->and(changeRejection(fn () => $save->handle($entry, $author, 'vi', [], ['template_override' => 'khong-co'])))->toBe('content_invalid')
            ->and(changeRejection(fn () => $save->handle($entry, $author, 'vi', [], ['template_override' => '../page'])))->toBe('content_invalid')
            ->and(fn () => $save->handle($entry, $other->fresh(), 'vi', ['title' => 'x']))->toThrow(AuthorizationException::class)
            ->and(EntryDraft::query()->count())->toBe(0);
    });
});

it('moves the change through the entry workflow as a change, and only an approver may approve it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản tin mới']);
        $move = app(ApplyEntryDraftTransition::class);

        expect($move->handle($entry, 'vi', $author, 'submit', $change->version()))->toBe('pending');

        $log = WorkflowLog::query()->sole();
        expect($log->target)->toBe(WorkflowEngine::TARGET_CHANGE)
            ->and($log->from_state)->toBe('draft')
            ->and($log->to_state)->toBe('pending')
            ->and(changeOf($entry)->workflow_state)->toBe('pending')
            ->and($entry->fresh()->workflow_state)->toBeNull();   // the entry itself did not move

        $notice = SiteNotification::query()->where('user_id', $reviewer->id)->sole();
        expect($notice->kind)->toBe('workflow.pending_review')
            ->and($notice->data)->toMatchArray(['change' => true, 'title' => 'Bản tin mới'])
            ->and($notice->summary())->toBe(__('notifications.workflow.pending_review.change', ['actor' => $author->name, 'title' => 'Bản tin mới']));

        expect(fn () => $move->handle($entry, 'vi', $author, 'approve', changeOf($entry)->version()))
            ->toThrow(AuthorizationException::class);
        expect($entry->fresh()->translationFor('vi')->title)->toBe('Bản tin vi')
            ->and(changeOf($entry)->workflow_state)->toBe('pending')
            ->and(WorkflowLog::query()->count())->toBe(1);
    });
});

it('refuses to send a pending change on an entry the actor may not edit', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author] = changeCast();
        $colleague = User::factory()->create();
        grantRole($colleague, 'author', ['entries.view', 'entries.edit.own', 'entries.submit']);
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản tin mới']);

        // The change belongs to an entry the colleague may not edit: sending it on is not theirs to do.
        expect(fn () => app(ApplyEntryDraftTransition::class)->handle($entry, 'vi', $colleague->fresh(), 'submit', $change->version()))
            ->toThrow(AuthorizationException::class);

        expect(WorkflowLog::query()->count())->toBe(0)
            ->and(changeOf($entry)->workflow_state)->toBeNull()
            ->and($entry->fresh()->status)->toBe('published')
            ->and($entry->fresh()->workflow_state)->toBeNull();
    });
});

it('locks a submitted change against edits and discarding until it is returned', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $save = app(SaveEntryDraft::class);
        $move = app(ApplyEntryDraftTransition::class);
        $move->handle($entry, 'vi', $author, 'submit', $save->handle($entry, $author, 'vi', ['title' => 'Lần một'])->version());

        expect(changeRejection(fn () => $save->handle($entry, $author, 'vi', ['title' => 'Lần hai'])))->toBe('change_locked')
            ->and(changeRejection(fn () => app(DiscardEntryDraft::class)->handle($entry, $author, changeOf($entry)->version())))->toBe('change_pending');

        // Returning needs a note, and hands the change back to its author with it.
        expect(fn () => $move->handle($entry, 'vi', $reviewer, 'reject', changeOf($entry)->version()))
            ->toThrow(InvalidTransitionException::class);
        expect($move->handle($entry, 'vi', $reviewer, 'reject', changeOf($entry)->version(), 'Sửa số liệu'))->toBe('draft');

        $returned = SiteNotification::query()->where('user_id', $author->id)->where('kind', 'workflow.returned')->sole();
        expect($returned->data)->toMatchArray(['change' => true, 'note' => 'Sửa số liệu']);

        $save->handle($entry, $author, 'vi', ['title' => 'Lần hai']);
        expect(changeOf($entry)->content['locales']['vi']['title'])->toBe('Lần hai')
            ->and(changeOf($entry)->workflow_state)->toBe('draft');
    });
});

it('applies an approved change to the website, keeps it as a publish revision and closes the change', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory(), ['vi', 'en']);
        changeWorkflow();
        $move = app(ApplyEntryDraftTransition::class);
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản tin mới', 'slug' => 'ban-tin-moi']);
        $move->handle($entry, 'vi', $author, 'submit', $change->version());
        $before = EntryRevision::query()->max('id');

        expect($move->handle($entry, 'vi', $reviewer, 'approve', changeOf($entry)->version()))->toBe('published');

        $live = $entry->fresh();
        expect(siteWordsOf('entry_search_words', 1, $entry->id))->toBe(['en' => ['ban' => 1, 'en' => 1, 'tin' => 1], 'vi' => ['ban' => 1, 'moi' => 1, 'tin' => 1]]);
        expect($live->translationFor('vi')->title)->toBe('Bản tin mới')
            ->and($live->translationFor('en')->title)->toBe('Bản tin en')
            ->and($live->status)->toBe('published')
            ->and(changeOf($entry))->toBeNull();

        // Only the language the change held: nothing every language shares changed.
        $new = EntryRevision::query()->where('id', '>', $before)->get();
        expect($new)->toHaveCount(1)
            ->and($new[0]->locale)->toBe('vi')
            ->and($new[0]->kind)->toBe(RevisionKind::Publish)
            ->and($new[0]->created_by)->toBe($reviewer->id)
            ->and($new[0]->snapshot)->toMatchArray(['title' => 'Bản tin mới', 'slug' => 'ban-tin-moi']);

        // A new address for live content: the route moves and the old one answers with a 301.
        expect(SiteRoute::query()->where('entry_id', $entry->id)->where('locale', 'vi')->value('path'))->toBe('/ban-tin-moi')
            ->and(Redirect::query()->where('from_path', '/ban-tin-vi')->where('to_path', '/ban-tin-moi')->exists())->toBeTrue();

        $audit = AuditLog::query()->where('action', EntryDraftAudit::APPLIED)->sole();
        expect($audit->actor_id)->toBe($reviewer->id)
            ->and($audit->meta)->toMatchArray(['entry_ulid' => $entry->ulid, 'locales' => ['vi'], 'workflow_state' => 'published', 'via' => 'workflow']);

        expect(SiteNotification::query()->where('user_id', $author->id)->where('kind', 'workflow.published')->sole()->data)
            ->toMatchArray(['change' => true, 'title' => 'Bản tin mới']);
        expect(WorkflowLog::query()->orderBy('id')->pluck('target')->all())->toBe(['change', 'change']);
    });

    $this->get('http://a.test/ban-tin-moi')->assertOk()->assertSee('Bản tin mới');
    $this->get('http://a.test/ban-tin-vi')->assertRedirect('http://a.test/ban-tin-moi');
});

it('applies every language of a change in locale order, recording every language when a shared field changed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory(), ['vi', 'en']);
        changeWorkflow();
        $save = app(SaveEntryDraft::class);
        $move = app(ApplyEntryDraftTransition::class);
        // Saved vi first, then en: the order written must not decide the order applied.
        $save->handle($entry, $author, 'vi', ['title' => 'Tiêu đề mới']);
        $change = $save->handle($entry, $author, 'en', ['title' => 'New title'], ['meta' => ['subtitle' => 'Phụ đề']]);
        $move->handle($entry, 'vi', $author, 'submit', $change->version());
        $before = EntryRevision::query()->max('id');

        $move->handle($entry, 'vi', $reviewer, 'approve', changeOf($entry)->version());

        $live = $entry->fresh();
        expect($live->translationFor('vi')->title)->toBe('Tiêu đề mới')
            ->and($live->translationFor('en')->title)->toBe('New title')
            ->and($live->meta)->toBe(['subtitle' => 'Phụ đề'])
            ->and(EntryRevision::query()->where('id', '>', $before)->orderBy('locale')->pluck('locale')->all())->toBe(['en', 'vi'])
            ->and(AuditLog::query()->where('action', EntryDraftAudit::APPLIED)->sole()->meta['locales'])->toBe(['en', 'vi']);
    });
});

it('writes the languages of a change in locale order, whatever order the change lists them in', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory(), ['vi', 'en']);
        $text = fn (string $title, string $slug): array => ['title' => $title, 'slug' => $slug, 'body' => ['blocks' => []]];
        // Not read back from jsonb (which happens to sort two-letter codes): listed vi first.
        $change = new EntryDraft(['entry_id' => $entry->id, 'content' => [
            'v' => 1,
            'shared' => ['template_override' => null, 'cover_media_id' => null, 'meta' => [], 'primary_category_id' => $entry->primaryCategory()->id],
            'locales' => ['vi' => $text('Tiếng Việt', 'tieng-viet'), 'en' => $text('English', 'english')],
        ]]);

        $applied = app(EntryDraftApplier::class)->apply($entry, $change);

        expect($applied['locales'])->toBe(['en', 'vi'])
            ->and(array_map(fn ($translation) => $translation->locale, $applied['translations']))->toBe(['en', 'vi'])
            ->and($applied['all_locales'])->toBeFalse();
    });
});

it('re-files the post under the change category only on approval', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $news = changeNewsCategory();
        $sub = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1, 'parent_id' => $news->id]);   // same section
        $entry = changeLivePost($author, $news, ['vi', 'en']);
        changeWorkflow();
        $move = app(ApplyEntryDraftTransition::class);
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', [], ['primary_category_id' => $sub->id]);
        $move->handle($entry, 'vi', $author, 'submit', $change->version());
        expect($entry->fresh()->primaryCategory()->id)->toBe($news->id);   // not before approval
        $before = EntryRevision::query()->max('id');

        $move->handle($entry, 'vi', $reviewer, 'approve', changeOf($entry)->version());

        // A revision holds no categories, so a change of category alone leaves no new revision
        // (each language's snapshot equals its newest one) — the audit line records the approval.
        expect($entry->fresh()->primaryCategory()->id)->toBe($sub->id)
            ->and(EntryRevision::query()->where('id', '>', $before)->count())->toBe(0)
            ->and(changeOf($entry))->toBeNull()
            ->and(AuditLog::query()->where('action', EntryDraftAudit::APPLIED)->exists())->toBeTrue();
    });
});

it('puts a language the change added online with its own address once approved', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $move = app(ApplyEntryDraftTransition::class);
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'en', ['title' => 'News', 'slug' => 'news']);
        $move->handle($entry, 'vi', $author, 'submit', $change->version());

        $move->handle($entry, 'vi', $reviewer, 'approve', changeOf($entry)->version());

        expect($entry->fresh()->translationFor('en')->status)->toBe('published')
            ->and(SiteRoute::query()->where('entry_id', $entry->id)->where('locale', 'en')->exists())->toBeTrue();
    });
});

it('puts a language that was still a draft online when the change that edited it is approved', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        // Approving a post publishes the language it was approved from: its other languages can
        // stay drafts while the post is live.
        $entry->translations()->create([
            'locale' => 'en', 'title' => 'Draft news', 'slug' => 'draft-news', 'status' => 'draft', 'body' => ['blocks' => []],
        ]);
        changeWorkflow();
        $move = app(ApplyEntryDraftTransition::class);
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'en', ['title' => 'News']);
        $move->handle($entry, 'en', $author, 'submit', $change->version());

        $move->handle($entry, 'en', $reviewer, 'approve', changeOf($entry)->version());

        $en = $entry->fresh()->translationFor('en');
        expect($en->title)->toBe('News')
            ->and($en->status)->toBe('published')
            ->and(SiteRoute::query()->where('entry_id', $entry->id)->where('locale', 'en')->value('path'))->toBe('/draft-news')
            ->and(EntryRevision::query()->where('entry_id', $entry->id)->where('locale', 'en')->where('kind', RevisionKind::Publish)->exists())->toBeTrue();
    });

    $this->get('http://a.test/en/draft-news')->assertOk()->assertSee('News');
});

it('refuses to approve a language the site switched off since, and leaves it out of a fold', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $move = app(ApplyEntryDraftTransition::class);
        $save = app(SaveEntryDraft::class);
        $save->handle($entry, $author, 'vi', ['title' => 'Tiếng Việt mới']);
        $change = $save->handle($entry, $author, 'en', ['title' => 'News', 'slug' => 'news']);
        $move->handle($entry, 'vi', $author, 'submit', $change->version());

        DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->where('locale', 'en')->update(['enabled' => false, 'is_public' => false]);
        app(SiteLocale::class)->forget();

        expect(changeRejection(fn () => $move->handle($entry, 'vi', $reviewer, 'approve', changeOf($entry)->version())))->toBe('locale_disabled')
            ->and(changeOf($entry)->workflow_state)->toBe('pending');

        DB::transaction(function () use ($entry, $reviewer): void {
            $entry->update(['status' => 'draft']);
            app(EntryDraftFolder::class)->fold($entry, $reviewer);
        });

        expect($entry->fresh()->translationFor('vi')->title)->toBe('Tiếng Việt mới')
            ->and($entry->fresh()->translationFor('en'))->toBeNull()
            ->and(AuditLog::query()->where('action', EntryDraftAudit::FOLDED)->sole()->meta)->toMatchArray(['skipped_locales' => ['en']]);
    });
});

it('lets a live post filed under no category keep none in its change', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $entry->assignCategories([]);
        $entry = $entry->fresh();

        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Không chuyên mục']);
        app(ApplyEntryDraft::class)->handle($entry, $publisher, $change->version());

        expect($change->content['shared']['primary_category_id'])->toBeNull()
            ->and($entry->fresh()->translationFor('vi')->title)->toBe('Không chuyên mục')
            ->and($entry->fresh()->primaryCategory())->toBeNull();
    });
});

it('rolls an approval back whole when the new address belongs to other content', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $category = changeNewsCategory();
        $entry = changeLivePost($author, $category);
        $other = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now(), 'meta' => []]);
        $other->translations()->create(['locale' => 'vi', 'title' => 'Khác', 'slug' => 'da-dung', 'status' => 'published', 'body' => ['blocks' => []]]);
        app(RouteSync::class)->sync($other, 'vi', 'da-dung');
        changeWorkflow();
        $move = app(ApplyEntryDraftTransition::class);
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Tên mới', 'slug' => 'da-dung']);
        $move->handle($entry, 'vi', $author, 'submit', $change->version());
        $revisions = EntryRevision::query()->count();

        expect(changeRejection(fn () => $move->handle($entry, 'vi', $reviewer, 'approve', changeOf($entry)->version())))->toBe('slug_taken');

        expect(WorkflowLog::query()->count())->toBe(1)   // the submit only
            ->and(EntryRevision::query()->count())->toBe($revisions)
            ->and(changeOf($entry)->workflow_state)->toBe('pending')
            ->and(changeOf($entry)->content['locales']['vi']['title'])->toBe('Tên mới')
            ->and($entry->fresh()->translationFor('vi')->title)->toBe('Bản tin vi')
            ->and(AuditLog::query()->where('action', EntryDraftAudit::APPLIED)->exists())->toBeFalse();
    });
});

it('refuses to approve a change resubmitted since the reviewer read it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $save = app(SaveEntryDraft::class);
        $move = app(ApplyEntryDraftTransition::class);
        $move->handle($entry, 'vi', $author, 'submit', $save->handle($entry, $author, 'vi', ['title' => 'Đã đọc'])->version());
        $read = changeOf($entry)->version();   // what the reviewer's open tab shows

        // Returned, edited and sent again: the same stage, different content.
        $move->handle($entry, 'vi', $reviewer, 'reject', $read, 'Thêm nguồn');
        $move->handle($entry, 'vi', $author, 'submit', $save->handle($entry, $author, 'vi', ['title' => 'Chưa đọc'])->version());

        expect(changeRejection(fn () => $move->handle($entry, 'vi', $reviewer, 'approve', $read)))->toBe('change_stale')
            ->and($entry->fresh()->translationFor('vi')->title)->toBe('Bản tin vi')
            ->and(changeOf($entry)->workflow_state)->toBe('pending');

        $move->handle($entry, 'vi', $reviewer, 'approve', changeOf($entry)->version());
        expect($entry->fresh()->translationFor('vi')->title)->toBe('Chưa đọc');
    });
});

it('fingerprints the content, not the order jsonb stores it in', function (): void {
    $a = new EntryDraft(['content' => ['v' => 1, 'shared' => ['meta' => [], 'cover_media_id' => null], 'locales' => ['vi' => ['title' => 'A', 'slug' => 'a']]]]);
    $b = new EntryDraft(['content' => ['locales' => ['vi' => ['slug' => 'a', 'title' => 'A']], 'shared' => ['cover_media_id' => null, 'meta' => []], 'v' => 1]]);
    $c = new EntryDraft(['content' => ['v' => 1, 'shared' => ['meta' => [], 'cover_media_id' => null], 'locales' => ['vi' => ['title' => 'B', 'slug' => 'a']]]]);

    expect($a->version())->toBe($b->version())->not->toBe($c->version());
});

it('folds an open change into an entry leaving the website, skipping content that no longer passes', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory(), ['vi', 'en']);
        changeWorkflow();
        app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Gộp vào bài']);
        // A language whose layout uses a block the editor no longer offers.
        $change = changeOf($entry);
        $content = $change->content;
        $content['locales']['en'] = ['title' => 'Broken', 'slug' => 'broken', 'body' => ['blocks' => [['type' => 'retired-block', 'props' => []]]]];
        $change->update(['content' => $content]);
        $revisions = EntryRevision::query()->count();
        $folder = app(EntryDraftFolder::class);

        // Still live: folding now would put unapproved content in front of visitors.
        expect(fn () => DB::transaction(fn () => $folder->fold($entry->fresh(), $reviewer)))->toThrow(LogicException::class);

        $folded = DB::transaction(function () use ($entry, $folder, $reviewer): bool {
            $entry->update(['status' => 'draft']);

            return $folder->fold($entry, $reviewer);
        });

        expect($folded)->toBeTrue()
            ->and($entry->fresh()->translationFor('vi')->title)->toBe('Gộp vào bài')
            ->and($entry->fresh()->translationFor('en')->title)->toBe('Bản tin en')
            // the folded text was never on the website; the other language's still is the one that was
            ->and($entry->fresh()->translationFor('vi')->status)->toBe('draft')
            ->and($entry->fresh()->translationFor('en')->status)->toBe('published')
            ->and(changeOf($entry))->toBeNull()
            ->and(EntryRevision::query()->count())->toBe($revisions)
            ->and(AuditLog::query()->where('action', EntryDraftAudit::FOLDED)->sole()->meta)
            ->toMatchArray(['locales' => ['vi'], 'skipped_locales' => ['en'], 'status' => 'draft']);

        expect(DB::transaction(fn () => $folder->fold($entry->fresh(), $reviewer)))->toBeFalse();
    });
});

it('lets only a publisher put a change online where no workflow governs the entry', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $save = app(SaveEntryDraft::class);
        $apply = app(ApplyEntryDraft::class);

        // Without the publish right an edit of live content is held back; with it, not — until a
        // change exists, which a direct save would otherwise be overwritten by.
        expect($save->holdsBack($entry, $author))->toBeTrue()
            ->and($save->holdsBack($entry, $publisher))->toBeFalse();

        $change = $save->handle($entry, $author, 'vi', ['title' => 'Chờ cập nhật']);
        expect($save->holdsBack($entry, $publisher))->toBeTrue()
            ->and(SiteNotification::query()->where('user_id', $publisher->id)->where('kind', 'workflow.pending_review')->sole()->data)
            ->toMatchArray(['change' => true]);

        // No workflow to move it through: the change goes online only by being applied.
        expect(fn () => app(ApplyEntryDraftTransition::class)->handle($entry, 'vi', $publisher, 'submit', $change->version()))->toThrow(EntryNotGovernedException::class);
        expect(fn () => $apply->handle($entry, $author, $change->version()))->toThrow(AuthorizationException::class);
        expect($entry->fresh()->translationFor('vi')->title)->toBe('Bản tin vi');

        expect($apply->handle($entry, $publisher, $change->version()))->toBe(['vi']);

        $newest = EntryRevision::query()->orderByDesc('id')->first();
        expect($entry->fresh()->translationFor('vi')->title)->toBe('Chờ cập nhật')
            ->and($newest->kind)->toBe(RevisionKind::Edit)
            ->and($newest->created_by)->toBe($publisher->id)
            ->and(changeOf($entry))->toBeNull()
            ->and(AuditLog::query()->where('action', EntryDraftAudit::APPLIED)->sole()->meta)->toMatchArray(['via' => 'direct', 'workflow_state' => null])
            ->and(SiteNotification::query()->where('user_id', $author->id)->where('kind', 'workflow.published')->exists())->toBeTrue();
    });
});

it('hands a change left mid-review by a switched-off workflow to the publishers, and back to the workflow when it returns', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $workflow = changeWorkflow();
        $save = app(SaveEntryDraft::class);
        $apply = app(ApplyEntryDraft::class);
        $change = $save->handle($entry, $author, 'vi', ['title' => 'Giữa chừng']);
        app(ApplyEntryDraftTransition::class)->handle($entry, 'vi', $author, 'submit', $change->version());

        expect(changeRejection(fn () => $apply->handle($entry, $publisher, changeOf($entry)->version())))->toBe('workflow_governed');

        $workflow->update(['is_active' => false]);

        // No longer locked: its author may keep editing, and the edit leaves the old stage behind.
        $save->handle($entry, $author, 'vi', ['title' => 'Sửa tiếp']);
        expect(changeOf($entry)->workflow_state)->toBeNull();

        $apply->handle($entry, $publisher, changeOf($entry)->version());
        expect($entry->fresh()->translationFor('vi')->title)->toBe('Sửa tiếp')
            ->and(changeOf($entry))->toBeNull();
    });
});

it('throws a change away only for someone who may edit the entry, and only the version they saw', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author] = changeCast();
        $other = User::factory()->create();
        grantRole($other, 'author', ['entries.view', 'entries.edit.own']);
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $save = app(SaveEntryDraft::class);
        $discard = app(DiscardEntryDraft::class);
        $seen = $save->handle($entry, $author, 'vi', ['title' => 'Bỏ đi'])->version();

        expect(fn () => $discard->handle($entry, $other->fresh(), $seen))->toThrow(AuthorizationException::class);

        $save->handle($entry, $author, 'vi', ['title' => 'Sửa sau đó']);
        expect(changeRejection(fn () => $discard->handle($entry, $author, $seen)))->toBe('change_stale');

        $discard->handle($entry, $author, changeOf($entry)->version());

        expect(changeOf($entry))->toBeNull()
            ->and($entry->fresh()->translationFor('vi')->title)->toBe('Bản tin vi')
            ->and(AuditLog::query()->where('action', EntryDraftAudit::DISCARDED)->sole()->meta)->toMatchArray(['locales' => ['vi'], 'entry_ulid' => $entry->ulid]);
    });
});

it('keeps each site to its own pending changes', function (): void {
    $siteA = app(Tenancy::class)->enter(1, function (): array {
        [$author] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        changeWorkflow();
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Của site A']);

        return [$entry, $change->version()];
    });
    [$entry, $version] = $siteA;

    app(Tenancy::class)->enter(2, function () use ($entry, $version): void {
        $intruder = User::factory()->create();
        grantRole($intruder, 'owner-b', ['entries.view', 'entries.edit.any', 'entries.submit', 'entries.approve', 'entries.review', 'entries.publish']);
        $intruder = $intruder->fresh();

        expect(EntryDraft::query()->count())->toBe(0)
            ->and(fn () => app(SaveEntryDraft::class)->handle($entry, $intruder, 'vi', ['title' => 'Chiếm']))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(ApplyEntryDraftTransition::class)->handle($entry, 'vi', $intruder, 'submit', $version))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(ApplyEntryDraft::class)->handle($entry, $intruder, $version))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(DiscardEntryDraft::class)->handle($entry, $intruder, $version))->toThrow(ModelNotFoundException::class);
    });

    app(Tenancy::class)->enter(1, function () use ($entry, $version): void {
        expect(changeOf($entry)->version())->toBe($version)
            ->and(changeOf($entry)->workflow_state)->toBeNull()
            ->and($entry->fresh()->translationFor('vi')->title)->toBe('Bản tin vi')
            ->and(WorkflowLog::query()->count())->toBe(0);
    });
});

it('approves a two-language change within its query budget', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $reviewer] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory(), ['vi', 'en']);
        changeWorkflow();
        $save = app(SaveEntryDraft::class);
        $move = app(ApplyEntryDraftTransition::class);
        $save->handle($entry, $author, 'vi', ['title' => 'Tiêu đề mới', 'slug' => 'tieu-de-moi']);
        $change = $save->handle($entry, $author, 'en', ['title' => 'New title']);
        $move->handle($entry, 'vi', $author, 'submit', $change->version());
        $version = changeOf($entry)->version();
        $reviewer->can('entries.approve');   // warm the permission cache, as a request would have

        $fresh = $entry->fresh();
        $queries = countQueries(fn () => $move->handle($fresh, 'vi', $reviewer, 'approve', $version));

        // The workflow lookup, lock + read, the post's section read again under the lock, the engine's guard and log (~10); per
        // language the translation read/write and block-usage rebuild (~6), plus the route move and
        // 301 for the one new address (~9); a revision per language (2 each); the storefront search
        // words of each language whose title changed (delete + insert, 2 each); delete, audit and the
        // author's notice with one read of what the reviewer is on the website; and, on a website with
        // several languages, one read of when the default language last changed, for a change that does
        // not name whose share picture it holds. Measured 47 with all of them. It grows with the languages in the change, never with the site's size.
        expect($queries)->toBeLessThanOrEqual(47);
    });
});

it('keeps saving and publishing a post that stores a layout of another role, and renders the default', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $entry->forceFill(['template_override' => 'grid-news'])->save();   // a list layout stored on a post
        $entry = $entry->fresh();

        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Ứng viên mới']);
        app(ApplyEntryDraft::class)->handle($entry, $publisher, $change->version());

        expect($entry->fresh()->translationFor('vi')->title)->toBe('Ứng viên mới')
            ->and($entry->fresh()->template_override)->toBe('grid-news');
    });

    $this->get('http://a.test/ban-tin-vi')->assertOk()->assertSee('Ứng viên mới');
});

it('lets a post be saved and published again after a restore left an open change carrying its old wrong-role layout', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $revision = EntryRevision::query()->where('entry_id', $entry->id)->where('locale', 'vi')->sole();
        $entry->forceFill(['template_override' => 'grid-news'])->save();   // a list layout stored on a post
        $entry = $entry->fresh();

        // The open change copies the live layout it was started from.
        app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản nháp']);
        expect(changeOf($entry)->content['shared']['template_override'])->toBe('grid-news');

        // The restore goes into the open change, as any edit of a post with one does: the old content
        // has no layout, so the change's becomes none while visitors keep the live one.
        app(RestoreEntryRevision::class)->handle($revision, $publisher);
        $entry = $entry->fresh();
        expect($entry->template_override)->toBe('grid-news')
            ->and(changeOf($entry)->content['shared']['template_override'])->toBeNull()
            ->and(changeOf($entry)->content['locales']['vi']['title'])->toBe('Bản tin vi');

        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản nháp hai']);
        expect($change->content['shared']['template_override'])->toBeNull();

        app(ApplyEntryDraft::class)->handle($entry, $publisher, $change->version());

        expect($entry->fresh()->translationFor('vi')->title)->toBe('Bản nháp hai')
            ->and($entry->fresh()->template_override)->toBeNull()
            ->and(array_keys(siteWordsOf('entry_search_words', 1, $entry->id)['vi'] ?? []))->toBe(['ban', 'hai', 'nhap']);
    });
});

it('refuses a new layout of the wrong role when a change is saved, and drops one found in a stored change', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now(), 'author_id' => $author->id, 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Đội ngũ', 'slug' => 'doi-ngu', 'status' => 'published', 'body' => ['blocks' => []]]);
        app(RouteSync::class)->sync($page->fresh(), 'vi', 'doi-ngu');
        $page = $page->fresh();

        // Saved: a post layout on a page.
        expect(changeRejection(fn () => app(SaveEntryDraft::class)->handle($page, $publisher, 'vi', [], ['template_override' => 'job'])))->toBe('content_invalid');

        // Applied: the same value found in a change that was stored before the rule.
        $change = EntryDraft::query()->create(['entry_id' => $page->id, 'content' => [
            'v' => RecordEntryRevision::FORMAT,
            'shared' => ['template_override' => 'job', 'cover_media_id' => null, 'meta' => [], 'primary_category_id' => null],
            'locales' => ['vi' => ['title' => 'Ứng viên mới', 'slug' => 'doi-ngu', 'body' => ['blocks' => []], 'excerpt' => null, 'seo_title' => null, 'seo_description' => null, 'og_image_id' => null]],
        ]]);
        app(ApplyEntryDraft::class)->handle($page, $publisher, $change->version());

        expect($page->fresh()->template_override)->toBeNull()
            ->and($page->fresh()->translationFor('vi')->title)->toBe('Ứng viên mới');
    });
});

it('carries a live post\'s byline through a pending change that leaves it out, and sets one the change names', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $entry->translationFor('vi')->update(['author_name' => 'Phòng Kỹ thuật']);
        $entry = $entry->fresh();

        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản tin mới']);
        expect($change->content['locales']['vi']['author_name'])->toBe('Phòng Kỹ thuật');
        app(ApplyEntryDraft::class)->handle($entry, $publisher, $change->version());
        expect($entry->fresh()->translationFor('vi'))->title->toBe('Bản tin mới')->author_name->toBe('Phòng Kỹ thuật');

        $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', ['author_name' => 'Nhóm Biên tập']);
        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->version());
        expect($entry->fresh()->translationFor('vi')->author_name)->toBe('Nhóm Biên tập');
    });
});

it('carries a live post\'s cover words through a pending change, and sets the ones the change names', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $entry->translationFor('vi')->update(['cover_alt' => 'Thợ đứng máy']);
        $entry = $entry->fresh();

        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản tin mới']);
        expect($change->content['locales']['vi']['cover_alt'])->toBe('Thợ đứng máy');

        $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', ['cover_alt' => 'Thợ đứng máy phay']);
        expect($entry->fresh()->translationFor('vi')->cover_alt)->toBe('Thợ đứng máy');   // visitors keep the live words
        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->version());
        expect($entry->fresh()->translationFor('vi'))->title->toBe('Bản tin mới')->cover_alt->toBe('Thợ đứng máy phay');

        // another picture held with no words for it: the old picture's words are not carried over
        // (named by its row: a storage key sent by a save names no picture)
        $other = Media::query()->create([
            'collection' => 'library', 'slug' => 'kho', 'hash' => str_repeat('d', 64),
            'storage_key' => 'a/library/kho-dddddddddddd.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ]);
        $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', ['title' => 'Ảnh mới'], ['cover_media_id' => $other->id]);
        expect($change->content['locales']['vi']['cover_alt'])->toBeNull();
        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->version());
        expect($entry->fresh()->translationFor('vi')->cover_alt)->toBeNull();
    });
});

it('empties every language\'s cover words in a pending change that swaps the picture, and on the live post when it is applied', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $picture = fn (string $slug, string $hash): Media => Media::query()->create([
            'collection' => 'library', 'slug' => $slug, 'hash' => str_repeat($hash, 64),
            'storage_key' => "a/library/{$slug}-".str_repeat($hash, 12).'.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ]);
        $old = $picture('xuong', 'c');
        $new = $picture('kho', 'd');
        $entry = changeLivePost($author, changeNewsCategory(), ['vi', 'en']);
        $live = function () use ($entry, $old): Entry {
            // written straight to the rows: the model in hand may still hold the values set before
            // (the pictures of this test are named by row: a storage key names none)
            Entry::query()->whereKey($entry->id)->update(['cover_media_id' => $old->id, 'meta' => '{}']);
            DB::table('entry_translations')->where('entry_id', $entry->id)->where('locale', 'vi')->update(['cover_alt' => 'Thợ đứng máy']);
            DB::table('entry_translations')->where('entry_id', $entry->id)->where('locale', 'en')->update(['cover_alt' => 'A machinist at work']);

            return $entry->fresh();
        };

        // English text held first, then the picture swapped from Vietnamese: both languages' words go
        $entry = $live();
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'en', ['title' => 'New title']);
        expect($change->content['locales']['en']['cover_alt'])->toBe('A machinist at work');
        $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', [], ['cover_media_id' => $new->id]);
        expect($change->content['locales']['vi']['cover_alt'])->toBeNull()
            ->and($change->content['locales']['en']['cover_alt'])->toBeNull()
            ->and($entry->fresh()->translationFor('en')->cover_alt)->toBe('A machinist at work');   // visitors keep the live words
        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->version());
        expect($entry->fresh()->translationFor('vi')->cover_alt)->toBeNull()
            ->and($entry->fresh()->translationFor('en')->cover_alt)->toBeNull();

        // the picture swapped first, English text held after: its live words are not carried into the change
        $entry = $live();
        expect(changeOf($entry))->toBeNull();
        app(SaveEntryDraft::class)->handle($entry, $author, 'vi', [], ['cover_media_id' => $new->id]);
        $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'en', ['title' => 'New title']);
        expect($change->content['locales']['en']['cover_alt'])->toBeNull();
        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->version());
        expect($entry->fresh()->translationFor('en'))->title->toBe('New title')->cover_alt->toBeNull();

        // a change that swaps the picture and then puts the live one back: the live words come back with it
        $entry = $live();
        app(SaveEntryDraft::class)->handle($entry, $author, 'en', ['title' => 'Newer title']);
        app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', [], ['cover_media_id' => $new->id]);
        $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', [], ['cover_media_id' => $old->id]);
        expect($change->content['locales']['vi']['cover_alt'])->toBe('Thợ đứng máy')
            ->and($change->content['locales']['en']['cover_alt'])->toBe('A machinist at work');
        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->version());
        expect($entry->fresh()->translationFor('en'))->title->toBe('Newer title')->cover_alt->toBe('A machinist at work')
            ->and($entry->fresh()->translationFor('vi')->cover_alt)->toBe('Thợ đứng máy');
    });
});

it('leaves the byline as it is when applying a change saved before bylines existed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản tin cũ']);
        $content = $change->content;
        unset($content['locales']['vi']['author_name']);
        $change->forceFill(['content' => $content])->save();
        $entry->translationFor('vi')->update(['author_name' => 'Phòng Kỹ thuật']);

        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->fresh()->version());

        expect($entry->fresh()->translationFor('vi'))->title->toBe('Bản tin cũ')->author_name->toBe('Phòng Kỹ thuật');
    });
});

it('carries a live post\'s focus keyword through a pending change, per language, and applies the one the change names', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory(), ['vi', 'en']);
        $entry->translationFor('vi')->update(['focus_keyword' => 'bản tin kỹ thuật']);
        $entry->translationFor('en')->update(['focus_keyword' => 'engineering news']);
        $entry = $entry->fresh();

        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản tin mới']);
        expect($change->content['locales']['vi']['focus_keyword'])->toBe('bản tin kỹ thuật');

        $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', ['focus_keyword' => 'tin gia công CNC']);
        expect($entry->fresh()->translationFor('vi')->focus_keyword)->toBe('bản tin kỹ thuật');   // the live words stay until applied
        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->version());
        expect($entry->fresh()->translationFor('vi'))->title->toBe('Bản tin mới')->focus_keyword->toBe('tin gia công CNC')
            ->and($entry->fresh()->translationFor('en')->focus_keyword)->toBe('engineering news');

        // words the column cannot take are refused, nothing held
        expect(changeRejection(fn () => app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', ['focus_keyword' => str_repeat('a', 121)])))
            ->toBe('content_invalid')
            ->and(changeOf($entry->fresh()))->toBeNull();
    });
});

it('leaves the focus keyword as it is when applying a change saved before it existed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', ['title' => 'Bản tin cũ']);
        $content = $change->content;
        unset($content['locales']['vi']['focus_keyword']);
        $change->forceFill(['content' => $content])->save();
        $entry->translationFor('vi')->update(['focus_keyword' => 'bản tin kỹ thuật']);

        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->fresh()->version());

        expect($entry->fresh()->translationFor('vi'))->title->toBe('Bản tin cũ')->focus_keyword->toBe('bản tin kỹ thuật');
    });
});

it('names the picture of a change by its row, and the applied post too, with no old key beside it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$author, $publisher] = changeCast();
        $media = Media::query()->create([
            'collection' => 'library', 'slug' => 'bia-moi', 'hash' => str_repeat('f', 64),
            'storage_key' => 'a/library/bia-moi-ffffffffffff.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ]);
        $entry = changeLivePost($author, changeNewsCategory());

        // by its row: an old key sent beside it is not kept
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', [], ['cover_media_id' => $media->id, 'meta' => ['image_url' => 'a/library/cu-000000000000.png']]);
        expect($change->content['shared']['cover_media_id'])->toBe($media->id)
            ->and($change->content['shared']['meta'])->not->toHaveKey('image_url');
        // the change's files are read FOR KEY SHARE in the apply's transaction: a purge meanwhile waits for it
        $held = [];
        DB::listen(function ($query) use (&$held): void {
            if (str_contains($query->sql, 'from "media"') && str_contains($query->sql, '"id" in') && str_contains($query->sql, 'for key share')) {
                $held[] = $query->bindings;
            }
        });
        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->version());
        expect($held)->not->toBeEmpty()
            ->and(in_array($media->id, array_merge(...$held), true))->toBeTrue()
            ->and($entry->fresh()->cover_media_id)->toBe($media->id)
            ->and($entry->fresh()->meta)->not->toHaveKey('image_url');

        // a change naming the picture by its storage key only (held from before): it used to be applied
        // as the row, and names no picture now; nothing of it stays in the post
        Entry::query()->whereKey($entry->id)->update(['cover_media_id' => null]);
        $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', ['title' => 'Không ảnh'], ['meta' => ['image_url' => $media->storage_key]]);
        expect($change->content['shared']['meta'])->not->toHaveKey('image_url');
        $content = $change->content;
        $content['shared']['meta']['image_url'] = $media->storage_key;
        $change->forceFill(['content' => $content])->save();
        app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->fresh()->version());
        expect($entry->fresh()->cover_media_id)->toBeNull()
            ->and($entry->fresh()->meta)->not->toHaveKey('image_url');

        // a glyph and an outside address are held and applied as they are
        foreach (['shield', 'https://cdn.example.test/a/b.jpg'] as $value) {
            $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', [], ['meta' => ['image_url' => $value]]);
            app(ApplyEntryDraft::class)->handle($entry->fresh(), $publisher, $change->version());
            expect($entry->fresh()->cover_media_id)->toBeNull()
                ->and($entry->fresh()->meta)->toMatchArray(['image_url' => $value]);
        }
    });
});

it('never puts live, nor sends for review, a change that holds an error of the check before publishing', function (): void {
    config(['cms.publish_check.enforce' => true]);

    app(Tenancy::class)->enter(1, function (): void {
        [$author, $approver] = changeCast();
        $entry = changeLivePost($author, changeNewsCategory());
        $before = $entry->translations()->where('locale', 'vi')->value('title');
        $bad = ['title' => 'Bản tin mới', 'body' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => 'MST [Mã số doanh nghiệp]']]]]];
        $change = app(SaveEntryDraft::class)->handle($entry, $author, 'vi', $bad);
        expect(fn () => app(ApplyEntryDraft::class)->handle($entry->fresh(), $approver, $change->fresh()->version()))
            ->toThrow(PublishBlockedException::class);

        changeWorkflow();
        $change = app(SaveEntryDraft::class)->handle($entry->fresh(), $author, 'vi', $bad);
        expect(fn () => app(ApplyEntryDraftTransition::class)->handle($entry->fresh(), 'vi', $author, 'submit', $change->fresh()->version()))
            ->toThrow(PublishBlockedException::class)
            ->and($entry->translations()->where('locale', 'vi')->value('title'))->toBe($before)
            ->and(changeOf($entry))->not->toBeNull();
    });
});
