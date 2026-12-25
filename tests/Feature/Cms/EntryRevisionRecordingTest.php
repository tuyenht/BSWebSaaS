<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Models\Workflow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Revision history is written on every road that puts an entry live — publish, the scheduler, a
 * workflow approval — and on every save while it is live, one row per language, never twice for
 * the same content, and never for a change that rolled back (design.md §8).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/**
 * A draft page with a vi translation (and optionally en), in the current site context.
 *
 * @param  list<string>  $locales
 */
function revisionPage(string $slug, array $locales = ['vi'], string $status = 'draft', ?User $author = null): Entry
{
    $entry = Entry::query()->create([
        'type' => 'page', 'status' => $status, 'author_id' => $author?->id, 'meta' => [],
        'published_at' => $status === 'published' ? now() : null,
    ]);

    foreach ($locales as $locale) {
        $entry->translations()->create([
            'locale' => $locale, 'title' => "Trang {$locale}", 'slug' => $slug, 'status' => $status === 'published' ? 'published' : 'draft',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => "Xin chào {$locale}"]]]],
        ]);
    }

    if ($status === 'published') {
        SiteRoute::query()->create(['locale' => 'vi', 'path' => "/{$slug}", 'entry_id' => $entry->id]);
    }

    return $entry->fresh();
}

/** @return array<string, int> revisions per "locale:kind" of an entry */
function revisionTally(Entry $entry): array
{
    $tally = [];
    foreach (EntryRevision::query()->where('entry_id', $entry->id)->get() as $revision) {
        $key = $revision->locale.':'.$revision->kind->value;
        $tally[$key] = ($tally[$key] ?? 0) + 1;
    }
    ksort($tally);

    return $tally;
}

/** A news post under an ACTIVE draft → pending → published workflow. */
function revisionGovernedPost(?User $author = null): Entry
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->firstOrCreate(
        ['key' => 'tin-tuc'],
        ['label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id],
    );
    SiteSetting::query()->updateOrCreate(['group_name' => 'permalinks', 'key' => 'tin-tuc'], ['value' => ['pattern' => 'category']]);

    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $author?->id]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Bản tin', 'slug' => 'ban-tin', 'status' => 'draft', 'body' => ['blocks' => []]]);
    $entry->assignCategories([$category->id]);

    $workflow = Workflow::query()->create([
        'key' => 'editorial', 'name' => 'Biên tập', 'applies_to_type' => 'tin-tuc', 'template' => 'editorial', 'is_active' => true,
    ]);
    $workflow->states()->create(['key' => 'draft', 'label' => 'Nháp', 'is_initial' => true]);
    $workflow->states()->create(['key' => 'pending', 'label' => 'Chờ duyệt']);
    $workflow->states()->create(['key' => 'published', 'label' => 'Đã đăng', 'is_published' => true]);
    $workflow->transitions()->create(['key' => 'submit', 'label' => 'Gửi', 'from_state' => 'draft', 'to_state' => 'pending', 'required_permission' => 'entries.submit']);
    $workflow->transitions()->create(['key' => 'approve', 'label' => 'Duyệt', 'from_state' => 'pending', 'to_state' => 'published', 'required_permission' => 'entries.approve']);

    return $entry->fresh();
}

it('records one publish revision per language when PublishEntry puts an entry live', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish']);
        $page = revisionPage('gioi-thieu', ['vi', 'en']);

        app(PublishEntry::class)->handle($page, 'vi', $editor->fresh());

        expect(revisionTally($page))->toBe(['en:publish' => 1, 'vi:publish' => 1]);

        $revision = EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'vi')->firstOrFail();
        expect($revision->created_by)->toBe($editor->id)
            ->and($revision->site_id)->toBe(1)
            ->and($revision->snapshot)->toMatchArray([
                'v' => RecordEntryRevision::FORMAT,
                'title' => 'Trang vi',
                'slug' => 'gioi-thieu',
                'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Xin chào vi']]]],
                'excerpt' => null,
                'og_image_id' => null,
                'author_name' => null,
                'template_override' => null,
                'cover_media_id' => null,
            ])
            // Status, workflow position and publication date are never part of the content.
            ->and($revision->snapshot)->not->toHaveKeys(['status', 'workflow_state', 'published_at', 'author_id', 'position']);

        // Publishing again with nothing changed writes nothing.
        app(PublishEntry::class)->handle($page->fresh(), 'vi', $editor->fresh());
        expect(revisionTally($page))->toBe(['en:publish' => 1, 'vi:publish' => 1]);
    });
});

