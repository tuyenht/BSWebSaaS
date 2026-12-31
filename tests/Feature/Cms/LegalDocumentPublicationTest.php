<?php

use App\Modules\Admin\Livewire\Categories\Index as CategoriesScreen;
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
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\EntryStatusAudit;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use App\Modules\Workflow\Models\WorkflowLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Events\QueryExecuted;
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

/** A loose category of the current website, in no section unless $parent is in one. */
function ldpCategory(?Taxonomy $parent = null): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 5, 'parent_id' => $parent?->id]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Loại '.$category->id, 'slug' => 'loai-'.$category->id]);
    app(TaxonomyPaths::class)->refreshBranch($category->id);

    return $category->fresh();
}

/** A post on the website now, filed under $categories in order (the first is its main one), with or without facts. */
function ldpLive(array $categories, ?string $number = null): Entry
{
    $post = ldpPost(null, ['status' => 'published', 'published_at' => now()->subDay()]);
    $post->assignCategories(array_map(static fn (Taxonomy $category): int => $category->id, $categories));
    if ($number !== null) {
        ldpFacts($post, ['doc_number' => $number]);
    }

    return $post->fresh();
}

/** @return string|null why a category change was refused; null when it went through */
function ldpRefusal(Closure $change): ?string
{
    try {
        DB::transaction($change);
    } catch (TaxonomyChangeRejectedException $refused) {
        return $refused->reason;
    }

    return null;
}

/** Delete $category, taking it off its posts (no other category chosen), the change of section confirmed. */
function ldpDetach(Taxonomy $category): Closure
{
    return fn () => app(DeleteTaxonomy::class)->handle($category->fresh(), CategoryItemsOnDelete::Detach, evenIfSectionChanges: true);
}

/** How many posts a refused category change says it would leave unfinished; 0 when it went through. */
function ldpSpoiled(Closure $change): int
{
    try {
        DB::transaction($change);
    } catch (TaxonomyChangeRejectedException $refused) {
        return $refused->count;
    }

    return 0;
}

/** Give a post a term that is no category (a facet or a tag). */
function ldpFacet(Entry $post): Taxonomy
{
    $term = Taxonomy::query()->create(['vocabulary' => 'sector', 'position' => 0]);
    $post->taxonomies()->attach($term->id, ['position' => Entry::FACET_POSITION_BASE, 'site_id' => $post->site_id]);

    return $term;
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
        // the rule's cost on publish: nothing for a post of another section (its categories are read once,
        // for the workflow, the address and the rule together), the one read of the facts for a post with none
        foreach ([[ldpSection('tin_tuc'), 0], [null, 1]] as [$category, $factReads]) {
            $post = ldpPost($category);
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(PublishEntry::class)->handle($post, 'vi', $publisher);
            $sql = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            $reads = static fn (string $of): int => count(array_filter($sql, static fn (string $query): bool => str_contains($query, $of)));
            expect($post->fresh()->status)->toBe('published')
                ->and($reads('from "legal_document_details"'))->toBe($factReads)
                ->and($reads('from "taxonomies" inner join "entry_taxonomies"'))->toBe(1);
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
        $typed = ldpCategory($root);
        $live = ldpPost($typed->fresh());
        ldpFacts($live, ['doc_number' => '20/2026/NĐ-CP']);
        $live->update(['status' => 'published', 'published_at' => now()->subDay()]);
        $detach = fn () => app(DeleteTaxonomy::class)->handle($typed->fresh(), CategoryItemsOnDelete::Detach, evenIfSectionChanges: true);
        expect($reason($detach))->toBe('documents_incomplete');
        $live->update(['status' => 'draft']);
        expect($reason($detach))->toBe('document_kind_required');   // a draft keeps a type too
        ldpPost($category);
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect($reason($move))->toBe('section_locked');   // its posts may join the section, the category itself may not
        DB::disableQueryLog();
        // refused whatever the files are, so none of them is held for it
        expect(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'from "media"') && str_contains($sql, 'for key share')))->toBe([])
            ->and($category->fresh()->parent_id)->toBeNull()
            ->and($reason($delete))->toBeNull()
            ->and($post->fresh()->primaryCategory()?->id)->toBe($documents->id);
        $second = $loose();
        ldpPost($second);
        expect($reason(fn () => app(DeleteTaxonomy::class)->handle($second, CategoryItemsOnDelete::Reassign, $documents, evenIfSectionChanges: true)))->toBeNull();
    });
});

