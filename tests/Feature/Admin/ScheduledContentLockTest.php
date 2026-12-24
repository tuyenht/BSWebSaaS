<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Actions\AddEntryLanguageDraft;
use App\Modules\Cms\Actions\ApplyEntryDraft;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\MovePage;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\PublishScheduledEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Actions\SaveEntrySeo;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Actions\UnpublishExpiredEntry;
use App\Modules\Cms\Data\EntryLanguageDraftData;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\EntryDraftRejectedException;
use App\Modules\Cms\Exceptions\EntryLanguageRejectedException;
use App\Modules\Cms\Exceptions\PageMoveRejectedException;
use App\Modules\Cms\Exceptions\RevisionRestoreRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\EntryDraftAudit;
use App\Modules\Cms\Support\PageRules;
use App\Modules\Cms\Support\ScheduledSubPages;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Enums\ImportProblem;
use App\Modules\Import\Support\DraftRefusal;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Scheduled content is cleared to go live: until its schedule is cancelled, only a member who may publish
 * it writes to it (SaveEntryDraft::scheduleLock). Everyone else is told so in one sentence, in the editor,
 * the list, the version history, the reviewer's Google boxes and the page tree, and nothing stored changes.
 * So is the address a scheduled page was given, through the link of the pages above it and the Trash.
 * The AI's versions and the move to another section keep the same rule in their own files' tests.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @param  list<string>  $permissions */
function sclMember(array $permissions, int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'scl-'.md5(implode(',', $permissions)), $permissions));

    return $user->fresh() ?? $user;
}

/** A member who writes their own content and may not publish. */
function sclWriter(): User
{
    return sclMember(['entries.view', 'entries.edit.own']);
}

/** The same writer, who may also move their own content to the Trash, bring it back and delete it for good. */
function sclDeleter(): User
{
    return sclMember(['entries.view', 'entries.edit.own', 'entries.delete.own']);
}

function sclPublisher(int $site = 1): User
{
    return sclMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish'], $site);
}

function sclDraft(?User $author, string $slug, string $type = 'post', ?Entry $parent = null): Entry
{
    $entry = Entry::query()->create(['type' => $type, 'status' => 'draft', 'author_id' => $author?->id, 'parent_id' => $parent?->id, 'meta' => []]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Bài '.$slug, 'slug' => $slug, 'status' => 'draft', 'excerpt' => 'Tóm tắt',
        'body' => ['blocks' => [['type' => 'richtext', 'props' => ['html' => '<p>Nội dung đã xem</p>']]]]]);
    if ($type === 'post') {
        $category = Taxonomy::query()->where('vocabulary', 'post_cat')->first();
        if ($category === null) {
            $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
            $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        }
        $entry->assignCategories([$category->id]);
    }

    return $entry->fresh() ?? $entry;
}

/** The same content, scheduled for tomorrow by $publisher. */
function sclScheduled(?User $author, User $publisher, string $slug, string $type = 'post', ?Entry $parent = null): Entry
{
    $entry = sclDraft($author, $slug, $type, $parent);
    app(TransitionEntryStatus::class)->handle($entry, EntryStatus::Scheduled, $publisher, now()->addDay());

    return $entry->fresh() ?? $entry;
}

/** @return array<string, mixed> everything stored of the entry that a save could write */
function sclStored(Entry $entry): array
{
    return [
        'entry' => (array) DB::table('entries')->where('id', $entry->id)->first(),
        'versions' => DB::table('entry_translations')->where('entry_id', $entry->id)->orderBy('id')->get()->map(fn (object $r): array => (array) $r)->all(),
        'terms' => DB::table('entry_taxonomies')->where('entry_id', $entry->id)->orderBy('taxonomy_id')->get()->map(fn (object $r): array => (array) $r)->all(),
        'revisions' => EntryRevision::query()->where('entry_id', $entry->id)->count(),
    ];
}

/** $count draft pages without a text under $parent, written straight to the table. */
function sclRows(int $count, Entry $parent, User $author): void
{
    $now = now();
    DB::table('entries')->insert(array_map(fn (int $i): array => ['site_id' => 1, 'ulid' => (string) Str::ulid(), 'type' => 'page', 'status' => 'draft', 'meta' => '{}',
        'parent_id' => $parent->id, 'author_id' => $author->id, 'position' => $i, 'created_at' => $now, 'updated_at' => $now], range(1, $count)));
}

function sclEditor(User $member, Entry $entry): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $entry->ulid]);
}

function sclSentence(): string
{
    return __('entries.err_scheduled_later');
}

/** The current website shows English beside Vietnamese. */
function sclEnglish(): void
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
}

/** The current website puts a page's address under its parent page's (`nested`), or not (`flat`). */
function sclPageAddresses(string $pattern): void
{
    SiteSetting::query()->updateOrCreate(['group_name' => 'permalinks', 'key' => 'pages'], ['value' => ['pattern' => $pattern]]);
}

/** The same sentence, naming the scheduled page it is about. */
function sclNamed(string $slug): string
{
    return '«Bài '.$slug.'»: '.sclSentence();
}

/** Why a scheduled page stays in the Trash while a page above it is there, named ($slug) or not. */
function sclBelowTrash(?string $slug = null): string
{
    return ($slug === null ? '' : '«Bài '.$slug.'»: ').__('entries.err_scheduled_parent');
}

/** Why a page stays in the Trash: the scheduled page out of it whose address would change, named. */
function sclMovedBack(string $slug): string
{
    return '«Bài '.$slug.'»: '.__('entries.err_scheduled_sub_on_restore');
}

/** Why the scheduled page is not moved to the Trash while a page above it is there, named. */
function sclUnderTrash(string $slug): string
{
    return '«Bài '.$slug.'»: '.__('entries.err_scheduled_under_trash');
}

/** The address the page has as it is stored now. */
function sclAddress(Entry $page, string $locale = 'vi'): string
{
    $page = $page->fresh() ?? $page;

    return app(PathBuilder::class)->forEntry($page, $locale, (string) $page->translationFor($locale)?->slug);
}

/**
 * The page has a version in exactly these languages.
 *
 * @param  list<string>  $locales
 */
function sclVersions(Entry $page, array $locales): void
{
    $version = $page->translationFor('vi');
    foreach ($locales as $locale) {
        $page->translations()->updateOrCreate(['locale' => $locale], ['title' => $version?->title, 'slug' => $version?->slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
    }
    $page->translations()->whereNotIn('locale', $locales)->delete();
}

it('puts a scheduled post live as it was scheduled, whatever its author without the right to publish sends meanwhile', function (): void {
    $writer = sclWriter();
    $publisher = sclPublisher();
    $post = app(Tenancy::class)->enter(1, fn (): Entry => sclScheduled($writer, $publisher, 'khuyen-mai'));

    app(Tenancy::class)->enter(1, function () use ($writer, $post): void {
        $before = sclStored($post);
        $form = sclEditor($writer, $post)
            ->set('title', 'Tiêu đề khác')
            ->set('excerpt', 'Tóm tắt khác')
            ->call('save');
        expect(sclStored($post))->toBe($before);
        $form->assertHasErrors('workflow')->assertSee(sclSentence());
    });

    $this->travel(2)->days();
    $this->artisan('entries:publish-due')->assertSuccessful();

    app(Tenancy::class)->enter(1, function () use ($post): void {
        expect($post->fresh()->status)->toBe('published')
            ->and($post->fresh()->translationFor('vi')?->title)->toBe('Bài khuyen-mai')
            ->and($post->fresh()->translationFor('vi')?->excerpt)->toBe('Tóm tắt')
            ->and(SiteRoute::query()->where('entry_id', $post->id)->exists())->toBeTrue();
    });
});

it('says the sentence in every admin language', function (string $locale): void {
    expect(trans('entries.err_scheduled_later', [], $locale))->not->toBe('entries.err_scheduled_later')
        ->toContain((string) trans('entries.unsched', [], $locale))
        // a row in the Trash has no such button: that sentence says what brings the page back
        ->and(trans('entries.err_scheduled_parent', [], $locale))->not->toBe('entries.err_scheduled_parent')
        ->not->toContain((string) trans('entries.unsched', [], $locale))
        ->and(trans('entries.err_scheduled_sub_trashed', [], $locale))->not->toBe('entries.err_scheduled_sub_trashed')
        ->not->toContain((string) trans('entries.unsched', [], $locale))
        ->and(trans('entries.err_scheduled_sub_in_trash', [], $locale))->not->toBe('entries.err_scheduled_sub_in_trash')
        ->not->toContain((string) trans('entries.unsched', [], $locale))
        ->and(trans('entries.err_scheduled_sub_on_restore', [], $locale))->not->toBe('entries.err_scheduled_sub_on_restore')
        ->and(trans('entries.err_scheduled_under_trash', [], $locale))->not->toBe('entries.err_scheduled_under_trash')
        ->and(trans('entries.skip_scheduled_under_trash', [], $locale))->not->toBe('entries.skip_scheduled_under_trash')
        ->and(trans('entries.skip_too_many_below', [], $locale))->not->toBe('entries.skip_too_many_below')
        ->and(trans('entries.err_too_many_below', [], $locale))->not->toBe('entries.err_too_many_below');
})->with(['vi', 'en', 'zh', 'ja']);

it('opens scheduled content locked for a member who may not publish it: the reason, no save and no «Hủy hẹn giờ»', function (string $type): void {
    $writer = sclWriter();
    $publisher = sclPublisher();

    app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $type): void {
        $entry = sclScheduled($writer, $publisher, 'hen-gio', $type);

        sclEditor($writer, $entry)
            ->assertSeeHtml('data-sched-band')
            ->assertSee(sclSentence())
            ->assertDontSeeHtml('data-unsched')
            ->assertDontSeeHtml('wire:click="save"');
        sclEditor($publisher, $entry)
            ->assertSeeHtml('data-sched-band')
            ->assertDontSee(sclSentence())
            ->assertSeeHtml('data-unsched')
            ->assertSeeHtml('wire:click="save"');

        // the writer's own draft keeps its save
        sclEditor($writer, sclDraft($writer, 'ban-nhap', $type))
            ->assertDontSeeHtml('data-sched-band')
            ->assertSeeHtml('wire:click="save"');
    });
})->with(['post', 'page']);

