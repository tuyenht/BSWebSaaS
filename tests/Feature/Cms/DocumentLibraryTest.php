<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Livewire\Categories\Index as Categories;
use App\Modules\Admin\Livewire\Entries\Editor as EntryEditor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Livewire\Entries\ReviewChanges;
use App\Modules\Admin\Livewire\Entries\ReviewInbox;
use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\Ai\AiTranslationRun;
use App\Modules\Admin\Support\Entries\EntryAiTranslation;
use App\Modules\Admin\Support\Entries\EntryRefusal;
use App\Modules\Admin\Support\Entries\PostCategoryChoices;
use App\Modules\Admin\Support\MediaDeleteRights;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\AddEntryLanguageDraft;
use App\Modules\Cms\Actions\ApplyEntryDraft;
use App\Modules\Cms\Actions\ApplyEntryDraftTransition;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\ApproveEntryForLater;
use App\Modules\Cms\Actions\ChangeEntryExpiry;
use App\Modules\Cms\Actions\DiscardEntryDraft;
use App\Modules\Cms\Actions\MoveEntryToSection;
use App\Modules\Cms\Actions\Permalinks\ReflowSitePermalinks;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\PublishScheduledEntry;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Actions\SaveEntrySeo;
use App\Modules\Cms\Actions\Taxonomies\DeleteTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\MergeTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\MoveTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\UpdateTaxonomy;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Data\EntryLanguageDraftData;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Enums\CategoryChildrenOnDelete;
use App\Modules\Cms\Enums\CategoryItemsOnDelete;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Exceptions\CategoryMoveUnderWayException;
use App\Modules\Cms\Exceptions\EntryMoveRejectedException;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\LegalDocumentRejectedException;
use App\Modules\Cms\Exceptions\SectionChangedMeanwhileException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\EntryDraftAudit;
use App\Modules\Cms\Support\EntryStatusAudit;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Actions\TrashMedia;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\PublishedFileNotDeletable;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Shared\Contracts\PublishedFiles;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use App\Modules\Workflow\Exceptions\InvalidTransitionException;
use App\Modules\Workflow\Models\WorkflowState;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * A post of the document library carries one file, and is never put on the website without it: every road
 * there refuses, a draft is always free, and posts of other sections are left as they were.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** The library of the current website (or another section) with one group under it; returns the group. */
function dlbGroup(string $key = DocumentLibrary::KEY): Taxonomy
{
    $root = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $root->translations()->create(['locale' => 'vi', 'name' => $key, 'slug' => $key]);
    ContentSection::query()->create(['key' => $key, 'label' => $key, 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 2]);
    $group = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $root->id]);
    $group->translations()->create(['locale' => 'vi', 'name' => 'Nhóm '.$key, 'slug' => 'nhom-'.$key]);

    return $group->fresh();
}

/** @param array<string, mixed> $more */
function dlbPost(Taxonomy $group, array $more = []): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'meta' => [], ...$more]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Catalogue', 'slug' => 'tl-'.$entry->id, 'status' => $entry->status === 'published' ? 'published' : 'draft', 'body' => ['blocks' => []]]);
    $entry->assignCategories([$group->id]);

    return $entry->fresh();
}

function dlbFile(string $slug, string $mime = 'application/pdf', int $size = 1024): Media
{
    $site = app(CurrentSite::class)->id();

    return Media::query()->create([
        'collection' => 'library', 'slug' => $slug, 'hash' => hash('sha256', $site.$slug), 'disk' => 'r2',
        'storage_key' => "s{$site}/library/{$slug}-abcdef123456.bin", 'original_filename' => "{$slug}.pdf", 'mime' => $mime, 'size' => $size,
    ]);
}

function dlbUser(string ...$rights): User
{
    $rights = $rights === [] ? ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit', 'entries.review', 'entries.approve', 'entries.delete.any', 'taxonomies.manage'] : $rights;
    $user = User::factory()->create();
    grantRole($user, 'dlb-'.substr(md5(implode(',', $rights)), 0, 8), $rights);

    return $user->fresh();
}

function dlbAttach(Entry $entry, ?Media $file, User $user): void
{
    app(LegalDocumentFiles::class)->attachOne($entry, $file?->ulid, $user);
}

/** @return list<string> the stored files of the post */
function dlbFiles(Entry $entry): array
{
    return array_column(app(LegalDocumentFiles::class)->of([$entry->id])[$entry->id] ?? [], 'ulid');
}

/** A document on the website with its file. */
function dlbLive(Taxonomy $group, User $user, string $slug = 'catalogue'): Entry
{
    $entry = dlbPost($group);
    dlbAttach($entry, dlbFile($slug), $user);
    app(PublishEntry::class)->handle($entry->fresh(), 'vi', $user);

    return $entry->fresh();
}

/** A document that was on the website, now in the Trash, and its file with it. */
function dlbOrphan(Taxonomy $group, User $user, string $slug = 'catalogue'): Entry
{
    $entry = dlbLive($group, $user, $slug);
    $entry->delete();
    Media::query()->where('slug', $slug)->firstOrFail()->delete();

    return Entry::onlyTrashed()->findOrFail($entry->id);
}

function dlbTrash(User $user, string $section = DocumentLibrary::KEY): mixed
{
    return Livewire::actingAs($user)->withQueryParams(['tab' => 'trash'])->test(Index::class, ['section' => $section]);
}

/** A check that a toast says each of these sentences. */
function dlbSays(string ...$words): Closure
{
    return static fn (string $name, array $toast): bool => array_filter($words, static fn (string $one): bool => ! str_contains((string) $toast['text'], $one)) === [];
}

/** Whether the change was refused for want of a file, and rolled back. */
function dlbRefused(Closure $change): bool
{
    try {
        DB::transaction($change);
    } catch (IncompleteLegalDocumentException $refused) {
        return $refused->lacksFile();
    }

    return false;
}

function dlbReason(Closure $change): ?string
{
    try {
        DB::transaction($change);
    } catch (LegalDocumentRejectedException|TaxonomyChangeRejectedException $refused) {
        return $refused->reason;
    }

    return null;
}

it('holds one file: a second takes the place of the first', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup());
        [$first, $second] = [dlbFile('mot'), dlbFile('hai', 'image/png')];
        dlbAttach($post, $first, $user);
        dlbAttach($post, $second, $user);
        expect(dlbFiles($post))->toBe([$second->ulid])
            ->and(Mediable::query()->where('mediable_type', 'entry')->where('mediable_id', $post->id)->where('collection', LegalDocumentFiles::COLLECTION)->count())->toBe(1);

        dlbAttach($post, null, $user);
        expect(dlbFiles($post))->toBe([]);
    });
});

it('takes only a file of this website, of an accepted kind and size, on a post of the library', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => dlbFile('nguoi-khac')->ulid);
    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup());
        $news = dlbPost(dlbGroup('posts'));
        $files = app(LegalDocumentFiles::class);
        $trashed = dlbFile('rac');
        $trashed->delete();
        expect(dlbReason(fn () => $files->attachOne($post, $foreign, $user)))->toBe('file_missing')
            ->and(dlbReason(fn () => $files->attachOne($post, $trashed->ulid, $user)))->toBe('file_missing')
            ->and(dlbReason(fn () => dlbAttach($post, dlbFile('bang-tinh', 'application/vnd.ms-excel'), $user)))->toBe('file_type')
            ->and(dlbReason(fn () => dlbAttach($post, dlbFile('nang', size: LegalDocumentFiles::MAX_BYTES + 1), $user)))->toBe('file_size')
            ->and(dlbReason(fn () => dlbAttach($news, dlbFile('tin'), $user)))->toBe('not_in_section')
            ->and(dlbReason(fn () => $files->sync($post, [dlbFile('vb')->ulid], $user)))->toBeIn(['off', 'not_in_section'])
            ->and([...dlbFiles($post), ...dlbFiles($news)])->toBe([]);
        expect(fn () => dlbAttach($post, dlbFile('xem'), dlbUser('entries.view')))->toThrow(AuthorizationException::class);
    });
});

it('is only read while the plan does not give the section', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup());
        $file = dlbFile('dong');
        config(['tenancy.writes_by_plan' => true]);
        DB::connection('pgsql_admin')->table('site_features')->upsert([['site_id' => 1, 'feature_key' => 'sections.documents', 'value' => 'false', 'created_at' => now(), 'updated_at' => now()]], ['site_id', 'feature_key'], ['value', 'updated_at']);
        expect(fn () => DB::transaction(fn () => dlbAttach($post, $file, $user)))->toThrow(SectionReadOnlyException::class)
            ->and(dlbFiles($post))->toBe([]);
    });
});

it('does not publish a document without a file, or with one in the Trash', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup());
        $publish = fn () => app(PublishEntry::class)->handle($post->fresh(), 'vi', $user);
        expect(dlbRefused($publish))->toBeTrue()->and($post->fresh()->status)->toBe('draft');

        $file = dlbFile('catalogue');
        dlbAttach($post, $file, $user);
        $file->delete();
        expect(dlbRefused($publish))->toBeTrue();
        $file->restore();
        expect(dlbRefused($publish))->toBeFalse()->and($post->fresh()->status)->toBe('published');
    });
});

it('keeps the file of a live document: it is replaced, never taken off', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbLive(dlbGroup(), $user);
        $kept = dlbFiles($post);
        expect(dlbRefused(fn () => dlbAttach($post, null, $user)))->toBeTrue()->and(dlbFiles($post))->toBe($kept);
        $other = dlbFile('ban-moi');
        dlbAttach($post, $other, $user);
        expect(dlbFiles($post))->toBe([$other->ulid]);
    });
});

it('refuses to move a live post without a file into the library, itself or with its category', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $this->actingAs($user);
        $group = dlbGroup();
        $news = dlbGroup('posts');
        $post = dlbPost($news, ['status' => 'published', 'published_at' => now()->subDay()]);
        expect(dlbRefused(fn () => app(EntryCategoryWriter::class)->assign($post, [$group->id], $user)))->toBeTrue()
            ->and($post->fresh()->primaryCategory()?->id)->toBe($news->id)
            ->and(dlbReason(fn () => app(MoveTaxonomy::class)->handle($news->fresh(), $group, 0, true)))->toBe('documents_no_file');

        $draft = dlbPost($news);
        app(EntryCategoryWriter::class)->assign($draft, [$group->id], $user);
        expect($draft->fresh()->primaryCategory()?->id)->toBe($group->id);
    });
});

it('refuses a live post without a file sent to the library by a move between sections, or with the category deleted', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $this->actingAs($user);
        $group = dlbGroup();
        $news = dlbGroup('posts');
        $post = dlbPost($news, ['status' => 'published', 'published_at' => now()->subDay()]);

        expect(dlbRefused(fn () => app(MoveEntryToSection::class)->handle($post->fresh(), DocumentLibrary::KEY, $group, $user, 'vi')))->toBeTrue()
            ->and(dlbReason(fn () => app(DeleteTaxonomy::class)->handle($news->fresh(), CategoryItemsOnDelete::Reassign, $group->fresh(), evenIfSectionChanges: true)))->toBe('documents_no_file')
            ->and($post->fresh()->primaryCategory()?->id)->toBe($news->id)
            ->and(Taxonomy::query()->whereKey($news->id)->exists())->toBeTrue();
    });
});

it('counts the live documents without a file, each website its own', function (): void {
    app(Tenancy::class)->enter(2, fn (): Entry => dlbPost(dlbGroup(), ['status' => 'published', 'published_at' => now()]));
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $group = dlbGroup();
        dlbLive($group, $user);
        $rule = app(LegalDocumentPublication::class);
        expect($rule->unfinishedOnline())->toBe([]);
        $bare = dlbPost($group, ['status' => 'published', 'published_at' => now()]);
        expect($rule->unfinishedOnline())->toBe([$bare->id])
            ->and($rule->newlyUnfinished([]))->toBe(1)->and($rule->onlyFilesLack([]))->toBeTrue()
            ->and($rule->newlyUnfinished([$bare->id]))->toBe(0);
    });
});

it('refuses an approval without a file, and at its time gives up a post approved for later', function (): void {
    $author = User::factory()->create();
    $id = app(Tenancy::class)->enter(1, function () use ($author): int {
        $approver = dlbUser();
        $group = dlbGroup();
        app(InstantiateWorkflow::class)->handle('admin_approval', DocumentLibrary::KEY, active: true);
        $post = dlbPost($group, ['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => $author->id]);
        expect(dlbRefused(fn () => app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $approver, 'approve')))->toBeTrue()
            ->and($post->fresh()->status)->toBe('pending');
        // approved with its file, which goes while the post waits for its time
        dlbAttach($post->fresh(), $file = dlbFile('catalogue'), $approver);
        app(ApproveEntryForLater::class)->approve($post->fresh(), 'vi', $approver, 'approve', now()->addHour());
        $file->delete();

        return $post->id;
    });
    $this->travel(2)->hours();
    $this->artisan('entries:publish-due')->assertSuccessful();
    app(Tenancy::class)->enter(1, function () use ($id, $author): void {
        expect(Entry::query()->findOrFail($id)->status)->toBe('pending')
            ->and(SiteNotification::query()->where('user_id', $author->id)->get()->filter(static fn (SiteNotification $n): bool => str_contains((string) json_encode($n->getAttributes()), 'failed_file_review'))->count())->toBe(1);
    });
});

it('does not publish a scheduled document without a file', function (): void {
    $id = app(Tenancy::class)->enter(1, fn (): int => dlbPost(dlbGroup(), ['status' => 'scheduled', 'published_at' => now()->subMinute()])->id);
    $this->artisan('entries:publish-due')->assertSuccessful();
    expect(app(Tenancy::class)->enter(1, fn (): string => Entry::query()->findOrFail($id)->status))->toBe('draft');
});

it('says in the review inbox that a document waits for its file', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $approver = dlbUser();
        $group = dlbGroup();
        app(InstantiateWorkflow::class)->handle('admin_approval', DocumentLibrary::KEY, active: true);
        $post = dlbPost($group, ['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id]);

        Livewire::actingAs($approver)->test(ReviewInbox::class)->set('tab', 'queue')
            ->call('open', $post->ulid)->call('apply', 'approve')
            ->assertHasErrors('inbox')->assertSee(__('document_library.no_file'));
        expect($post->fresh()->status)->toBe('pending');
    });
});

it('says beside a change of a live document to another group that it waits for its file', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $approver = dlbUser();
        $author = dlbUser('entries.view', 'entries.create', 'entries.edit.any', 'entries.submit');
        $group = dlbGroup();
        $other = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1, 'parent_id' => $group->parent_id]);
        $other->translations()->create(['locale' => 'vi', 'name' => 'Nhóm khác', 'slug' => 'nhom-khac']);
        $post = dlbLive($group, $approver);
        app(InstantiateWorkflow::class)->handle('admin_approval', DocumentLibrary::KEY, active: true);
        app(SaveEntryDraft::class)->handle($post->fresh(), $author, 'vi', ['title' => 'Tên mới'], ['primary_category_id' => $other->id]);
        app(ApplyEntryDraftTransition::class)->handle($post->fresh(), 'vi', $author, 'submit', EntryDraft::query()->where('entry_id', $post->id)->firstOrFail()->version());
        Media::query()->where('slug', 'catalogue')->toBase()->update(['deleted_at' => now()]);   // as a file that went before it was held back

        Livewire::actingAs($approver)->test(ReviewChanges::class)
            ->call('openChange', $post->ulid, 'approve', 'approve')->call('confirmChange')
            ->assertHasErrors('changes')->assertSee(__('document_library.no_file'));
        expect($post->fresh()->translationFor('vi')?->title)->toBe('Catalogue')
            ->and(EntryDraft::query()->where('entry_id', $post->id)->exists())->toBeTrue();
    });
});

it('brings a live document whose file is gone back from the Trash as a draft, written as any move to a draft', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $group = dlbGroup();
        $post = dlbOrphan($group, $user);
        $published = $post->published_at;
        expect($group->fresh()->items_count)->toBe(0);

        dlbTrash($user)->call('restore', $post->ulid)
            ->assertDispatched('bs-toast', fn (string $name, array $toast): bool => $toast['text'] === 'Đã khôi phục thành bản nháp vì tài liệu chưa có tệp. Hãy chọn tệp rồi đăng lại.' && $toast['stay'] === true);

        $back = Entry::query()->findOrFail($post->id);
        $log = AuditLog::query()->where('action', EntryStatusAudit::ACTION)->where('auditable_id', $post->id)->latest('id')->firstOrFail();
        expect($back->status)->toBe('draft')
            ->and($back->published_at?->equalTo($published))->toBeTrue()
            ->and($back->scheduled_by)->toBeNull()
            ->and([$log->meta['from'], $log->meta['to'], $log->meta['via'], $log->actor_id])->toBe(['published', 'draft', 'restore', $user->id])
            ->and(app(LegalDocumentPublication::class)->unfinishedOnline())->toBe([])
            ->and($group->fresh()->items_count)->toBe(1)
            ->and($group->translations()->where('locale', 'vi')->value('public_own_count'))->toBe(0);
    });
});

it('brings several back at once: those without a file as drafts, and says how many', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $group = dlbGroup();
        $bare = [dlbOrphan($group, $user, 'mot'), dlbOrphan($group, $user, 'hai')];
        $whole = dlbLive($group, $user, 'ba');
        $whole->delete();

        dlbTrash($user)->set('selected', [$bare[0]->ulid, $bare[1]->ulid, $whole->ulid])->call('bulkRestore')
            ->assertDispatched('bs-toast', dlbSays('Đã khôi phục 3 tài liệu.', '2 tài liệu trở về bản nháp vì chưa có tệp.'));
        expect(array_map(static fn (Entry $one): ?string => Entry::query()->find($one->id)?->status, [...$bare, $whole]))->toBe(['draft', 'draft', 'published'])
            ->and($group->fresh()->items_count)->toBe(3)
            ->and($group->translations()->where('locale', 'vi')->value('public_own_count'))->toBe(1);
    });
});

it('says the same when «Hoàn tác» brings them back', function (int $rows, string $words): void {
    app(Tenancy::class)->enter(1, function () use ($rows, $words): void {
        $user = dlbUser();
        $group = dlbGroup();
        $list = Livewire::actingAs($user)->test(Index::class, ['section' => DocumentLibrary::KEY]);
        $posts = [];
        for ($n = 1; $n <= $rows; $n++) {
            $posts[] = $post = dlbLive($group, $user, 'tep-'.$n);
            $list->call('trash', $post->ulid)->assertSet('trashUndo', array_column($posts, 'ulid'));
        }
        Media::query()->where('slug', 'like', 'tep-%')->get()->each(static fn (Media $file) => $file->delete());

        $list->call('undoTrash')->assertSet('toastMsg', $words)->assertSet('trashUndo', null);
        expect(Entry::query()->whereKey(array_column($posts, 'id'))->pluck('status')->all())->toBe(array_fill(0, $rows, 'draft'));
    });
})->with([
    'one row' => [1, 'Đã khôi phục thành bản nháp vì tài liệu chưa có tệp. Hãy chọn tệp rồi đăng lại.'],
    'two rows' => [2, 'Đã hoàn tác — 2 tài liệu trở lại danh sách · 2 tài liệu trở về bản nháp vì chưa có tệp.'],
]);

it('asks the right to restore alone for it, and refuses a member without that right', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbOrphan(dlbGroup(), $user);
        $writer = dlbUser('entries.view', 'entries.edit.any', 'entries.publish');
        expect(fn () => DB::transaction(fn () => app(TransitionEntryStatus::class)->restore($post->fresh(), $writer)))->toThrow(AuthorizationException::class)
            ->and(Entry::query()->find($post->id))->toBeNull();

        dlbTrash(dlbUser('entries.view', 'entries.delete.any'))->call('restore', $post->ulid);
        expect(Entry::query()->find($post->id)?->status)->toBe('draft');
    });
});

it('folds a pending change into the document that comes back as a draft', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbLive(dlbGroup(), $user);
        app(SaveEntryDraft::class)->handle($post->fresh(), $user, 'vi', ['title' => 'Tên mới']);
        $post->fresh()->delete();
        Media::query()->where('slug', 'catalogue')->firstOrFail()->delete();

        expect(app(TransitionEntryStatus::class)->restore(Entry::onlyTrashed()->findOrFail($post->id), $user))->toBeTrue()
            ->and($post->fresh()->status)->toBe('draft')
            ->and($post->fresh()->translationFor('vi')?->title)->toBe('Tên mới')
            ->and(EntryDraft::query()->where('entry_id', $post->id)->exists())->toBeFalse();
    });
});

it('puts a document under an approval flow back at the flow\'s start', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbLive(dlbGroup(), $user);
        app(InstantiateWorkflow::class)->handle('admin_approval', DocumentLibrary::KEY, active: true);
        $post->forceFill(['workflow_state' => WorkflowState::query()->where('is_published', true)->value('key')])->save();
        $post->delete();
        Media::query()->where('slug', 'catalogue')->firstOrFail()->delete();

        dlbTrash($user)->call('restore', $post->ulid);
        $back = Entry::query()->findOrFail($post->id);
        expect([$back->status, $back->workflow_state])->toBe(['draft', null]);
    });
});

it('brings a document with its file, and a post of another section, back live as before', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $document = dlbLive(dlbGroup(), $user);
        $news = dlbPost(dlbGroup('posts'), ['status' => 'published', 'published_at' => now()->subDay()]);
        $document->delete();
        $news->delete();

        dlbTrash($user)->call('restore', $document->ulid)
            ->assertDispatched('bs-toast', fn (string $name, array $toast): bool => $toast['text'] === 'Đã khôi phục tài liệu');
        dlbTrash($user, 'posts')->call('restore', $news->ulid)
            ->assertDispatched('bs-toast', dlbSays('Đã khôi phục'));
        expect(Entry::query()->findOrFail($document->id)->status)->toBe('published')
            ->and(Entry::query()->findOrFail($news->id)->status)->toBe('published');
    });
});

/** @param  list<Media>  $files */
function dlbSend(array $files): array
{
    $gone = app(TrashMedia::class)->trash(Media::query()->whereKey(array_column($files, 'id'))->orderBy('id')->get());

    return $gone->pluck('slug')->all();
}

function dlbMediaUser(string $right = 'media.delete.any'): User
{
    return dlbUser('media.view', 'media.upload', $right);
}

it('keeps the file of a published document out of the Trash, and lets every other document\'s file go', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $group = dlbGroup();
        $live = dlbLive($group, $user, 'dang-hien');
        dlbAttach(dlbPost($group), $draft = dlbFile('ban-nhap'), $user);
        dlbAttach($later = dlbPost($group), $scheduled = dlbFile('hen-gio'), $user);
        app(TransitionEntryStatus::class)->handle($later->fresh(), EntryStatus::Scheduled, $user, now()->addDay());
        dlbLive($group, $user, 'da-xoa')->delete();
        $trashed = Media::query()->where('slug', 'da-xoa')->sole();
        $official = dlbPost(dlbGroup(LegalDocumentSection::KEY), ['status' => 'published']);
        Mediable::query()->create(['media_id' => ($paper = dlbFile('van-ban'))->id, 'mediable_type' => 'entry', 'mediable_id' => $official->id, 'site_id' => 1, 'collection' => LegalDocumentFiles::COLLECTION, 'sort_order' => 0]);
        $held = Media::query()->where('slug', 'dang-hien')->sole();

        expect(dlbSend([$held, $draft, $scheduled, $trashed, $paper]))->toEqualCanonicalizing(['ban-nhap', 'hen-gio', 'da-xoa', 'van-ban'])
            ->and($held->fresh()?->trashed())->toBeFalse()
            ->and(dlbFiles($live))->toBe([$held->ulid]);

        // off the website, it is a file like any other
        app(TransitionEntryStatus::class)->handle($live->fresh(), EntryStatus::Draft, $user);
        expect(dlbSend([$held]))->toBe(['dang-hien']);
    });
});

