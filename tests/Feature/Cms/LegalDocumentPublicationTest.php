<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Livewire\Entries\ReviewInbox;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\ApproveEntryForLater;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\SaveLegalDocument;
use App\Modules\Cms\Actions\Taxonomies\DeleteTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\MoveTaxonomy;
use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Enums\CategoryItemsOnDelete;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\EntryStatusAudit;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use App\Modules\Workflow\Models\WorkflowLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;

/*
 * An official document is on the website only with its type, number, day issued, issuer and summary. The
 * rule holds on every road there (the Publish button, the schedule, an approval) and on every change to
 * one that is there already (its facts, its category, a category moved under the section). Posts of every
 * other section are published exactly as before.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    foreach ([1, 2] as $siteId) {
        DB::connection('pgsql_admin')->table('site_features')->upsert(
            [['site_id' => $siteId, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
            ['site_id', 'feature_key'],
            ['value', 'updated_at'],
        );
    }
});

/** A section of the current website with its own category and one under it (a type); returns the latter. */
function ldpSection(string $key = LegalDocumentSection::KEY): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => $key, 'slug' => str_replace('_', '-', $key)]);
    ContentSection::query()->create(['key' => $key, 'label' => $key, 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
    $type = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $category->id]);
    $type->translations()->create(['locale' => 'vi', 'name' => 'Loại '.$key, 'slug' => 'loai-'.str_replace('_', '-', $key)]);

    return $type->fresh();
}

/** @param array<string, mixed> $more */
function ldpPost(?Taxonomy $category, array $more = [], string $title = 'Quy định về chất thải'): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => [], ...$more]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'vb-'.$entry->id, 'status' => $entry->status === 'published' ? 'published' : 'draft', 'body' => ['blocks' => []]]);
    if ($category instanceof Taxonomy) {
        $entry->assignCategories([$category->id]);
    }

    return $entry->fresh();
}

/** Facts stored as given, past the writer's own rules (a number, a day and an issuer unless said otherwise). */
function ldpFacts(Entry $entry, array $facts = []): void
{
    $row = new LegalDocumentDetail(['entry_id' => $entry->id, 'doc_number' => '15/2026/NĐ-CP', 'issued_on' => '2026-03-01', 'issuer' => 'Chính phủ', ...$facts]);
    $row->site_id = $entry->site_id;
    $row->save();
}

function ldpMember(string ...$rights): User
{
    $user = User::factory()->create();
    grantRole($user, 'ldp-'.substr(md5(implode(',', $rights)), 0, 8), $rights);

    return $user->fresh();
}

function ldpPublisher(): User
{
    return ldpMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit', 'entries.review', 'entries.approve', 'taxonomies.manage');
}

/** @return list<string>|null what a refusal says is missing; null when the change went through */
function ldpMissing(Closure $change): ?array
{
    try {
        DB::transaction($change);
    } catch (IncompleteLegalDocumentException $refused) {
        return $refused->missing;
    }

    return null;
}

/** @return list<string> the sentences of the schedule notices $user got on site 1 */
function ldpNotices(User $user): array
{
    return app(Tenancy::class)->enter(1, fn (): array => SiteNotification::query()->where('user_id', $user->id)->where('kind', 'workflow.scheduled')
        ->orderBy('id')->get()->map(fn (SiteNotification $row): string => (string) ($row->data['sentence'] ?? ''))->all());
}

it('publishes a document only once every part is there, and names what is missing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $publisher = ldpPublisher();
        $documents = ldpSection();
        $publish = fn (Entry $entry): Closure => fn () => app(PublishEntry::class)->handle($entry, 'vi', $publisher);

        $bare = ldpPost($documents);
        expect(ldpMissing($publish($bare)))->toBe(['number', 'issued_on', 'issuer'])
            ->and($bare->fresh()->status)->toBe('draft')
            ->and(SiteRoute::query()->where('entry_id', $bare->id)->exists())->toBeFalse();

        foreach ([['doc_number' => null], ['issued_on' => null], ['issuer' => null]] as $i => $blank) {
            $post = ldpPost($documents);
            ldpFacts($post, $blank);
            expect(ldpMissing($publish($post)))->toBe([['number'], ['issued_on'], ['issuer']][$i]);
        }

        $untitled = ldpPost($documents, title: ' ');
        ldpFacts($untitled, ['doc_number' => '1/2026']);
        expect(ldpMissing($publish($untitled)))->toBe(['summary']);

        // the facts of a document, but no main category: the type is missing
        $untyped = ldpPost(null);
        ldpFacts($untyped, ['doc_number' => '2/2026']);
        expect(ldpMissing($publish($untyped)))->toBe(['type']);

        // filed under the section's own category, where the editor puts a post with no type picked
        $root = ldpPost(Taxonomy::query()->findOrFail($documents->parent_id));
        ldpFacts($root, ['doc_number' => '3/2026']);
        expect(ldpMissing($publish($root)))->toBe(['type']);

        ldpFacts($bare);
        expect(ldpMissing($publish($bare)))->toBeNull()
            ->and($bare->fresh()->status)->toBe('published');

        expect(__('legal_documents.incomplete', ['missing' => __('legal_documents.part_number', [], 'vi')], 'vi'))->toContain('số hiệu');
    });
});