it('refuses a form opened before the post was scheduled, keeps what was typed and shows the post as scheduled', function (string $save): void {
    $writer = sclWriter();
    $publisher = sclPublisher();

    app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $save): void {
        $post = sclDraft($writer, 'dang-viet');
        $form = sclEditor($writer, $post)->set('title', 'Đang viết dở');
        app(TransitionEntryStatus::class)->handle($post, EntryStatus::Scheduled, $publisher, now()->addDay());
        $before = sclStored($post);

        $form->call($save)
            ->assertSee(sclSentence())
            ->assertSet('status', 'scheduled')
            ->assertSet('title', 'Đang viết dở')
            ->assertDontSeeHtml('wire:click="save"');
        expect(sclStored($post))->toBe($before);
    });
})->with(['save', 'autosave']);

it('lets a member who may publish keep saving scheduled content, its time and status kept', function (string $rights): void {
    $member = $rights === 'any' ? sclPublisher() : sclMember(['entries.view', 'entries.edit.own', 'entries.publish']);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $post = sclScheduled($member, $member, 'sua-duoc');
        $at = $post->published_at;

        sclEditor($member, $post)->set('title', 'Tiêu đề mới')->call('save')->assertHasNoErrors();
        expect($post->fresh()->translationFor('vi')?->title)->toBe('Tiêu đề mới');

        Livewire::actingAs($member)->test(Index::class)
            ->call('saveTitle', (string) $post->ulid, 'Tiêu đề nữa')
            ->call('saveSlug', (string) $post->ulid, 'dia-chi-moi');
        $version = $post->fresh()->translationFor('vi');
        expect($version?->title)->toBe('Tiêu đề nữa')
            ->and($version?->slug)->toBe('dia-chi-moi')
            ->and(app(SaveEntrySeo::class)->handle($post, $member, 'vi', 'Google', '', SaveEntrySeo::print($version)))->toBeNull()
            ->and($post->fresh()->status)->toBe('scheduled')
            ->and($post->fresh()->published_at?->equalTo($at))->toBeTrue();
    });
})->with(['any', 'own']);

it('refuses the list’s quick title and address edits, and leaves another website’s post alone', function (): void {
    $writer = sclWriter();
    $publisher = sclPublisher();
    $other = app(Tenancy::class)->enter(2, fn (): Entry => sclDraft(null, 'web-khac'));
    $kept = app(Tenancy::class)->enter(2, fn (): array => sclStored($other));

    app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $other): void {
        $post = sclScheduled($writer, $publisher, 'trong-danh-sach');
        $before = sclStored($post);
        $said = fn (string $name, array $params): bool => $params['text'] === sclSentence();

        Livewire::actingAs($writer)->test(Index::class)
            ->call('saveTitle', (string) $post->ulid, 'Tên khác')->assertDispatched('bs-toast', $said);
        Livewire::actingAs($writer)->test(Index::class)
            ->call('saveSlug', (string) $post->ulid, 'dia-chi-khac')->assertDispatched('bs-toast', $said);
        expect(sclStored($post))->toBe($before);

        foreach ([['saveTitle', 'Tên khác'], ['saveSlug', 'dia-chi-khac']] as [$edit, $value]) {
            Livewire::actingAs($publisher)->test(Index::class)->call($edit, (string) $other->ulid, $value);
        }
    });

    expect(app(Tenancy::class)->enter(2, fn (): array => sclStored($other)))->toBe($kept);
});

it('restores no earlier version onto scheduled content for a member who may not publish it', function (): void {
    $writer = sclWriter();
    $publisher = sclPublisher();

    app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
        $post = sclDraft($writer, 'co-lich-su');
        app(RecordEntryRevision::class)->forLocale($post, $post->translationFor('vi'), RevisionKind::Edit, $writer);
        $version = EntryRevision::query()->where('entry_id', $post->id)->sole();
        $post->translationFor('vi')?->update(['title' => 'Bản đã xem']);
        app(TransitionEntryStatus::class)->handle($post, EntryStatus::Scheduled, $publisher, now()->addDay());
        $before = sclStored($post);

        expect(fn () => app(RestoreEntryRevision::class)->handle($version, $writer))
            ->toThrow(fn (RevisionRestoreRejectedException $e) => expect($e->userMessage())->toBe(sclSentence()));
        expect(sclStored($post))->toBe($before);

        app(RestoreEntryRevision::class)->handle($version, $publisher);
        expect($post->fresh()->translationFor('vi')?->title)->toBe('Bài co-lich-su')
            ->and($post->fresh()->status)->toBe('scheduled');
    });
});

it('writes no Google title onto a post scheduled while its reader was open', function (): void {
    $publisher = sclPublisher();
    $reviewer = sclMember(['entries.view', 'entries.edit.any', 'entries.review', 'entries.approve']);

    app(Tenancy::class)->enter(1, function () use ($publisher, $reviewer): void {
        $post = sclScheduled(null, $publisher, 'google');
        $before = sclStored($post);

        $why = app(SaveEntrySeo::class)->handle($post, $reviewer, 'vi', 'Google', 'Mô tả', SaveEntrySeo::print($post->translationFor('vi')));
        expect($why)->toBe('scheduled_later')
            ->and(sclStored($post))->toBe($before);
    });
});

describe('the page tree', function (): void {
    it('keeps a scheduled page’s parent, from the list and the editor, for a member who may not publish it', function (): void {
        $writer = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            $page = sclScheduled($writer, $publisher, 'gioi-thieu', 'page');
            $target = sclDraft($writer, 'dich-vu', 'page');
            $before = sclStored($page);

            Livewire::actingAs($writer)->test(Index::class)->call('movePageTo', $page->ulid, $target->ulid)
                ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains((string) $params['text'], sclSentence()));
            sclEditor($writer, $page)->set('parentUlid', (string) $target->ulid)->call('save')->assertSee(sclSentence());
            expect(sclStored($page))->toBe($before);

            Livewire::actingAs($publisher)->test(Index::class)->call('movePageTo', $page->ulid, $target->ulid);
            expect($page->fresh()->parent_id)->toBe($target->id);
        });
    });

    it('keeps a page in its place when a scheduled page under it is not the member’s to publish, naming that page', function (string $case): void {
        $writer = $case === 'publishes only their own' ? sclMember(['entries.view', 'entries.edit.own', 'entries.publish']) : sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $case): void {
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $target = sclDraft($writer, 'dich-vu', 'page');
            $sub = sclScheduled($case === 'may not publish' ? $writer : null, $publisher, 'doi-ngu', 'page', $page);
            $before = [sclStored($page), sclStored($sub)];

            Livewire::actingAs($writer)->test(Index::class)->call('movePageTo', $page->ulid, $target->ulid)
                ->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains((string) $params['text'], '«Bài doi-ngu»')
                    && str_contains((string) $params['text'], sclSentence()));
            expect([sclStored($page), sclStored($sub)])->toBe($before);

            // its author may publish it: the move goes through
            if ($case === 'publishes only their own') {
                $sub->update(['author_id' => $writer->id]);
                $this->actingAs($writer);
                app(MovePage::class)->into($page->fresh(), $target);
                expect($page->fresh()->parent_id)->toBe($target->id);
            }
        });
    })->with(['may not publish', 'publishes only their own']);

    it('judges the scheduled sub-pages in the same number of queries however many there are', function (): void {
        $publisher = sclPublisher();
        $writer = sclWriter();
        $this->actingAs($publisher);

        app(Tenancy::class)->enter(1, function () use ($publisher, $writer): void {
            $page = fn (string $status, ?Entry $parent = null, ?int $author = null): Entry => Entry::query()->create([
                'type' => 'page', 'status' => $status, 'published_at' => $status === 'scheduled' ? now()->addDay() : null, 'author_id' => $author, 'parent_id' => $parent?->id]);
            $move = function (int $subPages, string $under) use ($page, $publisher): int {
                $top = $page('draft', $page('draft'));
                $target = $page('draft');
                for ($i = 0; $i < $subPages; $i++) {
                    $page($under === 'mixed' && $i % 2 === 0 ? 'published' : 'scheduled', $top, $i % 3 === 0 ? null : $publisher->id);   // two authors among them
                }
                $queries = countQueries(fn () => app(MovePage::class)->into($top, $target));
                expect($top->fresh()->parent_id)->toBe($target->id);

                return $queries;
            };
            $move(3, 'mixed');   // the member's rights are read once, before counting

            expect($move(14, 'mixed'))->toBe($move(3, 'mixed'))
                ->and($move(14, 'scheduled'))->toBe($move(2, 'scheduled'));

            // refused: as many queries for one scheduled sub-page as for a dozen
            $this->actingAs($writer);
            $refused = function (int $subPages) use ($page, $writer): int {
                $top = $page('draft', null, $writer->id);
                $target = $page('draft', null, $writer->id);
                for ($i = 0; $i < $subPages; $i++) {
                    $page('scheduled', $top, $writer->id);
                }

                return countQueries(fn () => expect(fn () => app(MovePage::class)->into($top, $target))
                    ->toThrow(fn (PageMoveRejectedException $e) => expect($e->reason)->toBe('subpage_scheduled')));
            };
            $refused(1);
            expect($refused(12))->toBe($refused(1));
        });
    });
});