it('holds the one file the page of the document gives, not the annexes it kept from another section', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $live = dlbLive(dlbGroup(), dlbUser(), 'tep-chinh');
        foreach (['phu-luc-2' => 2, 'phu-luc-1' => 1, 'phu-luc-3' => 3] as $slug => $place) { // not in the order they were made
            Mediable::query()->create(['media_id' => dlbFile($slug)->id, 'mediable_type' => 'entry', 'mediable_id' => $live->id, 'site_id' => 1, 'collection' => LegalDocumentFiles::COLLECTION, 'sort_order' => $place]);
        }
        $file = static fn (string $slug): Media => Media::withTrashed()->where('slug', $slug)->sole();

        expect(app(PublishedFiles::class)->only(Media::query())->pluck('slug')->all())->toBe(['tep-chinh'])
            ->and(dlbSend([$file('tep-chinh'), $file('phu-luc-3')]))->toBe(['phu-luc-3'])
            ->and(dlbFiles($live)[0])->toBe($file('tep-chinh')->ulid);

        // with the first one gone, as before this rule, the page gives the next: that one stays
        Media::query()->where('slug', 'tep-chinh')->update(['deleted_at' => now()]);
        expect(dlbFiles($live)[0])->toBe($file('phu-luc-1')->ulid)
            ->and(dlbSend([$file('phu-luc-1'), $file('phu-luc-2')]))->toBe(['phu-luc-2']);
    });
});

it('holds the first of two files at the same place, and a file that is an annex elsewhere but first on one document', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $group = dlbGroup();
        $one = dlbLive($group, $user, 'mot');
        $two = dlbLive($group, $user, 'hai');
        $file = static fn (string $slug): Media => Media::withTrashed()->where('slug', $slug)->sole();
        foreach ([[$one, dlbFile('cung-cho')], [$two, $file('mot')]] as [$post, $annex]) {
            Mediable::query()->create(['media_id' => $annex->id, 'mediable_type' => 'entry', 'mediable_id' => $post->id, 'site_id' => 1, 'collection' => LegalDocumentFiles::COLLECTION, 'sort_order' => 0]);
        }

        expect(dlbFiles($one))->toBe([$file('mot')->ulid, $file('cung-cho')->ulid])
            ->and(dlbSend([$file('mot'), $file('hai'), $file('cung-cho')]))->toBe(['cung-cho']);
    });
});

it('leaves the open file\'s drawer where it is when the file stays after all', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup());
        dlbAttach($post, $file = dlbFile('catalogue'), $user);
        $library = Livewire::actingAs(dlbMediaUser())->test(Library::class)->call('openDetail', $file->ulid)->call('trashDetail')->assertSet('askTrashOpen', true);
        app(PublishEntry::class)->handle($post->fresh(), 'vi', $user);

        $library->call('confirmTrash')->assertSet('askTrashOpen', false)->assertSet('toastTone', 'error')->assertSet('pickerDetailUlid', $file->ulid)->assertSet('single', false);
        expect($file->fresh()?->trashed())->toBeFalse();
    });
});

it('refuses a direct delete of a published document\'s file, to the Trash or for good', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        dlbLive(dlbGroup(), dlbUser());
        $file = Media::query()->where('slug', 'catalogue')->sole();

        expect(fn () => $file->delete())->toThrow(PublishedFileNotDeletable::class)
            ->and(fn () => $file->fresh()?->forceDelete())->toThrow(PublishedFileNotDeletable::class)
            ->and($file->fresh()?->trashed())->toBeFalse();
        dlbFile('khac')->delete();
        expect(Media::onlyTrashed()->pluck('slug')->all())->toBe(['khac']);
    });
});

it('looks once for a whole batch, whatever its number of files', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        dlbLive(dlbGroup(), dlbUser());
        $looks = static function (int $from, int $to): int {
            $files = array_map(static fn (int $n): Media => dlbFile('tep-'.$n), range($from, $to));
            DB::flushQueryLog();
            DB::enableQueryLog();
            dlbSend($files);
            DB::disableQueryLog();

            return count(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'from "mediables" as "mb"')));
        };

        expect($looks(1, 2))->toBe(1)->and($looks(3, 22))->toBe(1);
    });
});

it('never counts another website\'s document', function (): void {
    $theirs = app(Tenancy::class)->enter(2, function (): int {
        dlbLive(dlbGroup(), dlbUser(), 'cua-ho');

        return Media::query()->where('slug', 'cua-ho')->sole()->id;
    });
    app(Tenancy::class)->enter(1, function () use ($theirs): void {
        dlbLive(dlbGroup(), dlbUser(), 'cua-minh');
        $ours = Media::query()->where('slug', 'cua-minh')->sole()->id;

        expect(app(PublishedFiles::class)->among([$ours, $theirs]))->toBe([$ours])
            ->and(app(PublishedFiles::class)->only(Media::query())->pluck('id')->all())->toBe([$ours])
            ->and(app(PublishedFiles::class)->exclude(Media::query())->exists())->toBeFalse();
    });
});

it('holds the document\'s file while it is put on the website or restored, so a move to the Trash at that moment waits', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup());
        dlbAttach($post, dlbFile('catalogue'), $user);
        $locks = static function (Closure $step): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $step();
            DB::disableQueryLog();

            return count(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'from "media"') && str_ends_with($sql, 'for key share')));
        };

        expect($locks(fn () => app(PublishEntry::class)->handle($post->fresh(), 'vi', $user)))->toBeGreaterThan(0);
        $post->fresh()->delete();
        expect($locks(fn () => app(TransitionEntryStatus::class)->restore(Entry::onlyTrashed()->findOrFail($post->id), $user)))->toBeGreaterThan(0)
            ->and($post->fresh()->status)->toBe('published');
    });
});

it('holds the document\'s files in the Trash too while it is put on the website, and waits for none of them', function (): void {
    $files = app(Tenancy::class)->enter(1, function (): array {
        $user = dlbUser();
        $alone = dlbPost(dlbGroup());
        dlbAttach($alone, $gone = dlbFile('mot-minh'), $user);
        $gone->delete();
        $both = dlbPost($alone->taxonomies()->firstOrFail());
        dlbAttach($both, dlbFile('con-day'), $user);
        foreach (['phu-luc-1', 'phu-luc-2'] as $place => $slug) {
            Mediable::query()->create(['media_id' => ($annex = dlbFile($slug))->id, 'mediable_type' => 'entry', 'mediable_id' => $both->id, 'site_id' => 1, 'collection' => LegalDocumentFiles::COLLECTION, 'sort_order' => $place + 1]);
            $annex->delete();
        }

        return ['alone' => $alone->id, 'both' => $both->id, 'annexes' => Media::onlyTrashed()->where('slug', 'like', 'phu-luc-%')->orderBy('id')->pluck('id')->all()];
    });
    $admin = DB::connection('pgsql_admin');
    // the rows nobody holds, as a second person's delete for good would find them
    $free = static fn (): array => $admin->table('media')->whereIn('id', $files['annexes'])->orderBy('id')->lock('for update skip locked')->pluck('id')->all();

    $admin->beginTransaction();
    try {
        $admin->table('media')->where('id', $files['annexes'][0])->lockForUpdate()->value('id'); // one annex is being deleted for good
        app(Tenancy::class)->enter(1, function () use ($files, $free): void {
            DB::statement("set local lock_timeout = '3s'");

            expect(LegalDocumentFiles::holdAny(Entry::query()->findOrFail($files['alone'])))->toBeFalse()
                ->and(LegalDocumentFiles::holdAny(Entry::query()->findOrFail($files['both'])))->toBeTrue()
                ->and($free())->toBe([$files['annexes'][0]]);
        });
        expect($free())->toBe($files['annexes']);
    } finally {
        $admin->rollBack();
    }
});

it('locks the files of a whole run before its first document, in the order a move to the Trash takes them', function (string $run): void {
    $log = [];
    $files = static function (array $log): array {
        return array_values(array_filter($log, static fn (array $query): bool => str_contains($query['query'], 'from "media"') && str_ends_with($query['query'], 'for key share')));
    };
    $ids = app(Tenancy::class)->enter(1, function () use ($run, &$log): array {
        $user = dlbUser();
        $group = dlbGroup();
        [$lower, $higher] = [dlbFile('tep-mot'), dlbFile('tep-hai')];
        dlbAttach($first = dlbPost($group), $higher, $user); // the first document has the later file
        dlbAttach($second = dlbPost($group), $lower, $user);
        $both = [$first->ulid, $second->ulid];
        $posts = Entry::query()->whereKey([$first->id, $second->id]);
        $list = null;
        if ($run === 'bulkRestore') {
            foreach ([$first, $second] as $post) {
                app(PublishEntry::class)->handle($post->fresh(), 'vi', $user);
                $post->fresh()->delete();
            }
            $list = dlbTrash($user)->set('selected', $both);
        } elseif ($run === 'due') {
            $posts->update(['status' => 'scheduled', 'published_at' => now()->subMinute()]);
        } else {
            if ($run !== 'bulkPublish') {
                app(InstantiateWorkflow::class)->handle('admin_approval', DocumentLibrary::KEY, active: true);
                $posts->update(['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id]);
            }
            $list = $run === 'approvePicked'
                ? Livewire::actingAs($user)->test(ReviewInbox::class)->set('tab', 'queue')->call('togglePick', $first->ulid)->call('togglePick', $second->ulid)
                : Livewire::actingAs($user)->test(Index::class, ['section' => DocumentLibrary::KEY])->set('selected', $both);
        }
        if ($list !== null) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $list->call($run, ...($run === 'bulkTransition' ? ['approve'] : []));
            DB::disableQueryLog();
            $log = DB::getQueryLog();
        }

        return [$first->id, $second->id];
    });
    if ($run === 'due') {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->artisan('entries:publish-due')->assertSuccessful();
        DB::disableQueryLog();
        $log = DB::getQueryLog();
    }

    expect($files($log)[0]['bindings'] ?? [])->toContain(...$ids)
        ->and($files($log)[0]['query'])->toContain('order by "id" asc')
        ->and(app(Tenancy::class)->enter(1, static fn (): array => Entry::query()->whereKey($ids)->pluck('status')->all()))->toBe(['published', 'published']);
})->with(['bulkPublish', 'bulkRestore', 'bulkTransition', 'approvePicked', 'due']);

it('locks every document and file of «Hoàn tác» before the first lot, when it brings back more than one lot', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $group = dlbGroup();
        $posts = array_map(static fn (): Entry => dlbPost($group), range(1, 201)); // one lot takes 200
        $ends = [$posts[0]->id, $posts[200]->id];
        dlbAttach($posts[0], dlbFile('tep-dau'), $user);
        dlbAttach($posts[200], dlbFile('tep-cuoi'), $user);
        $ulids = array_column($posts, 'ulid');
        $list = Livewire::actingAs($user)->test(Index::class, ['section' => DocumentLibrary::KEY])
            ->set('selected', array_slice($ulids, 0, 200))->call('bulkTrash')->call('trash', $ulids[200]);
        expect($list->get('trashUndo'))->toHaveCount(201);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $list->call('undoTrash')->assertSet('trashUndo', null);
        DB::disableQueryLog();
        $log = DB::getQueryLog();
        $first = static fn (string $table, string $lock): int => (int) array_key_first(array_filter($log,
            static fn (array $query): bool => str_contains($query['query'], 'from "'.$table.'"') && str_ends_with($query['query'], $lock)));
        $held = $first('entries', 'for update');
        $files = $first('media', 'for key share');

        expect($log[$held]['bindings'])->toContain(...$ends)
            ->and($log[$files]['bindings'])->toContain(...$ends)
            ->and($held)->toBeLessThan($files)
            ->and(Entry::query()->whereKey(array_column($posts, 'id'))->count())->toBe(201);
    });
});

/**
 * A published post of another section with a stored file, its category, and a group of the library to move that into.
 *
 * @return array{user: User, news: Taxonomy, group: Taxonomy, post: Entry, file: Media}
 */
function dlbComing(string $from = 'posts'): array
{
    $user = dlbUser();
    $news = dlbGroup($from);
    $post = dlbPost($news, ['status' => 'published', 'published_at' => now()->subDay()]);
    $file = dlbFile('catalogue');
    Mediable::query()->create(['media_id' => $file->id, 'mediable_type' => 'entry', 'mediable_id' => $post->id, 'site_id' => 1, 'collection' => LegalDocumentFiles::COLLECTION, 'sort_order' => 0]);

    return ['user' => $user, 'news' => $news, 'group' => dlbGroup(), 'post' => $post, 'file' => $file];
}

it('waits for the move to the Trash of a file whose post comes into the library', function (string $change): void {
    $made = app(Tenancy::class)->enter(1, dlbComing(...));
    $this->actingAs($made['user']);
    $move = static fn () => match ($change) {
        'its category moves' => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true),
        'its category is deleted, its posts re-filed' => app(DeleteTaxonomy::class)->handle($made['news']->fresh(), CategoryItemsOnDelete::Reassign, $made['group']->fresh(), evenIfSectionChanges: true),
        'its category is merged into a group' => app(MergeTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), true),
        'its category is deleted, a group moves up' => app(DeleteTaxonomy::class)->handle($made['news']->fresh(), CategoryItemsOnDelete::Detach, evenIfSectionChanges: true),
    };
    if ($change === 'its category is deleted, a group moves up') {
        app(Tenancy::class)->enter(1, static fn () => $made['post']->assignCategories([$made['news']->id, $made['group']->id]));
    }
    $admin = DB::connection('pgsql_admin');

    $admin->beginTransaction();
    try {
        $admin->table('media')->where('id', $made['file']->id)->lockForUpdate()->first(); // as TrashMedia locks what it sends there
        $admin->table('media')->where('id', $made['file']->id)->update(['deleted_at' => now()]);
        expect(fn () => app(Tenancy::class)->enter(1, function () use ($move): void {
            DB::statement("set local lock_timeout = '300ms'");
            $move();
        }))->toThrow('lock timeout');
        $admin->commit();
    } finally {
        if ($admin->transactionLevel() > 0) {
            $admin->rollBack();
        }
    }

    app(Tenancy::class)->enter(1, function () use ($made, $move): void {
        expect(dlbReason($move))->toBe('documents_no_file')
            ->and($made['news']->fresh()->parent_id)->toBe($made['news']->parent_id);
    });
})->with(['its category moves', 'its category is deleted, its posts re-filed', 'its category is merged into a group', 'its category is deleted, a group moves up']);

it('keeps in the Trash the only file of a post that comes into the library, until the change is done', function (string $change, bool $postInTrash): void {
    $made = app(Tenancy::class)->enter(1, function () use ($postInTrash): array {
        $made = dlbComing();
        $made['file']->delete();
        $postInTrash && $made['post']->delete();

        return $made;
    });
    $this->actingAs($made['user']);
    $admin = DB::connection('pgsql_admin');
    // the file as somebody who takes it back out of the Trash would find it: held, or free
    $free = static fn (): array => $admin->table('media')->where('id', $made['file']->id)->lock('for update skip locked')->pluck('id')->all();
    expect($free())->toBe([$made['file']->id]);
    if ($change === 'its category moves') {
        // the addresses follow the category: such a move is counted when it is done, not refused before it starts
        app(Tenancy::class)->enter(1, dlbAddressesFollow(...));
    }
    $found = null;
    DB::listen(function (QueryExecuted $query) use (&$found, $free): void {
        if ($found === null && $query->connectionName !== 'pgsql_admin' && preg_match('/^\s*(update|insert into|delete from) "?(entry_)?taxonomies/i', $query->sql) === 1) {
            $found = $free();
        }
    });

    app(Tenancy::class)->enter(1, function () use ($made, $change): void {
        expect(dlbReason(static fn () => match ($change) {
            'its category moves' => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true),
            'its category is deleted' => app(DeleteTaxonomy::class)->handle($made['news']->fresh(), CategoryItemsOnDelete::Reassign, $made['group']->fresh(), evenIfSectionChanges: true),
        }))->toBe('documents_no_file');
    });
    expect($found)->toBe([])
        ->and($free())->toBe([$made['file']->id]);
})->with(['its category moves', 'its category is deleted'])->with(['the post is on the website' => false, 'the post is in the Trash' => true]);

it('takes a file out of the Trash only after the change that holds it there is done', function (): void {
    $file = app(Tenancy::class)->enter(1, function (): Media {
        $file = dlbComing()['file'];
        $file->delete();

        return $file;
    });
    $restore = static fn (): array => app(Tenancy::class)->enter(1, function () use ($file): array {
        DB::statement("set local lock_timeout = '300ms'");

        return app(TrashMedia::class)->restore(Media::onlyTrashed()->whereKey($file->id)->get())->pluck('id')->all();
    });
    $admin = DB::connection('pgsql_admin');

    $admin->beginTransaction();
    try {
        $admin->table('media')->where('id', $file->id)->lock('for key share skip locked')->first(); // as a change into the library holds it
        expect($restore)->toThrow('lock timeout');
    } finally {
        $admin->rollBack();
    }
    expect($restore())->toBe([$file->id]);
});

it('holds no file for a category of official documents that may not move into the library', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $made = dlbComing(LegalDocumentSection::KEY);
        $this->actingAs($made['user']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(dlbReason(fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true)))->toBe('section_locked');
        DB::disableQueryLog();
        $log = array_column(DB::getQueryLog(), 'query');
        // refused whatever the files are: no post and no file waits for it
        expect(array_filter($log, static fn (string $sql): bool => str_contains($sql, 'from "media"') && str_contains($sql, 'for key share')))->toBe([])
            ->and(array_filter($log, static fn (string $sql): bool => str_contains($sql, 'from "entries"') && str_ends_with($sql, 'for update')))->toBe([]);
    });
});

it('locks every post of a category that goes, then their files, before it writes a category', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $made = dlbComing();
        $draft = dlbPost($made['news']);
        $this->actingAs($made['user']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(DeleteTaxonomy::class)->handle($made['news']->fresh(), CategoryItemsOnDelete::Reassign, $made['group']->fresh(), evenIfSectionChanges: true);
        DB::disableQueryLog();
        $log = DB::getQueryLog();
        $first = static fn (Closure $is): ?int => array_key_first(array_filter(array_column($log, 'query'), $is));
        $posts = $first(static fn (string $sql): bool => str_contains($sql, 'from "entries"') && str_ends_with($sql, 'order by "id" asc for update'));
        $files = $first(static fn (string $sql): bool => str_contains($sql, 'from "media"') && str_ends_with($sql, 'order by "id" asc for key share'));
        $write = $first(static fn (string $sql): bool => preg_match('/^\s*update "?taxonomies/i', $sql) === 1);

        expect($posts)->not->toBeNull()->and($files)->not->toBeNull()->and($write)->not->toBeNull()
            ->and($log[$posts]['query'])->not->toContain('"status"') // a draft is locked along, in the order of the ids
            ->and($posts)->toBeLessThan($files)
            ->and($files)->toBeLessThan($write)
            ->and($draft->fresh()->taxonomies()->first()?->id)->toBe($made['group']->id)
            ->and(dlbSend([$made['file']]))->toBe([]);
    });
});

it('locks the posts, then their files, before it writes a category that comes into the library', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $made = dlbComing();
        $this->actingAs($made['user']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true);
        DB::disableQueryLog();
        $log = array_column(DB::getQueryLog(), 'query');
        $first = static fn (Closure $is): ?int => array_key_first(array_filter($log, $is));
        $posts = $first(static fn (string $sql): bool => str_contains($sql, 'from "entries"') && str_ends_with($sql, 'order by "id" asc for update'));
        $files = $first(static fn (string $sql): bool => str_contains($sql, 'from "media"') && str_ends_with($sql, 'order by "id" asc for key share'));
        $write = $first(static fn (string $sql): bool => preg_match('/^\s*update "?taxonomies/i', $sql) === 1);

        expect($posts)->not->toBeNull()->and($files)->not->toBeNull()->and($write)->not->toBeNull()
            ->and($posts)->toBeLessThan($files)
            ->and($files)->toBeLessThan($write)
            ->and($made['news']->fresh()->parent_id)->toBe($made['group']->id)
            ->and(dlbSend([$made['file']]))->toBe([]); // the document's file from then on
    });
});

it('locks every post of an approval or a due run in the order of the ids, one without a file too', function (string $run): void {
    [$ids, $log] = app(Tenancy::class)->enter(1, function () use ($run): array {
        $user = dlbUser();
        $group = dlbGroup();
        $bare = dlbPost($group);
        dlbAttach($full = dlbPost($group), dlbFile('catalogue'), $user);
        $ids = [$bare->id, $full->id];
        $posts = Entry::query()->whereKey($ids);
        if ($run === 'due') {
            $posts->update(['status' => 'scheduled', 'published_at' => now()->subMinute()]);

            return [$ids, []];
        }
        app(InstantiateWorkflow::class)->handle('admin_approval', DocumentLibrary::KEY, active: true);
        $posts->update(['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id]);
        $inbox = Livewire::actingAs($user)->test(ReviewInbox::class)->set('tab', 'queue')->call('togglePick', $full->ulid)->call('togglePick', $bare->ulid);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $inbox->call('approvePicked');
        DB::disableQueryLog();

        return [$ids, DB::getQueryLog()];
    });
    if ($run === 'due') {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->artisan('entries:publish-due')->assertSuccessful();
        DB::disableQueryLog();
        $log = DB::getQueryLog();
    }
    $locks = array_values(array_filter($log, static fn (array $query): bool => str_contains($query['query'], 'from "entries"') && str_ends_with($query['query'], 'for update')));

    expect($locks[0]['bindings'] ?? [])->toContain(...$ids)
        ->and($locks[0]['query'])->toContain('order by "id" asc')->not->toContain('"mediables"') // all of them, not those with a file
        ->and(app(Tenancy::class)->enter(1, static fn (): string => Entry::query()->findOrFail($ids[1])->status))->toBe('published');
})->with(['approvePicked', 'due']);

it('locks every post of an approval or a due run in the order of the ids when none of them has a document', function (string $run): void {
    [$ids, $log] = app(Tenancy::class)->enter(1, function () use ($run): array {
        $user = dlbUser();
        $group = dlbGroup('tin-khac');
        $ids = [($first = dlbPost($group))->id, ($second = dlbPost($group))->id];
        $posts = Entry::query()->whereKey($ids);
        if ($run === 'due') {
            $posts->update(['status' => 'scheduled', 'published_at' => now()->subMinute()]);

            return [$ids, []];
        }
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tin-khac', active: true);
        $posts->update(['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id]);
        $inbox = Livewire::actingAs($user)->test(ReviewInbox::class)->set('tab', 'queue')->call('togglePick', $second->ulid)->call('togglePick', $first->ulid);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $inbox->call('approvePicked');
        DB::disableQueryLog();

        return [$ids, DB::getQueryLog()];
    });
    if ($run === 'due') {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->artisan('entries:publish-due')->assertSuccessful();
        DB::disableQueryLog();
        $log = DB::getQueryLog();
    }
    $locks = array_values(array_filter($log, static fn (array $query): bool => str_contains($query['query'], 'from "entries"') && str_ends_with($query['query'], 'for update')));

    expect($locks[0]['bindings'] ?? [])->toContain(...$ids)
        ->and($locks[0]['query'])->toContain('order by "id" asc')
        ->and(app(Tenancy::class)->enter(1, static fn (): array => Entry::query()->whereKey($ids)->pluck('status')->all()))->toBe(['published', 'published']);
})->with(['approvePicked', 'due']);

it('puts a website off when a long change holds its sections, and publishes those after it on time', function (): void {
    $here = app(Tenancy::class)->enter(1, static function (): int {
        $draft = dlbBare()['draft'];
        $draft->update(['status' => 'scheduled', 'published_at' => now()->subMinute()]);

        return $draft->id;
    });
    $there = app(Tenancy::class)->enter(2, static function (): int {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'scheduled', 'published_at' => now()->subMinute()]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Trang hẹn giờ', 'slug' => 'trang-hen-gio', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $page->id;
    });
    $status = static fn (int $site, int $id): string => app(Tenancy::class)->enter($site, static fn (): string => Entry::query()->findOrFail($id)->status);
    $admin = DB::connection('pgsql_admin');

    Exceptions::fake();
    $admin->beginTransaction();
    try {
        $admin->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['document_sections:1']); // as a content pack being loaded holds it
        $this->artisan('entries:publish-due')
            ->expectsOutputToContain('Website 1 is left for the next run after a lock conflict.')
            ->expectsOutputToContain('Published 1 scheduled entr(y/ies), skipped 0 governed by an approval workflow, 0 failed, 1 site(s) left for the next run after a lock conflict.')
            ->assertSuccessful();
    } finally {
        $admin->rollBack();
    }
    Exceptions::assertNothingReported();   // ordinary work on the categories is no fault
    expect($status(1, $here))->toBe('scheduled')
        ->and($status(2, $there))->toBe('published');

    $this->artisan('entries:publish-due')->assertSuccessful();
    expect($status(1, $here))->toBe('published');
});

it('judges a post given a time by the category it has once locked, not the one its screen loaded', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $made = dlbBare();
        $loaded = $made['draft']->fresh()->load('taxonomies');
        $made['draft']->fresh()->assignCategories([$made['group']->id]);   // a colleague files it in the library meanwhile

        expect(static fn () => app(TransitionEntryStatus::class)->handle($loaded, EntryStatus::Scheduled, $made['user'], now()->addHour()))
            ->toThrow(IncompleteLegalDocumentException::class)
            ->and($made['draft']->fresh()->status)->toBe('draft');
    });
});