it('leaves the posts of other sections, and posts with no category, as they were', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $publisher = ldpPublisher();
        ldpSection();
        foreach ([ldpSection('tin_tuc'), null] as $category) {
            $post = ldpPost($category);
            app(PublishEntry::class)->handle($post, 'vi', $publisher);
            expect($post->fresh()->status)->toBe('published');
        }

        // a listed post of another section never has its facts read
        $news = Entry::query()->with('taxonomies')->latest('id')->skip(1)->firstOrFail();
        app(LegalDocumentPublication::class)->missing($news);   // the section is remembered for the request
        expect($news->taxonomies)->toHaveCount(1)
            ->and(countQueries(fn () => app(LegalDocumentPublication::class)->missing($news)))->toBe(0);
    });
});

it('does not publish an unfinished document at its time, and tells its author and scheduler once', function (): void {
    $author = User::factory()->create();
    [$unfinished, $finished, $news] = app(Tenancy::class)->enter(1, function () use ($author): array {
        $documents = ldpSection();
        $due = ['status' => 'scheduled', 'published_at' => now()->subMinute(), 'author_id' => $author->id];
        $unfinished = ldpPost($documents, $due);
        ldpFacts($unfinished, ['issuer' => null]);
        $finished = ldpPost($documents, $due);
        ldpFacts($finished, ['doc_number' => '16/2026/NĐ-CP']);

        return [$unfinished->id, $finished->id, ldpPost(ldpSection('tin_tuc'), $due)->id];
    });

    Exceptions::fake();
    $this->artisan('entries:publish-due')
        ->expectsOutputToContain('Published 2 scheduled entr(y/ies)')
        ->expectsOutputToContain('1 official document(s) not published')
        ->assertSuccessful();
    Exceptions::assertNothingReported();

    app(Tenancy::class)->enter(1, function () use ($unfinished, $finished, $news): void {
        $held = Entry::query()->findOrFail($unfinished);
        expect($held->status)->toBe('draft')
            ->and($held->published_at)->toBeNull()
            ->and(SiteRoute::query()->where('entry_id', $unfinished)->exists())->toBeFalse()
            ->and(Entry::query()->whereKey([$finished, $news])->pluck('status')->unique()->all())->toBe(['published']);
        $line = AuditLog::query()->where('action', EntryStatusAudit::ACTION)->where('auditable_id', $unfinished)->orderByDesc('id')->firstOrFail();
        expect($line->meta)->toMatchArray(['from' => 'scheduled', 'to' => 'draft', 'via' => 'scheduler', 'held' => 'document', 'missing' => ['issuer']]);
    });
    expect(ldpNotices($author))->toBe(['failed_document'])
        ->and(app(Tenancy::class)->enter(1, fn (): string => SiteNotification::query()->where('user_id', $author->id)->firstOrFail()->summary()))->toContain('Quy định về chất thải')->not->toContain('notifications.');

    // the next run finds nothing due and tells nobody again
    $this->artisan('entries:publish-due')->expectsOutputToContain('0 official document(s) not published')->assertSuccessful();
    expect(ldpNotices($author))->toHaveCount(1);
});