it('leaves the schedule itself to those who may publish', function (): void {
    $writer = sclWriter();
    $publisher = sclPublisher();

    app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
        $post = sclScheduled($writer, $publisher, 'gio-dang');
        $before = sclStored($post);

        sclEditor($writer, $post)->set('scheduleAt', now()->addDays(5)->format('Y-m-d\TH:i'))->call('save');
        sclEditor($writer, $post)->call('unschedule');
        Livewire::actingAs($writer)->test(Index::class)->call('unschedule', (string) $post->ulid);
        expect(sclStored($post))->toBe($before);
    });
});

describe('the link of a page above a scheduled one', function (): void {
    it('is not changed from the list by a member who may not publish the page under it', function (string $under): void {
        $writer = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $under): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $parent = $under === 'two levels down' ? sclDraft($writer, 'cong-ty', 'page', $page) : $page;
            sclScheduled($writer, $publisher, 'doi-ngu', 'page', $parent);
            $before = sclStored($page);

            Livewire::actingAs($writer)->test(Index::class)->call('saveSlug', $page->ulid, 'abc')
                ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === sclNamed('doi-ngu'));
            expect(sclStored($page))->toBe($before);

            // its title is not part of an address
            Livewire::actingAs($writer)->test(Index::class)->call('saveTitle', $page->ulid, 'Về chúng tôi');
            expect($page->fresh()->translationFor('vi')?->title)->toBe('Về chúng tôi');

            Livewire::actingAs($publisher)->test(Index::class)->call('saveSlug', $page->ulid, 'abc');
            expect($page->fresh()->translationFor('vi')?->slug)->toBe('abc');
        });
    })->with(['its sub-page', 'two levels down']);

    it('is changed freely where page addresses are not nested, or no page under it is scheduled', function (string $case): void {
        $writer = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $case): void {
            sclPageAddresses($case === 'flat' ? 'flat' : 'nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $case === 'flat'
                ? sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page)
                : sclDraft($writer, 'doi-ngu', 'page', $page);
            sclScheduled($writer, $publisher, 'noi-khac', 'page');

            Livewire::actingAs($writer)->test(Index::class)->call('saveSlug', $page->ulid, 'abc');
            sclEditor($writer, $page)->set('slug', 'xyz')->call('save')->assertHasNoErrors();
            expect($page->fresh()->translationFor('vi')?->slug)->toBe('xyz');
        });
    })->with(['flat', 'a draft under it']);

    it('is refused on the link field in the editor, everything typed kept', function (): void {
        $writer = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page);
            $before = sclStored($page);

            $form = sclEditor($writer, $page)->set('title', 'Về chúng tôi')->set('slug', 'abc')->call('save')
                ->assertHasErrors('slug')
                ->assertSee(sclNamed('doi-ngu'))
                ->assertSet('title', 'Về chúng tôi')
                ->assertSet('slug', 'abc');
            expect(sclStored($page))->toBe($before);

            // the link put back: the rest is saved
            $form->set('slug', 'gioi-thieu')->call('save')->assertHasNoErrors();
            expect($page->fresh()->translationFor('vi')?->title)->toBe('Về chúng tôi');

            sclEditor($publisher, $page)->set('slug', 'abc')->call('save')->assertHasNoErrors();
            expect($page->fresh()->translationFor('vi')?->slug)->toBe('abc');
        });
    });

    it('is made in another language by a first version only where the page under it is not in that language', function (): void {
        $writer = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclEnglish();
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page)
                ->translations()->create(['locale' => 'en', 'title' => 'Our team', 'slug' => 'our-team', 'status' => 'draft', 'body' => ['blocks' => []]]);
            $before = sclStored($page);

            Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
                ->set('title', 'About us')->set('slug', 'about-us')->call('save')
                ->assertHasErrors('slug')
                ->assertSee(sclNamed('doi-ngu'))
                ->assertSet('title', 'About us');
            expect(sclStored($page))->toBe($before);

            Livewire::actingAs($publisher)->test(Editor::class, ['ulid' => $page->ulid, 'locale' => 'en'])
                ->set('title', 'About us')->set('slug', 'about-us')->call('save')->assertHasNoErrors();
            expect($page->fresh()->translationFor('en')?->slug)->toBe('about-us');

            // a page whose scheduled sub-page is in Vietnamese only has no English address to change
            $other = sclDraft($writer, 'dich-vu', 'page');
            sclScheduled($writer, $publisher, 'tu-van', 'page', $other);
            Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $other->ulid, 'locale' => 'en'])
                ->set('title', 'Services')->set('slug', 'services')->call('save')->assertHasNoErrors();
            expect($other->fresh()->translationFor('en')?->slug)->toBe('services');
        });
    });

    it('is made in another language by a content action only as the editor makes it', function (): void {
        $writer = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclEnglish();
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page);
            $sub->translations()->create(['locale' => 'en', 'title' => 'Our team', 'slug' => 'our-team', 'status' => 'draft', 'body' => ['blocks' => []]]);
            $other = sclDraft($writer, 'dich-vu', 'page');
            sclScheduled($writer, $publisher, 'tu-van', 'page', $other);
            $before = sclStored($page);
            $add = fn (Entry $to, User $by): mixed => app(AddEntryLanguageDraft::class)->handle($to, new EntryLanguageDraftData(locale: 'en', title: 'About us', slug: 'about-us-'.$to->id), $by);

            expect(fn () => $add($page, $writer))->toThrow(function (EntryLanguageRejectedException $e): void {
                expect($e->reason)->toBe('subpage_scheduled')->and($e->userMessage())->toBe(sclNamed('doi-ngu'));
                $said = DraftRefusal::of($e, true);
                expect($said->code)->toBe(ImportProblem::Forbidden)->and($said->sentence)->toBe(sclNamed('doi-ngu'));
            });
            expect(sclStored($page))->toBe($before)->and(sclAddress($sub, 'en'))->toBe('/our-team');

            // the scheduled page under the other one has no English address to change
            $add($other, $writer);
            expect($other->fresh()->translationFor('en')?->slug)->toBe('about-us-'.$other->id);

            $add($page, $publisher);
            expect(sclAddress($sub, 'en'))->toBe('/about-us-'.$page->id.'/our-team');
        });
    });

    it('is not changed when too many pages are under the page to find the scheduled ones', function (): void {
        $writer = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            sclRows(PageRules::WALK_SIZE + 1, $page, $writer);
            sclScheduled($writer, $publisher, 'noi-khac', 'page', sclDraft($writer, 'bon', 'page'));

            Livewire::actingAs($writer)->test(Index::class)->call('saveSlug', $page->ulid, 'abc')
                ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === __('entries.err_too_many_below'));
            expect(sclAddress($page))->toBe('/gioi-thieu');

            Livewire::actingAs($publisher)->test(Index::class)->call('saveSlug', $page->ulid, 'abc');
            expect(sclAddress($page))->toBe('/abc');
        });
    });

    it('is not brought back by an earlier version', function (): void {
        $writer = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            app(RecordEntryRevision::class)->forLocale($page, $page->translationFor('vi'), RevisionKind::Edit, $writer);
            $otherLink = EntryRevision::query()->where('entry_id', $page->id)->sole();
            $page->translationFor('vi')?->update(['slug' => 've-chung-toi', 'title' => 'Về chúng tôi']);
            app(RecordEntryRevision::class)->forLocale($page->fresh(), $page->fresh()->translationFor('vi'), RevisionKind::Edit, $writer);
            $sameLink = EntryRevision::query()->where('entry_id', $page->id)->whereKeyNot($otherLink->id)->sole();
            $page->translationFor('vi')?->update(['title' => 'Tiêu đề mới']);
            sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page);
            $before = sclStored($page);

            expect(fn () => app(RestoreEntryRevision::class)->handle($otherLink, $writer))
                ->toThrow(fn (RevisionRestoreRejectedException $e) => expect([$e->reason, $e->userMessage()])->toBe(['subpage_scheduled', sclNamed('doi-ngu')]));
            expect(sclStored($page))->toBe($before);

            app(RestoreEntryRevision::class)->handle($sameLink, $writer);
            expect($page->fresh()->translationFor('vi')?->title)->toBe('Về chúng tôi');

            app(RestoreEntryRevision::class)->handle($otherLink, $publisher);
            expect($page->fresh()->translationFor('vi')?->slug)->toBe('gioi-thieu');
        });
    });

    it('goes into the pending change of a live page, which is put on the website only by a member the page under it is not locked for', function (): void {
        $owner = sclMember(['entries.view', 'entries.edit.own', 'entries.publish']);
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($owner, $publisher): void {
            sclPageAddresses('nested');
            $page = sclDraft($owner, 'gioi-thieu', 'page');
            app(PublishEntry::class)->handle($page, 'vi', $publisher);
            sclScheduled(null, $publisher, 'doi-ngu', 'page', $page);
            $change = app(SaveEntryDraft::class)->handle($page->fresh(), $owner, 'vi', ['slug' => 'abc']);
            $before = sclStored($page);

            expect(fn () => app(ApplyEntryDraft::class)->handle($page->fresh(), $owner, $change->version()))
                ->toThrow(fn (EntryDraftRejectedException $e) => expect([$e->reason, $e->userMessage()])->toBe(['subpage_scheduled', sclNamed('doi-ngu')]));
            expect(sclStored($page))->toBe($before)
                ->and($change->fresh())->not->toBeNull();

            app(ApplyEntryDraft::class)->handle($page->fresh(), $publisher, $change->version());
            expect($page->fresh()->translationFor('vi')?->slug)->toBe('abc');
        });
    });

    it('says in the editor which language of the pending change is held', function (string $changed, string $field): void {
        $owner = sclMember(['entries.view', 'entries.edit.own', 'entries.publish']);
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($owner, $publisher, $changed, $field): void {
            sclEnglish();
            sclPageAddresses('nested');
            $page = sclDraft($owner, 'gioi-thieu', 'page');
            $page->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about', 'status' => 'draft', 'body' => ['blocks' => []]]);
            app(PublishEntry::class)->handle($page, 'vi', $publisher);
            sclScheduled(null, $publisher, 'doi-ngu', 'page', $page)
                ->translations()->create(['locale' => 'en', 'title' => 'Our team', 'slug' => 'our-team', 'status' => 'draft', 'body' => ['blocks' => []]]);
            app(SaveEntryDraft::class)->handle($page->fresh(), $owner, $changed, ['slug' => 'abc']);
            $before = sclStored($page);

            $form = sclEditor($owner, $page)->call('askApplyChange')->call('applyChange')->assertHasErrors($field);
            $said = (string) $form->errors()->first($field);
            expect($said)->toBe($changed === 'vi' ? sclNamed('doi-ngu') : LangBar::name('en').': '.sclNamed('doi-ngu'))
                ->and(sclStored($page))->toBe($before);
        });
    })->with([['vi', 'slug'], ['en', 'workflow']]);
});