/**
 * Run $work as another request would while this one is under way: on a connection of its own, with nothing this
 * request remembers of the sections, and giving up a lock after 300 ms. Only inside the website's transaction.
 */
function dlbBeside(Closure $work): mixed
{
    config(['database.connections.pgsql_beside' => config('database.connections.pgsql')]);
    $mine = DB::getDefaultConnection();
    $sections = app(SectionResolver::class);
    app()->forgetInstance(SectionResolver::class);
    DB::setDefaultConnection('pgsql_beside');
    try {
        return app(Tenancy::class)->enter(1, static function () use ($work): mixed {
            DB::statement("set local lock_timeout = '300ms'");

            return $work();
        });
    } finally {
        DB::setDefaultConnection($mine);
        app()->instance(SectionResolver::class, $sections);
        app(CurrentSite::class)->setId(1);
    }
}

/** What stopped $work beside this request, or 'nothing'. */
function dlbStopped(Closure $work): string
{
    try {
        dlbBeside($work);
    } catch (Throwable $stopped) {
        return $stopped::class.': '.$stopped->getMessage();
    }

    return 'nothing';
}

/**
 * The website of dlbComing(), a draft without a file in its category, and a live post without one in another section.
 *
 * @return array{user: User, news: Taxonomy, group: Taxonomy, draft: Entry, live: Entry}
 */
function dlbBare(): array
{
    $made = dlbComing();

    return ['user' => $made['user'], 'news' => $made['news'], 'group' => $made['group'], 'draft' => dlbPost($made['news']),
        'live' => dlbPost(dlbGroup('tin-khac'), ['status' => 'published', 'published_at' => now()->subDay()])];
}

it('lets no category into the library while a post without a file is being put on the website in it', function (string $road): void {
    $made = app(Tenancy::class)->enter(1, dlbBare(...));
    $this->actingAs($made['user']);
    if ($road === 'published at its time') {
        app(Tenancy::class)->enter(1, static fn () => $made['draft']->update(['status' => 'scheduled', 'published_at' => now()->subMinute()]));
    }
    $move = static fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true);
    $filed = false;
    $stopped = null;
    $reads = 0;
    // the moment after the post's own check: it goes live, or the section of its new category has been read: in
    // one query, or in two (the category's own, then those above it)
    DB::listen(static function (QueryExecuted $query) use ($road, $move, &$filed, &$reads, &$stopped): void {
        if ($stopped !== null || $query->connectionName === 'pgsql_beside') {
            return;
        }
        $filed = $filed || str_starts_with($query->sql, 'insert into "entry_taxonomies"');
        if ($filed && str_contains($query->sql, 'content_section_categories')) {
            $reads += str_contains($query->sql, 'recursive') ? 2 : 1;
        }
        if ($road !== 're-filed' ? str_starts_with($query->sql, 'update "entries"') && in_array('published', $query->bindings, true) : $reads >= 2) {
            $stopped = '';
            $stopped = dlbStopped($move);
        }
    });

    app(Tenancy::class)->enter(1, static fn () => match ($road) {
        'published' => app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']),
        'published at its time' => app(PublishScheduledEntry::class)->handle($made['draft']->fresh()),
        're-filed' => app(EntryCategoryWriter::class)->assign($made['live']->fresh(), [$made['news']->id], $made['user']),
    });

    expect($stopped)->toContain('lock timeout')->toContain('pg_advisory_xact_lock(');
    app(Tenancy::class)->enter(1, function () use ($move, $made): void {
        expect(dlbReason($move))->toBe('documents_no_file')
            ->and($made['news']->fresh()->parent_id)->toBe($made['news']->parent_id)
            ->and(app(LegalDocumentPublication::class)->unfinishedOnline())->toBe([]);
    });
})->with(['published', 'published at its time', 're-filed']);

it('puts no post on the website while its category comes into the library, and none without a file after', function (): void {
    $made = app(Tenancy::class)->enter(1, dlbBare(...));
    $this->actingAs($made['user']);
    // found anew: a model reads through the connection it came by
    $publish = static fn () => app(PublishEntry::class)->handle(Entry::query()->findOrFail($made['draft']->id), 'vi', $made['user']);
    $stopped = null;
    // the moment after the move has counted the posts that lack something
    DB::listen(static function (QueryExecuted $query) use ($publish, &$stopped): void {
        if ($stopped === null && $query->connectionName !== 'pgsql_beside' && str_starts_with($query->sql, 'select count(*)') && str_contains($query->sql, 'as "unfinished"')) {
            $stopped = '';
            $stopped = dlbStopped($publish);
        }
    });

    app(Tenancy::class)->enter(1, static fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true));

    expect($stopped)->toContain('A change of the categories was still under way');
    app(Tenancy::class)->enter(1, function () use ($publish, $made): void {
        expect($made['news']->fresh()->parent_id)->toBe($made['group']->id)
            ->and(dlbRefused($publish))->toBeTrue()
            ->and($made['draft']->fresh()->status)->toBe('draft');
    });
});

it('asks for the section of a post as it is now, not as the request read it earlier', function (string $road): void {
    $made = app(Tenancy::class)->enter(1, dlbBare(...));
    $this->actingAs($made['user']);

    app(Tenancy::class)->enter(1, function () use ($made, $road): void {
        expect(app(SectionResolver::class)->forCategory($made['news']->fresh())['key'] ?? null)->toBe('posts');
        dlbBeside(static fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true));

        expect($made['news']->fresh()->parent_id)->toBe($made['group']->id)
            ->and(dlbRefused(static fn () => match ($road) {
                'published' => app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']),
                're-filed' => app(EntryCategoryWriter::class)->assign($made['live']->fresh(), [$made['news']->id], $made['user']),
            }))->toBeTrue()
            ->and(app(LegalDocumentPublication::class)->unfinishedOnline())->toBe([]);
    });
})->with(['published', 're-filed']);

it('waits for a change of the sections before it writes a category, as such a change goes', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $made = dlbBare();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(EntryCategoryWriter::class)->assign($made['draft']->fresh(), [$made['group']->id], $made['user']);
        DB::disableQueryLog();
        $sql = array_column(DB::getQueryLog(), 'query');
        $first = static fn (string $like): ?int => array_key_first(array_filter($sql, static fn (string $query): bool => preg_match($like, $query) === 1));

        expect($first('/^update "?taxonomies/i'))->not->toBeNull()
            ->and($first('/pg_advisory_xact_lock_shared/'))->not->toBeNull()
            ->and($first('/pg_advisory_xact_lock_shared/'))->toBeLessThan($first('/^insert into "entry_taxonomies/'))
            ->and($first('/pg_advisory_xact_lock_shared/'))->toBeLessThan($first('/^update "?taxonomies/i'));
    });
});

it('reads the posts of a change, then their files, and locks each by their ids in lots, in the order of the ids', function (): void {
    $made = app(Tenancy::class)->enter(1, dlbComing(...));
    // more live documents than one statement names
    $admin = DB::connection('pgsql_admin');
    $admin->statement("insert into entries (ulid, site_id, type, status, meta, published_at, created_at, updated_at) select 'AA'||lpad(g::text, 24, '0'), 1, 'post', 'published', '{}', now(), now(), now() from generate_series(1, 1001) g");
    $admin->statement("insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position) select 1, id, ?, 0 from entries where site_id = 1 and ulid like 'AA0%'", [$made['news']->id]);
    $admin->statement("insert into media (ulid, site_id, collection, slug, hash, storage_key, disk, mime, size) select 'AA'||lpad(g::text, 24, '0'), 1, 'library', 'nhieu-'||g, md5(g::text), 's1/library/nhieu-'||g, 'r2', 'application/pdf', 1000 from generate_series(1, 1001) g");
    $admin->statement("insert into mediables (media_id, mediable_type, mediable_id, site_id, collection) select m.id, 'entry', e.id, 1, 'document_file' from media m join entries e on e.site_id = m.site_id and e.ulid = m.ulid where m.site_id = 1 and m.ulid like 'AA0%'");
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(MoveTaxonomy::class)->handle($made['news'], $made['group'], 0, true);
        DB::disableQueryLog();
        $log = array_column(DB::getQueryLog(), 'query');
        $ids = static fn (string $end, string $table): array => array_map(
            static fn (string $sql): array => preg_match('/"id" in \(([\d, ]+)\)/', $sql, $named) === 1 ? array_map(intval(...), explode(', ', $named[1])) : [],
            array_values(array_filter($log, static fn (string $sql): bool => str_contains($sql, "from \"{$table}\"") && str_ends_with($sql, $end))),
        );
        $posts = $ids('order by "id" asc for update', 'entries');
        $files = $ids('order by "id" asc for key share', 'media');

        expect(array_map(count(...), $posts))->toBe([1000, 2])
            // before the lock of the sections, and once more after it
            ->and(array_map(count(...), $files))->toBe([1000, 2, 1000, 2])
            ->and($ids('order by "id" asc for key share skip locked', 'media'))->toBe($files)
            ->and([$files[2], $files[3]])->toBe([$files[0], $files[1]]);
        foreach ([array_merge(...$posts), [...$files[0], ...$files[1]]] as $locked) {
            $sorted = $locked;
            sort($sorted);
            expect($locked)->toBe($sorted);
        }
        // nobody can publish while these run: none of them joins the posts to their files or categories in one read
        $tables = static fn (string $sql): int => count(array_filter(['entries', 'media', 'mediables', 'entry_taxonomies'], static fn (string $table): bool => str_contains($sql, "\"{$table}\"")));
        $held = array_filter($log, static fn (string $sql): bool => str_contains($sql, 'for key share') || (str_contains($sql, 'from "entries"') && str_contains($sql, 'for update')) || str_contains($sql, 'from "mediables"'));
        expect(array_filter($held, static fn (string $sql): bool => $tables($sql) > 1))->toBe([])
            ->and($made['news']->fresh()->parent_id)->toBe($made['group']->id);
    });
});

it('says in the question which files stay for a published document, and moves the others', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        dlbLive(dlbGroup(), dlbUser(), 'dang-hien');
        $held = Media::query()->where('slug', 'dang-hien')->sole();
        $plain = dlbFile('thuong');
        $words = trans_choice('media.lib.ask_trash_kept_document', 1, ['n' => '1']);

        Livewire::actingAs(dlbMediaUser())->test(Library::class)->set('picked', [$held->ulid, $plain->ulid])
            ->call('trashPicked')->assertSet('askTrashOpen', true)
            ->assertSet('trashGo', 1)->assertSet('trashKept', 1)->assertSet('trashKeptBrand', 0)->assertSet('trashKeptDocument', 1)
            ->assertSee($words)
            ->call('confirmTrash')->assertSet('toast', __('media.lib.trashed', ['n' => '1']).' '.$words);
        expect($held->fresh()?->trashed())->toBeFalse()->and(Media::onlyTrashed()->pluck('slug')->all())->toBe(['thuong']);
    });
});

it('says at once that the one chosen file stays for its document, and asks nothing', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        dlbLive(dlbGroup(), dlbUser());
        $held = Media::query()->where('slug', 'catalogue')->sole();

        Livewire::actingAs(dlbMediaUser())->test(Library::class)->set('picked', [$held->ulid])
            ->call('trashPicked')->assertSet('askTrashOpen', false)->assertSet('toastTone', 'error')
            ->assertSet('toast', trans_choice('media.lib.trash_none_document', 1, ['n' => '1']));
        expect($held->fresh()?->trashed())->toBeFalse();
    });
});

it('counts the files and their documents in the words, also in a language without plural forms', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        [$group, $user] = [dlbGroup(), dlbUser()];
        dlbLive($group, $user, 'mot');
        dlbLive($group, $user, 'hai');
        $held = Media::query()->orderBy('id')->pluck('ulid')->all();
        $plain = dlbFile('thuong');

        $library = Livewire::actingAs(dlbMediaUser())->test(Library::class)->set('picked', [$held[0]])->call('trashPicked');
        expect($library->get('toast'))->toStartWith('Tệp đã chọn đang dùng trong một tài liệu đã đăng');
        $library->set('picked', $held)->call('trashPicked');
        expect($library->get('toast'))->toStartWith('2 tệp đã chọn đang dùng trong các tài liệu đã đăng');
        $library->set('picked', [$held[0], $plain->ulid])->call('trashPicked')->assertSee('1 tệp đang dùng trong tài liệu đã đăng')->call('cancelTrash')
            ->set('picked', [...$held, $plain->ulid])->call('trashPicked')->assertSee('2 tệp đang dùng trong các tài liệu đã đăng');
    });
});

it('writes those counts in every language of the admin', function (string $locale): void {
    app()->setLocale($locale);
    foreach (['trash_none_document', 'ask_trash_kept_document', 'ask_trash_kept_document_ask'] as $key) {
        expect(trans_choice('media.lib.'.$key, 2, ['n' => '2']))->toContain('2')->not->toContain('|')->not->toContain('[')->not->toContain('{')->not->toContain('media.lib');
    }
})->with(['vi', 'en', 'zh', 'ja']);

it('sends a member who may not replace the file to somebody who can', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        dlbLive(dlbGroup(), dlbUser(), 'dang-hien');
        $held = Media::query()->where('slug', 'dang-hien')->sole();
        $plain = dlbFile('thuong');
        $own = dlbMediaUser('media.delete.own');
        Media::query()->update(['created_by' => $own->id]);
        $says = '1 tệp đang dùng trong tài liệu đã đăng nên giữ nguyên. Muốn thay tệp này, hãy nhờ người quản lý website.';

        $library = Livewire::actingAs($own)->test(Library::class)->set('picked', [$held->ulid])->call('trashPicked')->assertSet('toast', $says)
            ->set('picked', [$held->ulid, $plain->ulid])->call('trashPicked')->assertSet('askTrashOpen', true)
            ->assertSee($says)->assertDontSee('Hãy thay tệp khác');
        $library->call('confirmTrash')->assertSet('toast', __('media.lib.trashed', ['n' => '1']).' '.$says);
        expect(Media::onlyTrashed()->pluck('slug')->all())->toBe(['thuong']);
    });
});

it('advises to replace the file only to who can', function (array $rights, bool $support, bool $advised): void {
    app(Tenancy::class)->enter(1, function () use ($rights, $support, $advised): void {
        $member = dlbUser(...$rights);
        auth()->setUser($member);
        if ($support) {
            request()->setLaravelSession(app('session')->driver());
            app(SupportSession::class)->start(dlbUser(), $member, 1, 'xem giúp', now()->addHour());
        }

        expect(str_contains(MediaDeleteRights::documentsOnly(1, '1'), 'Hãy thay tệp khác'))->toBe($advised)
            ->and(str_contains(MediaDeleteRights::documentsKept(1, '1'), 'hãy nhờ người quản lý website'))->toBe(! $advised);
    });
})->with([
    'deletes any file and uploads' => [['media.view', 'media.delete.any', 'media.upload'], false, true],
    'deletes any file, uploads none' => [['media.view', 'media.delete.any'], false, false],
    'support staff signed in for a member' => [['media.view', 'media.delete.any', 'media.upload'], true, false],
]);

it('keeps the file in the picker too, and shows why', function (string $right, string $says): void {
    enableCatalog(); // the product editor draws its picker only with a shop
    app(Tenancy::class)->enter(1, function () use ($right, $says): void {
        dlbLive(dlbGroup(), dlbUser(), 'dang-hien');
        $held = Media::query()->where('slug', 'dang-hien')->sole();
        $plain = dlbFile('thuong');
        $user = dlbUser('catalog.view', 'catalog.manage', 'media.view', 'media.upload', $right);
        Media::query()->update(['created_by' => $user->id]);

        Livewire::actingAs($user)->test(Editor::class)->call('openImagePicker', 'gallery')
            ->set('pickerSelected', [$held->id, $plain->id])->call('pickerBulkDelete')
            ->assertSee('1 tệp đang dùng trong tài liệu đã đăng nên giữ nguyên. '.$says);
        expect(Media::onlyTrashed()->pluck('slug')->all())->toBe(['thuong']);
    });
})->with([
    'for who may replace it' => ['media.delete.any', 'Hãy thay tệp khác, hoặc gỡ tài liệu khỏi website trước.'],
    'for who may not' => ['media.delete.own', 'Muốn thay tệp này, hãy nhờ người quản lý website.'],
]);

it('still lets a published document\'s file be replaced, and never by a member who may only delete unused files', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        dlbLive(dlbGroup(), dlbUser());
        $any = dlbMediaUser();
        $own = dlbMediaUser('media.delete.own');
        Media::query()->where('slug', 'catalogue')->update(['created_by' => $own->id]);
        $may = static function (User $user, string $what): bool {
            auth()->setUser($user);

            return app(MediaDeleteRights::class)->{$what}(Media::query()->where('slug', 'catalogue'))->exists();
        };

        expect([$may($any, 'replaceable'), $may($any, 'trashable'), $may($own, 'replaceable'), $may($own, 'trashable')])->toBe([true, false, false, false]);
    });
});

it('takes another file in the place of a published document\'s, from the library\'s drawer', function (): void {
    Storage::fake('r2');
    Queue::fake();
    config(['media.storage_enforce' => false]);
    app(Tenancy::class)->enter(1, function (): void {
        $post = dlbLive(dlbGroup(), dlbUser());
        $file = Media::query()->where('slug', 'catalogue')->sole();
        $key = '_incoming/s1/01new.pdf';
        $bytes = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n%mới";
        Storage::disk('r2')->put($key, $bytes);
        Cache::put(PresignMediaUpload::ownershipKey($key), 1, now()->addMinutes(5));

        Livewire::actingAs(dlbMediaUser())->test(Library::class)->call('openDetail', $file->ulid)
            ->call('replaceDetail', $file->ulid, $key)->assertOk()->assertSet('toastTone', 'success');
        expect($file->fresh()?->hash)->toBe(hash('sha256', $bytes))->and(dlbFiles($post))->toBe([$file->ulid]);
    });
});

it('refuses a time for a document without its file, says so as for publishing now, and takes one with it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup());
        $time = app(SiteTime::class)->forDisplay(now()->addDays(2))?->format('Y-m-d\TH:i') ?? '';
        $list = Livewire::actingAs($user)->test(Index::class, ['section' => DocumentLibrary::KEY]);

        expect(fn () => app(TransitionEntryStatus::class)->handle($post->fresh(), EntryStatus::Scheduled, $user, now()->addDay()))->toThrow(IncompleteLegalDocumentException::class);
        $list->call('scheduleEntry', $post->ulid, $time)->assertDispatched('bs-toast', text: __('document_library.no_file'));
        expect($post->fresh()->only(['status', 'published_at']))->toBe(['status' => 'draft', 'published_at' => null]);

        dlbAttach($post->fresh(), dlbFile('catalogue'), $user);
        $list->call('scheduleEntry', $post->ulid, $time);
        expect($post->fresh()->status)->toBe('scheduled');
    });
});

it('refuses to approve a document for later without its file, and approves it with one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $user = dlbUser();
        $group = dlbGroup();
        app(InstantiateWorkflow::class)->handle('admin_approval', DocumentLibrary::KEY, active: true);
        $post = dlbPost($group, ['status' => 'pending', 'workflow_state' => 'pending']);
        $approve = static fn () => app(ApproveEntryForLater::class)->approve($post->fresh(), 'vi', $user, 'approve', now()->addHour());

        expect($approve)->toThrow(IncompleteLegalDocumentException::class)->and($post->fresh()->status)->toBe('pending');
        dlbAttach($post->fresh(), dlbFile('catalogue'), $user);
        $approve();
        expect($post->fresh()->status)->toBe('scheduled');
    });
});

it('says in the review inbox that a document without its file is not approved for later', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $approver = dlbUser();
        $group = dlbGroup();
        app(InstantiateWorkflow::class)->handle('admin_approval', DocumentLibrary::KEY, active: true);
        $post = dlbPost($group, ['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id]);
        $time = app(SiteTime::class)->forDisplay(now()->addDays(2))?->format('Y-m-d\TH:i') ?? '';
        $inbox = Livewire::actingAs($approver)->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $post->ulid);

        $inbox->call('approveLater', 'approve', $time)->assertReturned(null)
            ->assertHasErrors('inbox')->assertHasNoErrors('workflow')->assertSee(__('document_library.no_file'));
        expect($post->fresh()->only(['status', 'published_at']))->toBe(['status' => 'pending', 'published_at' => null]);

        dlbAttach($post->fresh(), dlbFile('catalogue'), $approver);
        $inbox->call('approveLater', 'approve', $time)->assertHasNoErrors();
        expect($post->fresh()->status)->toBe('scheduled');
    });
});

it('does not ask an official document for its facts when a time is set', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $post = dlbPost(dlbGroup(LegalDocumentSection::KEY));
        app(TransitionEntryStatus::class)->handle($post, EntryStatus::Scheduled, dlbUser(), now()->addDay());
        expect($post->fresh()->status)->toBe('scheduled');
    });
});

it('reads a stored time of a replacement outside a sensible range as none', function (string $at): void {
    app(Tenancy::class)->enter(1, function () use ($at): void {
        $post = dlbLive(dlbGroup(), dlbUser());
        $put = app(LegalDocumentFiles::class)->of([$post->id])[$post->id][0]['changed'];
        DB::update("update media set meta = jsonb_build_object(?::text, jsonb_build_array(jsonb_build_object('at', ?::jsonb))) where slug = 'catalogue'", [MediaKey::PREVIOUS_KEYS, $at]);

        expect(app(LegalDocumentFiles::class)->of([$post->id])[$post->id][0]['changed'])->toBe($put);
    });
})->with(['past every date' => ['1e40'], 'in milliseconds' => ['1764000000000']]);

/** From now on the address of a post holds its category's, so a move of the category changes it. */
function dlbAddressesFollow(): void
{
    SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => 'posts', 'value' => ['pattern' => 'category']]);
    app(PermalinkConfig::class)->flush();
}

/** Run $work once, the first time a query like $like has run on this request's own connection. */
function dlbOnce(string $like, Closure $work, ?string $bound = null): void
{
    $done = false;
    DB::listen(static function (QueryExecuted $query) use ($like, $work, $bound, &$done): void {
        if (! $done && $query->connectionName !== 'pgsql_beside' && str_contains($query->sql, $like)
            && ($bound === null || in_array($bound, $query->bindings, true))) {
            $done = true;
            $work();
        }
    });
}

/** Give $post its document, as staff did before the test. */
function dlbGive(Entry $post, Media $file): void
{
    Mediable::query()->create(['media_id' => $file->id, 'mediable_type' => 'entry', 'mediable_id' => $post->id, 'site_id' => 1, 'collection' => LegalDocumentFiles::COLLECTION, 'sort_order' => 0]);
}

it('puts no post live in the section its category left while the write waited, and does so at the next try', function (string $road): void {
    $made = app(Tenancy::class)->enter(1, function (): array {
        $made = dlbBare();
        dlbGive($made['draft'], dlbFile('nhap'));
        dlbGive($made['live'], dlbFile('dang-hien'));

        return $made;
    });
    $this->actingAs($made['user']);
    if ($road === 'published at its time') {
        app(Tenancy::class)->enter(1, static fn () => $made['draft']->update(['status' => 'scheduled', 'published_at' => now()->subMinute()]));
    }
    $write = static fn () => match ($road) {
        'published' => app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']),
        'published at its time' => app(PublishScheduledEntry::class)->handle($made['draft']->fresh()),
        'given a time' => app(TransitionEntryStatus::class)->handle($made['draft']->fresh(), EntryStatus::Scheduled, $made['user'], now()->addHour()),
        're-filed' => app(EntryCategoryWriter::class)->assign($made['live']->fresh(), [$made['news']->id], $made['user']),
    };

    app(Tenancy::class)->enter(1, function () use ($made, $road, $write): void {
        $sections = app(SectionResolver::class);
        expect($sections->forCategory($made['news']->fresh())['key'] ?? null)->toBe('posts');
        dlbBeside(static fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true));

        $before = $made['draft']->fresh()->status;
        expect(static fn () => DB::transaction($write))->toThrow(SectionChangedMeanwhileException::class);
        expect($made['draft']->fresh()->status)->toBe($before)
            ->and($made['live']->fresh()->primaryCategory()?->id)->not->toBe($made['news']->id)
            // forgotten: the next try judges the section the category is in now
            ->and($sections->forCategory($made['news']->fresh())['key'] ?? null)->toBe(DocumentLibrary::KEY);

        DB::transaction($write);
        expect($road === 're-filed' ? $made['live']->fresh()->primaryCategory()?->id : $made['draft']->fresh()->status)
            ->toBe(match ($road) {
                're-filed' => $made['news']->id,
                'given a time' => 'scheduled',
                default => 'published',
            });
    });
})->with(['published', 'published at its time', 'given a time', 're-filed']);