it('never lets a restore put a post without facts on the website after its category moved under the section', function (): void {
    $publisher = app(Tenancy::class)->enter(1, fn (): User => ldpMember('entries.view', 'entries.delete.any', 'entries.publish', 'taxonomies.manage'));
    $this->actingAs($publisher);
    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $documents = ldpSection();
        $category = ldpCategory();
        $post = ldpLive([$category]);
        $post->delete();
        $move = fn () => app(MoveTaxonomy::class)->handle($category->fresh(), $documents, 0, true);
        $merge = fn () => app(DeleteTaxonomy::class)->handle($category->fresh(), CategoryItemsOnDelete::Reassign, $documents, evenIfSectionChanges: true);

        expect(ldpRefusal($move))->toBe('documents_incomplete')
            ->and(ldpRefusal($merge))->toBe('documents_incomplete')
            ->and(__('categories.reason_documents_incomplete', [], 'vi'))->toContain('Thùng rác');
        // a re-filing of the post itself is held the same way there
        expect(ldpMissing(fn () => app(EntryCategoryWriter::class)->assign(Entry::onlyTrashed()->findOrFail($post->id), [$documents->id], null)))->toBe(['number', 'issued_on', 'issuer']);

        // restored, it is back as the ordinary post it was
        Livewire::actingAs($publisher)->test(Index::class, ['type' => 'post'])->call('restore', $post->ulid);
        $back = Entry::query()->findOrFail($post->id);
        expect($back->status)->toBe('published')
            ->and(app(LegalDocumentPublication::class)->missing($back))->toBe([]);

        // one with its facts, or a draft, does not stand in the way from the Trash
        ldpFacts($back);
        $back->delete();
        ldpPost($category)->delete();
        expect(ldpRefusal($move))->toBe('section_locked')
            ->and(ldpRefusal($merge))->toBeNull();
        Entry::onlyTrashed()->findOrFail($post->id)->restore();
        expect(app(LegalDocumentPublication::class)->missing(Entry::query()->findOrFail($post->id)))->toBe([]);
    });
});

it('never lets a restore put a document without a type on the website after its type was deleted', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $type = ldpCategory(ldpSection());
        $post = ldpLive([$type], '21/2026');
        $post->delete();

        expect(ldpRefusal(ldpDetach($type)))->toBe('documents_incomplete');
        Entry::onlyTrashed()->findOrFail($post->id)->restore();
        $back = Entry::query()->findOrFail($post->id);
        expect($back->status)->toBe('published')
            ->and($back->primaryCategory()?->id)->toBe($type->id)
            ->and(app(LegalDocumentPublication::class)->missing($back))->toBe([]);
    });
});

it('refuses to delete a category when the next one would make a live post a document without facts', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $type = ldpSection();
        $first = ldpCategory(ldpSection('tin_tuc'));
        $second = ldpCategory();
        $unready = ldpLive([$first, $second, $type]);
        expect(ldpRefusal(ldpDetach($second)))->toBeNull()   // its main category stays
            ->and(ldpRefusal(ldpDetach($first)))->toBe('documents_incomplete')
            ->and($unready->fresh()->primaryCategory()?->id)->toBe($first->id);
        ldpFacts($unready, ['doc_number' => '30/2026']);
        expect(ldpRefusal(ldpDetach($first)))->toBeNull()
            ->and($unready->fresh()->primaryCategory()?->id)->toBe($type->id)
            ->and(app(LegalDocumentPublication::class)->missing($unready->fresh()))->toBe([]);

        // posts that were never documents lose their only category as before
        $plain = ldpCategory();
        ldpLive([$plain]);
        expect(ldpRefusal(ldpDetach($plain)))->toBeNull();
    });
});