describe('the link of a page taken down above a scheduled one', function (): void {
    /** A live page in Vietnamese with a pending change (its link, its title, a first English version) above a page scheduled in both. */
    $setUp = function (User $owner, User $publisher, string $pattern = 'nested'): array {
        sclEnglish();
        sclPageAddresses($pattern);
        $page = sclDraft($owner, 'gioi-thieu', 'page');
        app(PublishEntry::class)->handle($page, 'vi', $publisher);
        $sub = sclScheduled(null, $publisher, 'doi-ngu', 'page', $page);
        $sub->translations()->create(['locale' => 'en', 'title' => 'Our team', 'slug' => 'our-team', 'status' => 'draft', 'body' => ['blocks' => []]]);
        app(SaveEntryDraft::class)->handle($page->fresh(), $owner, 'vi', ['slug' => 'abc', 'title' => 'Về chúng tôi']);
        app(SaveEntryDraft::class)->handle($page->fresh(), $owner, 'en', ['slug' => 'about-us', 'title' => 'About us']);

        return [$page->fresh(), $sub];
    };

    it('stays as it was, the rest of the pending change folded in and the proposed link in the audit line', function (string $road) use ($setUp): void {
        $owner = sclMember(['entries.view', 'entries.edit.own', 'entries.publish']);
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($owner, $publisher, $setUp, $road): void {
            [$page, $sub] = $setUp($owner, $publisher);
            if ($road === 'by hand') {
                app(TransitionEntryStatus::class)->handle($page, EntryStatus::Draft, $publisher);
            } else {
                $page->update(['expires_at' => now()->addHour()]);
                $this->travel(2)->hours();
                expect(app(UnpublishExpiredEntry::class)->handle($page->fresh()))->toBe(UnpublishExpiredEntry::UNPUBLISHED);
            }

            $page = $page->fresh();
            expect($page->status)->not->toBe('published')
                ->and($page->translationFor('vi')->slug)->toBe('gioi-thieu')
                ->and($page->translationFor('vi')->title)->toBe('Về chúng tôi')
                // no version yet in English: there is no link to keep, so its own is written, and said
                ->and($page->translationFor('en')->slug)->toBe('about-us')
                ->and(EntryDraft::query()->where('entry_id', $page->id)->exists())->toBeFalse()
                ->and(AuditLog::query()->where('action', EntryDraftAudit::FOLDED)->latest('id')->firstOrFail()->meta)
                ->toMatchArray(['locales' => ['en', 'vi'], 'proposed_links' => [
                    'en' => ['proposed' => 'about-us', 'kept' => null],
                    'vi' => ['proposed' => 'abc', 'kept' => 'gioi-thieu'],
                ]]);

            $this->travel(2)->days();
            app(PublishScheduledEntry::class)->handle($sub->fresh());
            expect(SiteRoute::query()->where('entry_id', $sub->id)->orderBy('locale')->pluck('path', 'locale')->all())
                ->toBe(['en' => '/about-us/our-team', 'vi' => '/gioi-thieu/doi-ngu']);
        });
    })->with(['by hand', 'at its end time']);

    it('names no link in a language the scheduled page under it is not in', function () use ($setUp): void {
        $owner = sclMember(['entries.view', 'entries.edit.own', 'entries.publish']);
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($owner, $publisher, $setUp): void {
            [$page, $sub] = $setUp($owner, $publisher);
            $sub->translations()->where('locale', 'en')->delete();
            app(TransitionEntryStatus::class)->handle($page, EntryStatus::Draft, $publisher);

            expect($page->fresh()->translationFor('en')->slug)->toBe('about-us')
                ->and(AuditLog::query()->where('action', EntryDraftAudit::FOLDED)->latest('id')->firstOrFail()->meta['proposed_links'])
                ->toEqual(['vi' => ['proposed' => 'abc', 'kept' => 'gioi-thieu']]);
        });
    });

    it('is folded in as before where no scheduled page’s address would change', function (string $case) use ($setUp): void {
        $owner = sclMember(['entries.view', 'entries.edit.own', 'entries.publish']);
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($owner, $publisher, $setUp, $case): void {
            [$page, $sub] = $setUp($owner, $publisher, $case === 'flat addresses' ? 'flat' : 'nested');
            if ($case === 'the page under it is a draft') {
                app(TransitionEntryStatus::class)->handle($sub->fresh(), EntryStatus::Draft, $publisher);
            }
            app(TransitionEntryStatus::class)->handle($page, EntryStatus::Draft, $publisher);

            expect($page->fresh()->translationFor('vi')->slug)->toBe('abc')
                ->and(AuditLog::query()->where('action', EntryDraftAudit::FOLDED)->latest('id')->firstOrFail()->meta)->not->toHaveKey('proposed_links');
        });
    })->with(['flat addresses', 'the page under it is a draft']);
});

