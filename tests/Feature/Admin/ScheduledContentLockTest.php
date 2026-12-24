<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Cms\Actions\ApplyEntryDraft;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\MovePage;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Actions\SaveEntrySeo;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\EntryDraftRejectedException;
use App\Modules\Cms\Exceptions\PageMoveRejectedException;
use App\Modules\Cms\Exceptions\RevisionRestoreRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Scheduled content is cleared to go live: until its schedule is cancelled, only a member who may publish
 * it writes to it (SaveEntryDraft::scheduleLock). Everyone else is told so in one sentence, in the editor,
 * the list, the version history, the reviewer's Google boxes and the page tree, and nothing stored changes.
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
        ->toContain((string) trans('entries.unsched', [], $locale));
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