it('leaves a post due for the next run when its category changed section while the run waited', function (): void {
    $made = app(Tenancy::class)->enter(1, function (): array {
        $made = dlbBare();
        dlbGive($made['draft'], dlbFile('nhap'));
        $made['draft']->update(['status' => 'scheduled', 'published_at' => now()->subMinute()]);

        return $made;
    });
    $this->actingAs($made['user']);
    // the run has read the post's section, and not yet asked for the lock
    dlbOnce('from "workflows"', static fn () => dlbBeside(static fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true)));
    $status = static fn (): string => app(Tenancy::class)->enter(1, static fn (): string => Entry::query()->findOrFail($made['draft']->id)->status);

    Exceptions::fake();
    $this->artisan('entries:publish-due');
    expect($status())->toBe('scheduled');
    Exceptions::assertNothingReported();   // a colleague's ordinary work, not a fault

    $this->artisan('entries:publish-due')->assertSuccessful();
    expect($status())->toBe('published');
});

it('lets no approval of the old section count when the category changed section meanwhile', function (string $road): void {
    app(Tenancy::class)->enter(1, function () use ($road): void {
        $made = dlbBare();
        dlbGive($made['draft'], dlbFile('nhap'));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $made['draft']->update(['status' => 'pending', 'workflow_state' => 'pending']);
        // the change of the sections the write waited for is done when the lock is given
        dlbOnce('pg_advisory_xact_lock_shared', static fn () => DB::update('update taxonomies set parent_id = ?, path = (select path from taxonomies where id = ?) || id::text::ltree where id = ?', [$made['group']->id, $made['group']->id, $made['news']->id]));

        expect(static fn () => DB::transaction(static fn () => $road === 'now'
            ? app(ApplyEntryWorkflowTransition::class)->handle($made['draft']->fresh(), 'vi', $made['user'], 'approve')
            : app(ApproveEntryForLater::class)->approve($made['draft']->fresh(), 'vi', $made['user'], 'approve', now()->addHour())))
            ->toThrow(InvalidTransitionException::class);
        expect($made['draft']->fresh()->status)->toBe('pending');
    });
})->with(['now', 'later']);

it('takes the lock of the sections for another main category alone', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $made = dlbBare();
        $locks = static function (Closure $write): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $write();
            DB::disableQueryLog();

            return count(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock_shared')));
        };
        $assign = static fn (array $categories) => app(EntryCategoryWriter::class)->assign($made['draft']->fresh(), $categories, $made['user']);

        expect($locks(static fn () => $assign([$made['news']->id])))->toBe(0)
            ->and($locks(static fn () => $assign([$made['news']->id, $made['group']->id])))->toBe(0)
            ->and($locks(static fn () => $assign([$made['group']->id])))->toBe(1);

        // and a draft that saves itself
        $made['user']->givePermissionTo('entries.view');
        $editor = Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['draft']->ulid])->set('title', 'Tên mới');
        expect($locks(static fn () => $editor->call('autosave')->assertHasNoErrors()))->toBe(0)
            ->and($made['draft']->fresh()->translationFor('vi')?->title)->toBe('Tên mới');
    });
});

it('refuses a category whose posts lack a file before it locks any of them', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $made = dlbComing();
        $this->actingAs($made['user']);
        dlbPost($made['news'], ['status' => 'published', 'published_at' => now()->subDay()]);
        dlbPost($made['news'], ['status' => 'published', 'published_at' => now()->subDay()])->delete();
        // a section of its own inside the branch keeps its posts: they are not counted
        $nested = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $made['news']->id]);
        $nested->translations()->create(['locale' => 'vi', 'name' => 'Riêng', 'slug' => 'rieng']);
        ContentSection::query()->create(['key' => 'rieng', 'label' => 'rieng', 'entry_type' => 'post', 'taxonomy_id' => $nested->id, 'permission_prefix' => 'entries', 'sort_order' => 3]);
        dlbPost($nested->fresh(), ['status' => 'published', 'published_at' => now()->subDay()]);
        $root = Taxonomy::query()->findOrFail($made['group']->parent_id);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $refused = null;
        try {
            DB::transaction(static fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $root, 0, true));
        } catch (TaxonomyChangeRejectedException $refusal) {
            $refused = [$refusal->reason, $refusal->count];
        }
        DB::disableQueryLog();
        $locks = array_filter(DB::getQueryLog(), static fn (array $query): bool => $query['bindings'] === ['document_sections:1'] || str_contains($query['query'], 'for key share')
            || (str_contains($query['query'], 'from "entries"') && str_contains($query['query'], 'for update')));

        expect($refused)->toBe(['documents_no_file', 2])->and(array_values($locks))->toBe([]);

        // without them it moves, the nested section's own post and all
        Entry::withTrashed()->where('status', 'published')->whereDoesntHave('taxonomies', static fn ($q) => $q->whereKey($nested->id))->whereKeyNot($made['post']->id)->update(['status' => 'draft']);
        app(MoveTaxonomy::class)->handle($made['news']->fresh(), $root, 0, true);
        expect($made['news']->fresh()->parent_id)->toBe($root->id);
    });
});

it('locks every post whose address may follow the category before the lock of the sections', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $made = dlbComing();
        $this->actingAs($made['user']);
        dlbAddressesFollow();
        dlbPost($made['news'], ['status' => 'published', 'published_at' => now()->subDay()]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $reason = dlbReason(static fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true));
        DB::disableQueryLog();
        $sql = array_column(DB::getQueryLog(), 'query');
        $every = array_key_first(array_filter($sql, static fn (string $query): bool => str_contains($query, 'from "entries"') && str_contains($query, 'for update) as "held"') && ! str_contains($query, 'mediables')));
        $lock = array_key_first(array_filter(DB::getQueryLog(), static fn (array $query): bool => $query['bindings'] === ['document_sections:1']));

        expect($reason)->toBe('documents_no_file')
            ->and($every)->not->toBeNull()
            ->and($lock)->toBeGreaterThan($every);
        // no post is locked by the change once it holds the sections
        expect(array_filter(array_slice($sql, (int) $lock), static fn (string $query): bool => str_contains($query, 'from "entries"') && str_contains($query, 'for update')))->toBe([]);
    });
});

it('keeps the file of a post that went live while the category waited to come in', function (): void {
    $made = app(Tenancy::class)->enter(1, function (): array {
        $made = dlbComing();
        $made['draft'] = dlbPost($made['news']);
        $made['its'] = dlbFile('moi-dang');
        dlbGive($made['draft'], $made['its']);

        return $made;
    });
    $this->actingAs($made['user']);
    // the posts and their files are held, the lock of the sections is not asked for yet
    dlbOnce('for key share skip locked', static fn () => dlbBeside(static fn () => app(PublishEntry::class)->handle(Entry::query()->findOrFail($made['draft']->id), 'vi', $made['user'])));
    $stopped = null;
    dlbOnce('as "unfinished"', static function () use ($made, &$stopped): void {
        $stopped = dlbStopped(static fn () => app(TrashMedia::class)->trash(Media::query()->whereKey($made['its']->id)->get()));
    });

    app(Tenancy::class)->enter(1, static fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true));

    expect($stopped)->toContain('lock timeout')->toContain('"media"');
    app(Tenancy::class)->enter(1, function () use ($made): void {
        expect($made['draft']->fresh()->status)->toBe('published')
            ->and($made['news']->fresh()->parent_id)->toBe($made['group']->id)
            ->and(app(TrashMedia::class)->trash(Media::query()->whereKey($made['its']->id)->get()))->toBeEmpty()
            ->and($made['its']->fresh()->deleted_at)->toBeNull();
    });
});

it('keeps the file of a live post filed under a category while it waited to lift its sub-categories and send its posts to the library', function (): void {
    $made = app(Tenancy::class)->enter(1, function (): array {
        $made = dlbComing();
        dlbAddressesFollow();
        dlbUnder($made['news'], 'con', 0);
        $elsewhere = dlbUnder(Taxonomy::query()->findOrFail($made['news']->parent_id), 'cho-khac');
        $made['its'] = dlbFile('moi-xep');
        dlbGive(dlbPost($made['news']), dlbFile('co-san'));
        $made['filed'] = dlbPost($elsewhere, ['status' => 'published', 'published_at' => now()->subDay()]);
        dlbGive($made['filed'], $made['its']);

        return $made;
    });
    $this->actingAs($made['user']);
    // the posts and their files are held, the lock of the sections is not asked for yet
    dlbOnce('for key share skip locked', static fn () => dlbBeside(static fn () => app(EntryCategoryWriter::class)->assign(Entry::query()->findOrFail($made['filed']->id), [$made['news']->id], null)));
    $stopped = null;
    dlbOnce('as "unfinished"', static function () use ($made, &$stopped): void {
        $stopped = dlbStopped(static fn () => app(TrashMedia::class)->trash(Media::query()->whereKey($made['its']->id)->get()));
    });

    app(Tenancy::class)->enter(1, static fn () => app(DeleteTaxonomy::class)->handle($made['news']->fresh(), CategoryItemsOnDelete::Reassign, $made['group']->fresh(), CategoryChildrenOnDelete::Lift, true));

    expect($stopped)->toContain('lock timeout')->toContain('"media"');
    app(Tenancy::class)->enter(1, function () use ($made): void {
        expect($made['filed']->fresh()->primaryCategory()?->id)->toBe($made['group']->id)
            ->and($made['its']->fresh()->deleted_at)->toBeNull();
    });
});

/**
 * A draft whose category is about to move to $to: out of the library, to another section, or to another place in its
 * own one. The addresses of all these sections hold every category above the post, in Vietnamese and in English.
 *
 * @return array{user: User, draft: Entry, category: Taxonomy, to: Taxonomy, was: string, becomes: string}
 */
function dlbMoving(string $move): array
{
    $from = $move === 'out of the library' ? DocumentLibrary::KEY : 'posts';
    $category = dlbGroup($from);
    if ($move === 'to another place in its section') {
        $to = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1, 'parent_id' => $category->parent_id]);
        $to->translations()->create(['locale' => 'vi', 'name' => 'Nhóm khác', 'slug' => 'nhom-khac']);
        $above = '/posts/nhom-khac';
    } else {
        $to = dlbGroup('tin-khac');
        $above = '/tin-khac/nhom-tin-khac';
    }
    foreach (Taxonomy::query()->with('translations')->get() as $each) {
        $each->translations()->create(['locale' => 'en', 'name' => 'EN', 'slug' => 'en-'.$each->translationFor('vi')?->slug]);
    }
    foreach (ContentSection::query()->pluck('key') as $key) {
        SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => $key, 'value' => ['pattern' => 'category_path']]);
    }
    app(PermalinkConfig::class)->flush();
    $draft = dlbPost($category);
    $draft->translations()->create(['locale' => 'en', 'title' => 'Catalogue', 'slug' => 'en-tl-'.$draft->id, 'status' => 'draft', 'body' => ['blocks' => []]]);
    dlbGive($draft, dlbFile('nhap'));

    return ['user' => dlbUser(), 'draft' => $draft, 'category' => $category, 'to' => $to->fresh(),
        'was' => "/{$from}/nhom-{$from}/tl-{$draft->id}", 'becomes' => "{$above}/nhom-{$from}/tl-{$draft->id}"];
}

/** The change dlbMoving() is about, on the connection of whoever runs it. */
function dlbMove(array $made, bool $confirmed = true): void
{
    app(MoveTaxonomy::class)->handle(Taxonomy::query()->findOrFail($made['category']->id), Taxonomy::query()->findOrFail($made['to']->id), 0, $confirmed);
}

/** Where visitors find $post, and where its address $was sends them. @return array{string|null, string|null} */
function dlbAddress(Entry $post, string $was, string $locale = 'vi'): array
{
    return [SiteRoute::query()->where('entry_id', $post->id)->where('locale', $locale)->value('path'),
        Redirect::query()->where('locale', $locale)->where('from_path', $was)->where('status_code', 301)->value('to_path')];
}

it('leaves no post at the address its category had while the post was being put on the website', function (string $move): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => dlbMoving($move));
    $this->actingAs($made['user']);
    $stopped = null;
    // the moment the post goes live: its category has been read, its address is not written yet
    dlbOnce('update "entries"', static function () use ($made, &$stopped): void {
        $stopped = dlbStopped(static fn () => dlbMove($made));
    }, 'published');

    app(Tenancy::class)->enter(1, static fn () => app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']));
    if ($stopped !== 'nothing') {
        app(Tenancy::class)->enter(1, static fn () => dlbMove($made));   // it waited until the post was live
    }

    app(Tenancy::class)->enter(1, function () use ($made): void {
        expect($made['category']->fresh()->parent_id)->toBe($made['to']->id)
            ->and(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], $made['becomes']]);
    });
    expect($stopped)->toContain('lock timeout')->toContain('pg_advisory_xact_lock(');
})->with(['out of the library', 'to another section', 'to another place in its section']);

it('gives a post that went live while its category waited to move the new address, in every language', function (string $move): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => dlbMoving($move));
    $this->actingAs($made['user']);
    // the posts of the category are held, the lock of the sections is not asked for yet
    dlbOnce(' as "held"', static fn () => dlbBeside(static function () use ($made): void {
        foreach (['vi', 'en'] as $locale) {
            app(PublishEntry::class)->handle(Entry::query()->findOrFail($made['draft']->id), $locale, $made['user']);
        }
    }));

    app(Tenancy::class)->enter(1, static fn () => dlbMove($made));

    app(Tenancy::class)->enter(1, function () use ($made): void {
        $english = static fn (string $path): string => str_replace('/', '/en-', $path);
        expect($made['draft']->fresh()->status)->toBe('published')
            ->and(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], $made['becomes']])
            ->and(dlbAddress($made['draft'], $english($made['was']), 'en'))->toBe([$english($made['becomes']), $english($made['becomes'])])
            ->and(AuditLog::query()->where('action', 'cms.taxonomy.moved')->where('auditable_id', $made['category']->id)->latest('id')->first()?->meta['routes_moved'] ?? null)->toBe(2);
    });
})->with(['out of the library', 'to another section', 'to another place in its section']);

it('asks again about a post filed under the category while it waited to move', function (bool $governed, string $reason): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($governed): array {
        $made = dlbMoving('to another section');
        $made['draft']->assignCategories([$made['to']->id]);   // no post in the category yet
        $governed && app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        return $made;
    });
    $this->actingAs($made['user']);
    dlbOnce('select distinct "entry_id" from "entry_taxonomies"', static fn () => dlbBeside(static fn () => app(EntryCategoryWriter::class)->assign(Entry::query()->findOrFail($made['draft']->id), [$made['category']->id], null)));

    app(Tenancy::class)->enter(1, function () use ($made, $governed, $reason): void {
        expect(dlbReason(static fn () => dlbMove($made, confirmed: $governed)))->toBe($reason)
            ->and($made['category']->fresh()->parent_id)->toBe($made['category']->parent_id);
    });
})->with(['its section is left' => [false, 'section_changed'], 'the approval of its section is left' => [true, 'workflow_governed']]);

it('puts no post live at the address of the place its category has just left', function (string $road): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => dlbMoving('to another place in its section'));
    $this->actingAs($made['user']);
    if ($road === 'published at its time') {
        app(Tenancy::class)->enter(1, static fn () => $made['draft']->update(['status' => 'scheduled', 'published_at' => now()->subMinute()]));
    }
    $publish = static fn () => $road === 'published'
        ? app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user'])
        : app(PublishScheduledEntry::class)->handle($made['draft']->fresh());
    // the change is done between the read of the post's category and the lock
    dlbOnce('from "workflows"', static fn () => dlbBeside(static fn () => dlbMove($made)));

    app(Tenancy::class)->enter(1, function () use ($made, $publish): void {
        $before = $made['draft']->fresh()->status;
        expect(static fn () => DB::transaction($publish))->toThrow(SectionChangedMeanwhileException::class);
        expect($made['draft']->fresh()->status)->toBe($before);

        DB::transaction($publish);
        expect(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], null]);
    });
})->with(['published', 'published at its time']);

it('keeps the posts being published waiting only for a move that changes their section or their address', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $this->actingAs(dlbUser());
        $news = dlbGroup('posts');
        $other = dlbGroup('tin-khac');
        $category = static function (?int $under, string $slug, string $vocabulary = 'post_cat'): Taxonomy {
            $made = Taxonomy::query()->create(['vocabulary' => $vocabulary, 'position' => 1, 'parent_id' => $under]);
            $made->translations()->create(['locale' => 'vi', 'name' => $slug, 'slug' => $slug]);

            return $made->fresh();
        };
        $beside = $category($news->parent_id, 'ben-canh');
        [$machines, $parts] = [$category(null, 'may', 'product_cat'), $category(null, 'phu-tung', 'product_cat')];
        $waits = static function (Taxonomy $moved, ?Taxonomy $under, int $position = 0): bool {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(MoveTaxonomy::class)->handle($moved->fresh(), $under?->fresh(), $position, true);
            DB::disableQueryLog();

            return array_filter(DB::getQueryLog(), static fn (array $query): bool => $query['bindings'] === ['document_sections:1']) !== [];
        };
        $root = Taxonomy::query()->findOrFail($news->parent_id);

        // no address holds a category: only another section counts
        expect($waits($news, $root, 1))->toBeFalse()
            ->and($waits($news, $beside))->toBeFalse()
            ->and($waits($parts, $machines))->toBeFalse()
            ->and($waits($news, $other))->toBeTrue()
            ->and($waits($news, null))->toBeTrue()
            ->and($waits($news, $root))->toBeTrue();

        dlbAddressesFollow();
        expect($waits($news, $root, 1))->toBeFalse()
            ->and($waits($news, $beside))->toBeTrue()
            ->and($waits($parts, null))->toBeFalse();
    });
});

/** The addresses of each section from now on. @param array<string, string> $patterns the pattern by section; "base" puts the section's key in front */
function dlbPatterns(array $patterns): void
{
    foreach ($patterns as $key => $pattern) {
        SiteSetting::query()->updateOrCreate(['group_name' => 'permalinks', 'key' => $key], ['value' => ['pattern' => $pattern, ...($pattern === 'base' ? ['base' => $key] : [])]]);
    }
    app(PermalinkConfig::class)->flush();
}

/** A category under $under. */
function dlbUnder(?Taxonomy $under, string $slug, int $position = 1): Taxonomy
{
    $made = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => $position, 'parent_id' => $under?->id]);
    $made->translations()->create(['locale' => 'vi', 'name' => $slug, 'slug' => $slug]);

    return $made->fresh();
}

it('says «try again» to an approval whose category went to another place in its section meanwhile, and approves it then', function (string $road): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbMoving('to another place in its section');
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $made['draft']->update(['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id]);

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made, $road): void {
        $page = match ($road) {
            'action' => null,
            'inbox' => Livewire::actingAs($made['user'])->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $made['draft']->ulid),
            'editor' => Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['draft']->ulid]),
            default => Livewire::actingAs($made['user'])->test(Index::class, ['section' => 'posts']),
        };
        $approve = static fn () => match ($road) {
            'action' => DB::transaction(static fn () => app(ApplyEntryWorkflowTransition::class)->handle($made['draft']->fresh(), 'vi', $made['user'], 'approve')),
            'inbox' => $page->call('apply', 'approve'),
            'editor' => $page->call('applyTransition', 'approve'),
            'list' => $page->call('applyTransition', $made['draft']->ulid, 'approve'),
            'bulk' => $page->set('selected', [$made['draft']->ulid])->call('bulkTransition', 'approve'),
        };
        $stored = static fn (): array => [(array) DB::table('entries')->where('id', $made['draft']->id)->first(['status', 'workflow_state', 'published_at']), DB::table('workflow_log')->count()];
        $before = $stored();
        Exceptions::fake();
        // the post's row is locked and its category read; the lock of the sections is not asked for yet
        dlbOnce('insert into "workflow_log"', static fn () => dlbBeside(static fn () => dlbMove($made)));

        if ($road === 'action') {
            expect($approve)->toThrow(static function (SectionChangedMeanwhileException $changed): void {
                expect($changed->placeOnly)->toBeTrue();
            });
        } else {
            $approve();
        }
        match ($road) {
            'action' => null,
            'inbox' => $page->assertHasErrors('inbox')->assertSee(__('entries.conflict_again')),
            'editor' => $page->assertHasErrors('workflow')->assertSee(__('entries.conflict_again')),
            default => $page->assertDispatched('bs-toast', text: __($road === 'bulk' ? 'entries.bulk_conflict' : 'entries.conflict_again')),
        };
        expect($stored())->toBe($before)
            ->and($made['category']->fresh()->parent_id)->toBe($made['to']->id);
        Exceptions::assertNothingReported();   // a colleague's ordinary work, not a fault

        $approve();
        expect($made['draft']->fresh()->status)->toBe('published')
            ->and(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], null]);
    });
})->with(['action', 'inbox', 'editor', 'list', 'bulk']);

it('puts a post live at the address of now when a category higher up than its own moved meanwhile', function (string $moved, string $road): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($moved, $road): array {
        $made = dlbMoving('to another place in its section');
        $home = $made['category'];
        $path = '/posts/nhom-posts';
        if ($moved === 'the root of the section') {
            $made['category'] = Taxonomy::query()->findOrFail($home->parent_id);
        } else {
            $home = dlbUnder($made['category'], 'con', 0);
            $path .= '/con';
        }
        $made['to'] = dlbUnder(null, 'tren');
        if ($moved === 'the category above its own') {
            // a second category at the top that the same section covers
            ContentSection::query()->where('key', 'posts')->sole()->categories()->create(['taxonomy_id' => $made['to']->id]);
        }
        $draft = dlbPost($home);
        if ($road === 'approved') {
            app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
            $draft->update(['status' => 'pending', 'workflow_state' => 'pending']);
        }

        return [...$made, 'draft' => $draft, 'was' => "{$path}/tl-{$draft->id}",
            'becomes' => ($moved === 'the root of the section' ? '/tren/posts/nhom-posts' : '/tren/nhom-posts/con')."/tl-{$draft->id}"];
    });
    $this->actingAs($made['user']);
    // the post's category has been read, the lock of the sections is not asked for yet
    dlbOnce($road === 'approved' ? 'insert into "workflow_log"' : 'from "workflows"', static fn () => dlbBeside(static fn () => dlbMove($made)));

    app(Tenancy::class)->enter(1, function () use ($made, $road): void {
        $road === 'approved'
            ? app(ApplyEntryWorkflowTransition::class)->handle($made['draft']->fresh(), 'vi', $made['user'], 'approve')
            : app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']);

        expect($made['category']->fresh()->parent_id)->toBe($made['to']->id)
            ->and($made['draft']->fresh()->status)->toBe('published')
            ->and(app(SectionResolver::class)->forEntry($made['draft']->fresh())['key'] ?? null)->toBe('posts')
            ->and(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], null]);
    });
})->with(['the category above its own', 'the root of the section'])->with(['published', 'approved']);

/**
 * A draft whose category is about to give its posts another address without moving: by a new slug, or as the category
 * above its own goes, which lifts it. The addresses hold every category above the post, in Vietnamese and in English.
 *
 * @return array{user: User, draft: Entry, home: Taxonomy, category: Taxonomy, to: Taxonomy, was: string, becomes: string, change: string}
 */
function dlbReaddressing(string $change): array
{
    $made = [...dlbMoving('to another place in its section'), 'change' => $change];
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
    if ($change === 'renamed') {
        return [...$made, 'home' => $made['category'], 'becomes' => "/posts/nhom-moi/tl-{$made['draft']->id}"];
    }
    $home = dlbUnder($made['category'], 'con', 0);
    $home->translations()->create(['locale' => 'en', 'name' => 'EN', 'slug' => 'en-con']);
    $draft = dlbPost($home);
    $draft->translations()->create(['locale' => 'en', 'title' => 'Catalogue', 'slug' => 'en-tl-'.$draft->id, 'status' => 'draft', 'body' => ['blocks' => []]]);

    return [...$made, 'home' => $home, 'draft' => $draft, 'was' => "/posts/nhom-posts/con/tl-{$draft->id}", 'becomes' => "/posts/con/tl-{$draft->id}"];
}