it('records nothing when a submit parks the entry as pending', function (): void {
    $author = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        $page = revisionPage('cho-duyet', ['vi'], 'draft', $author);

        expect(app(PublishEntry::class)->handle($page, 'vi', $author->fresh()))->toBe('pending')
            ->and(revisionTally($page))->toBe([]);
    });
});

it('leaves no revision behind when the publish rolls back', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish']);
        revisionPage('trung-duong-dan', ['vi'], 'published');
        $clash = revisionPage('trung-duong-dan');

        expect(fn () => app(PublishEntry::class)->handle($clash, 'vi', $editor->fresh()))->toThrow(RouteConflictException::class);
        expect(revisionTally($clash))->toBe([]);
    });
});

it('records a publish revision without an author when the scheduler publishes', function (): void {
    $page = null;

    app(Tenancy::class)->enter(1, function () use (&$page): void {
        $page = revisionPage('khuyen-mai', ['vi', 'en'], 'scheduled');
        $page->update(['published_at' => now()->subMinute()]);
    });

    $this->artisan('entries:publish-due')->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($page): void {
        expect(revisionTally($page))->toBe(['en:publish' => 1, 'vi:publish' => 1])
            ->and(EntryRevision::query()->where('entry_id', $page->id)->whereNotNull('created_by')->exists())->toBeFalse();
    });
});

it('records a publish revision only when a workflow transition reaches the published stage', function (): void {
    $author = User::factory()->create();
    $approver = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($author, $approver): void {
        grantRole($author, 'author', ['entries.edit.own', 'entries.submit']);
        grantRole($approver, 'approver', ['entries.approve']);
        $post = revisionGovernedPost($author);
        $action = app(ApplyEntryWorkflowTransition::class);

        $action->handle($post, 'vi', $author->fresh(), 'submit');
        expect(revisionTally($post))->toBe([]);

        $action->handle($post->fresh(), 'vi', $approver->fresh(), 'approve');
        expect(revisionTally($post))->toBe(['vi:publish' => 1])
            ->and(EntryRevision::query()->where('entry_id', $post->id)->value('created_by'))->toBe($approver->id);
    });
});

it('records nothing for the status menu, which only ever takes content off the site', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.edit.any', 'entries.publish']);
        $page = revisionPage('an-bai', ['vi'], 'published');

        app(TransitionEntryStatus::class)->handle($page, EntryStatus::Archived, $editor->fresh());
        app(TransitionEntryStatus::class)->handle($page->fresh(), EntryStatus::Scheduled, $editor->fresh(), now()->addDay());

        expect(revisionTally($page))->toBe([]);
    });
});

it('records an edit revision for the saved language when the editor saves live content, once per change', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $page = revisionPage('lien-he', ['vi', 'en'], 'published');

        $component = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->set('title', 'Liên hệ mới')
            ->call('save')
            ->assertHasNoErrors();

        expect(revisionTally($page))->toBe(['vi:edit' => 1]);
        expect(EntryRevision::query()->where('entry_id', $page->id)->value('snapshot'))->toMatchArray(['title' => 'Liên hệ mới']);

        // Saving again without a change adds nothing.
        $component->call('save')->assertHasNoErrors();
        expect(revisionTally($page))->toBe(['vi:edit' => 1]);

        // Publish from the editor on live content: the save and the publish agree, so vi is not
        // written twice; en had no revision yet, so the publish records it.
        $component->call('publish')->assertHasNoErrors();
        expect(revisionTally($page))->toBe(['en:publish' => 1, 'vi:edit' => 1]);
    });
});