it('lets a type be deleted when the document still has another one, and not when it has none', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $typeB = ldpSection();
        $root = Taxonomy::query()->findOrFail($typeB->parent_id);
        $news = ldpSection('tin_tuc');
        $missing = static fn (Entry $post): array => app(LegalDocumentPublication::class)->missing($post->fresh());

        // with another type left, a type may go; with the section's own category left, or none, it may not
        $typeA = ldpCategory($root);
        $two = ldpLive([$typeA, $typeB], '31/2026');
        expect(ldpRefusal(ldpDetach($typeA)))->toBeNull()
            ->and($two->fresh()->primaryCategory()?->id)->toBe($typeB->id)
            ->and($missing($two))->toBe([]);
        foreach ([[$root], []] as $i => $left) {
            $type = ldpCategory($root);
            ldpLive([$type, ...$left], '4'.$i.'/2026');
            expect(ldpRefusal(ldpDetach($type)))->toBe('documents_incomplete');
        }

        // with a category of another section left it would be an ordinary post there: no longer a document
        $gone = ldpCategory($root);
        $moved = ldpLive([$gone, $news], '50/2026');
        expect(ldpRefusal(ldpDetach($gone)))->toBe('document_kind_required')
            ->and($moved->fresh()->primaryCategory()?->id)->toBe($gone->id)
            ->and($missing($moved))->toBe([]);
    });
});

it('checks a delete in the same number of queries however many posts it touches', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $type = ldpSection();
        $root = Taxonomy::query()->findOrFail($type->parent_id);
        $news = ldpSection('tin_tuc');
        foreach ([$root->id, (int) $news->parent_id] as $top) {
            app(TaxonomyPaths::class)->refreshBranch($top);   // stored paths, as every writer leaves them
        }
        $number = 100;
        // the check alone, each post in a category of its own
        $check = [];
        foreach ([1, 6] as $posts) {
            for ($i = 0; $i < $posts; $i++) {
                ldpLive([ldpCategory($root)], $number++.'/2026');
                ldpLive([ldpCategory($news)]);
            }
            $check[] = countQueries(function (): void {
                expect(app(LegalDocumentPublication::class)->unfinishedOnline())->toBe([]);
            });
        }
        // the whole delete (the first round fills what a request remembers: rights, settings)
        $delete = [];
        foreach ([1, 1, 6] as $posts) {
            $deleted = ldpCategory($root);
            for ($i = 0; $i < $posts; $i++) {
                ldpLive([$deleted, $type], $number++.'/2026');
                ldpPost(null)->assignCategories([$deleted->id, $type->id, $news->id]);
            }
            $delete[] = countQueries(function () use ($deleted): void {
                expect(ldpRefusal(ldpDetach($deleted)))->toBeNull();
            });
        }
        expect($check[1])->toBe($check[0])
            ->and($check[0])->toBeLessThanOrEqual(8)
            ->and($delete[2])->toBe($delete[1]);
    });
});

it('counts the published posts that break the rule, and leaves a section nested in this one alone', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $type = ldpSection();
        $root = Taxonomy::query()->findOrFail($type->parent_id);
        $nested = ldpCategory($type);
        ContentSection::query()->create(['key' => 'notices', 'label' => 'Thông báo', 'entry_type' => 'post', 'taxonomy_id' => $nested->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);
        $beside = ldpCategory();
        ContentSection::query()->where('key', LegalDocumentSection::KEY)->firstOrFail()->categories()->create(['site_id' => 1, 'taxonomy_id' => $beside->id]);

        // in order: complete; of the nested section, and below it; of no section; a draft
        ldpLive([$type], '60/2026');
        ldpLive([$nested]);
        ldpLive([ldpCategory($nested)]);
        ldpLive([ldpCategory()]);
        ldpPost($type);
        $rule = app(LegalDocumentPublication::class);
        expect($rule->unfinishedOnline())->toBe([]);

        $wrong = [ldpLive([ldpCategory($type)]), ldpLive([$beside]), ldpLive([$root], '61/2026'), ldpLive([], '62/2026'), ldpLive([$type])];
        $wrong[4]->delete();
        foreach ([['doc_number' => null], ['issued_on' => null], ['issuer' => null]] as $blank) {
            ldpFacts($wrong[] = ldpLive([$type]), $blank);
        }
        $ids = array_map(static fn (Entry $post): int => $post->id, $wrong);
        expect($rule->unfinishedOnline())->toEqualCanonicalizing($ids)
            ->and($rule->newlyUnfinished([]))->toBe(8)
            ->and($rule->newlyUnfinished(array_slice($ids, 0, 3)))->toBe(5)
            ->and($rule->newlyUnfinished($ids))->toBe(0);
        foreach ($wrong as $post) {
            expect($rule->missing(Entry::withTrashed()->findOrFail($post->id)))->not->toBe([]);   // post by post, the same answer
        }
    });
    app(Tenancy::class)->enter(2, function (): void {
        ldpSection();
        expect(app(LegalDocumentPublication::class)->unfinishedOnline())->toBe([]);   // the other website's are not its own
    });
});