/** The change dlbReaddressing() is about, on the connection of whoever runs it. */
function dlbReaddress(array $made): void
{
    $category = Taxonomy::query()->findOrFail($made['category']->id);
    $to = Taxonomy::query()->findOrFail($made['to']->id);
    match ($made['change']) {
        'renamed' => app(UpdateTaxonomy::class)->handle($category, new TaxonomyData(slugs: ['vi' => 'nhom-moi', 'en' => 'en-nhom-moi'])),
        'lifted' => app(DeleteTaxonomy::class)->handle($category, CategoryItemsOnDelete::Reassign, $to, CategoryChildrenOnDelete::Lift),
        'merged' => app(MergeTaxonomy::class)->handle($category, $to),
    };
}

it('leaves no post at the address its category had before a new slug or a lift, while the post was being put on the website', function (string $change): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => dlbReaddressing($change));
    $this->actingAs($made['user']);
    $stopped = null;
    // the post has just been given the address of before, and nobody else can see it yet
    dlbOnce('insert into "routes"', static function () use ($made, &$stopped): void {
        $stopped = dlbStopped(static fn () => dlbReaddress($made));
    }, $made['was']);

    app(Tenancy::class)->enter(1, static fn () => app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']));
    if ($stopped !== 'nothing') {
        app(Tenancy::class)->enter(1, static fn () => dlbReaddress($made));   // it waited until the post was live
    }

    app(Tenancy::class)->enter(1, static fn () => expect(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], $made['becomes']]));
    expect($stopped)->toContain('lock timeout')->toContain('pg_advisory_xact_lock(');
})->with(['renamed', 'lifted', 'merged']);

it('gives a post that went live while its category waited for a new slug or a lift the new address, in every language', function (string $change): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($change): array {
        $made = dlbReaddressing($change);
        dlbPost($made['home'], ['status' => 'published', 'published_at' => now()->subDay()]);

        return $made;
    });
    $this->actingAs($made['user']);
    // the posts of before are held, the lock of the sections is not asked for yet
    dlbOnce('for update', static fn () => dlbBeside(static function () use ($made): void {
        foreach (['vi', 'en'] as $locale) {
            app(PublishEntry::class)->handle(Entry::query()->findOrFail($made['draft']->id), $locale, $made['user']);
        }
    }));

    app(Tenancy::class)->enter(1, static fn () => dlbReaddress($made));

    app(Tenancy::class)->enter(1, function () use ($made): void {
        $english = static fn (string $path): string => str_replace('/', '/en-', $path);
        expect($made['draft']->fresh()->status)->toBe('published')
            ->and(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], $made['becomes']])
            ->and(dlbAddress($made['draft'], $english($made['was']), 'en'))->toBe([$english($made['becomes']), $english($made['becomes'])]);
    });
})->with(['renamed', 'lifted', 'merged']);

it('tells a post to try again that goes live during a new slug or a lift, and gives it the new address then', function (string $change): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => dlbReaddressing($change));
    $this->actingAs($made['user']);
    $publish = static fn () => app(PublishEntry::class)->handle(Entry::query()->findOrFail($made['draft']->id), 'vi', $made['user']);
    $stopped = null;
    dlbOnce($change === 'renamed' ? 'update "taxonomy_translations"' : 'update "taxonomies"', static function () use ($publish, &$stopped): void {
        $stopped = dlbStopped($publish);
    });

    app(Tenancy::class)->enter(1, static fn () => dlbReaddress($made));
    expect($stopped)->toStartWith(CategoryMoveUnderWayException::class);

    app(Tenancy::class)->enter(1, function () use ($made, $publish): void {
        $publish();
        expect(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], null]);
    });
})->with(['renamed', 'lifted', 'merged']);

it('writes the address of now for a post whose category got a new slug or was lifted after the post was read', function (string $change, string $road): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($change, $road): array {
        $made = dlbReaddressing($change);
        match ($road) {
            'published at its time' => $made['draft']->update(['status' => 'scheduled', 'published_at' => now()->subMinute()]),
            'approved' => $made['draft']->update(['status' => 'pending', 'workflow_state' => 'pending']),
            'filed there while live' => $made['draft']->assignCategories([$made['to']->id]),
            default => null,
        };
        in_array($road, ['filed there while live', 'another link while live'], true) && app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']);
        $road === 'approved' && app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        return $made;
    });
    $this->actingAs($made['user']);

    app(Tenancy::class)->enter(1, function () use ($made, $road): void {
        $post = $made['draft'];
        $guarded = ! str_ends_with($road, 'while live');
        $page = $guarded ? null : Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $post->ulid])->set('title', 'Tên mới');
        $road === 'filed there while live' && $page->set('categoryId', $made['home']->id);
        $road === 'another link while live' && $page->set('slug', 'moi');
        app(SectionResolver::class)->flush();
        // the change is done between the read of the post's category and the lock
        dlbOnce(match ($road) {
            'approved' => 'insert into "workflow_log"',
            'filed there while live' => 'insert into "entry_taxonomies"',
            default => 'from "workflows"',
        }, static fn () => dlbBeside(static fn () => dlbReaddress($made)));
        $write = static fn () => match ($road) {
            'published' => app(PublishEntry::class)->handle($post->fresh(), 'vi', $made['user']),
            'published at its time' => app(PublishScheduledEntry::class)->handle($post->fresh()),
            'approved' => app(ApplyEntryWorkflowTransition::class)->handle($post->fresh(), 'vi', $made['user'], 'approve'),
            default => $page->call('publish')->assertHasNoErrors(),
        };
        if ($guarded && $made['change'] !== 'renamed') {
            // its category stands directly under another one now
            expect(static fn () => DB::transaction($write))->toThrow(SectionChangedMeanwhileException::class);
        }
        DB::transaction($write);

        $becomes = $road === 'another link while live' ? str_replace('tl-'.$post->id, 'moi', $made['becomes']) : $made['becomes'];
        $before = $road === 'filed there while live' ? "/posts/nhom-khac/tl-{$post->id}" : $made['was'];
        expect($post->fresh()->status)->toBe('published')
            ->and(dlbAddress($post, $before))->toBe([$becomes, $guarded ? null : $becomes]);
    });
})->with(['renamed', 'lifted'])->with(['published', 'published at its time', 'approved', 'filed there while live', 'another link while live']);

it('locks the posts whose address follows a new slug or a lift in one order, then the sections, then writes', function (string $change): void {
    app(Tenancy::class)->enter(1, function () use ($change): void {
        $made = dlbReaddressing($change);
        $this->actingAs($made['user']);
        app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']);
        $held = [$made['draft']->id];
        if ($change !== 'renamed') {
            // a draft in the category that goes, older than the live post of the lifted one, and one younger
            $held = [Entry::query()->where('type', 'post')->min('id'), ...$held, dlbPost($made['category'])->id];
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        dlbReaddress($made);
        DB::disableQueryLog();
        $log = DB::getQueryLog();
        $locks = array_filter($log, static fn (array $query): bool => str_contains($query['query'], 'from "entries"') && str_contains($query['query'], 'for update'));
        $first = static fn (Closure $is): ?int => array_key_first(array_filter($log, $is));
        $posts = array_key_first($locks);
        $sections = $first(static fn (array $query): bool => $query['bindings'] === ['document_sections:1']);
        $write = $first(static fn (array $query): bool => preg_match('/^\s*(update|insert into) "?(taxonom|routes|redirects|entry_taxonomies)/i', $query['query']) === 1);
        $ids = static function (array $query): array {
            preg_match('/"id" in \(([\d, ?]+)\)/', $query['query'], $in);

            return str_contains($in[1] ?? '?', '?') ? array_values(array_filter($query['bindings'], is_int(...))) : array_map(intval(...), explode(',', $in[1]));
        };

        expect($posts)->not->toBeNull()
            ->and($first(static fn (array $query): bool => $query['bindings'] === ['taxonomies:1']))->toBeLessThan($posts)
            ->and($ids($log[$posts]))->toBe($held)
            ->and($sections)->toBeGreaterThan($posts)
            ->and($write)->toBeGreaterThan($sections);
        // once it holds the sections, the change locks no post it did not hold before
        foreach ($locks as $at => $query) {
            $at > $sections && expect(array_diff(array_filter($query['bindings'], static fn (mixed $bound): bool => $bound !== 1), $held))->toBe([]);
        }
        expect(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], $made['becomes']]);
    });
})->with(['renamed', 'lifted', 'merged']);

it('asks again about a post filed under the category that goes while its sub-categories waited to be lifted', function (bool $governed, string $reason, bool $placed = true): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($governed): array {
        $made = dlbMoving('to another section');
        dlbUnder($made['category'], 'con', 0);
        $made['draft']->assignCategories([$made['to']->id]);   // no post in the category yet
        $governed && app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        return $made;
    });
    $this->actingAs($made['user']);
    dlbOnce('select distinct "entry_id" from "entry_taxonomies"', static fn () => dlbBeside(static fn () => app(EntryCategoryWriter::class)->assign(Entry::query()->findOrFail($made['draft']->id), [$made['category']->id], null)));

    app(Tenancy::class)->enter(1, function () use ($made, $governed, $reason, $placed): void {
        expect(dlbReason(static fn () => app(DeleteTaxonomy::class)->handle($made['category']->fresh(), $placed ? CategoryItemsOnDelete::Reassign : null, $placed ? $made['to']->fresh() : null, CategoryChildrenOnDelete::Lift, $governed)))->toBe($reason)
            ->and($made['category']->fresh())->not->toBeNull();
    });
})->with(['its section is left' => [false, 'section_changed'], 'the approval of its section is left' => [true, 'workflow_governed'],
    'nobody was asked where it goes' => [false, 'has_items', false]]);

it('waits for no post and locks none for a new name, or for a slug or a lift that no address of a post holds', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $this->actingAs(dlbUser());
        $news = dlbGroup('posts');
        $root = Taxonomy::query()->findOrFail($news->parent_id);
        dlbPost($news, ['status' => 'published', 'published_at' => now()->subDay()]);
        $product = static function (?int $under, string $slug): Taxonomy {
            $made = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 1, 'parent_id' => $under]);
            $made->translations()->create(['locale' => 'vi', 'name' => $slug, 'slug' => $slug]);

            return $made->fresh();
        };
        $waits = static function (Closure $change): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $change();
            DB::disableQueryLog();
            $log = DB::getQueryLog();

            return [array_filter($log, static fn (array $query): bool => $query['bindings'] === ['document_sections:1']) !== [],
                array_filter($log, static fn (array $query): bool => str_contains($query['query'], 'from "entries"') && str_contains($query['query'], 'for update')) !== []];
        };
        $save = static fn (Taxonomy $category, TaxonomyData $data): array => $waits(static fn () => app(UpdateTaxonomy::class)->handle($category->fresh(), $data));
        // a category with one below it, which holds a live post, goes
        $lift = static function (bool $below = true) use ($root, $waits): array {
            $middle = dlbUnder($root, 'giua');
            $below && dlbPost(dlbUnder($middle, 'duoi-'.$middle->id), ['status' => 'published', 'published_at' => now()->subDay()]);

            return $waits(static fn () => app(DeleteTaxonomy::class)->handle($middle, children: $below ? CategoryChildrenOnDelete::Lift : null));
        };
        $products = static function () use ($product, $waits): array {
            $above = $product(null, 'may');
            $product($above->id, 'phu-tung-'.$above->id);

            return $waits(static fn () => app(DeleteTaxonomy::class)->handle($above, children: CategoryChildrenOnDelete::Lift));
        };
        [$none, $both] = [[false, false], [true, true]];

        expect($save($news, new TaxonomyData(slugs: ['vi' => 'mot'])))->toBe($none)->and($lift())->toBe($none);

        dlbPatterns(['posts' => 'base']);   // holds no category, but may change as a post changes section
        expect($save($news, new TaxonomyData(slugs: ['vi' => 'hai'])))->toBe($none);

        dlbPatterns(['posts' => 'category_path', 'products' => 'category_path']);
        $machines = $product(null, 'thiet-bi');
        expect($save($news, new TaxonomyData(names: ['vi' => 'Tên mới'], slugs: ['vi' => 'hai'], descriptions: ['vi' => 'Lời'])))->toBe($none)
            ->and($save($machines, new TaxonomyData(slugs: ['vi' => 'thiet-bi-moi'])))->toBe($none)
            ->and($products())->toBe($none)
            ->and($lift(below: false))->toBe($none)
            ->and($save($news, new TaxonomyData(slugs: ['vi' => 'ba'])))->toBe($both)
            ->and($lift())->toBe($both);
    });
});

it('takes the live posts along when the root of their section moves, and waits for the posts being published', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbMoving('to another place in its section');
        app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']);
        $made['late'] = dlbPost($made['category']);

        return [...$made, 'category' => Taxonomy::query()->findOrFail($made['category']->parent_id), 'to' => dlbUnder(null, 'tren')];
    });
    $this->actingAs($made['user']);
    $stopped = null;
    dlbOnce('update "entries"', static function () use ($made, &$stopped): void {
        $stopped = dlbStopped(static fn () => dlbMove($made));
    }, 'published');
    app(Tenancy::class)->enter(1, static fn () => app(PublishEntry::class)->handle($made['late']->fresh(), 'vi', $made['user']));
    expect($stopped)->toContain('lock timeout')->toContain('pg_advisory_xact_lock(');

    app(Tenancy::class)->enter(1, static fn () => dlbMove($made));
    app(Tenancy::class)->enter(1, function () use ($made): void {
        foreach ([$made['draft'], $made['late']] as $post) {
            $was = "/posts/nhom-posts/tl-{$post->id}";
            expect(dlbAddress($post, $was))->toBe(['/tren'.$was, '/tren'.$was]);
        }
        expect(app(SectionResolver::class)->forEntry($made['draft']->fresh())['key'] ?? null)->toBe('posts');
    });
});

it('gives the posts the addresses of the section their category comes into, whatever each section\'s are', function (string $from, string $to, string $was, string $becomes): void {
    app(Tenancy::class)->enter(1, function () use ($from, $to, $was, $becomes): void {
        $this->actingAs($user = dlbUser());
        dlbPatterns(['bang' => 'flat', 'goc' => 'base', 'muc' => 'category', 'cay' => 'category_path']);
        $groups = [];
        foreach (['bang', 'goc', 'muc', 'cay'] as $key) {
            $groups[$key] = dlbGroup($key);
        }
        $post = dlbPost($groups[$from]);
        app(PublishEntry::class)->handle($post, 'vi', $user);
        $at = static fn (string $path): string => $path."/tl-{$post->id}";
        expect(dlbAddress($post, '')[0])->toBe($at($was));

        app(MoveTaxonomy::class)->handle($groups[$from]->fresh(), $groups[$to]->fresh(), 0, true);
        expect(dlbAddress($post, $at($was)))->toBe([$at($becomes), $at($becomes)]);
    });
})->with([
    'plain to every category above' => ['bang', 'cay', '', '/cay/nhom-cay/nhom-bang'],
    'plain to the main category' => ['bang', 'muc', '', '/nhom-bang'],
    'plain to a fixed word' => ['bang', 'goc', '', '/goc'],
    'a fixed word to every category above' => ['goc', 'cay', '/goc', '/cay/nhom-cay/nhom-goc'],
    'the main category to a fixed word' => ['muc', 'goc', '/nhom-muc', '/goc'],
    'every category above to the plain one' => ['cay', 'bang', '/cay/nhom-cay', ''],
]);

it('waits in every section once the addresses of one are not plain, and changes only those that hold the place', function (string $key, bool $follows): void {
    app(Tenancy::class)->enter(1, function () use ($key, $follows): void {
        $this->actingAs($user = dlbUser());
        $groups = [];
        foreach (['bang', 'goc', 'muc', 'cay'] as $each) {
            $groups[$each] = dlbGroup($each);
        }
        $beside = dlbUnder(Taxonomy::query()->findOrFail($groups[$key]->parent_id), 'ben-canh');
        $post = dlbPost($groups[$key]);
        $waits = static function (?Taxonomy $under) use ($groups, $key): bool {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(MoveTaxonomy::class)->handle($groups[$key]->fresh(), $under?->fresh(), 0, true);
            DB::disableQueryLog();

            return array_filter(DB::getQueryLog(), static fn (array $query): bool => $query['bindings'] === ['document_sections:1']) !== [];
        };
        $root = Taxonomy::query()->findOrFail($groups[$key]->parent_id);
        expect($waits($beside))->toBeFalse()->and($waits($root))->toBeFalse();   // all of them plain

        dlbPatterns(['goc' => 'base', 'muc' => 'category', 'cay' => 'category_path']);
        app(PublishEntry::class)->handle($post->fresh(), 'vi', $user);
        $was = dlbAddress($post, '')[0];
        expect($waits($beside))->toBeTrue()
            ->and(dlbAddress($post, (string) $was))->toBe($follows ? ["/cay/ben-canh/nhom-cay/tl-{$post->id}", "/cay/ben-canh/nhom-cay/tl-{$post->id}"] : [$was, null]);
    });
})->with(['plain' => ['bang', false], 'a fixed word' => ['goc', false], 'the main category' => ['muc', false], 'every category above' => ['cay', true]]);

it('puts a change of a live post on the website by the section its category is in now, not the one the editor read', function (bool $governed): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($governed): array {
        $user = dlbUser();
        $made = ['user' => $user, 'category' => dlbGroup('posts'), 'to' => dlbGroup('tin-khac')];
        dlbPatterns(['posts' => 'base', 'tin-khac' => 'base']);
        $made['post'] = dlbPost($made['category']);
        app(PublishEntry::class)->handle($made['post']->fresh(), 'vi', $user);
        $governed && app(InstantiateWorkflow::class)->handle('admin_approval', 'tin-khac', active: true);
        app(SaveEntryDraft::class)->handle($made['post']->fresh(), dlbUser('entries.view', 'entries.create', 'entries.edit.any', 'entries.submit'), 'vi', ['title' => 'Tên mới', 'slug' => 'moi']);

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made, $governed): void {
        $page = Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['post']->ulid]);
        app(SectionResolver::class)->flush();   // the click is a request of its own
        // the editor has asked which approval holds, and so the post's section; the post is not locked yet
        dlbOnce('from "workflows"', static fn () => dlbBeside(static fn () => dlbMove($made)));
        $page->call('applyChange');

        $post = $made['post']->fresh();
        expect($made['category']->fresh()->parent_id)->toBe($made['to']->id);
        if ($governed) {
            expect($page->get('refusal')['text'] ?? null)->toBe(__('entries.change_err_workflow_governed'))
                ->and($post->translationFor('vi')?->title)->toBe('Catalogue')
                ->and(EntryDraft::query()->where('entry_id', $post->id)->exists())->toBeTrue()
                ->and(dlbAddress($post, '')[0])->toBe("/tin-khac/tl-{$post->id}");

            return;
        }
        $page->assertHasNoErrors();
        expect($post->translationFor('vi')?->title)->toBe('Tên mới')
            ->and(dlbAddress($post, "/tin-khac/tl-{$post->id}"))->toBe(['/tin-khac/moi', '/tin-khac/moi']);
    });
})->with(['without an approval there' => false, 'with an approval there' => true]);

/**
 * A live post in a category of «posts», with a second category beside it and another section to go to; the addresses
 * of both sections begin with the section's own word.
 *
 * @return array{user: User, category: Taxonomy, beside: Taxonomy, to: Taxonomy, post: Entry}
 */
function dlbEdited(bool $governed): array
{
    $made = ['user' => dlbUser(), 'category' => dlbGroup('posts'), 'to' => dlbGroup('tin-khac')];
    $made['beside'] = dlbUnder(Taxonomy::query()->findOrFail($made['category']->parent_id), 'ben-canh');
    dlbPatterns(['posts' => 'base', 'tin-khac' => 'base']);
    $made['post'] = dlbPost($made['category']);
    app(PublishEntry::class)->handle($made['post']->fresh(), 'vi', $made['user']);
    $governed && app(InstantiateWorkflow::class)->handle('admin_approval', 'tin-khac', active: true);

    return $made;
}

it('puts nothing on the website from a save that waited while the post\'s category went to another section, and keeps what was typed', function (bool $governed, string $button): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => dlbEdited($governed));
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made, $governed, $button): void {
        $id = $made['post']->id;
        $page = Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['post']->ulid])->set('title', 'Tên mới')->set('slug', 'moi');
        app(SectionResolver::class)->flush();   // the click is a request of its own
        // the save has asked which approval holds, and so the post's section; the post is not locked yet
        dlbOnce('from "workflows"', static fn () => dlbBeside(static fn () => dlbMove($made)));
        $page->call($button);

        $post = $made['post']->fresh();
        expect($made['category']->fresh()->parent_id)->toBe($made['to']->id)
            ->and([$post->translationFor('vi')?->title, $post->translationFor('vi')?->slug])->toBe(['Catalogue', "tl-{$id}"])
            ->and(dlbAddress($post, "/tin-khac/tl-{$id}"))->toBe(["/tin-khac/tl-{$id}", null])
            ->and(EntryDraft::query()->where('entry_id', $id)->exists())->toBeFalse();
        $page->assertHasErrors('categoryId')->assertSee(__('entries.move.err_moved_elsewhere'))
            ->assertSet('title', 'Tên mới')->assertSet('slug', 'moi');

        // opened again, the same text goes where its section sends it
        app(SectionResolver::class)->flush();
        Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['post']->ulid])
            ->set('title', 'Tên mới')->set('slug', 'moi')->call('publish')->assertHasNoErrors();
        $live = $made['post']->fresh()->translationFor('vi')?->title;
        if ($governed) {
            expect($live)->toBe('Catalogue')
                ->and(EntryDraft::query()->where('entry_id', $id)->sole()->content['locales']['vi']['title'] ?? null)->toBe('Tên mới');

            return;
        }
        expect($live)->toBe('Tên mới')
            ->and(dlbAddress($post, "/tin-khac/tl-{$id}"))->toBe(['/tin-khac/moi', '/tin-khac/moi']);
    });
})->with(['without an approval there' => false, 'with an approval there' => true])->with(['publish', 'save']);

it('does not file a live post under a category that went to another section while the save waited', function (bool $governed): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => dlbEdited($governed));
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $page = Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['post']->ulid])
            ->set('title', 'Tên mới')->set('categoryId', $made['beside']->id);
        app(SectionResolver::class)->flush();
        dlbOnce('from "workflows"', static fn () => dlbBeside(static fn () => dlbMove([...$made, 'category' => $made['beside']])));
        $page->call('publish');

        $post = $made['post']->fresh();
        expect($made['beside']->fresh()->parent_id)->toBe($made['to']->id)
            ->and($post->translationFor('vi')?->title)->toBe('Catalogue')
            ->and($post->primaryCategory()?->id)->toBe($made['category']->id)
            ->and(dlbAddress($post, '')[0])->toBe("/posts/tl-{$post->id}");
        $page->assertHasErrors('categoryId')->assertSet('title', 'Tên mới')->assertSet('categoryId', $made['beside']->id);
    });
})->with(['without an approval there' => false, 'with an approval there' => true]);

it('gives a changed link the place its category has now when that moved inside its section while the save waited', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbMoving('to another place in its section');
        app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']);

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $page = Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['draft']->ulid])->set('title', 'Tên mới')->set('slug', 'moi');
        app(SectionResolver::class)->flush();
        dlbOnce('from "workflows"', static fn () => dlbBeside(static fn () => dlbMove($made)));
        $page->call('publish')->assertHasNoErrors();

        expect($made['category']->fresh()->parent_id)->toBe($made['to']->id)
            ->and($made['draft']->fresh()->translationFor('vi')?->title)->toBe('Tên mới')
            ->and(dlbAddress($made['draft'], $made['becomes']))->toBe(['/posts/nhom-khac/nhom-posts/moi', '/posts/nhom-khac/nhom-posts/moi']);
    });
});