it('holds the rule when a post is approved, now or for later', function (): void {
    $author = User::factory()->create();
    [$later, $ready] = app(Tenancy::class)->enter(1, function () use ($author): array {
        $approver = ldpPublisher();
        $documents = ldpSection();
        app(InstantiateWorkflow::class)->handle('admin_approval', LegalDocumentSection::KEY, active: true);
        $waiting = ['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => $author->id];
        $approve = fn (Entry $entry): Closure => fn () => app(ApplyEntryWorkflowTransition::class)->handle($entry, 'vi', $approver, 'approve');

        $post = ldpPost($documents, $waiting);
        expect(ldpMissing($approve($post)))->toBe(['number', 'issued_on', 'issuer'])
            ->and($post->fresh()->status)->toBe('pending')
            ->and(WorkflowLog::query()->count())->toBe(0);     // the move and its trail row roll back together

        // a move that does not publish asks for nothing
        $draft = ldpPost($documents, ['author_id' => $approver->id]);
        app(ApplyEntryWorkflowTransition::class)->handle($draft, 'vi', $approver, 'submit');
        expect($draft->fresh()->status)->toBe('pending');

        ldpFacts($post);
        expect(ldpMissing($approve($post)))->toBeNull()
            ->and($post->fresh()->status)->toBe('published');

        $later = ldpPost($documents, $waiting);
        $ready = ldpPost($documents, $waiting);
        ldpFacts($ready, ['doc_number' => '17/2026/NĐ-CP']);
        foreach ([$later, $ready] as $entry) {
            app(ApproveEntryForLater::class)->approve($entry, 'vi', $approver, 'approve', now()->addHour());
        }

        return [$later->id, $ready->id];
    });

    $this->travel(2)->hours();
    $this->artisan('entries:publish-due')->expectsOutputToContain('1 official document(s) not published')->assertSuccessful();
    $this->artisan('entries:publish-due')->expectsOutputToContain('0 official document(s) not published')->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($later, $ready): void {
        $held = Entry::query()->findOrFail($later);
        expect([$held->status, $held->workflow_state, $held->published_at, $held->scheduled_by])->toBe(['pending', 'pending', null, null])
            ->and(Entry::query()->whereKey($ready)->value('status'))->toBe('published');
    });
    expect(array_count_values(ldpNotices($author))['failed_document_review'] ?? 0)->toBe(1);
});

it('keeps a live document complete: its facts cannot be emptied, nor a live post filed there without them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $editor = ldpPublisher();
        $documents = ldpSection();
        $news = ldpSection('tin_tuc');
        $live = ['status' => 'published', 'published_at' => now()->subDay()];
        $full = new LegalDocumentData('15/2026/NĐ-CP', CarbonImmutable::parse('2026-03-01'), 'Chính phủ');
        $save = app(SaveLegalDocument::class);

        $document = ldpPost($documents, $live);
        ldpFacts($document);
        expect(ldpMissing(fn () => $save->handle($document, new LegalDocumentData('15/2026/NĐ-CP'), $editor)))->toBe(['issued_on', 'issuer'])
            ->and($document->legalDocument()->firstOrFail()->issuer)->toBe('Chính phủ');

        // a live post of another section: refused without facts, let in with them in one save
        $post = ldpPost($news, $live);
        $file = fn (Entry $entry) => app(EntryCategoryWriter::class)->assign($entry, [$documents->id], $editor);
        expect(ldpMissing(fn () => $file($post)))->toBe(['number', 'issued_on', 'issuer'])
            ->and($post->fresh()->primaryCategory()?->id)->toBe($news->id);
        $save->handle($post, new LegalDocumentData('18/2026/NĐ-CP', $full->issuedOn, 'Chính phủ'), $editor, $file);
        expect($post->fresh()->primaryCategory()?->id)->toBe($documents->id);

        // a draft goes there freely, and its facts may be emptied
        $draft = ldpPost($news);
        $file($draft);
        $save->handle($draft, new LegalDocumentData('19/2026/NĐ-CP'), $editor);
        $save->handle($draft, new LegalDocumentData, $editor);
        expect($draft->legalDocument()->firstOrFail()->doc_number)->toBeNull();
    });
});

it('refuses a category change that would bring live posts without facts under the section', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $documents = ldpSection();
        $reason = function (Closure $change): ?string {
            try {
                DB::transaction($change);
            } catch (TaxonomyChangeRejectedException $e) {
                return $e->reason;
            }

            return null;
        };
        $loose = fn (): Taxonomy => tap(Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 5]), fn (Taxonomy $t) => $t->translations()->create(['locale' => 'vi', 'name' => 'Loại '.$t->id, 'slug' => 'loai-'.$t->id]))->fresh();

        $category = $loose();
        $post = ldpPost($category, ['status' => 'published', 'published_at' => now()->subDay()]);
        $move = fn () => app(MoveTaxonomy::class)->handle($category, $documents, 0, true);
        $delete = fn () => app(DeleteTaxonomy::class)->handle($category, CategoryItemsOnDelete::Reassign, $documents, evenIfSectionChanges: true);
        expect($reason($move))->toBe('documents_incomplete')
            ->and($reason($delete))->toBe('documents_incomplete')
            ->and(__('categories.reason_documents_incomplete', [], 'vi'))->toContain('loại văn bản');

        // with its facts the same changes go through; a draft never stands in the way
        ldpFacts($post);
        $root = Taxonomy::query()->findOrFail($documents->parent_id);
        // but a live document may not lose its type: to the section's own category, or to none
        expect($reason(fn () => app(DeleteTaxonomy::class)->handle($category, CategoryItemsOnDelete::Reassign, $root, evenIfSectionChanges: true)))->toBe('documents_incomplete');
        $typed = $loose();
        DB::transaction(fn () => app(MoveTaxonomy::class)->handle($typed, $documents, 0, true));
        $live = ldpPost($typed->fresh());
        ldpFacts($live, ['doc_number' => '20/2026/NĐ-CP']);
        $live->update(['status' => 'published', 'published_at' => now()->subDay()]);
        $detach = fn () => app(DeleteTaxonomy::class)->handle($typed->fresh(), CategoryItemsOnDelete::Detach, evenIfSectionChanges: true);
        expect($reason($detach))->toBe('documents_incomplete');
        $live->update(['status' => 'draft']);
        expect($reason($detach))->toBeNull();
        ldpPost($category);
        expect($reason($move))->toBeNull()
            ->and($category->fresh()->parent_id)->toBe($documents->id);
        $second = $loose();
        ldpPost($second);
        expect($reason(fn () => app(DeleteTaxonomy::class)->handle($second, CategoryItemsOnDelete::Reassign, $documents, evenIfSectionChanges: true)))->toBeNull();
    });
});