describe('the Trash of a website that nests page addresses', function (): void {
    /**
     * A page and a scheduled page under it, both written by $writer and in the Trash.
     *
     * @return array{Entry, Entry}
     */
    $trashed = function (User $writer, User $publisher, string $lower = 'the parent'): array {
        sclPageAddresses('nested');
        if ($lower === 'the parent') {
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page);
        } else {
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $sub->update(['parent_id' => $page->id]);
        }
        $sub->delete();
        $page->delete();

        return [$page, $sub];
    };
    $said = fn (string $text): Closure => fn (string $name, array $params): bool => $params['text'] === $text;
    $contains = fn (string $text): Closure => fn (string $name, array $params): bool => str_contains((string) $params['text'], $text);

    it('gives back a scheduled page only after the pages above it, for a member who may not publish it', function () use ($trashed, $said): void {
        $writer = sclDeleter();
        $publisher = sclMember(['entries.view', 'entries.edit.any', 'entries.delete.any', 'entries.publish']);

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $trashed, $said): void {
            [$page, $sub] = $trashed($writer, $publisher);
            $list = Livewire::actingAs($writer)->test(Index::class);
            $list->call('restore', $sub->ulid)->assertDispatched('bs-toast', $said(sclBelowTrash()));
            expect($sub->fresh()->trashed())->toBeTrue();

            $list->call('restore', $page->ulid)->call('restore', $sub->ulid);
            expect($page->fresh()->trashed())->toBeFalse()->and($sub->fresh()->trashed())->toBeFalse();

            $sub->fresh()->delete();
            $page->fresh()->delete();
            Livewire::actingAs($publisher)->test(Index::class)->call('restore', $sub->ulid);
            expect($sub->fresh()->trashed())->toBeFalse()->and($page->fresh()->trashed())->toBeTrue();
        });
    });

    it('looks at every page above it, not only its parent', function () use ($said): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $said): void {
            sclPageAddresses('nested');
            $top = sclDraft($writer, 'gioi-thieu', 'page');
            $middle = sclDraft($writer, 'cong-ty', 'page', $top);
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $middle);
            foreach ([$sub, $top] as $row) {
                $row->delete();
            }

            Livewire::actingAs($writer)->test(Index::class)->call('restore', $sub->ulid)->assertDispatched('bs-toast', $said(sclBelowTrash()));
            expect($sub->fresh()->trashed())->toBeTrue();
        });
    });

    /**
     * Bring the page $page back as $member by one road of the list. «Hoàn tác» is said for a move of the page with
     * all that is under it: $under comes back by another hand before it is pressed.
     */
    $bringBack = function (string $road, User $member, Entry $page, Entry ...$under): Testable {
        $list = Livewire::actingAs($member)->test(Index::class);
        if ($road === 'the row') {
            return $list->call('restore', $page->ulid);
        }
        if ($road === 'the ticked rows') {
            return $list->call('setTab', 'trash')->set('selected', [$page->ulid])->call('bulkRestore');
        }
        $page->fresh()->restore();
        $list->call('trash', $page->ulid, true);
        foreach ($under as $row) {
            $row->fresh()->restore();
        }

        return $list->call('undoTrash');
    };
    $roads = ['the row', 'the ticked rows', '«Hoàn tác»'];

    it('keeps a page in the Trash while a scheduled page out of it would get another address, for a member who may not publish that one', function (string $road) use ($bringBack, $contains): void {
        $writer = sclDeleter();
        $publisher = sclMember(['entries.view', 'entries.edit.any', 'entries.delete.any', 'entries.publish']);

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $road, $bringBack, $contains): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $middle = sclDraft($writer, 'cong-ty', 'page', $page);
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $middle);
            $page->delete();
            expect(sclAddress($sub))->toBe('/cong-ty/doi-ngu');

            $bringBack($road, $writer, $page, $middle, $sub)->assertDispatched('bs-toast', $contains(sclMovedBack('doi-ngu')));
            expect($page->fresh()->trashed())->toBeTrue()->and(sclAddress($sub))->toBe('/cong-ty/doi-ngu');

            $bringBack($road, $publisher, $page, $middle, $sub);
            expect($page->fresh()->trashed())->toBeFalse()->and(sclAddress($sub))->toBe('/gioi-thieu/cong-ty/doi-ngu');
        });
    })->with($roads);

    it('gives a page back while the page between it and the scheduled one is in the Trash', function (string $road) use ($bringBack): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $road, $bringBack): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $middle = sclDraft($writer, 'cong-ty', 'page', $page);
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $middle);
            $middle->delete();
            $page->delete();

            $bringBack($road, $writer, $page, $sub);
            expect($page->fresh()->trashed())->toBeFalse()->and($middle->fresh()->trashed())->toBeTrue()
                ->and($sub->fresh()->trashed())->toBeFalse()->and(sclAddress($sub))->toBe('/doi-ngu');
        });
    })->with($roads);

    it('gives the ticked rows the same answers in whichever order they are ticked and were made', function (bool $topFirst, bool $reversed) use ($contains): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $topFirst, $reversed, $contains): void {
            sclPageAddresses('nested');
            $made = [];
            foreach ($topFirst ? ['tren', 'giua', 'duoi'] : ['duoi', 'giua', 'tren'] as $slug) {
                $made[$slug] = $slug === 'duoi' ? sclScheduled($writer, $publisher, $slug, 'page') : sclDraft($writer, $slug, 'page');
            }
            $out = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $made['giua']);
            $made['giua']->update(['parent_id' => $made['tren']->id]);
            $made['duoi']->update(['parent_id' => $made['giua']->id]);
            $made['khac'] = sclDraft($writer, 'khac', 'page');
            foreach ($made as $row) {
                $row->delete();
            }
            $ticked = array_values(array_map(fn (Entry $row): string => $row->ulid, $made));

            // «giua» is held by the scheduled page out of the Trash under it, «duoi» waits for «giua»; the others come back
            $list = Livewire::actingAs($writer)->test(Index::class)->call('setTab', 'trash')->set('selected', $reversed ? array_reverse($ticked) : $ticked);
            expect(collect($list->viewData('bulk'))->firstWhere('key', 'restore')['ok'])->toBe(2)
                ->and($list->viewData('bulkSkip'))->toContain(__('entries.skip_scheduled_sub'))->toContain(__('entries.skip_scheduled_parent'));
            $list->call('bulkRestore')
                ->assertDispatched('bs-toast', $contains(__('entries.bulk_restored', ['count' => 2])))
                ->assertDispatched('bs-toast', $contains(__('entries.bulk_skipped_trash', ['count' => 2])))
                ->assertDispatched('bs-toast', $contains(sclMovedBack('doi-ngu')))
                ->assertNotDispatched('bs-toast', $contains(__('entries.err_scheduled_parent')));
            expect(array_map(fn (Entry $row): bool => $row->fresh()->trashed(), array_replace(['tren' => $made['tren'], 'giua' => $made['giua'], 'duoi' => $made['duoi'], 'khac' => $made['khac']])))
                ->toBe(['tren' => false, 'giua' => true, 'duoi' => true, 'khac' => false])
                ->and(sclAddress($out))->toBe('/doi-ngu');
        });
    })->with([[true, false], [true, true], [false, false], [false, true]]);

    it('brings a page back past scheduled pages that do not move with it, though too many are under it to read', function (): void {
        $writer = sclDeleter();
        $publisher = sclMember(['entries.view', 'entries.edit.any', 'entries.delete.any', 'entries.publish']);

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            sclRows(PageRules::WALK_SIZE + 1, $page, $writer);
            $elsewhere = sclScheduled($writer, $publisher, 'noi-khac', 'page', sclDraft($writer, 'bon', 'page'));
            $below = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $between = sclDraft($writer, 'cong-ty', 'page', $page));
            $between->delete();
            $page->delete();
            $before = [sclAddress($elsewhere), sclAddress($below)];
            Livewire::actingAs($writer)->test(Index::class)->call('restore', $page->ulid);
            expect($page->fresh()->trashed())->toBeFalse()
                ->and([sclAddress($elsewhere), sclAddress($below)])->toBe($before);
        });
    });

    it('looks under the ticked pages once per level, for twenty as for two', function (): void {
        $writer = sclDeleter();

        app(Tenancy::class)->enter(1, function () use ($writer): void {
            sclPageAddresses('nested');
            $looks = function (int $n) use ($writer): int {
                $ticked = [];
                for ($i = 0; $i < $n; $i++) {
                    $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $writer->id]);
                    Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $writer->id, 'parent_id' => $page->id]);
                    $page->delete();
                    $ticked[] = $page->ulid;
                }
                $list = Livewire::actingAs($writer)->test(Index::class)->call('setTab', 'trash')->set('selected', $ticked);
                DB::flushQueryLog();
                DB::enableQueryLog();
                $list->call('bulkRestore');
                $queries = array_column(DB::getQueryLog(), 'query');
                DB::disableQueryLog();
                expect(Entry::onlyTrashed()->count())->toBe(0);

                return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"scheduled_by"') && str_contains($sql, '"parent_id" in')));
            };

            // the pages under them, and the ones under those
            expect($looks(2))->toBe(2)->and($looks(20))->toBe(2);
        });
    });

    /** Move the page to the Trash as $member by one road. */
    $toTrash = fn (string $road, User $member, Entry $page): Testable => match ($road) {
        'the row' => Livewire::actingAs($member)->test(Index::class)->call('trash', $page->ulid, true),
        'the ticked rows' => Livewire::actingAs($member)->test(Index::class)->set('selected', [$page->ulid])->call('bulkTrash'),
        default => sclEditor($member, $page)->call('trash'),
    };
    $trashRoads = ['the row', 'the ticked rows', 'the editor'];

    it('leaves a scheduled page out of the Trash while a page above it is there, so it keeps the address it was scheduled at', function (string $road, bool $between) use ($toTrash, $contains): void {
        $writer = sclDeleter();
        $publisher = sclMember(['entries.view', 'entries.edit.any', 'entries.delete.any', 'entries.publish']);

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $road, $between, $toTrash, $contains): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $middle = $between ? sclDraft($writer, 'cong-ty', 'page', $page) : null;
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $middle ?? $page);
            $page->delete();
            $address = $between ? '/cong-ty/doi-ngu' : '/doi-ngu';
            expect(sclAddress($sub))->toBe($address);

            // the page above does not come back alone, the scheduled one does not follow it there, so the two cannot come back together
            Livewire::actingAs($writer)->test(Index::class)->call('restore', $page->ulid)->assertDispatched('bs-toast', $contains(sclMovedBack('doi-ngu')));
            $toTrash($road, $writer, $sub)->assertDispatched('bs-toast', $contains(sclUnderTrash('doi-ngu')));
            expect($sub->fresh()->trashed())->toBeFalse();
            Livewire::actingAs($writer)->test(Index::class)->call('setTab', 'trash')->set('selected', [$page->ulid, $sub->ulid])->call('bulkRestore');
            expect($page->fresh()->trashed())->toBeTrue()->and($sub->fresh()->status)->toBe('scheduled')->and(sclAddress($sub))->toBe($address);

            $toTrash($road, $publisher, $sub);
            expect($sub->fresh()->trashed())->toBeTrue();
        });
    })->with($trashRoads)->with(['right under it' => false, 'with a live page between' => true]);

    it('takes no page to the Trash with a scheduled page under it while a page above both is there', function () use ($said): void {
        $writer = sclDeleter();
        $publisher = sclMember(['entries.view', 'entries.edit.any', 'entries.delete.any', 'entries.publish']);

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $said): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $middle = sclDraft($writer, 'cong-ty', 'page', $page);
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $middle);
            $page->delete();

            Livewire::actingAs($writer)->test(Index::class)->call('trash', $middle->ulid, true)->assertDispatched('bs-toast', $said(sclUnderTrash('doi-ngu')));
            expect($middle->fresh()->trashed())->toBeFalse()->and($sub->fresh()->trashed())->toBeFalse();

            Livewire::actingAs($publisher)->test(Index::class)->call('trash', $middle->ulid, true);
            expect($middle->fresh()->trashed())->toBeTrue()->and($sub->fresh()->trashed())->toBeTrue();
        });
    });

    it('moves a scheduled page to the Trash and back as before where no page above it is there', function (string $road) use ($toTrash): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $road, $toTrash): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page);

            $toTrash($road, $writer, $sub);
            expect($sub->fresh()->trashed())->toBeTrue();
            Livewire::actingAs($writer)->test(Index::class)->call('restore', $sub->ulid);
            expect($sub->fresh()->trashed())->toBeFalse();

            // the page with all that is under it, and «Hoàn tác»
            $list = Livewire::actingAs($writer)->test(Index::class)->call('trash', $page->ulid, true);
            expect($page->fresh()->trashed())->toBeTrue()->and($sub->fresh()->trashed())->toBeTrue();
            $list->call('undoTrash');
            expect($page->fresh()->trashed())->toBeFalse()->and($sub->fresh()->trashed())->toBeFalse()->and(sclAddress($sub))->toBe('/gioi-thieu/doi-ngu');

            // where addresses are not nested the page above changes nothing
            sclPageAddresses('flat');
            app(PermalinkConfig::class)->flush();
            $page->fresh()->delete();
            $toTrash($road, $writer, $sub);
            expect($sub->fresh()->trashed())->toBeTrue();
        });
    })->with($trashRoads);

    it('leaves such a scheduled page out of «Chuyển vào Thùng rác», on the count and in the run', function (): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page);
            $other = sclDraft($writer, 'lien-he', 'page');
            $page->delete();

            $list = Livewire::actingAs($writer)->test(Index::class)->set('selected', [$sub->ulid, $other->ulid]);
            expect(collect($list->viewData('bulk'))->firstWhere('key', 'trash')['ok'])->toBe(1)
                ->and($list->viewData('bulkSkip'))->toContain(__('entries.skip_scheduled_under_trash'));
            $list->call('bulkTrash')
                ->assertSet('toastMsg', fn (string $text): bool => str_contains($text, __('entries.bulk_trashed', ['count' => 1])) && str_contains($text, sclUnderTrash('doi-ngu')));
            expect($sub->fresh()->trashed())->toBeFalse()->and($other->fresh()->trashed())->toBeTrue();
        });
    });

    it('reads the pages above the ticked ones only for scheduled ones, together, on the way to the Trash', function (): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('nested');
            $looks = function (int $n, bool $scheduled) use ($writer, $publisher): int {
                $ticked = [];
                for ($i = 0; $i < $n; $i++) {
                    $key = Str::lower(Str::random(8));
                    $parent = sclDraft($writer, 'cha-'.$key, 'page');
                    $ticked[] = ($scheduled ? sclScheduled($writer, $publisher, 'con-'.$key, 'page', $parent) : sclDraft($writer, 'con-'.$key, 'page', $parent))->ulid;
                }
                $list = Livewire::actingAs($writer)->test(Index::class)->set('selected', $ticked);
                DB::flushQueryLog();
                DB::enableQueryLog();
                $list->call('bulkTrash');
                $queries = array_column(DB::getQueryLog(), 'query');
                DB::disableQueryLog();
                expect(Entry::onlyTrashed()->whereIn('ulid', $ticked)->count())->toBe($n);

                return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'select "id", "site_id", "parent_id", "deleted_at" from "entries"')));
            };

            expect($looks(2, false))->toBe(0)->and($looks(20, false))->toBe(0)
                ->and($looks(2, true))->toBe(1)->and($looks(20, true))->toBe(1);

            $rule = app(ScheduledSubPages::class);
            $held = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $above = sclDraft($writer, 'gioi-thieu', 'page'));
            $above->delete();
            expect(array_keys($rule->heldOutOfTrash([$held], $writer)))->toBe([$held->id]);
            sclPageAddresses('flat');
            app(PermalinkConfig::class)->flush();
            app(PermalinkConfig::class)->pagesNested();
            expect(countQueries(fn () => expect($rule->heldOutOfTrash([$held], $writer))->toBe([])))->toBe(0);
        });
    });

    /*
     * A page's address in a language holds the links of the pages above it that have one in that language, up to
     * the first page that has none.
     */
    it('is held by a scheduled page under it only for a language in which that one’s address would change', function (array $page, ?array $middle, array $sub, bool $held) use ($contains): void {
        $writer = sclDeleter();
        $publisher = sclMember(['entries.view', 'entries.edit.any', 'entries.delete.any', 'entries.publish']);

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $page, $middle, $sub, $held, $contains): void {
            sclEnglish();
            sclPageAddresses('nested');
            $top = sclDraft($writer, 'gioi-thieu', 'page');
            $between = $middle === null ? null : sclDraft($writer, 'cong-ty', 'page', $top);
            $low = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $between ?? $top);
            sclVersions($low, $sub);
            sclVersions($top, $page);
            if ($between !== null) {
                sclVersions($between, $middle);
            }
            $top->delete();
            $addresses = fn (): array => array_map(fn (string $locale): string => sclAddress($low, $locale), $sub);
            $before = $addresses();

            $list = Livewire::actingAs($writer)->test(Index::class)->call('restore', $top->ulid);
            expect($top->fresh()->trashed())->toBe($held)->and($addresses())->toBe($before);
            if ($held) {
                // named in a language it has, also when that is not the website's default one
                $list->assertDispatched('bs-toast', $contains('»: '.__('entries.err_scheduled_sub_on_restore')));
                Livewire::actingAs($publisher)->test(Index::class)->call('restore', $top->ulid);
                expect($addresses())->not->toBe($before);
            }
        });
    })->with([
        'no language in common' => [['vi'], null, ['en'], false],
        'one in common' => [['vi'], null, ['vi', 'en'], true],
        'the page between has no link in it' => [['vi', 'en'], ['vi'], ['en'], false],
        'the page between has one too' => [['vi', 'en'], ['vi', 'en'], ['en'], true],
    ]);

    it('gives the Home page its link in one more language past a scheduled page under it, whose address holds none of it', function (): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclEnglish();
            sclPageAddresses('nested');
            $home = sclDraft($writer, PathBuilder::HOME_SLUG, 'page');
            $low = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $home);
            sclVersions($low, ['vi', 'en']);
            $before = sclAddress($low, 'en');
            $rule = app(ScheduledSubPages::class);

            expect($rule->heldBy($home, $writer, ['en' => 'about']))->toBe(sclNamed('doi-ngu'))
                ->and($rule->heldBy($home, $writer, ['en' => PathBuilder::HOME_SLUG]))->toBeNull();
            sclVersions($home, ['vi', 'en']);
            expect(sclAddress($low, 'en'))->toBe($before);
        });
    });

    it('says on the bar when a page is held only because too many pages are under it', function (bool $under): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $under): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            sclScheduled($writer, $publisher, 'noi-khac', 'page', sclDraft($writer, 'bon', 'page'));
            if ($under) {
                sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page);
            }
            sclRows(PageRules::WALK_SIZE + 1, $page, $writer);
            $page->delete();

            $list = Livewire::actingAs($writer)->test(Index::class)->call('setTab', 'trash')->set('selected', [$page->ulid]);
            [$said, $other] = $under ? ['entries.skip_scheduled_sub', 'entries.skip_too_many_below'] : ['entries.skip_too_many_below', 'entries.skip_scheduled_sub'];
            $button = fn (string $key): array => collect($list->viewData('bulk'))->firstWhere('key', $key);
            expect($button('destroy')['ok'])->toBe(0)->and($button('destroy')['title'])->toContain(__($said))->not->toContain(__($other))
                ->and($button('restore')['ok'])->toBe($under ? 0 : 1);
            // the page really under it is the one named, though another was made first
            $list->call('bulkRestore');
            expect($page->fresh()->trashed())->toBe($under);
            if ($under) {
                $list->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains((string) $params['text'], sclMovedBack('doi-ngu')));
            }
        });
    })->with(['none found under it' => false, 'one found under it' => true]);

    it('keeps the place of a page above a scheduled page in the Trash, the page between in the Trash too', function () use ($contains): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $contains): void {
            sclPageAddresses('nested');
            // a tree made deeper than a move allows: the page moves up, to the top level
            $top = sclDraft($writer, 'tren-cung', 'page');
            $page = sclDraft($writer, 'gioi-thieu', 'page', $top);
            $middle = sclDraft($writer, 'cong-ty', 'page', $page);
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $middle);
            $sub->delete();
            $middle->delete();

            Livewire::actingAs($writer)->test(Index::class)->call('movePageTo', $page->ulid, null)
                ->assertDispatched('bs-toast', $contains('«Bài doi-ngu»: '.__('entries.err_scheduled_sub_in_trash')));
            expect($page->fresh()->parent_id)->toBe($top->id);

            Livewire::actingAs($publisher)->test(Index::class)->call('movePageTo', $page->ulid, null);
            expect($page->fresh()->parent_id)->toBeNull();
        });
    });

    it('holds the link and the place of a page for a scheduled page under it in the Trash, named to a member whose Trash lists it', function (string $road, bool $own): void {
        $writer = sclDeleter();
        $colleague = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $colleague, $publisher, $road, $own): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $target = sclDraft($writer, 'dich-vu', 'page');
            $sub = sclScheduled($own ? $writer : $colleague, $publisher, 'doi-ngu', 'page', $page);
            $sub->delete();
            $before = [sclStored($page), sclStored($sub)];
            $sentence = ($own ? '«Bài doi-ngu»: ' : '').__('entries.err_scheduled_sub_in_trash');
            $toast = fn (string $name, array $params): bool => str_contains((string) $params['text'], $sentence)
                && str_contains((string) $params['text'], 'doi-ngu') === $own;

            match ($road) {
                'the list' => Livewire::actingAs($writer)->test(Index::class)->call('saveSlug', $page->ulid, 'abc')->assertDispatched('bs-toast', $toast),
                'a move' => Livewire::actingAs($writer)->test(Index::class)->call('movePageTo', $page->ulid, $target->ulid)->assertDispatched('bs-toast', $toast),
                default => expect(sclEditor($writer, $page)->set('slug', 'abc')->call('save')->assertHasErrors('slug')->errors()->first('slug'))->toBe($sentence),
            };
            expect([sclStored($page), sclStored($sub)])->toBe($before);

            match ($road) {
                'the list' => Livewire::actingAs($publisher)->test(Index::class)->call('saveSlug', $page->ulid, 'abc'),
                'a move' => Livewire::actingAs($publisher)->test(Index::class)->call('movePageTo', $page->ulid, $target->ulid),
                default => sclEditor($publisher, $page)->set('slug', 'abc')->call('save')->assertHasNoErrors(),
            };
            expect(sclAddress($page))->toBe($road === 'a move' ? '/dich-vu/gioi-thieu' : '/abc');
        });
    })->with(['the list', 'the editor', 'a move'])->with(['their own' => true, 'a colleague’s' => false]);

    it('moves a page freely above a scheduled page in the Trash where page addresses are not nested', function (): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('flat');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $target = sclDraft($writer, 'dich-vu', 'page');
            sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page)->delete();
            Livewire::actingAs($writer)->test(Index::class)->call('movePageTo', $page->ulid, $target->ulid);
            expect($page->fresh()->parent_id)->toBe($target->id);
        });
    });

    it('keeps the stored link of a page taken down above a scheduled page in the Trash, not above one whose address does not hang on it', function (): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $middle = sclDraft($writer, 'cong-ty', 'page', $page);
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $middle);
            $rule = app(ScheduledSubPages::class);

            // out of the Trash itself, under a page in it: its address starts below that page
            $middle->delete();
            expect($rule->linksHeld($page, ['vi' => 'abc']))->toBe([])->and($rule->heldBy($page, $writer, ['vi' => 'abc']))->toBeNull();

            $sub->delete();
            expect($rule->linksHeld($page, ['vi' => 'abc']))->toBe(['vi' => 'gioi-thieu'])->and($rule->heldBy($page, $writer, ['vi' => 'abc']))->not->toBeNull();
        });
    });

    it('sends nobody to someone who may publish for a page approved for later, locked for them too', function () use ($said, $contains): void {
        $publisher = sclMember(['entries.view', 'entries.edit.any', 'entries.delete.any', 'entries.publish']);

        app(Tenancy::class)->enter(1, function () use ($publisher, $said, $contains): void {
            sclPageAddresses('nested');
            $page = sclDraft($publisher, 'gioi-thieu', 'page');
            $target = sclDraft($publisher, 'dich-vu', 'page');
            $sub = sclScheduled($publisher, $publisher, 'doi-ngu', 'page', $page);
            $sub->update(['scheduled_by' => $publisher->id]);
            $sentence = '«Bài doi-ngu»: '.__('entries.err_approved_later');
            $list = Livewire::actingAs($publisher)->test(Index::class);

            $list->call('saveSlug', $page->ulid, 'abc')->assertDispatched('bs-toast', $said($sentence));
            $list->call('movePageTo', $page->ulid, $target->ulid)->assertDispatched('bs-toast', $contains($sentence));
            $list->call('movePageTo', $sub->ulid, $target->ulid)->assertDispatched('bs-toast', fn (string $name, array $params): bool => str_contains((string) $params['text'], __('entries.err_approved_later'))
                && ! str_contains((string) $params['text'], '«Bài doi-ngu»: '));
            $page->delete();
            $list->call('restore', $page->ulid)->assertDispatched('bs-toast', $said($sentence));
            $list->call('forceDelete', $page->ulid)->assertDispatched('bs-toast', $said($sentence));
            expect($page->fresh()?->trashed())->toBeTrue()->and($sub->fresh()->parent_id)->toBe($page->id);
        });
    });

    it('leaves a scheduled page ticked without its parent out of «Khôi phục», on the count and in the run', function () use ($trashed, $contains): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $trashed, $contains): void {
            [$page, $sub] = $trashed($writer, $publisher);
            $other = sclDraft($writer, 'lien-he', 'page');
            $other->delete();

            $list = Livewire::actingAs($writer)->test(Index::class)->call('setTab', 'trash')->set('selected', [$sub->ulid, $other->ulid]);
            expect(collect($list->viewData('bulk'))->firstWhere('key', 'restore')['ok'])->toBe(1)
                ->and($list->viewData('bulkSkip'))->toContain(__('entries.skip_scheduled_parent'));
            $list->call('bulkRestore')
                ->assertDispatched('bs-toast', $contains(__('entries.bulk_restored', ['count' => 1])))
                ->assertDispatched('bs-toast', $contains(__('entries.bulk_skipped_trash', ['count' => 1])))
                ->assertDispatched('bs-toast', $contains(sclBelowTrash('doi-ngu')));
            expect($sub->fresh()->trashed())->toBeTrue()->and($other->fresh()->trashed())->toBeFalse()->and($page->fresh()->trashed())->toBeTrue();
        });
    });

    it('gives back a scheduled page and its parent ticked together, whichever was made first', function (string $lower) use ($trashed): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $trashed, $lower): void {
            [$page, $sub] = $trashed($writer, $publisher, $lower);
            $list = Livewire::actingAs($writer)->test(Index::class)->call('setTab', 'trash')->set('selected', [$sub->ulid, $page->ulid]);
            expect(collect($list->viewData('bulk'))->firstWhere('key', 'restore')['ok'])->toBe(2)
                ->and($list->viewData('bulkSkip'))->toBeNull();
            $list->call('bulkRestore');
            expect($sub->fresh()->trashed())->toBeFalse()->and($page->fresh()->trashed())->toBeFalse();
        });
    })->with(['the parent', 'the sub-page']);

    it('keeps a scheduled page in the Trash on «Hoàn tác» when its parent went there meanwhile, and brings a whole branch back', function () use ($trashed, $contains): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $trashed, $contains): void {
            [$page, $sub] = $trashed($writer, $publisher, 'the sub-page');
            $page->restore();
            $sub->restore();

            $list = Livewire::actingAs($writer)->test(Index::class)->call('trash', $sub->ulid)->assertSet('trashUndo', [$sub->ulid]);
            $page->fresh()->delete();
            $list->call('undoTrash')->assertDispatched('bs-toast', $contains(sclBelowTrash('doi-ngu')));
            expect($sub->fresh()->trashed())->toBeTrue();

            $page->fresh()->restore();
            $sub->fresh()->restore();
            $list->call('trash', $page->ulid, true);
            expect($sub->fresh()->trashed())->toBeTrue();
            $list->call('undoTrash');
            expect($sub->fresh()->trashed())->toBeFalse()->and($page->fresh()->trashed())->toBeFalse();
        });
    });

    it('brings back a branch of more rows than one read takes, a scheduled page read long after the scheduled one above it', function (): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('nested');
            $top = sclDraft($writer, 'tren-cung', 'page');
            $middle = sclDraft($writer, 'giua', 'page', $top);
            $upper = sclScheduled($writer, $publisher, 'hen-tren', 'page', $middle);
            sclRows(200, $top, $writer);
            // the lowest page has the highest id, so it is read with the second 200 rows: by then only $upper is still above it
            $lower = sclScheduled($writer, $publisher, 'hen-duoi', 'page', $upper);

            $list = Livewire::actingAs($writer)->test(Index::class)->call('trash', $top->ulid, true);
            expect(Entry::onlyTrashed()->count())->toBe(204)->and(count($list->get('trashUndo')))->toBe(204);
            $list->call('undoTrash')
                ->assertSet('toastMsg', __('entries.undo_trash_done', ['count' => 204, 'noun' => __('entries.noun_page')]));
            expect(Entry::onlyTrashed()->count())->toBe(0)->and($lower->fresh()->parent_id)->toBe($upper->id);
        });
    });

    it('holds a page only for a scheduled page really under it when the branches are too big to read together', function (): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            sclPageAddresses('nested');
            [$one, $two, $three] = array_map(fn (string $slug): Entry => sclDraft($writer, $slug, 'page'), ['mot', 'hai', 'ba']);
            $half = intdiv(PageRules::WALK_SIZE, 2) + 1;
            sclRows($half, $one, $writer);
            sclRows($half, $two, $writer);
            $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $two);
            $elsewhere = sclScheduled($writer, $publisher, 'noi-khac', 'page', sclDraft($writer, 'bon', 'page'));
            $under = fn (): array => array_map(array_keys(...), app(ScheduledSubPages::class)->scheduledUnder([$one, $two, $three], $writer));

            expect(PageRules::under([$one->id, $two->id, $three->id], PageRules::WALK_SIZE, withTrashed: true))->toBeNull()
                ->and($under())->toBe([$two->id => [$sub->id]]);

            // a branch too big by itself is not known page by page: every scheduled page may be under it, the others’ answer stays
            sclRows($half, $one, $writer);
            expect($under())->toBe([$one->id => [$sub->id, $elsewhere->id], $two->id => [$sub->id]]);

            // two of them: that list is read once, whatever the number of pages asked about
            sclRows($half, $two, $writer);
            DB::flushQueryLog();
            DB::enableQueryLog();
            expect($under())->toBe([$one->id => [$sub->id, $elsewhere->id], $two->id => [$sub->id, $elsewhere->id]]);
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            expect(count(array_filter($queries, fn (string $sql): bool => ! str_contains($sql, '"parent_id" in') && str_contains($sql, '"status" = ?'))))->toBe(1)
                ->and(count($queries))->toBeLessThanOrEqual(20);
        });
    });

    it('deletes a page for good only once no scheduled page is left under it, for a member who may not publish that one', function (string $sub) use ($trashed, $said): void {
        $writer = sclDeleter();
        $publisher = sclMember(['entries.view', 'entries.edit.any', 'entries.delete.any', 'entries.publish']);

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $sub, $trashed, $said): void {
            [$page, $kid] = $trashed($writer, $publisher);
            if ($sub === 'out of the Trash') {
                $kid->restore();
            }
            Livewire::actingAs($writer)->test(Index::class)->call('forceDelete', $page->ulid)
                ->assertDispatched('bs-toast', $said($sub === 'in the Trash' ? '«Bài doi-ngu»: '.__('entries.err_scheduled_sub_trashed') : sclNamed('doi-ngu')));
            expect($kid->fresh()->parent_id)->toBe($page->id);

            Livewire::actingAs($publisher)->test(Index::class)->call('forceDelete', $page->ulid);
            expect($page->fresh())->toBeNull()->and($kid->fresh()->parent_id)->toBeNull();
        });
    })->with(['in the Trash', 'out of the Trash']);

    it('names a scheduled sub-page in the Trash only to a member whose Trash lists it', function (bool $any) use ($said): void {
        $writer = $any ? sclMember(['entries.view', 'entries.edit.any', 'entries.delete.any']) : sclDeleter();
        $colleague = sclWriter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $colleague, $publisher, $any, $said): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            $sub = sclScheduled($colleague, $publisher, 'doi-ngu', 'page', $page);
            $sub->delete();
            $page->delete();
            Livewire::actingAs($writer)->test(Index::class)->call('forceDelete', $page->ulid)
                ->assertDispatched('bs-toast', $said(($any ? '«Bài doi-ngu»: ' : '').__('entries.err_scheduled_sub_trashed')));
            expect($page->fresh())->not->toBeNull();
        });
    })->with(['their own only' => false, 'everyone’s' => true]);

    it('names no page when the ones below are too many to read and the scheduled one is elsewhere', function () use ($said): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $said): void {
            sclPageAddresses('nested');
            $page = sclDraft($writer, 'gioi-thieu', 'page');
            sclRows(PageRules::WALK_SIZE + 1, $page, $writer);
            sclScheduled($writer, $publisher, 'noi-khac', 'page', sclDraft($writer, 'bon', 'page'));
            $page->delete();
            Livewire::actingAs($writer)->test(Index::class)->call('forceDelete', $page->ulid)
                ->assertDispatched('bs-toast', $said(__('entries.err_too_many_below')));
            expect($page->fresh())->not->toBeNull();
        });
    });

    it('leaves a page with a scheduled page under it out of «Xóa vĩnh viễn», naming that page', function () use ($trashed, $contains): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $trashed, $contains): void {
            [$page] = $trashed($writer, $publisher);
            $list = Livewire::actingAs($writer)->test(Index::class)->call('setTab', 'trash')->set('selected', [$page->ulid]);
            expect(collect($list->viewData('bulk'))->firstWhere('key', 'destroy')['ok'])->toBe(0)
                ->and($list->viewData('bulkSkip'))->toContain(__('entries.skip_scheduled_sub'));
            $list->call('bulkForceDelete')->assertDispatched('bs-toast', $contains('«Bài doi-ngu»: '.__('entries.err_scheduled_sub_trashed')));
            expect($page->fresh())->not->toBeNull();
        });
    });

    it('deletes for good a branch ticked whole, scheduled pages on two levels, whichever was made first', function (string $order): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $order): void {
            sclPageAddresses('nested');
            $rows = [];
            foreach ($order === 'top first' ? ['top', 'middle', 'low'] : ['low', 'middle', 'top'] as $name) {
                $rows[$name] = $name === 'top' ? sclDraft($writer, $name, 'page') : sclScheduled($writer, $publisher, $name, 'page');
            }
            $rows['middle']->update(['parent_id' => $rows['top']->id]);
            $rows['low']->update(['parent_id' => $rows['middle']->id]);
            foreach ($rows as $row) {
                $row->delete();
            }
            $ids = array_map(fn (Entry $row): int => $row->id, array_values($rows));

            Livewire::actingAs($writer)->test(Index::class)->call('setTab', 'trash')
                ->set('selected', array_map(fn (Entry $row): string => $row->ulid, array_values($rows)))->call('bulkForceDelete');
            expect(Entry::withTrashed()->whereKey($ids)->count())->toBe(0);
        });
    })->with(['top first', 'top last']);

    it('takes no page out of the Trash from a list of posts', function (string $action) use ($trashed): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher, $trashed, $action): void {
            $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
            ContentSection::query()->firstOrCreate(['key' => 'tin-tuc'], ['label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $category->id]);
            [$page] = $trashed($writer, $publisher);

            Livewire::actingAs($writer)->test(Index::class, ['section' => 'tin-tuc'])->assertSet('entryType', 'post')
                ->set('selected', [$page->ulid])->call($action);
            expect($page->fresh()?->trashed())->toBeTrue();
        });
    })->with(['bulkRestore', 'bulkForceDelete']);

    it('asks the question only where addresses are nested, in as many queries for many pages as for one', function (): void {
        $writer = sclDeleter();
        $publisher = sclPublisher();

        app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
            $rule = app(ScheduledSubPages::class);
            $branches = function (int $n) use ($writer, $publisher): array {
                $pages = [];
                for ($i = 0; $i < $n; $i++) {
                    $key = Str::lower(Str::random(8));
                    $page = sclDraft($writer, 'cha-'.$key, 'page');
                    $sub = sclScheduled($writer, $publisher, 'con-'.$key, 'page', $page);
                    $sub->delete();
                    $page->delete();
                    array_push($pages, $page, $sub);
                }

                return $pages;
            };
            $post = sclDraft($writer, 'tin', 'post');
            $post->delete();
            $plain = sclDraft($writer, 'mot-minh', 'page');
            $plain->delete();
            $many = $branches(5);
            $one = $branches(1);

            sclPageAddresses('flat');
            app(PermalinkConfig::class)->flush();
            app(PermalinkConfig::class)->pagesNested();
            expect(countQueries(fn () => expect($rule->trashedAbove($many, $writer))->toBe([])))->toBe(0)
                ->and(countQueries(fn () => expect($rule->movedByRestore($many, $writer))->toBe([])))->toBe(0)
                ->and(countQueries(fn () => expect($rule->scheduledUnder($many, $writer))->toBe([])))->toBe(0);

            sclPageAddresses('nested');
            app(PermalinkConfig::class)->flush();
            app(PermalinkConfig::class)->pagesNested();
            $rule->trashedAbove($one, $writer);   // the member's rights are read once, before counting
            expect(countQueries(fn () => $rule->trashedAbove([$post, $plain], $writer)))->toBe(0)
                ->and(countQueries(fn () => $rule->scheduledUnder([$post], $writer)))->toBe(0)
                ->and(countQueries(fn () => $rule->movedByRestore([$post], $writer)))->toBe(0)
                ->and(countQueries(fn () => $rule->movedByRestore([$plain], $writer)))->toBe(1)
                ->and(countQueries(fn () => $rule->scheduledUnder([$plain], $writer)))->toBe(1)
                ->and(countQueries(fn () => expect($rule->trashedAbove($many, $writer))->toHaveCount(5)))->toBe(1)
                ->and(countQueries(fn () => $rule->trashedAbove($one, $writer)))->toBe(1)
                ->and(countQueries(fn () => expect($rule->scheduledUnder($many, $writer))->toHaveCount(5)))
                ->toBe(countQueries(fn () => $rule->scheduledUnder($one, $writer)));
        });
    });
});