it('refuses to take the last category off a live document, whatever else the post carries', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $type = ldpSection();
        $news = ldpCategory(ldpSection('tin_tuc'));

        // a facet or a tag is no category: the type would be missing
        $document = ldpLive([$type], '70/2026');
        ldpFacet($document);
        expect(ldpRefusal(ldpDetach($type)))->toBe('documents_incomplete')
            ->and($document->fresh()->primaryCategory()?->id)->toBe($type->id);

        // a document re-filed to the news keeps its facts and is an ordinary post there…
        $post = ldpLive([$type], '71/2026');
        app(EntryCategoryWriter::class)->assign($post, [$news->id], null);
        expect($post->legalDocument()->exists())->toBeTrue()
            ->and(app(LegalDocumentPublication::class)->missing($post->fresh()))->toBe([]);
        // …but with no category at all it would be a document again, without a type
        expect(ldpRefusal(ldpDetach($news)))->toBe('documents_incomplete')
            ->and(app(LegalDocumentPublication::class)->missing($post->fresh()->setRelation('taxonomies', new Collection)))->toBe(['type']);
        $post->update(['status' => 'draft']);
        expect(ldpRefusal(ldpDetach($news)))->toBeNull();
    });
});

it('refuses the delete when a post goes on the website while it runs', function (bool $losesType): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function () use ($losesType): void {
        $type = ldpSection();
        $deleted = $losesType ? ldpCategory($type) : ldpCategory();
        $post = ldpPost($deleted);
        if ($losesType) {
            ldpFacts($post);
        }
        // the other person's publish is committed after the delete's first look and before it locks the posts
        $published = false;
        DB::listen(function (QueryExecuted $query) use ($post, &$published): void {
            if (! $published && str_starts_with($query->sql, 'select distinct "entry_id" from "entry_taxonomies"')) {
                $published = true;
                DB::table('entries')->where('site_id', 1)->where('id', $post->id)->update(['status' => 'published', 'published_at' => now()]);
            }
        });
        $delete = fn () => app(DeleteTaxonomy::class)->handle($deleted->fresh(), $losesType ? CategoryItemsOnDelete::Detach : CategoryItemsOnDelete::Reassign, $losesType ? null : $type, evenIfSectionChanges: true);

        expect(ldpRefusal($delete))->toBe('documents_incomplete')
            ->and($published)->toBeTrue()
            ->and($deleted->fresh())->not->toBeNull()
            ->and($post->fresh()->primaryCategory()?->id)->toBe($deleted->id);
    });
})->with(['a document that would lose its type' => true, 'a post that would become a document without facts' => false]);

it('refuses the delete when a document is filed and published there after its posts were re-filed', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $type = ldpCategory(ldpSection());
        $filed = false;
        // the other person's save lands once the delete has read which posts to re-file: only its rows' own
        // removal takes the type off this one
        DB::listen(function (QueryExecuted $query) use ($type, &$filed): void {
            if (! $filed && str_starts_with($query->sql, 'select distinct "entry_id" from "entry_taxonomies"')) {
                $filed = true;
                ldpLive([$type], '72/2026');
            }
        });

        expect(ldpRefusal(ldpDetach($type)))->toBe('documents_incomplete')
            ->and($filed)->toBeTrue()
            ->and($type->fresh())->not->toBeNull();
    });
});