it('records nothing when the editor saves a draft, and one publish revision when it is published', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish']);
        $page = revisionPage('ban-nhap');

        $component = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->set('title', 'Bản nháp đã sửa')
            ->call('save')
            ->assertHasNoErrors();
        expect(revisionTally($page))->toBe([]);

        $component->call('publish')->assertHasNoErrors();
        expect(revisionTally($page))->toBe(['vi:publish' => 1]);
    });
});

it('records an edit revision when live content is renamed inline from the list', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $live = revisionPage('dich-vu', ['vi'], 'published');
        $draft = revisionPage('nhap');

        Livewire::actingAs($editor->fresh())->test(Index::class)
            ->call('saveTitle', $live->ulid, 'Dịch vụ mới')
            ->call('saveSlug', $live->ulid, 'Dịch vụ khác')
            ->call('saveTitle', $draft->ulid, 'Nháp mới');

        expect(revisionTally($live))->toBe(['vi:edit' => 2])
            ->and(revisionTally($draft))->toBe([]);
    });
});

it('rejects a kind outside the CHECK list at the database', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $page = revisionPage('kiem-tra');

        foreach (RevisionKind::cases() as $kind) {
            EntryRevision::query()->create(['entry_id' => $page->id, 'locale' => 'vi', 'kind' => $kind, 'snapshot' => ['v' => 1]]);
        }

        expect(fn () => DB::transaction(fn () => DB::table('entry_revisions')->insert([
            'ulid' => (string) Str::ulid(), 'site_id' => 1, 'entry_id' => $page->id, 'locale' => 'vi',
            'kind' => 'autosave', 'snapshot' => '{}', 'created_at' => now(),
        ])))->toThrow(QueryException::class);

        expect(EntryRevision::query()->where('entry_id', $page->id)->count())->toBe(count(RevisionKind::cases()));
    });
});

it('records every language when an editor save on live content changes the shared cover', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        // may publish: the save of someone who may not waits in the page's pending change instead
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish', 'media.view']);
        $page = revisionPage('bia', ['vi', 'en'], 'published');
        $cover = Media::query()->create([
            'collection' => 'library', 'slug' => 'bia-moi', 'hash' => str_repeat('9', 64),
            'storage_key' => 'a/library/bia-moi.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
        ]);

        Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $page->ulid])
            ->call('openCoverPicker')->call('togglePickerItem', $cover->id)->call('insertPicked')
            ->call('save')
            ->assertHasNoErrors();

        expect(revisionTally($page))->toBe(['en:edit' => 1, 'vi:edit' => 1])
            ->and(EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'en')->value('snapshot'))
            ->toMatchArray(['title' => 'Trang en', 'cover_media_id' => $cover->id, 'meta' => []]);
    });
});

it('adds at most four queries to an editor save of live content', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view', 'entries.edit.any', 'entries.publish']);
        $draft = revisionPage('ngan-sach-nhap');
        $live = revisionPage('ngan-sach-song', ['vi'], 'published');

        // Second save of each: the first one warms the permission cache and the component.
        $measure = function (Entry $entry) use ($editor): int {
            $component = Livewire::actingAs($editor->fresh())->test(Editor::class, ['ulid' => $entry->ulid])
                ->set('title', 'Lần một')
                ->call('save');

            return countQueries(fn () => $component->set('title', 'Lần hai')->call('save')->assertHasNoErrors());
        };

        $onDraft = $measure($draft);
        $onLive = $measure($live);

        // two for the version; two to judge, under the row lock, whether the save waits in a pending
        // change instead (the workflow of the stored category, the change itself)
        expect(revisionTally($live))->toBe(['vi:edit' => 2])
            ->and($onLive - $onDraft)->toBeGreaterThan(0)
            ->and($onLive - $onDraft)->toBeLessThanOrEqual(4);
    });
});