it('reads the scheduled pages under a page without their texts, those approved for later held for everyone', function (): void {
    $writer = sclWriter();
    $publisher = sclPublisher();

    app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
        sclPageAddresses('nested');
        $page = sclDraft($writer, 'gioi-thieu', 'page');
        $sub = sclScheduled($writer, $publisher, 'doi-ngu', 'page', $page);
        $rule = app(ScheduledSubPages::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        expect($rule->heldBy($page, $writer, ['vi' => 'abc']))->toBe(sclNamed('doi-ngu'));
        $read = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $content = array_filter($read, fn (string $sql): bool => preg_match('/from "(entries|entry_translations)"/', $sql) === 1);
        expect($content)->not->toBeEmpty();
        foreach ($content as $sql) {
            expect($sql)->not->toMatch('/^select \*|"meta"|"body"|"excerpt"/');
        }

        expect($rule->heldBy($page, $publisher, ['vi' => 'abc']))->toBeNull();
        $sub->update(['scheduled_by' => $publisher->id]);
        expect($rule->heldBy($page, $publisher, ['vi' => 'abc']))->toBe('«Bài doi-ngu»: '.__('entries.err_approved_later'));
    });
});

it('offers no save in the leave dialog and the builder while the entry is locked for the member', function (): void {
    $writer = sclWriter();
    $publisher = sclPublisher();

    app(Tenancy::class)->enter(1, function () use ($writer, $publisher): void {
        $page = sclScheduled($writer, $publisher, 'hen-gio', 'page');

        sclEditor($writer, $page)
            ->assertViewHas('leave', fn (array $leave): bool => $leave['method'] === null)
            ->assertViewHas('builder', fn (array $builder): bool => $builder['save'] === null)
            ->assertSeeHtml('data-unsaved-nosave')
            ->assertSeeHtml('data-pb-save=""')
            ->assertDontSeeHtml('saveShrink()');
        sclEditor($publisher, $page)
            ->assertViewHas('leave', fn (array $leave): bool => $leave['method'] === 'save')
            ->assertDontSeeHtml('data-unsaved-nosave')
            ->assertSeeHtml('data-pb-save="save"')
            ->assertSeeHtml('saveShrink()');
    });
});