it('writes nothing for a member whose categories the post left while the save waited, and says which they are', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbEdited(false);
        $made['sub'] = dlbUnder($made['category'], 'con');
        $made['post']->assignCategories([$made['sub']->id]);
        app(TaxonomyPaths::class)->rebuild();   // the member's reach is read from the stored paths
        MemberCategoryScope::query()->create(['user_id' => $made['user']->id, 'taxonomy_id' => $made['category']->id]);
        app(CategoryScopes::class)->forget();
        $made['lead'] = User::factory()->create();
        grantRole($made['lead'], 'dlb-lead', ['taxonomies.manage', 'users.manage']);
        $made['lead']->roles()->update(['level' => 90]);

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $page = Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['post']->ulid])->set('title', 'Tên mới');
        app(SectionResolver::class)->flush();
        app(CategoryScopes::class)->forget();
        $move = static function () use ($made): void {
            [$limits, $me] = [app(CategoryScopes::class), auth()->user()];
            app()->forgetInstance(CategoryScopes::class);
            auth()->setUser($made['lead']->fresh());
            try {
                dlbBeside(static fn () => dlbMove(['category' => $made['sub'], 'to' => $made['beside']]));
            } finally {
                auth()->setUser($me);
                app()->instance(CategoryScopes::class, $limits);
            }
        };
        // the save has read the member's limits, and now the post; that is not locked yet
        dlbOnce('FROM member_category_scopes', static fn () => dlbOnce('from "entries"', $move));
        $page->call('publish')->assertOk();

        expect($made['sub']->fresh()->parent_id)->toBe($made['beside']->id)
            ->and($made['post']->fresh()->translationFor('vi')?->title)->toBe('Catalogue');
        $page->assertHasErrors('categoryId')->assertSee(__('entries.category_scope_only', ['categories' => 'Nhóm posts']))->assertSet('title', 'Tên mới');
    });
});

it('sends a change on by the approval of the section its category is in now', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbEdited(true);
        app(SaveEntryDraft::class)->handle($made['post']->fresh(), $made['user'], 'vi', ['title' => 'Tên mới']);

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $post = $made['post']->fresh();
        $change = EntryDraft::query()->where('entry_id', $post->id)->sole();
        expect(app(SectionResolver::class)->forEntry($post)['key'] ?? null)->toBe('posts');   // what the screen asked
        dlbBeside(static fn () => dlbMove($made));

        expect(app(ApplyEntryDraftTransition::class)->handle($post, 'vi', $made['user'], 'submit', $change->version()))->toBe('pending')
            ->and($change->fresh()?->workflow_state)->toBe('pending')
            ->and($post->fresh()->translationFor('vi')?->title)->toBe('Catalogue');
    });
});

/**
 * A post in a category that a member's limits cover, and somebody who may move that category out of them; the post is
 * live, or a draft.
 *
 * @return array{user: User, limited: User, lead: User, category: Taxonomy, sub: Taxonomy, beside: Taxonomy, to: Taxonomy, post: Entry}
 */
function dlbInLimits(bool $live = true): array
{
    $made = dlbEdited(false);
    $made['sub'] = dlbUnder($made['category'], 'con');
    $made['post'] = dlbPost($made['sub']);
    $live && app(PublishEntry::class)->handle($made['post']->fresh(), 'vi', $made['user']);
    app(TaxonomyPaths::class)->rebuild();   // the member's reach is read from the stored paths
    $made['limited'] = dlbUser();
    MemberCategoryScope::query()->create(['user_id' => $made['limited']->id, 'taxonomy_id' => $made['category']->id]);
    app(CategoryScopes::class)->forget();
    $made['lead'] = User::factory()->create();
    grantRole($made['lead'], 'dlb-lead', ['taxonomies.manage', 'users.manage']);
    $made['lead']->roles()->update(['level' => 90]);

    return $made;
}

/** The category of dlbInLimits() goes out of the member's limits, beside this request: what this one remembers stays. */
function dlbOutOfLimits(array $made): void
{
    [$limits, $me] = [app(CategoryScopes::class), auth()->user()];
    app()->forgetInstance(CategoryScopes::class);
    auth()->setUser($made['lead']->fresh());
    try {
        dlbBeside(static fn () => dlbMove(['category' => $made['sub'], 'to' => $made['beside']]));
    } finally {
        auth()->setUser($me);
        app()->instance(CategoryScopes::class, $limits);
    }
}

it('asks for the member\'s categories again once it holds the post, and writes nothing when the post has left them', function (string $act): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($act): array {
        $change = in_array($act, ['approve a change', 'put a change live'], true);
        $made = dlbInLimits($change || $act === 'save a change');
        if ($change) {
            $writer = dlbUser('entries.view', 'entries.create', 'entries.edit.any', 'entries.submit');
            $act === 'approve a change' && app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
            app(SaveEntryDraft::class)->handle($made['post']->fresh(), $writer, 'vi', ['title' => 'Tên mới']);
            $act === 'approve a change' && app(ApplyEntryDraftTransition::class)
                ->handle($made['post']->fresh(), 'vi', $writer, 'submit', EntryDraft::query()->sole()->version());
        }
        if (in_array($act, ['approve', 'approve for later', 'its time comes'], true)) {
            app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
            app(ApplyEntryWorkflowTransition::class)->handle($made['post']->fresh(), 'vi', $made['user'], 'submit');
        }
        $act === 'its time comes' && app(ApproveEntryForLater::class)->approve($made['post']->fresh(), 'vi', $made['limited'], 'approve', now()->addHour());

        return $made;
    });
    $act === 'its time comes' && $this->travel(2)->hours();
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made, $act): void {
        [$post, $member] = [$made['post']->fresh(), $made['limited']];
        $was = $post->status;
        $version = EntryDraft::query()->first()?->version() ?? '';
        expect(app(CategoryScopes::class)->coversEntry($member, $post))->toBeTrue();   // what the screen asked
        dlbOutOfLimits($made);

        $do = static fn (): mixed => match ($act) {
            'approve a change' => app(ApplyEntryDraftTransition::class)->handle($post, 'vi', $member, 'approve', $version),
            'put a change live' => app(ApplyEntryDraft::class)->handle($post, $member, $version),
            'save a change' => app(SaveEntryDraft::class)->handle($post, $member, 'vi', ['title' => 'Tên mới']),
            'approve' => app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $member, 'approve'),
            'publish' => app(PublishEntry::class)->handle($post, 'vi', $member),
            'set a time' => app(TransitionEntryStatus::class)->handle($post, EntryStatus::Scheduled, $member, now()->addHour()),
            'approve for later' => app(ApproveEntryForLater::class)->approve($post, 'vi', $member, 'approve', now()->addHour()),
            'its time comes' => app(ApproveEntryForLater::class)->publishDue($post),
        };
        if ($act === 'its time comes') {
            expect($do())->toBe('held')->and($made['post']->fresh()->status)->toBe('pending');

            return;
        }
        expect($do)->toThrow(AuthorizationException::class);
        $now = $made['post']->fresh();
        expect($made['sub']->fresh()->parent_id)->toBe($made['beside']->id)
            ->and([$now->status, $now->translationFor('vi')?->title])->toBe([$was, 'Catalogue'])
            ->and(EntryDraft::query()->first()?->version() ?? '')->toBe($version);
    });
})->with(['approve a change', 'put a change live', 'save a change', 'approve', 'publish', 'set a time', 'approve for later', 'its time comes']);

/** What is stored of the post of dlbInLimits(), in the Trash or not; null once it is gone. */
function dlbStored(array $made): ?array
{
    $post = Entry::withTrashed()->find($made['post']->id);
    $text = $post?->translationFor('vi');

    return $post === null ? null : [
        $post->status, $post->trashed(), $post->expires_at, $post->scheduled_by, $post->primaryCategory()?->id,
        $text?->title, $text?->slug, $text?->seo_title, EntryDraft::query()->where('entry_id', $post->id)->first()?->version(),
    ];
}

it('leaves a post that is no longer in the member\'s categories as it is, whatever was asked of it before', function (string $act): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($act): array {
        $made = dlbInLimits(! in_array($act, ['write its Google texts', 'cancel its approval for later'], true));
        [$post, $user] = [$made['post']->fresh(), $made['user']];
        MemberCategoryScope::query()->create(['user_id' => $made['limited']->id, 'taxonomy_id' => $made['to']->id]);   // the section it would go to
        str_starts_with($act, 'bring a version back') && $post->translationFor('vi')->update(['title' => 'Bản mới hơn']);
        $act === 'bring a version back to a draft' && app(TransitionEntryStatus::class)->handle($post, EntryStatus::Draft, $user);
        $act === 'take it out of the Trash' && $post->delete();
        $act === 'throw its change away' && app(SaveEntryDraft::class)->handle($post, $user, 'vi', ['title' => 'Tên mới']);
        if ($act === 'cancel its approval for later') {
            app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
            app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $user, 'submit');
            app(ApproveEntryForLater::class)->approve($made['post']->fresh(), 'vi', $user, 'approve', now()->addHour());
        }
        app(CategoryScopes::class)->forget();

        return $made;
    });
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made, $act): void {
        [$post, $member] = [Entry::withTrashed()->findOrFail($made['post']->id), $made['limited']];
        $stored = dlbStored($made);
        expect(app(CategoryScopes::class)->coversEntry($member, $post))->toBeTrue();   // what the screen asked
        dlbOutOfLimits($made);

        expect(static fn (): mixed => match ($act) {
            'bring a version back', 'bring a version back to a draft' => app(RestoreEntryRevision::class)
                ->handle(EntryRevision::query()->where('entry_id', $post->id)->orderBy('id')->firstOrFail(), $member),
            'take it out of the Trash' => app(TransitionEntryStatus::class)->restore($post, $member),
            'move it to another section' => app(MoveEntryToSection::class)->handle($post, 'tin-khac', $made['to'], $member, 'vi'),
            'write its Google texts' => app(SaveEntrySeo::class)->handle($post, $member, 'vi', 'Tiêu đề Google', 'Mô tả', SaveEntrySeo::print($post->translationFor('vi'))),
            'set its end' => app(ChangeEntryExpiry::class)->handle($post, now()->addDay(), $member),
            'throw its change away' => app(DiscardEntryDraft::class)->handle($post, $member, EntryDraft::query()->sole()->version()),
            'cancel its approval for later' => app(ApproveEntryForLater::class)->cancel($post, $member),
            'add a language to it' => app(AddEntryLanguageDraft::class)->handle($post, new EntryLanguageDraftData(locale: 'en', title: 'In English'), $member),
        })->toThrow(AuthorizationException::class)
            ->and($made['sub']->fresh()->parent_id)->toBe($made['beside']->id)
            ->and(dlbStored($made))->toEqual($stored);
    });
})->with(['bring a version back', 'bring a version back to a draft', 'take it out of the Trash', 'move it to another section', 'write its Google texts',
    'set its end', 'throw its change away', 'cancel its approval for later', 'add a language to it']);

it('says which categories a member may write in, and changes nothing, when the post left them while the list or the editor waited for it', function (string $call, array $typed = []): void {
    $gone = in_array($call, ['restore', 'forceDelete'], true);
    $made = app(Tenancy::class)->enter(1, static function () use ($gone): array {
        $made = dlbInLimits();
        $gone && $made['post']->fresh()->delete();

        return $made;
    });
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made, $call, $typed, $gone): void {
        $ulid = $made['post']->ulid;
        $page = match (true) {
            $gone => dlbTrash($made['limited'], 'posts'),
            $call === 'trash in the editor' => Livewire::actingAs($made['limited'])->test(EntryEditor::class, ['ulid' => $ulid]),
            default => Livewire::actingAs($made['limited'])->test(Index::class, ['section' => 'posts']),
        };
        $stored = dlbStored($made);
        app(CategoryScopes::class)->forget();   // the click is a request of its own
        dlbOnce('FROM member_category_scopes', static fn () => dlbOutOfLimits($made));   // it has asked for the limits, and not yet for the post's row
        $call === 'trash in the editor' ? $page->call('trash') : $page->call($call, $ulid, ...$typed);

        $page->assertOk()->assertDispatched('bs-toast', dlbSays(__('entries.category_scope_only', ['categories' => 'Nhóm posts'])));
        expect($made['sub']->fresh()->parent_id)->toBe($made['beside']->id)
            ->and(dlbStored($made))->toEqual($stored);
    });
})->with(['title' => ['saveTitle', ['Tên mới']], 'link' => ['saveSlug', ['ten-moi']], 'Trash' => ['trash'], 'out of the Trash' => ['restore'], 'for good' => ['forceDelete'],
    'Trash from the editor' => ['trash in the editor']]);

it('keeps the draft and says why when the post left the member\'s categories between the save and the publish', function (): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => dlbInLimits(false));
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $page = Livewire::actingAs($made['limited'])->test(EntryEditor::class, ['ulid' => $made['post']->ulid])->set('title', 'Tên mới');
        dlbOnce('update "entry_translations"', static fn () => dlbOutOfLimits($made));
        $page->call('publish')->assertOk();

        $post = $made['post']->fresh();
        expect($made['sub']->fresh()->parent_id)->toBe($made['beside']->id)
            ->and([$post->status, $post->translationFor('vi')?->title])->toBe(['draft', 'Tên mới'])
            ->and($page->errors()->first('workflow'))->toBe(__('entries.category_scope_only', ['categories' => 'Nhóm posts']));
        $page->assertSet('status', 'draft')->assertSet('title', 'Tên mới');
    });
});

it('writes no pending change and says why when the post left the member\'s categories after the save had asked', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbInLimits();
        dlbPatterns(['posts' => 'flat', 'tin-khac' => 'flat']);   // where no address follows a category, moving one waits for no post
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);

        return $made;
    });
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $page = Livewire::actingAs($made['limited'])->test(EntryEditor::class, ['ulid' => $made['post']->ulid])->set('title', 'Tên mới');
        $stored = dlbStored($made);
        app(CategoryScopes::class)->forget();
        // the second time the save asks is once it holds the post
        dlbOnce('FROM member_category_scopes', static fn () => dlbOnce('FROM member_category_scopes', static fn () => dlbOutOfLimits($made)));
        $page->call('save')->assertOk();

        expect($made['sub']->fresh()->parent_id)->toBe($made['beside']->id)
            ->and(dlbStored($made))->toEqual($stored)
            ->and($page->errors()->first('categoryId'))->toBe(__('entries.category_scope_only', ['categories' => 'Nhóm posts']));
        $page->assertSet('title', 'Tên mới');
    });
});

it('keeps a live post where it is when an approval came to govern its category after the screen had asked for its section', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbEdited(true);
        $made['third'] = dlbGroup();

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $post = $made['post']->fresh();
        expect(app(SectionResolver::class)->forEntry($post)['key'] ?? null)->toBe('posts');   // what the screen asked
        dlbBeside(static fn () => dlbMove($made));
        $reason = null;
        try {
            app(MoveEntryToSection::class)->handle($post, DocumentLibrary::KEY, $made['third'], $made['user'], 'vi');
        } catch (EntryMoveRejectedException $refused) {
            $reason = $refused->reason;
        }

        expect($reason)->toBe('source_governed')
            ->and($made['post']->fresh()->primaryCategory()?->id)->toBe($made['category']->id);
    });
});

it('leaves the Trash as it is when the post went there, or was deleted for good, while the list waited for it', function (bool $purged, bool $limited): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => $limited ? dlbInLimits(false) : dlbEdited(false));
    $member = $made[$limited ? 'limited' : 'user'];
    $this->actingAs($member);
    app(Tenancy::class)->enter(1, function () use ($made, $member, $purged): void {
        $id = $made['post']->id;
        $since = now()->subDays(3)->startOfSecond();
        app(CategoryScopes::class)->forget();
        $page = Livewire::actingAs($member)->test(Index::class, ['section' => 'posts']);
        // the list has read the post, and not yet asked for its row
        dlbOnce('select * from "entries" where "entries"."id" = ?', static fn () => dlbBeside(static function () use ($id, $purged, $since): void {
            $post = Entry::query()->findOrFail($id);
            $post->delete();
            $purged ? $post->forceDelete() : DB::table('entries')->where('id', $id)->update(['deleted_at' => $since]);
        }));
        $page->call('trash', $made['post']->ulid)->assertOk()
            ->assertDispatched('bs-toast', dlbSays(__('entries.row_stale', ['noun' => __('entries.noun_post')])));

        $post = Entry::withTrashed()->find($id);
        expect($purged ? $post === null : $post?->deleted_at?->equalTo($since))->toBeTrue();
    });
})->with(['in the Trash' => [false], 'for good' => [true]])->with(['a member without limits' => [false], 'a member with limits' => [true]]);

it('moves only the sub-pages that are still there when a page goes to the Trash, and brings back only those', function (bool $purged): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = ['user' => dlbUser()];
        foreach (['parent' => null, 'went' => 'parent', 'stays' => 'parent'] as $name => $under) {
            $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'parent_id' => $under === null ? null : $made[$under]->id]);
            $page->translations()->create(['locale' => 'vi', 'title' => 'Trang '.$name, 'slug' => 'trang-'.$name, 'status' => 'draft', 'body' => ['blocks' => []]]);
            $made[$name] = $page->fresh();
        }

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made, $purged): void {
        $since = now()->subDays(3)->startOfSecond();
        $live = static fn (): array => Entry::query()->whereKey([$made['parent']->id, $made['went']->id, $made['stays']->id])->orderBy('id')->pluck('id')->all();
        $page = Livewire::actingAs($made['user'])->test(Index::class, ['type' => 'page']);
        // the Home page question comes once the sub-pages have been read, before any row is asked for
        $met = false;
        $goes = static function () use ($made, $purged, $since, &$met): void {
            $met = true;
            dlbBeside(static fn () => $purged
                ? DB::table('entries')->where('id', $made['went']->id)->delete()
                : DB::table('entries')->where('id', $made['went']->id)->update(['deleted_at' => $since]));
        };
        dlbOnce('pg_advisory_xact_lock', static fn () => dlbOnce('select distinct "entry_id" from "entry_translations"', $goes));
        $page->call('trash', $made['parent']->ulid, true)->assertOk();

        $went = Entry::withTrashed()->find($made['went']->id);
        expect($met)->toBeTrue()
            ->and($live())->toBe([])
            ->and($purged ? $went === null : $went?->deleted_at?->equalTo($since))->toBeTrue()
            ->and($page->get('trashUndo'))->toBe([$made['parent']->ulid, $made['stays']->ulid]);

        $page->call('undoTrash')->assertOk();
        expect($live())->toBe([$made['parent']->id, $made['stays']->id]);
    });
})->with(['one in the Trash' => [false], 'one deleted for good' => [true]]);

it('names the categories a member may write in when a post of the review inbox was filed elsewhere meanwhile', function (string $act): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbInLimits(false);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($made['post']->fresh(), 'vi', $made['user'], 'submit');

        return $made;
    });
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made, $act): void {
        [$id, $to] = [$made['post']->id, $made['beside']->id];
        $page = Livewire::actingAs($made['limited'])->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $made['post']->ulid)->set('seoTitle', 'Tiêu đề Google');
        app(CategoryScopes::class)->forget();
        // the inbox has loaded the post with its categories, and not yet asked for its row
        dlbOnce('from "taxonomy_translations"', static fn () => dlbBeside(static fn () => DB::table('entry_taxonomies')->where('entry_id', $id)->where('position', 0)->update(['taxonomy_id' => $to])));
        $act === 'seo' ? $page->call('saveSeo') : $page->call('apply', 'approve');

        $post = $made['post']->fresh();
        expect($post->primaryCategory()?->id)->toBe($to)
            ->and($page->errors()->first($act))->toBe(__('entries.category_scope_only', ['categories' => 'Nhóm posts']))
            ->and([$post->status, $post->translationFor('vi')?->seo_title])->toBe(['pending', null]);
    });
})->with(['Google texts' => ['seo'], 'approve' => ['inbox']]);

it('says the post is not there any more, not that the role is too low, when a colleague put it in the Trash while an approval waited', function (string $who, bool $later): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbInLimits(false);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($made['post']->fresh(), 'vi', $made['user'], 'submit');

        return $made;
    });
    $this->actingAs($made[$who]);
    app(Tenancy::class)->enter(1, function () use ($made, $who, $later): void {
        $page = Livewire::actingAs($made[$who])->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $made['post']->ulid);
        $met = false;
        $goes = static function () use ($made, &$met): void {
            $met = true;
            dlbBeside(static fn () => DB::table('entries')->where('id', $made['post']->id)->update(['deleted_at' => now()]));
        };
        dlbOnce('from "taxonomy_translations"', $goes);   // the inbox has read the post, and the step has not yet asked for its row
        $time = app(SiteTime::class)->forDisplay(now()->addDays(2))?->format('Y-m-d\TH:i') ?? '';
        $later ? $page->call('approveLater', 'approve', $time) : $page->call('apply', 'approve');

        expect($met)->toBeTrue()
            ->and($page->errors()->first('inbox'))->toBe(__('entries.lang_err_gone'))
            ->and(Entry::withTrashed()->findOrFail($made['post']->id)->status)->toBe('pending');
    });
})->with(['limited', 'user'])->with(['now' => [false], 'for later' => [true]]);

it('says the role is too low, and names no categories, when only a right is missing for a step', function (string $who): void {
    app(Tenancy::class)->enter(1, function () use ($who): void {
        $made = dlbInLimits(false);
        $said = EntryRefusal::ofStep($made[$who], $made['post']->fresh(), new AuthorizationException(__('workflow.err_transition_forbidden')));

        expect($said)->toBe(__('admin.wfb.err_forbidden'));
    });
})->with(['limited', 'user']);

it('names the categories a member may write in when the pending change files the post outside them', function (string $screen): void {
    $governed = $screen !== 'the editor without an approval';
    $made = app(Tenancy::class)->enter(1, static function () use ($governed): array {
        $made = dlbInLimits();
        $governed && app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(SaveEntryDraft::class)->handle($made['post']->fresh(), $made['user'], 'vi', ['title' => 'Tên mới'], ['primary_category_id' => $made['beside']->id]);
        $governed && app(ApplyEntryDraftTransition::class)->handle($made['post']->fresh(), 'vi', $made['user'], 'submit', EntryDraft::query()->sole()->version());
        app(CategoryScopes::class)->forget();

        return $made;
    });
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made, $screen): void {
        $stored = dlbStored($made);
        $list = $screen === 'the list of changes';
        $page = $list
            ? Livewire::actingAs($made['limited'])->test(ReviewChanges::class)->call('openChange', $made['post']->ulid, 'approve')->call('confirmChange')
            : Livewire::actingAs($made['limited'])->test(EntryEditor::class, ['ulid' => $made['post']->ulid])->call('askApplyChange')->call('applyChange');

        expect($page->errors()->first($list ? 'changes' : 'workflow'))->toBe(__('entries.category_scope_only', ['categories' => 'Nhóm posts']))
            ->and(dlbStored($made))->toEqual($stored);
    });
})->with(['the list of changes', 'the editor with an approval', 'the editor without an approval']);

it('names the categories a member may write in, not their role, when the review inbox refuses for them', function (string $act): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbInLimits(false);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tin-khac', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($made['post']->fresh(), 'vi', $made['user'], 'submit');

        return $made;
    });
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made, $act): void {
        $page = Livewire::actingAs($made['limited'])->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $made['post']->ulid)->set('seoTitle', 'Tiêu đề Google');
        $stored = dlbStored($made);
        app(CategoryScopes::class)->forget();
        dlbOnce('FROM member_category_scopes', static fn () => dlbOutOfLimits($made));
        $act === 'seo' ? $page->call('saveSeo') : $page->call('apply', 'approve');

        expect($made['sub']->fresh()->parent_id)->toBe($made['beside']->id)
            ->and($page->errors()->first($act))->toBe(__('entries.category_scope_only', ['categories' => 'Nhóm posts']))
            ->and(dlbStored($made))->toEqual($stored);
    });
})->with(['Google texts' => ['seo'], 'approve' => ['inbox']]);

it('publishes at its time a post whose category came into its approver\'s limits after the run had asked about them', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbInLimits(false);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(ApplyEntryWorkflowTransition::class)->handle($made['post']->fresh(), 'vi', $made['user'], 'submit');
        app(ApproveEntryForLater::class)->approve($made['post']->fresh(), 'vi', $made['limited'], 'approve', now()->addHour());

        return $made;
    });
    $this->travel(2)->hours();
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        dlbOutOfLimits($made);
        app(CategoryScopes::class)->forget();
        expect(app(CategoryScopes::class)->coversEntry($made['limited'], $made['post']->fresh()))->toBeFalse();   // as the run asked for another post
        dlbOutOfLimits([...$made, 'beside' => $made['category']]);   // back where it was

        expect(app(ApproveEntryForLater::class)->publishDue($made['post']->fresh()))->toBe('published')
            ->and($made['post']->fresh()->status)->toBe('published');
    });
});