it('keeps in what capacity each version was saved: a member, the platform\'s staff, or neither', function (): void {
    [$member, $staff, $both, $elsewhere, $nobody] = User::factory()->count(5)->create()->all();
    foreach ([$staff, $both] as $person) {
        app(PlatformAccess::class)->onPlatform(fn () => $person->assignRole('support'));
    }
    app(Tenancy::class)->enter(2, fn () => grantRole($elsewhere, 'editor', ['entries.view']));
    app(TeamContext::class)->forget();

    app(Tenancy::class)->enter(1, function () use ($member, $staff, $both, $elsewhere, $nobody): void {
        grantRole($member, 'editor', ['entries.view']);
        grantRole($both, 'editor', ['entries.view']);

        foreach ([[$member, false], [$staff, true], [$both, false], [$elsewhere, null], [$nobody, null], [null, null]] as $i => [$actor, $expected]) {
            $page = revisionPage("tu-cach-{$i}", ['vi', 'en']);
            expect(app(RecordEntryRevision::class)->forAllLocales($page, RevisionKind::Edit, $actor))->toBe(2);

            // every language of the call, not the first alone
            expect(EntryRevision::query()->where('entry_id', $page->id)->get()->map(fn (EntryRevision $revision): ?bool => $revision->by_platform)->all())
                ->toBe([$expected, $expected], "person {$i}");
        }

        // the first language is unchanged and writes nothing: the second still says who
        $page = revisionPage('tu-cach-mot-tieng', ['en', 'vi']);
        app(RecordEntryRevision::class)->forAllLocales($page, RevisionKind::Edit, null);
        $page->translations()->where('locale', 'vi')->update(['title' => 'Trang đã sửa']);
        expect(app(RecordEntryRevision::class)->forAllLocales($page->fresh(), RevisionKind::Edit, $staff))->toBe(1)
            ->and(EntryRevision::query()->where('entry_id', $page->id)->where('locale', 'vi')->orderByDesc('id')->first()?->by_platform)->toBeTrue();
    });
});

it('says the platform\'s staff saved a version in a support session, for the member signed in as alone', function (): void {
    [$member, $other, $staff] = User::factory()->count(3)->create()->all();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));

    app(Tenancy::class)->enter(1, function () use ($member, $other, $staff): void {
        grantRole($member, 'editor', ['entries.view']);
        grantRole($other, 'editor', ['entries.view']);
        $this->actingAs($member);
        request()->setLaravelSession(app('session')->driver());
        app(SupportSession::class)->start($staff, $member, 1, 'Sửa giúp bài', now()->addMinutes(30));
        expect(app(SupportSession::class)->active())->toBeTrue();

        foreach ([[$member, true], [$other, false], [null, null]] as $i => [$actor, $expected]) {
            $page = revisionPage("ho-tro-{$i}", ['vi']);
            app(RecordEntryRevision::class)->forAllLocales($page, RevisionKind::Edit, $actor);
            expect(EntryRevision::query()->where('entry_id', $page->id)->firstOrFail()->by_platform)->toBe($expected, "person {$i}");
        }
    });
});

it('reads the capacity in the comparison\'s own statement, once for all languages', function (): void {
    $editor = User::factory()->create();

    app(Tenancy::class)->enter(1, function () use ($editor): void {
        grantRole($editor, 'editor', ['entries.view']);
        $page = revisionPage('mot-lan-doc', ['vi', 'en']);

        DB::enableQueryLog();
        DB::flushQueryLog();
        app(RecordEntryRevision::class)->forAllLocales($page, RevisionKind::Edit, $editor);
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        expect(array_filter($sql, fn (string $query): bool => str_contains($query, 'model_has_roles')))->toHaveCount(1)
            // a comparison and an insert for each language, as before
            ->and(array_filter($sql, fn (string $query): bool => str_contains($query, 'entry_revisions')))->toHaveCount(4);
    });
});