it('lets a workflow switched on later take a scheduled post back to review, never live, its text as it was', function (): void {
    $writer = sclMember(['entries.view', 'entries.create', 'entries.edit.own', 'entries.submit']);
    $publisher = sclPublisher();

    $post = app(Tenancy::class)->enter(1, function () use ($writer, $publisher): Entry {
        $post = sclScheduled($writer, $publisher, 'khuyen-mai');
        ContentSection::query()->create([
            'key' => 'posts', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $post->primaryCategory()?->id,
            'permission_prefix' => 'entries', 'sort_order' => 1,
        ]);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true);
        app(SectionResolver::class)->flush(); // the section comes in a later request than the schedule
        $versions = sclStored($post)['versions'];

        app(ApplyEntryWorkflowTransition::class)->handle($post->fresh(), 'vi', $writer, 'submit');
        expect($post->fresh()->status)->toBe('pending')
            ->and(array_map(fn (array $v): array => [$v['title'], $v['slug'], $v['body']], sclStored($post)['versions']))
            ->toBe(array_map(fn (array $v): array => [$v['title'], $v['slug'], $v['body']], $versions));

        return $post;
    });

    $this->travel(2)->days();
    $this->artisan('entries:publish-due')->assertSuccessful();
    app(Tenancy::class)->enter(1, function () use ($post): void {
        expect($post->fresh()->status)->toBe('pending')
            ->and(SiteRoute::query()->where('entry_id', $post->id)->exists())->toBeFalse();
    });
});