it('refuses the delete when a draft is filed there after its posts were re-filed', function (bool $moved, bool $second): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function () use ($moved, $second): void {
        $other = ldpSection();
        $type = ldpCategory(Taxonomy::query()->findOrFail($other->parent_id));
        $draft = null;
        $order = [];
        // the other person's draft lands as above; nothing moves its next category up any more
        DB::listen(function (QueryExecuted $query) use ($type, $other, $second, &$draft, &$order): void {
            if ($draft === null && str_starts_with($query->sql, 'select distinct "entry_id" from "entry_taxonomies"')) {
                $order[] = 're-file';
                $draft = ldpPost(null);
                $draft->assignCategories($second ? [$type->id, $other->id] : [$type->id]);
            }
            if (preg_match('/^select .* from "taxonomies" .*order by "id" asc for update$/', $query->sql) === 1) {
                $order[] = 'lock';
            }
            if (str_starts_with($query->sql, 'delete from "taxonomies"')) {
                $order[] = 'delete';
            }
        });
        $delete = $moved ? fn () => app(DeleteTaxonomy::class)->handle($type->fresh(), CategoryItemsOnDelete::Reassign, $other) : ldpDetach($type);

        expect(ldpRefusal($delete))->toBe('document_kind_required')
            ->and($draft)->not->toBeNull()
            ->and($order)->toBe(['re-file', 'lock', 'delete'])   // locked earlier, it could wait for a save that waits for it
            ->and($type->fresh())->not->toBeNull();
    });
})->with(['its posts detached' => false, 'its posts moved' => true])->with(['no other type' => false, 'another type next' => true]);

it('lets a post that was already unfinished stand in nobody\'s way, and counts only the ones a change spoils', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $type = ldpSection();
        $news = ldpSection('tin_tuc');
        ldpLive([$type]);   // unfinished from before the rule

        $unrelated = ldpCategory($news);
        ldpLive([$unrelated]);
        $branch = ldpCategory(Taxonomy::query()->findOrFail($type->parent_id));
        ldpLive([$branch], '80/2026');
        expect(ldpRefusal(ldpDetach($unrelated)))->toBeNull()
            ->and(ldpRefusal(fn () => app(MoveTaxonomy::class)->handle($branch->fresh(), $type, 0, true)))->toBeNull();

        $bad = ldpCategory();
        $trashed = ldpLive([$bad]);
        $trashed->delete();
        ldpLive([$bad]);
        ldpPost($bad);
        expect(ldpSpoiled(fn () => app(MoveTaxonomy::class)->handle($bad->fresh(), $type, 0, true)))->toBe(2)
            ->and($bad->fresh()->parent_id)->toBeNull()
            ->and(ldpSpoiled(fn () => app(DeleteTaxonomy::class)->handle($bad->fresh(), CategoryItemsOnDelete::Reassign, $type, evenIfSectionChanges: true)))->toBe(2);

        // a delete that takes one unfinished document out of the section and the type from another is still refused
        $mixed = ldpCategory($type);
        ldpLive([$mixed, $news]);
        ldpLive([$mixed], '81/2026');
        expect(ldpSpoiled(ldpDetach($mixed)))->toBe(1);
    });
});

it('says how many posts stand in the way, in every language', function (string $locale): void {
    expect(__('categories.reason_documents_incomplete', ['count' => 37], $locale))->toContain('37')->not->toContain(':count');
})->with(['en', 'vi', 'ja', 'zh']);

it('shows that number on the categories screen when it refuses a delete', function (): void {
    $publisher = app(Tenancy::class)->enter(1, fn (): User => ldpPublisher());
    app(Tenancy::class)->enter(1, function () use ($publisher): void {
        $type = ldpSection();
        ldpLive([$type], '70/2026');
        ldpLive([$type], '71/2026');
        $said = __('sections.legal_documents.categories.reason_documents_incomplete', ['count' => 2]);

        Livewire::actingAs($publisher)->test(CategoriesScreen::class)
            ->call('delete', LegalDocumentSection::KEY, $type->ulid, null, 'detach', null, true)
            ->assertReturned(fn (mixed $answer): bool => $answer === ['ok' => false, 'reason' => 'documents_incomplete', 'message' => $said]);
        expect($type->fresh())->not->toBeNull();
    });
});