it('says why on each screen that publishes', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $publisher = ldpPublisher();
        $documents = ldpSection();
        app()->setLocale('vi');
        $said = 'ngày ban hành, cơ quan ban hành';

        $post = ldpPost($documents);
        ldpFacts($post, ['issued_on' => null, 'issuer' => null]);
        $editor = Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('title', 'Trích yếu mới')
            ->call('publish')
            ->assertHasErrors('workflow')
            ->assertSee($said);
        expect($editor->get('status'))->toBe('draft')
            ->and($post->fresh()->status)->toBe('draft')
            ->and($post->translations()->value('title'))->toBe('Trích yếu mới');   // what was typed is kept

        Livewire::actingAs($publisher)->test(Index::class, ['type' => 'post', 'section' => LegalDocumentSection::KEY])
            ->call('changeStatus', $post->ulid, 'published')->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains(json_encode($params, JSON_UNESCAPED_UNICODE), $said))
            ->set('selected', [$post->ulid])
            ->call('bulkPublish')->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains(json_encode($params, JSON_UNESCAPED_UNICODE), 'còn thiếu thông tin bắt buộc'));
        expect($post->fresh()->status)->toBe('draft');

        app(InstantiateWorkflow::class)->handle('admin_approval', LegalDocumentSection::KEY, active: true);
        $post->update(['status' => 'pending', 'workflow_state' => 'pending']);
        Livewire::actingAs($publisher)->test(ReviewInbox::class)->set('tab', 'queue')
            ->call('open', $post->ulid)->call('apply', 'approve')->assertHasErrors('inbox')->assertSee($said);
        expect($post->fresh()->status)->toBe('pending');
    });
});

it('tells the editor why a live post of another section cannot be filed here, and leaves it where it was', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $publisher = ldpPublisher();
        $documents = ldpSection();
        $news = ldpSection('tin_tuc');
        $post = ldpPost($news, ['status' => 'published', 'published_at' => now()->subDay()]);
        $count = $news->fresh()->items_count;
        expect($count)->toBe(1);

        Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('title', 'Tên mới')
            ->call('toggleCategory', $documents->ulid)
            ->call('setMainCategory', $documents->ulid)
            ->assertHasNoErrors()
            ->call('save')
            ->assertHasErrors('workflow');
        expect($post->fresh()->primaryCategory()?->id)->toBe($news->id)
            ->and($news->fresh()->items_count)->toBe($count)
            ->and($documents->fresh()->items_count)->toBe(0)
            ->and($post->fresh()->status)->toBe('published');
    });
});

it('judges each website by its own documents', function (): void {
    $complete = app(Tenancy::class)->enter(1, function (): int {
        $post = ldpPost(ldpSection());
        ldpFacts($post);

        return $post->id;
    });
    app(Tenancy::class)->enter(2, function () use ($complete): void {
        $publisher = ldpPublisher();
        $post = ldpPost(ldpSection());
        expect(LegalDocumentDetail::query()->find($complete))->toBeNull()
            ->and(ldpMissing(fn () => app(PublishEntry::class)->handle($post, 'vi', $publisher)))->toBe(['number', 'issued_on', 'issuer']);
        ldpFacts($post);     // the same number as the other website's
        expect(ldpMissing(fn () => app(PublishEntry::class)->handle($post, 'vi', $publisher)))->toBeNull();
    });
});