it('asks once more for the categories of a member with limits on record who publishes, and of nobody else', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $made = dlbInLimits(false);
        $asked = function (User $member) use ($made): int {
            $this->actingAs($member);
            app(CategoryScopes::class)->forget();
            $post = dlbPost($made['sub']);
            expect($member->can('publish', $post))->toBeTrue();   // what the screen asked
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(PublishEntry::class)->handle($post, 'vi', $member);
            DB::disableQueryLog();

            return count(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'FROM member_category_scopes')));
        };
        // an owner is never limited, but the limits still on record from before are read
        $owner = dlbUser();
        $owner->roles()->update(['level' => 90]);
        MemberCategoryScope::query()->create(['user_id' => $owner->id, 'taxonomy_id' => $made['category']->id]);
        expect([$asked($made['limited']), $asked($owner), $asked($made['user'])])->toBe([1, 1, 0]);
    });
});

/** The AI answers every text with "EN: <text>", after $during (what somebody else does while it works). */
function dlbAi(Closure $during): void
{
    resetAiLedger();
    Cache::flush();
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
    TextTranslationAgent::fake(static function (string $prompt) use ($during): array {
        $during();

        return ['translations' => array_map(static fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
    });
}

/** $post in English too, with a text of its own ('' for a language it does not have yet); the English is live with the post. */
function dlbInEnglish(Entry $post, string $title): void
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
    $title !== '' && $post->translations()->create(['locale' => 'en', 'title' => $title, 'slug' => 'en-'.$post->id, 'status' => $post->status, 'body' => ['blocks' => []]]);
}

it('puts a translation made again into the pending change when the category came under an approval while the AI worked', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbEdited(true);
        dlbInEnglish($made['post']->fresh(), 'Catalogue EN');

        return $made;
    });
    $this->actingAs($made['user']);
    dlbAi(static fn () => dlbBeside(static fn () => dlbMove($made)));
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $item = app(EntryAiTranslation::class)->item($made['post']->fresh(), $made['user']);
        $said = app(AiTranslationRun::class)->run($item, 'vi', 'en', $item->version('en'));

        expect($said['ok'])->toBeTrue()
            ->and($made['category']->fresh()->parent_id)->toBe($made['to']->id)
            ->and($made['post']->fresh()->translationFor('en')?->title)->toBe('Catalogue EN')
            ->and(EntryDraft::query()->where('entry_id', $made['post']->id)->sole()->content['locales']['en']['title'] ?? null)->toBe('EN: Catalogue');
    });
});

it('writes no translation of a post that left the member\'s categories while the AI worked, says which they are and gives the words back', function (bool $live, string $title): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($live, $title): array {
        $made = dlbInLimits($live);
        dlbInEnglish($made['post']->fresh(), $title);

        return $made;
    });
    $this->actingAs($made['limited']);
    dlbAi(static fn () => dlbOutOfLimits($made));
    app(Tenancy::class)->enter(1, function () use ($made, $title): void {
        $post = $made['post']->fresh();
        expect($made['limited']->can('update', $post))->toBeTrue();   // as the screen asks before it sends anything
        $item = app(EntryAiTranslation::class)->item($post, $made['limited']);
        $said = app(AiTranslationRun::class)->run($item, 'vi', 'en', $title === '' ? null : $item->version('en'));

        expect($made['sub']->fresh()->parent_id)->toBe($made['beside']->id)
            ->and([$said['ok'], $said['message']])->toBe([false, __('entries.category_scope_only', ['categories' => 'Nhóm posts'])])
            ->and($made['post']->fresh()->translationFor('en')?->title ?? '')->toBe($title)
            ->and(EntryDraft::query()->where('entry_id', $post->id)->exists())->toBeFalse()
            ->and((int) DB::table('ai_usage_monthly')->where('tenant_id', 1)->sum('words_used'))->toBe(0)
            ->and((int) DB::table('ai_usage_holds')->sum('units'))->toBe(0);
    });
})->with(['a live post' => [true, 'Catalogue EN'], 'a draft' => [false, 'Catalogue EN'], 'a language it does not have yet' => [false, '']]);

it('keeps the categories in other sections as stored when an approval was switched on while the save waited', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbEdited(false);
        $made['draft'] = dlbPost($made['category']);
        $made['other'] = $made['to'];
        $made['draft']->assignCategories([$made['category']->id, $made['other']->id]);

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $page = Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['draft']->ulid]);
        app(SectionResolver::class)->flush();
        dlbOnce('from "workflows"', static fn () => dlbBeside(static fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true)));
        // one request, as the browser sends clicks made together: the first tick asks which approval holds
        $page->update(calls: array_map(static fn (array $call): array => ['method' => $call[0], 'params' => array_slice($call, 1), 'path' => ''],
            [['toggleCategory', $made['beside']->ulid], ['toggleCategory', $made['other']->ulid], ['save']]));

        expect($made['draft']->fresh()->taxonomies()->pluck('taxonomies.id')->all())->toEqualCanonicalizing([$made['category']->id, $made['beside']->id, $made['other']->id]);
    });
});

it('refuses a save whose category went to another section meanwhile, on a website with more categories than the card reads', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbEdited(false);
        DB::table('taxonomies')->where('site_id', 1)->where('id', $made['category']->id)->update(['position' => 9]);
        DB::insert("insert into taxonomies (site_id, vocabulary, position, created_at, updated_at) select 1, 'post_cat', 1, now(), now() from generate_series(1, ?::int)", [PostCategoryChoices::LIMIT]);

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $page = Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['post']->ulid])->set('title', 'Tên mới');
        app(SectionResolver::class)->flush();
        dlbOnce('from "workflows"', static function () use ($made): void {
            dlbBeside(static fn () => dlbMove($made));
            // still one the card does not read
            DB::connection('pgsql_beside')->transaction(static function () use ($made): void {
                DB::connection('pgsql_beside')->statement("set local app.current_site_id = '1'");
                DB::connection('pgsql_beside')->table('taxonomies')->where('site_id', 1)->where('id', $made['category']->id)->update(['position' => 9]);
            });
        });
        $page->call('publish');

        expect($made['category']->fresh()->parent_id)->toBe($made['to']->id)
            ->and($made['post']->fresh()->translationFor('vi')?->title)->toBe('Catalogue');
        $page->assertHasErrors('categoryId')->assertSee(__('entries.move.err_moved_elsewhere'));
    });
});

it('leaves a post at its new address when its category moves between two parts of a run over the addresses', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbEdited(false);
        $made['second'] = dlbPost($made['category']);
        app(PublishEntry::class)->handle($made['second']->fresh(), 'vi', $made['user']);

        return $made;
    });
    $this->actingAs($made['user']);
    $run = app(ReflowSitePermalinks::class);
    $last = app(Tenancy::class)->enter(1, static fn (): ?int => $run->chunk(ReflowSitePermalinks::ENTRIES, null, [], 0, 1)['last']);
    expect($last)->toBe($made['post']->id);
    app(Tenancy::class)->enter(1, static fn () => dlbBeside(static fn () => dlbMove($made)));

    app(Tenancy::class)->enter(1, function () use ($made, $run, $last): void {
        $rows = $run->chunk(ReflowSitePermalinks::ENTRIES, null, [], (int) $last, 1)['rows'];
        expect(array_column($rows, 'status'))->toBe(['unchanged'])
            ->and(dlbAddress($made['second'], '')[0])->toBe("/tin-khac/tl-{$made['second']->id}");
    });
});

it('locks the live posts of a category that moves, then the sections, then writes the category', function (string $move): void {
    app(Tenancy::class)->enter(1, function () use ($move): void {
        $made = dlbMoving($move);
        $this->actingAs($made['user']);
        app(PublishEntry::class)->handle($made['draft']->fresh(), 'vi', $made['user']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        dlbMove($made);
        DB::disableQueryLog();
        $log = DB::getQueryLog();
        $first = static fn (Closure $is): ?int => array_key_first(array_filter($log, $is));
        $posts = $first(static fn (array $query): bool => str_contains($query['query'], 'for update) as "held"'));
        $sections = $first(static fn (array $query): bool => $query['bindings'] === ['document_sections:1']);
        $write = $first(static fn (array $query): bool => preg_match('/^\s*update "?taxonomies/i', $query['query']) === 1);

        expect($first(static fn (array $query): bool => $query['bindings'] === ['taxonomies:1']))->toBeLessThan($posts)
            ->and($posts)->not->toBeNull()
            ->and($sections)->toBeGreaterThan($posts)
            ->and($write)->toBeGreaterThan($sections)
            // no post is locked by the change once it holds the sections
            ->and(array_filter(array_slice($log, (int) $sections), static fn (array $query): bool => str_contains($query['query'], 'from "entries"') && str_contains($query['query'], 'for update')))->toBe([])
            ->and(dlbAddress($made['draft'], $made['was']))->toBe([$made['becomes'], $made['becomes']]);
    });
})->with(['out of the library', 'to another section', 'to another place in its section']);

it('puts a website off when a post of its run is held by another write, and publishes it at the next run', function (): void {
    $here = app(Tenancy::class)->enter(1, static function (): array {
        $group = dlbGroup('tin-khac');

        return array_map(static fn (): int => dlbPost($group, ['status' => 'scheduled', 'published_at' => now()->subMinute()])->id, [1, 2]);
    });
    $there = app(Tenancy::class)->enter(2, static function (): int {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'scheduled', 'published_at' => now()->subMinute()]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Trang hẹn giờ', 'slug' => 'trang-hen-gio', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $page->id;
    });
    $statuses = static fn (int $site, array $ids): array => app(Tenancy::class)->enter($site, static fn (): array => Entry::query()->whereKey($ids)->orderBy('id')->pluck('status')->all());
    $admin = DB::connection('pgsql_admin');

    Exceptions::fake();
    Log::spy();
    $heldAt = null;
    DB::connection('pgsql')->beforeExecuting(static function (string $sql) use (&$heldAt): void {
        if (str_contains($sql, 'for update')) {
            $heldAt ??= $sql;
        }
    });
    $admin->beginTransaction();
    try {
        $admin->table('entries')->where('id', $here[1])->lockForUpdate()->first(['id']);   // as an editor saving it holds it
        $this->artisan('entries:publish-due')
            ->expectsOutputToContain('Website 1 is left for the next run after a lock conflict.')
            ->expectsOutputToContain('Published 1 scheduled entr(y/ies), skipped 0 governed by an approval workflow, 0 failed, 1 site(s) left for the next run after a lock conflict.')
            ->assertSuccessful();
    } finally {
        $admin->rollBack();
    }
    Exceptions::assertNothingReported();   // a colleague's ordinary work, not a fault
    Log::shouldHaveReceived('info')->withArgs(static fn (string $line, array $about = []): bool => str_starts_with($line, 'entries:publish-due left a website') && $about === ['site_id' => 1])->once();
    expect($heldAt)->toContain('order by "id" asc for update')   // where the run locks all its posts, before the first of them
        ->and($statuses(1, $here))->toBe(['scheduled', 'scheduled'])
        ->and($statuses(2, [$there]))->toBe(['published']);

    $this->artisan('entries:publish-due')->assertSuccessful();
    expect($statuses(1, $here))->toBe(['published', 'published']);
});

it('puts a website off when content past its end time is held by another write, and takes it down at the next run', function (string $command, string $table): void {
    $past = ['status' => 'published', 'published_at' => now()->subDays(2), 'expires_at' => now()->subMinute()];
    $make = static function () use ($table, $past): int {
        $row = $table === 'products' ? Product::query()->create($past) : Entry::query()->create(['type' => 'page', ...$past]);
        $row->translations()->create(['locale' => 'vi', 'slug' => 'het-han-'.$row->id, ...($table === 'products' ? ['name' => 'Hết hạn'] : ['title' => 'Hết hạn', 'status' => 'published', 'body' => ['blocks' => []]])]);

        return $row->id;
    };
    $here = app(Tenancy::class)->enter(1, static fn (): array => [$make(), $make()]);
    $there = app(Tenancy::class)->enter(2, $make);
    $admin = DB::connection('pgsql_admin');
    $statuses = static fn (int ...$ids): array => $admin->table($table)->whereIn('id', $ids)->orderBy('id')->pluck('status')->all();

    Exceptions::fake();
    Log::spy();
    $admin->beginTransaction();
    try {
        $admin->statement("set local idle_in_transaction_session_timeout = '20s'");   // a run that waits for ever fails here, it does not hang
        $admin->table($table)->where('id', $here[1])->lockForUpdate()->first(['id']);   // as an editor saving it holds it
        $this->artisan($command)
            ->expectsOutputToContain('Website 1 is left for the next run after a lock conflict.')
            ->expectsOutputToContain('0 failed, 1 site(s) left for the next run after a lock conflict.')
            ->assertSuccessful();
    } finally {
        $admin->rollBack();
    }
    Exceptions::assertNothingReported();   // a colleague's ordinary work, not a fault
    Log::shouldHaveReceived('info')->withArgs(static fn (string $line, array $about = []): bool => str_starts_with($line, $command.' left a website') && $about === ['site_id' => 1])->once();
    expect($statuses(...$here))->toBe(['published', 'published'])   // its whole batch waits
        ->and($statuses($there))->toBe(['archived']);

    $this->artisan($command)->assertSuccessful();
    expect($statuses(...$here))->toBe(['archived', 'archived']);
})->with(['posts and pages' => ['entries:unpublish-due', 'entries'], 'products' => ['products:unpublish-due', 'products']]);

it('tells the person to try again when a category is still being moved after three seconds, waits no longer, and logs no fault', function (string $road): void {
    $made = app(Tenancy::class)->enter(1, static fn (): array => ['user' => dlbUser(), 'post' => dlbPost(dlbGroup('posts'))]);
    $this->actingAs($made['user']);
    $admin = DB::connection('pgsql_admin');
    app(Tenancy::class)->enter(1, function () use ($made, $admin, $road): void {
        $limit = static fn (): mixed => DB::scalar("select current_setting('lock_timeout')");
        $page = Livewire::actingAs($made['user'])->test(Index::class, ['section' => 'posts']);
        $before = $limit();
        $publish = static fn () => $road === 'one'
            ? $page->call('changeStatus', $made['post']->ulid, 'published')
            : $page->set('selected', [$made['post']->ulid])->call('bulkPublish');
        Exceptions::fake();
        DB::statement("set local statement_timeout = '15s'");   // a wait without a limit fails here instead of holding the run
        $admin->beginTransaction();
        try {
            $admin->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['document_sections:1']);   // as the move holds it
            $since = hrtime(true);
            $publish()->assertOk()->assertDispatched('bs-toast', text: __($road === 'one' ? 'entries.conflict_again' : 'entries.bulk_conflict'));
            expect((hrtime(true) - $since) / 1e9)->toBeGreaterThan(2.5)->toBeLessThan(10.0);
        } finally {
            $admin->rollBack();
        }
        expect($made['post']->fresh()->status)->toBe('draft')->and($limit())->toBe($before);

        $publish()->assertOk();
        expect($made['post']->fresh()->status)->toBe('published')->and($limit())->toBe($before);
        Exceptions::assertNothingReported();
    });
})->with(['one', 'bulk']);

it('tells the person to try again when their change met another one, and the page goes on', function (string $screen): void {
    app(Tenancy::class)->enter(1, function () use ($screen): void {
        $made = dlbBare();
        $made['user']->givePermissionTo('entries.view');
        $clash = static fn () => DB::statement("do $$ begin raise exception 'met another change' using errcode = '40P01'; end $$");
        if ($screen === 'categories') {
            $page = Livewire::actingAs($made['user'])->test(Categories::class);
            dlbOnce('update "taxonomies"', $clash);
            $sub = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1, 'parent_id' => $made['news']->parent_id]);
            $sub->translations()->create(['locale' => 'vi', 'name' => 'Khác', 'slug' => 'khac']);
            $answer = $page->call('move', 'posts', $sub->ulid, $made['news']->ulid, 0, true)->effects['returns'][0] ?? null;
            expect($answer)->toBe(['ok' => false, 'reason' => 'conflict', 'message' => __('entries.conflict_again')])
                ->and($sub->fresh()->parent_id)->toBe($made['news']->parent_id);

            return;
        }
        $page = Livewire::actingAs($made['user'])->test(EntryEditor::class, ['ulid' => $made['draft']->ulid])->set('title', 'Tên mới');
        dlbOnce($screen === 'publish' ? 'pg_advisory_xact_lock_shared' : 'update "entry_translations"', $clash);
        $page->call($screen === 'autosave' ? 'autosave' : 'publish');
        $screen === 'autosave' ? $page->assertHasNoErrors() : $page->assertHasErrors('workflow')->assertSee(__('entries.conflict_again'));
        // the draft is not on the website; what was saved before the clash stays, the rest is taken back
        expect($made['draft']->fresh()->status)->toBe('draft')
            ->and($made['draft']->fresh()->translationFor('vi')?->title)->toBe($screen === 'publish' ? 'Tên mới' : 'Catalogue');

        $page->call('publish')->assertHasNoErrors();
        expect($made['draft']->fresh()->status)->toBe('published')
            ->and($made['draft']->fresh()->translationFor('vi')?->title)->toBe('Tên mới');
    });
})->with(['categories', 'publish', 'save before publish', 'autosave']);

it('says «try again» for one post of the list, the inbox or the move dialog when its change met another one', function (string $act): void {
    app(Tenancy::class)->enter(1, function () use ($act): void {
        $user = dlbUser();
        $home = dlbGroup('posts');
        $flow = in_array($act, ['step', 'inbox', 'later'], true);
        if ($flow) {
            app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        }
        $time = app(SiteTime::class)->forDisplay(now()->addDays(2))?->format('Y-m-d\TH:i') ?? '';
        $post = dlbPost($home, match (true) {
            $flow => ['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id],
            in_array($act, ['unschedule', 'unschedule in the editor'], true) => ['status' => 'scheduled', 'published_at' => now()->addDays(2)],
            default => [],
        });
        if ($act === 'restore') {
            $post->delete();
        }
        $stored = static fn (): array => (array) DB::table('entries')->where('id', $post->id)->first(['status', 'workflow_state', 'published_at', 'deleted_at']);
        $page = match ($act) {
            'inbox', 'later' => Livewire::actingAs($user)->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $post->ulid),
            'move', 'unschedule in the editor' => Livewire::actingAs($user)->test(EntryEditor::class, ['ulid' => $post->ulid]),
            default => Livewire::actingAs($user)->test(Index::class, ['section' => 'posts']),
        };
        $run = static fn () => match ($act) {
            'publish' => $page->call('changeStatus', $post->ulid, 'published'),
            'schedule' => $page->call('scheduleEntry', $post->ulid, $time),
            'unschedule' => $page->call('unschedule', $post->ulid),
            'unschedule in the editor' => $page->call('unschedule'),
            'restore' => $page->call('restore', $post->ulid),
            'step' => $page->call('applyTransition', $post->ulid, 'approve'),
            'inbox' => $page->call('apply', 'approve'),
            'later' => $page->call('approveLater', 'approve', $time),
            'move' => $page->call('moveToSection', DocumentLibrary::KEY, dlbGroup()->ulid),
        };
        $before = $stored();

        dlbOnce($act === 'move' ? 'for update' : 'update "entries"', static fn () => DB::statement("do $$ begin raise exception 'met another change' using errcode = '40P01'; end $$"));
        $run();

        match ($act) {
            'inbox', 'later' => $page->assertHasErrors('inbox')->assertSee(__('entries.conflict_again')),
            'move' => expect($page->assertHasErrors('move')->errors()->first('move'))->toBe(__('entries.conflict_again')),
            default => $page->assertDispatched('bs-toast'),
        };
        if (! in_array($act, ['inbox', 'later', 'move'], true)) {
            expect(collect($page->effects['dispatches'] ?? [])->pluck('params.text')->all())->toContain(__('entries.conflict_again'));
        }
        expect($stored())->toBe($before);
        if ($act !== 'move') {
            $run();   // the page goes on: the same change, tried again, is made
            expect($stored())->not->toBe($before);
        }
    });
})->with(['publish', 'schedule', 'unschedule', 'unschedule in the editor', 'restore', 'step', 'inbox', 'later', 'move']);

it('says «try again» for a change of a live post, or a copy of one, that met another write', function (string $act): void {
    app(Tenancy::class)->enter(1, function () use ($act): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup('posts'), ['status' => 'published', 'published_at' => now()->subDay()]);
        $flow = in_array($act, ['approve', 'approve in the editor'], true);
        if ($flow) {
            app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        }
        if ($act !== 'duplicate') {
            $author = dlbUser('entries.view', 'entries.create', 'entries.edit.any', 'entries.submit');
            app(SaveEntryDraft::class)->handle($post->fresh(), $author, 'vi', ['title' => 'Tên mới']);
            if ($flow) {
                app(ApplyEntryDraftTransition::class)->handle($post->fresh(), 'vi', $author, 'submit', EntryDraft::query()->where('entry_id', $post->id)->firstOrFail()->version());
            }
        }
        $page = Livewire::actingAs($user)->test(...match ($act) {
            'approve' => [ReviewChanges::class],
            'duplicate' => [Index::class, ['section' => 'posts']],
            default => [EntryEditor::class, ['ulid' => $post->ulid]],
        });
        $run = static fn () => match ($act) {
            'approve' => $page->call('openChange', $post->ulid, 'approve', 'approve')->call('confirmChange'),
            'duplicate' => $page->call('duplicate', $post->ulid),
            default => $page->call('applyChange'),
        };
        $made = static fn (): bool => $act === 'duplicate' ? Entry::query()->count() > 1 : $post->fresh()->translationFor('vi')?->title === 'Tên mới';

        dlbOnce($act === 'duplicate' ? 'insert into "entries"' : 'update "entry_translations"', static fn () => DB::statement("do $$ begin raise exception 'met another change' using errcode = '40P01'; end $$"));
        $run();

        match ($act) {
            'approve' => $page->assertHasErrors('changes')->assertSee(__('entries.conflict_again')),
            'duplicate' => $page->assertDispatched('bs-toast', text: __('entries.conflict_again')),
            default => $page->assertHasErrors('workflow')->assertSee(__('entries.conflict_again')),
        };
        expect($made())->toBeFalse();
        $run();
        expect($made())->toBeTrue();
    });
})->with(['approve', 'approve in the editor', 'apply in the editor', 'duplicate']);

it('takes the whole step back when only its record or its notice met another write, and logs the clash once', function (string $act, string $at): void {
    app(Tenancy::class)->enter(1, function () use ($act, $at): void {
        $user = dlbUser();
        $author = dlbUser('entries.view', 'entries.create', 'entries.edit.any', 'entries.submit');
        $change = in_array($act, ['approve a change', 'apply a change'], true);
        $post = dlbPost(dlbGroup('posts'), [
            'author_id' => $author->id,
            ...match (true) {
                $change => ['status' => 'published', 'published_at' => now()->subDay()],
                $act === 'unschedule' => ['status' => 'scheduled', 'workflow_state' => 'pending', 'scheduled_by' => $user->id, 'published_at' => now()->addDays(2)],
                default => ['status' => 'pending', 'workflow_state' => 'pending'],
            },
        ]);
        if ($act !== 'apply a change') {
            app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        }
        if ($change) {
            app(SaveEntryDraft::class)->handle($post->fresh(), $author, 'vi', ['title' => 'Tên mới']);
            if ($act === 'approve a change') {
                app(ApplyEntryDraftTransition::class)->handle($post->fresh(), 'vi', $author, 'submit', EntryDraft::query()->where('entry_id', $post->id)->firstOrFail()->version());
            }
        }
        $time = app(SiteTime::class)->forDisplay(now()->addDays(2))?->format('Y-m-d\TH:i') ?? '';
        $page = Livewire::actingAs($user)->test(...match ($act) {
            'approve', 'approve for later' => [ReviewInbox::class],
            'approve a change' => [ReviewChanges::class],
            'unschedule' => [Index::class, ['section' => 'posts']],
            default => [EntryEditor::class, ['ulid' => $post->ulid]],
        });
        if ($page->instance() instanceof ReviewInbox) {
            $page->set('tab', 'queue')->call('open', $post->ulid);
        }
        $run = static fn () => match ($act) {
            'approve' => $page->call('apply', 'approve'),
            'approve for later' => $page->call('approveLater', 'approve', $time),
            'approve a change' => $page->call('openChange', $post->ulid, 'approve', 'approve')->call('confirmChange'),
            'unschedule' => $page->call('unschedule', $post->ulid),
            default => $page->call('applyChange'),
        };
        $stored = static fn (): array => [
            (array) DB::table('entries')->where('id', $post->id)->first(['status', 'workflow_state', 'published_at', 'scheduled_by']),
            $post->fresh()->translationFor('vi')?->title,
            DB::table('entry_drafts')->where('entry_id', $post->id)->count(),
            DB::table('audit_logs')->count(),
            DB::table('site_notifications')->count(),
        ];
        $before = $stored();

        Exceptions::fake();
        $met = false;
        dlbOnce('insert into "'.$at.'"', static function () use (&$met): void {
            $met = true;
            DB::statement("do $$ begin raise exception 'met another change' using errcode = '40P01'; end $$");
        }, match (true) {   // the line of the move itself: a new date of publishing leaves one of its own, earlier
            $at !== 'audit_logs' => null,
            $change => EntryDraftAudit::APPLIED,
            default => EntryStatusAudit::ACTION,
        });
        $run();

        expect($met)->toBeTrue()->and($stored())->toBe($before);
        Exceptions::assertReportedCount(1);

        $run();   // tried again, all of it is made
        [, , , $records, $notices] = $stored();
        expect($stored()[0] === $before[0] && $stored()[1] === $before[1])->toBeFalse()
            ->and($records)->toBeGreaterThan($before[3])
            ->and($notices)->toBeGreaterThan($before[4]);
        Exceptions::assertReportedCount(1);
    });
})->with(['approve', 'approve for later', 'unschedule', 'approve a change', 'apply a change'])->with(['audit_logs', 'site_notifications']);

