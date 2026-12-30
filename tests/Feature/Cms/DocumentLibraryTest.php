<?php

use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\ApproveEntryForLater;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\Taxonomies\MoveTaxonomy;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\LegalDocumentRejectedException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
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
        app(ApproveEntryForLater::class)->approve($post, 'vi', $approver, 'approve', now()->addHour());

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

it('does not bring a live document back from the Trash while its file is gone', function (): void {
    [$user, $post, $file] = app(Tenancy::class)->enter(1, function (): array {
        $user = dlbUser();
        $post = dlbLive(dlbGroup(), $user);
        $file = Media::query()->where('ulid', dlbFiles($post)[0])->firstOrFail();
        $post->delete();
        $file->delete();

        return [$user, $post, $file];
    });
    app(Tenancy::class)->enter(1, function () use ($user, $post, $file): void {
        $list = Livewire::actingAs($user)->withQueryParams(['tab' => 'trash'])->test(Index::class, ['section' => DocumentLibrary::KEY]);
        $list->call('restore', $post->ulid);
        expect(Entry::query()->find($post->id))->toBeNull();
        $list->set('selected', [$post->ulid])->call('bulkRestore');
        expect(Entry::query()->find($post->id))->toBeNull();
        $file->restore();
        $list->call('restore', $post->ulid);
        expect(Entry::query()->find($post->id)?->status)->toBe('published');
    });
});