it('answers by the category tree as it is after a refused move', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $type = ldpSection();
        $category = ldpCategory();
        $post = ldpLive([$category]);
        expect(ldpRefusal(fn () => app(MoveTaxonomy::class)->handle($category->fresh(), $type, 0, true)))->toBe('documents_incomplete')
            ->and(app(SectionResolver::class)->forEntry($post->fresh()))->toBeNull();
    });
});

it('costs a website without the section one small read on each side of a category change', function (): void {
    $this->actingAs(app(Tenancy::class)->enter(1, fn (): User => ldpPublisher()));
    app(Tenancy::class)->enter(1, function (): void {
        $news = ldpSection('tin_tuc');
        $gone = ldpCategory($news);
        ldpLive([$gone, $news]);
        $moved = ldpCategory();
        $run = function (Closure $change): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            expect(ldpRefusal($change))->toBeNull();
            $sql = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return array_map(static fn (string $of): int => count(array_filter($sql, static fn (string $query): bool => str_contains($query, $of))), ['held(id, section, level)', 'legal_document_details']);
        };
        expect($run(ldpDetach($gone)))->toBe([3, 0])   // and one, whether its posts may come into the document library
            ->and($run(fn () => app(MoveTaxonomy::class)->handle($moved->fresh(), $news, 0, true)))->toBe([2, 0])
            ->and($run(fn () => app(MoveTaxonomy::class)->handle($moved->fresh(), $news, 1, true)))->toBe([0, 0]);   // only another place in the list
        expect(countQueries(fn () => app(LegalDocumentPublication::class)->newlyUnfinished([])))->toBe(1);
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
            ->assertSet('saveFailed', true)
            ->assertSee($said);
        // stopped before anything is stored; what was typed stays in the form
        expect($editor->get('status'))->toBe('draft')
            ->and($editor->get('title'))->toBe('Trích yếu mới')
            ->and($post->fresh()->status)->toBe('draft')
            ->and($post->translations()->value('title'))->not->toBe('Trích yếu mới');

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

it('tells the editor why a live post cannot be filed here, and leaves it where it was', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $publisher = ldpPublisher();
        $documents = ldpSection();
        $news = ldpSection('tin_tuc');
        app()->setLocale('vi');

        // a post of another section: the category card does not take the tick, so the save has nothing to refuse
        $post = ldpPost($news, ['status' => 'published', 'published_at' => now()->subDay()]);
        $count = $news->fresh()->items_count;
        expect($count)->toBe(1);
        Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $post->ulid])
            ->set('title', 'Tên mới')
            ->call('toggleCategory', $documents->ulid)
            ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains(json_encode($params, JSON_UNESCAPED_UNICODE), 'Không chọn được'))
            ->call('save')
            ->assertHasNoErrors();
        expect($post->fresh()->taxonomies()->pluck('taxonomies.id')->all())->toBe([$news->id])
            ->and($news->fresh()->items_count)->toBe($count)
            ->and($documents->fresh()->items_count)->toBe(0)
            ->and($post->fresh()->status)->toBe('published');

        // a post in no section is offered the first section's categories, here this one's: the save says what is missing
        $loose = ldpCategory();
        $post = ldpLive([$loose]);
        Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $post->ulid])
            ->assertSet('sectionKey', LegalDocumentSection::KEY)
            ->call('toggleCategory', $documents->ulid)
            ->call('setMainCategory', $documents->ulid)
            ->assertSet('categoryId', $documents->id)
            ->assertHasNoErrors()
            ->call('save')
            ->assertHasErrors('workflow')
            ->assertSee('cơ quan ban hành');
        expect($post->fresh()->primaryCategory()?->id)->toBe($loose->id)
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