it('keeps the reason of a return, and the post at its stage, when the return met another write', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $post = dlbPost(dlbGroup('posts'), ['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id]);
        $page = Livewire::actingAs(dlbUser())->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $post->ulid)
            ->call('askNote', 'reject')->set('note', 'Thiếu ảnh');
        dlbOnce('insert into "audit_logs"', static fn () => DB::statement("do $$ begin raise exception 'met another change' using errcode = '40P01'; end $$"), EntryStatusAudit::ACTION);

        $page->call('apply', 'reject')->assertHasErrors('inbox')->assertSet('noteOpen', true)->assertSet('noteKey', 'reject')->assertSet('note', 'Thiếu ảnh');
        expect($post->fresh()->workflow_state)->toBe('pending');

        $page->call('apply', 'reject')->assertHasNoErrors()->assertSet('noteOpen', false);
        expect($post->fresh()->workflow_state)->not->toBe('pending');
    });
});

/** From now on the first statement like $like meets another write; it has run by then, so what it wrote must be taken back. */
function dlbClash(string $like, ?string $bound = null): void
{
    dlbOnce($like, static fn () => DB::statement("do $$ begin raise exception 'met another change' using errcode = '40P01'; end $$"), $bound);
}

/** @return array<string, mixed> all that a step on posts may write, as stored now */
function dlbWritten(): array
{
    $rows = static fn (string $table, string $order = 'id'): array => DB::table($table)->orderBy($order)->get()->map(static fn (object $row): array => (array) $row)->all();

    return [
        'entries' => $rows('entries'), 'texts' => $rows('entry_translations'), 'changes' => $rows('entry_drafts'), 'versions' => $rows('entry_revisions'),
        'addresses' => $rows('routes'), 'redirects' => $rows('redirects'), 'categories' => $rows('taxonomies'),
        'records' => DB::table('audit_logs')->count(), 'notices' => DB::table('site_notifications')->count(),
    ];
}

/** @return list<string> the messages the last request sent to the browser */
function dlbToasts(mixed $page): array
{
    return array_values(array_filter(array_map(static fn (array $sent): ?string => $sent['params']['text'] ?? null, $page->effects['dispatches'] ?? [])));
}

/** A page of the website, a page above it when $under is given. */
function dlbPage(string $title, ?Entry $under = null, int $position = 0): Entry
{
    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'parent_id' => $under?->id, 'position' => $position, 'meta' => []]);
    $page->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => 'trang-'.$page->id, 'status' => 'draft', 'body' => ['blocks' => []]]);

    return $page->fresh();
}

it('takes a step of the list back whole when it met another write, says «try again», and makes it at the next try', function (string $act, string $at, ?string $bound = null): void {
    app(Tenancy::class)->enter(1, function () use ($act, $at, $bound): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup('posts'));
        app(PublishEntry::class)->handle($post, 'vi', $user);
        [$above, $page] = [dlbPage('Trang trên'), dlbPage('Trang dưới', position: 1)];
        $child = dlbPage('Trang con', $page);
        $act === 'delete a post for good' && $post->delete();
        $act === 'delete a page for good' && $child->delete();
        $list = match ($act) {
            'delete a post for good' => dlbTrash($user, 'posts'),
            'delete a page for good' => Livewire::actingAs($user)->withQueryParams(['tab' => 'trash'])->test(Index::class),
            'title', 'link', 'copy', 'trash' => Livewire::actingAs($user)->test(Index::class, ['section' => 'posts'])->set('selected', [$post->ulid]),
            default => Livewire::actingAs($user)->test(Index::class)->set('selected', [$above->ulid]),
        };
        $run = static fn () => match ($act) {
            'title' => $list->call('saveTitle', $post->ulid, 'Tên mới'),
            'link' => $list->call('saveSlug', $post->ulid, 'duong-dan-moi'),
            'copy' => $list->call('duplicate', $post->ulid),
            'trash' => $list->call('trash', $post->ulid),
            'trash a page and those under it' => $list->call('trash', $page->ulid, true),
            'delete a post for good' => $list->call('forceDelete', $post->ulid),
            'delete a page for good' => $list->call('forceDelete', $child->ulid),
            'move a page' => $list->call('movePageTo', $page->ulid, $above->ulid),
            'move a page one place' => $list->call('movePageStep', $page->ulid, 'up'),
        };
        [$before, $selected] = [dlbWritten(), $list->get('selected')];

        Exceptions::fake();
        dlbClash($at, $bound);
        $run();

        expect(dlbToasts($list))->toBe([__('entries.conflict_again')])
            ->and(dlbWritten())->toBe($before)
            ->and($list->get('selected'))->toBe($selected);
        Exceptions::assertReportedCount(1);
        if ($act === 'title' || $act === 'link') {
            // the field is still open, with what was typed in it
            $list->assertSet('typedUlid', $post->ulid)->assertSet('typedIn', $act === 'title' ? 'title' : 'slug')->assertSeeHtml('wire:key="typed-'.$post->ulid.'-1"');
        }

        $run();
        expect(dlbWritten())->not->toBe($before)->and(dlbToasts($list))->not->toContain(__('entries.conflict_again'));
        if ($act === 'title' || $act === 'link') {
            $list->assertSet('typedUlid', '')->assertDontSeeHtml('wire:key="typed-');
            expect($post->fresh()->translationFor('vi')?->only(['title', 'slug']))->toBe($act === 'title' ? ['title' => 'Tên mới', 'slug' => 'tl-'.$post->id] : ['title' => 'Catalogue', 'slug' => 'duong-dan-moi']);
        }
        Exceptions::assertReportedCount(1);
    });
})->with([
    'title' => ['title', 'insert into "entry_revisions"'],
    'link' => ['link', 'insert into "entry_revisions"'],
    'copy' => ['copy', 'block_usages'],
    'trash' => ['trash', 'update "entries"'],
    'trash a page and those under it' => ['trash a page and those under it', 'update "entries"'],
    'delete a post for good' => ['delete a post for good', 'delete from "entries"'],
    'delete a page for good' => ['delete a page for good', 'delete from "entries"'],
    'move a page' => ['move a page', 'insert into "audit_logs"', 'cms.page.moved'],
    'move a page one place' => ['move a page one place', 'insert into "audit_logs"', 'cms.page.moved'],
]);

it('offers «Hoàn tác» again when it met another write, and takes the step back at the next try', function (string $act): void {
    app(Tenancy::class)->enter(1, function () use ($act): void {
        [$above, $page] = [dlbPage('Trang trên'), dlbPage('Trang dưới', position: 1)];
        $list = Livewire::actingAs(dlbUser())->test(Index::class);
        $act === 'trash' ? $list->call('trash', $page->ulid) : $list->call('movePageTo', $page->ulid, $above->ulid);
        $offer = $act === 'trash' ? 'trashUndo' : 'moveUndo';
        [$before, $offered] = [dlbWritten(), $list->get($offer)];
        expect($offered)->not->toBeNull();

        $act === 'trash' ? dlbClash('update "entries"') : dlbClash('insert into "audit_logs"', 'cms.page.moved');
        $list->call($act === 'trash' ? 'undoTrash' : 'undoMovePage');
        $list->assertSet('toastMsg', __($act === 'trash' ? 'entries.bulk_conflict' : 'entries.conflict_again'))->assertSet('toastTone', 'warn')->assertSet($offer, $offered);
        expect(dlbToasts($list))->toBe([])->and(dlbWritten())->toBe($before);

        $list->call($act === 'trash' ? 'undoTrash' : 'undoMovePage')->assertSet('toastTone', 'success')->assertSet('trashUndo', null)->assertSet('moveUndo', null);
        expect(Entry::query()->whereKey($page->id)->whereNull('parent_id')->exists())->toBeTrue();
    });
})->with(['trash', 'move']);

it('takes a step of the editor back whole when it met another write, keeps what is typed, and makes it at the next try', function (string $act): void {
    app(Tenancy::class)->enter(1, function () use ($act): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup('posts'));
        app(PublishEntry::class)->handle($post, 'vi', $user);
        if ($act === 'restore') {
            $post->translationFor('vi')?->update(['title' => 'Tên sau']);
        }
        if ($act === 'throw the change away') {
            app(SaveEntryDraft::class)->handle($post->fresh(), dlbUser('entries.view', 'entries.create', 'entries.edit.any', 'entries.submit'), 'vi', ['title' => 'Tên trong thay đổi']);
        }
        $page = Livewire::actingAs($user)->test(EntryEditor::class, ['ulid' => $post->ulid]);
        $act === 'restore' && $page->call('askRestore', EntryRevision::query()->where('entry_id', $post->id)->orderBy('id')->firstOrFail()->ulid)->assertSet('revAskOpen', true);
        $page->set('excerpt', 'Đang gõ');
        $run = static fn () => match ($act) {
            'trash' => $page->call('trash'),
            'restore' => $page->call('restoreRevision'),
            'throw the change away' => $page->call('discardChange'),
            'new category' => $page->call('addCategory', 'Chuyên mục mới'),
        };
        $before = dlbWritten();

        Exceptions::fake();
        match ($act) {
            'trash' => dlbClash('update "entries"'),
            'restore' => dlbClash('insert into "audit_logs"', RestoreEntryRevision::AUDIT_ACTION),
            'throw the change away' => dlbClash('insert into "audit_logs"', EntryDraftAudit::DISCARDED),
            'new category' => dlbClash('insert into "audit_logs"', 'cms.taxonomy.created'),
        };
        $run();

        match ($act) {
            'throw the change away' => $page->assertHasErrors('workflow')->assertSee(__('entries.conflict_again')),
            'new category' => $page->assertHasErrors('catNew')->assertSee(__('entries.conflict_again')),
            default => expect(dlbToasts($page))->toBe([__('entries.conflict_again')]),
        };
        $page->assertSet('excerpt', 'Đang gõ');
        // the question about the version stays open with its button
        $act === 'restore' && $page->assertSet('revAskOpen', true)->assertSet('revRefusal', null)->assertSeeHtml('data-rev-do');
        expect(dlbWritten())->toBe($before);
        Exceptions::assertReportedCount(1);

        $run();
        expect(match ($act) {
            'trash' => Entry::onlyTrashed()->whereKey($post->id)->exists(),
            'restore' => $post->fresh()->translationFor('vi')?->title === 'Catalogue',
            'throw the change away' => EntryDraft::query()->where('entry_id', $post->id)->doesntExist(),
            'new category' => DB::table('taxonomy_translations')->where('name', 'Chuyên mục mới')->exists(),
        })->toBeTrue();
        // a move to the Trash leaves no line in the log
        expect(DB::table('audit_logs')->count() > $before['records'])->toBe($act !== 'trash');
        Exceptions::assertReportedCount(1);
    });
})->with(['trash', 'restore', 'throw the change away', 'new category']);

it('keeps the saved text and the typed end time when only the end time met another write', function (string $button): void {
    app(Tenancy::class)->enter(1, function () use ($button): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup('posts'));
        $button === 'publish' && app(PublishEntry::class)->handle($post, 'vi', $user);
        $at = (string) app(SiteTime::class)->forDisplay(now()->addDays(9))?->format('Y-m-d\TH:i');
        $page = Livewire::actingAs($user)->test(EntryEditor::class, ['ulid' => $post->ulid])->set('title', 'Tên mới')->set('expiresAt', $at);

        dlbClash('"expires_at" = ?');
        $page->call($button)->assertHasErrors('expiresAt')->assertSet('expiresAt', $at)->assertSee(__('entries.conflict_again'));
        expect($post->fresh()->expires_at)->toBeNull()->and($post->fresh()->translationFor('vi')?->title)->toBe('Tên mới');

        $page->call($button)->assertHasNoErrors();
        expect(app(SiteTime::class)->forDisplay($post->fresh()->expires_at)?->format('Y-m-d\TH:i'))->toBe($at);
    });
})->with(['save', 'publish']);

it('writes the end time at the next try when it met another write after the post went up before its schedule', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $post = dlbPost(dlbGroup('posts'), ['status' => 'scheduled', 'published_at' => now()->addDays(5)]);
        $at = (string) app(SiteTime::class)->forDisplay(now()->addDays(2))?->format('Y-m-d\TH:i');   // before the schedule: it waits for the post to go up
        $page = Livewire::actingAs(dlbUser())->test(EntryEditor::class, ['ulid' => $post->ulid])->set('expiresAt', $at);

        dlbClash('"expires_at" = ?');
        $page->call('publish')->assertHasErrors('expiresAt')->assertSet('expiresAt', $at)->assertSee(__('entries.conflict_again'));
        expect($post->fresh()->only(['status', 'expires_at']))->toBe(['status' => 'published', 'expires_at' => null]);

        $page->call('publish')->assertHasNoErrors();
        expect(app(SiteTime::class)->forDisplay($post->fresh()->expires_at)?->format('Y-m-d\TH:i'))->toBe($at);
    });
});

it('keeps the Google texts typed in the inbox, and the ticks of a bulk approval, when they met another write', function (string $act): void {
    app(Tenancy::class)->enter(1, function () use ($act): void {
        $home = dlbGroup('posts');
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $posts = array_map(static fn (): Entry => dlbPost($home, ['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id]), [1, 2]);
        $ticked = [$posts[0]->ulid, $posts[1]->ulid];
        $page = Livewire::actingAs(dlbUser())->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $posts[0]->ulid);
        $act === 'approve' ? $page->call('togglePick', $ticked[0])->call('togglePick', $ticked[1]) : $page->set('seoTitle', 'Tên trên Google')->set('seoDescription', 'Mô tả trên Google');
        $before = dlbWritten();

        Exceptions::fake();
        dlbClash($act === 'approve' ? 'order by "id" asc for update' : 'update "entry_translations"');
        $page->call($act === 'approve' ? 'approvePicked' : 'saveSeo');
        $act === 'approve'
            ? $page->assertHasErrors('inbox')->assertSet('picked', $ticked)->assertSet('bulkFailed', [])
            : $page->assertHasErrors('seo')->assertSet('seoTitle', 'Tên trên Google')->assertSet('seoDescription', 'Mô tả trên Google')->assertSet('current', $posts[0]->ulid);
        $page->assertSee(__('entries.conflict_again'));
        expect(dlbWritten())->toBe($before);
        Exceptions::assertReportedCount(1);

        $page->call($act === 'approve' ? 'approvePicked' : 'saveSeo')->assertHasNoErrors();
        $act === 'approve'
            ? expect(Entry::query()->whereIn('ulid', $ticked)->pluck('status')->all())->toBe(['published', 'published'])
            : expect($posts[0]->fresh()->translationFor('vi')?->only(['seo_title', 'seo_description']))->toBe(['seo_title' => 'Tên trên Google', 'seo_description' => 'Mô tả trên Google']);
    });
})->with(['approve', 'google texts']);

it('sends a fault that is no other write to the error page, with nothing stored', function (string $act): void {
    app(Tenancy::class)->enter(1, function () use ($act): void {
        $user = dlbUser();
        $post = dlbPost(dlbGroup('posts'));
        $page = $act === 'trash in the editor'
            ? Livewire::actingAs($user)->test(EntryEditor::class, ['ulid' => $post->ulid])
            : Livewire::actingAs($user)->test(Index::class, ['section' => 'posts']);
        $before = dlbWritten();
        dlbOnce($act === 'title' ? 'update "entry_translations"' : 'update "entries"', static fn () => throw new LogicException('a fault of ours'));

        expect(static fn () => match ($act) {
            'title' => $page->call('saveTitle', $post->ulid, 'Tên mới'),
            'trash' => $page->call('trash', $post->ulid),
            'trash in the editor' => $page->call('trash'),
        })->toThrow(LogicException::class, 'a fault of ours')
            ->and(dlbWritten())->toBe($before);
    });
})->with(['title', 'trash', 'trash in the editor']);

it('says a post is gone, and writes nothing, when a colleague took it away at the moment of the step', function (string $act, string $how): void {
    $made = app(Tenancy::class)->enter(1, static function () use ($act): array {
        $user = dlbUser();
        $home = dlbGroup('posts');
        $waits = in_array($act, ['google texts', 'approve', 'approve for later'], true);
        $waits && app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        $post = dlbPost($home, match (true) {
            $waits => ['status' => 'pending', 'workflow_state' => 'pending', 'author_id' => User::factory()->create()->id],
            $act === 'unschedule' => ['status' => 'scheduled', 'published_at' => now()->addDays(2)],
            default => [],
        });
        if (in_array($act, ['apply the change', 'throw the change away', 'restore'], true)) {
            app(PublishEntry::class)->handle($post, 'vi', $user);
            $act !== 'restore' && app(SaveEntryDraft::class)->handle($post->fresh(), dlbUser('entries.view', 'entries.create', 'entries.edit.any', 'entries.submit'), 'vi', ['title' => 'Tên mới']);
        }

        return ['user' => $user, 'post' => $post->fresh()];
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made, $act, $how): void {
        ['user' => $user, 'post' => $post] = $made;
        $page = match ($act) {
            'title', 'link' => Livewire::actingAs($user)->test(Index::class, ['section' => 'posts']),
            'google texts', 'approve', 'approve for later' => Livewire::actingAs($user)->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $post->ulid),
            default => Livewire::actingAs($user)->test(EntryEditor::class, ['ulid' => $post->ulid]),
        };
        $act === 'restore' && $page->call('askRestore', EntryRevision::query()->where('entry_id', $post->id)->firstOrFail()->ulid);
        $act === 'google texts' ? $page->set('seoTitle', 'Tên trên Google') : null;
        in_array($act, ['title', 'link', 'google texts', 'approve', 'approve for later'], true) || $page->set('title', 'Tên đang gõ');
        $texts = static fn (): array => DB::table('entry_translations')->where('entry_id', $post->id)->get(['title', 'slug', 'seo_title'])->all();
        [$before, $records] = [$texts(), DB::table('audit_logs')->count()];

        $met = false;
        $goes = static function () use ($post, $how, &$met): void {
            $met = true;
            dlbBeside(static fn () => $how === 'trashed'
                ? DB::table('entries')->where('id', $post->id)->update(['deleted_at' => now()])
                : DB::table('entries')->where('id', $post->id)->delete());
        };
        // after the screen's own read of the post, before the step asks for its row
        match ($act) {
            'title', 'link', 'save', 'throw the change away' => dlbOnce('"ulid" = ?', $goes, $post->ulid),
            'unschedule' => dlbOnce('"ulid" = ?', static fn () => dlbOnce('"ulid" = ?', $goes, $post->ulid), $post->ulid),
            'apply the change' => dlbOnce('from "entry_drafts"', $goes),
            'restore' => dlbOnce('from "entry_revisions"', $goes),
            default => dlbOnce('from "taxonomy_translations"', $goes),
        };
        $time = app(SiteTime::class)->forDisplay(now()->addDays(2))?->format('Y-m-d\TH:i') ?? '';
        match ($act) {
            'title' => $page->call('saveTitle', $post->ulid, 'Tên mới'),
            'link' => $page->call('saveSlug', $post->ulid, 'duong-dan-moi'),
            'google texts' => $page->call('saveSeo'),
            'approve' => $page->call('apply', 'approve'),
            'approve for later' => $page->call('approveLater', 'approve', $time),
            'save' => $page->call('save'),
            'unschedule' => $page->call('unschedule'),
            'apply the change' => $page->call('applyChange'),
            'throw the change away' => $page->call('discardChange'),
            'restore' => $page->call('restoreRevision'),
        };

        expect($met)->toBeTrue();
        match ($act) {
            'title', 'link' => expect(dlbToasts($page))->toBe([__('entries.row_stale')]),
            'google texts', 'approve', 'approve for later' => expect($page->errors()->first('inbox'))->toBe(__('admin.inbox.err_gone')),
            default => expect(dlbToasts($page->assertSet('title', 'Tên đang gõ')))->toBe([__('admin.editor.gone')]),
        };
        expect($texts())->toEqual($how === 'trashed' ? $before : [])
            ->and(DB::table('audit_logs')->count())->toBe($records);
    });
})->with([
    ['title', 'trashed'], ['title', 'deleted'], ['link', 'trashed'], ['link', 'deleted'], ['google texts', 'trashed'], ['google texts', 'deleted'],
    ['approve', 'deleted'], ['approve for later', 'deleted'], ['save', 'trashed'], ['save', 'deleted'], ['unschedule', 'trashed'], ['unschedule', 'deleted'],
    ['apply the change', 'deleted'], ['throw the change away', 'deleted'], ['restore', 'deleted'],
]);

it('logs no fault when a person or a bulk run is asked to try again because a category changed section', function (string $road): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbBare();
        dlbGive($made['draft'], dlbFile('nhap'));
        $made['user']->givePermissionTo('entries.view');

        return $made;
    });
    $this->actingAs($made['user']);
    app(Tenancy::class)->enter(1, function () use ($made, $road): void {
        $list = Livewire::actingAs($made['user'])->test(Index::class, ['section' => 'posts']);
        expect(app(SectionResolver::class)->forCategory($made['news']->fresh())['key'] ?? null)->toBe('posts');
        Exceptions::fake();
        // the category goes over to the library after the run has read the sections, before it writes
        dlbOnce('for update', static fn () => dlbBeside(static fn () => app(MoveTaxonomy::class)->handle($made['news']->fresh(), $made['group']->fresh(), 0, true)));

        $road === 'one'
            ? $list->call('changeStatus', $made['draft']->ulid, 'published')
            : $list->set('selected', [$made['draft']->ulid])->call('bulkPublish');

        $list->assertDispatched('bs-toast', text: __($road === 'one' ? 'entries.conflict_again' : 'entries.bulk_conflict'));
        expect($made['draft']->fresh()->status)->toBe('draft');
        Exceptions::assertNothingReported();
    });
})->with(['one', 'bulk']);

it('asks for the member\'s categories again once a bulk run holds the posts, and leaves out one that has left them', function (): void {
    $made = app(Tenancy::class)->enter(1, static function (): array {
        $made = dlbInLimits(false);

        return [...$made, 'stays' => dlbPost($made['category'])];
    });
    $this->actingAs($made['limited']);
    app(Tenancy::class)->enter(1, function () use ($made): void {
        $list = Livewire::actingAs($made['limited'])->test(Index::class, ['section' => 'posts'])->set('selected', [$made['post']->ulid, $made['stays']->ulid]);
        app(CategoryScopes::class)->forget();   // the click is a request of its own
        expect(app(CategoryScopes::class)->coversEntry($made['limited'], $made['post']->fresh()))->toBeTrue();   // what it asked before it held the posts
        dlbOutOfLimits($made);

        $list->call('bulkTrash')->assertOk();
        expect($made['sub']->fresh()->parent_id)->toBe($made['beside']->id)
            ->and(Entry::withTrashed()->findOrFail($made['post']->id)->trashed())->toBeFalse()
            ->and(Entry::withTrashed()->findOrFail($made['stays']->id)->trashed())->toBeTrue();
    });
});
