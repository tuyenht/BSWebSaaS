<?php

use App\Modules\Admin\Livewire\Entries\Editor as EntryEditor;
use App\Modules\Cms\Actions\AddEntryLanguageDraft;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\CreateEntryDraft;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Data\EntryDraftData;
use App\Modules\Cms\Data\EntryLanguageDraftData;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Exceptions\EntryCapReachedException;
use App\Modules\Cms\Exceptions\EntryDraftTeamMismatchException;
use App\Modules\Cms\Exceptions\EntryLanguageRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Fixtures\StorefrontCards;

/*
 * One more language of a page or post that was never on the website, written by a content action (an
 * import, a tool) through the checks of the editor's language tab: the same rights, the same cleaning
 * and link, one row per language, nothing else of the entry touched. Refused on an entry that is, or
 * was, on the website, that waits for review or is in the Trash; a language already there is kept.
 */

const ALD_WRITER = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit', 'media.view'];

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test), Vietnamese default
    foreach (['en', 'ja'] as $locale) {
        DB::connection('pgsql_admin')->table('site_locales')->insert([
            'site_id' => 1, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    StorefrontCards::pinMediaConfig();
    app()->setLocale('vi');
});

/** @param  list<string>  $permissions */
function aldMember(array $permissions = ALD_WRITER, int $site = 1): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'ald-'.$site.'-'.substr(md5(implode($permissions)), 0, 6), $permissions));

    return $user->fresh() ?? $user;
}

/** A post category of website 1, with an English name. */
function aldCategory(string $slug): Taxonomy
{
    return app(Tenancy::class)->enter(1, function () use ($slug): Taxonomy {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Mục '.$slug, 'slug' => $slug]);
        $category->translations()->create(['locale' => 'en', 'name' => 'Section '.$slug, 'slug' => $slug.'-en']);

        return $category;
    });
}

function aldSection(Taxonomy $category): void
{
    app(Tenancy::class)->enter(1, fn () => ContentSection::query()->create([
        'key' => 'posts', 'label' => 'Tin', 'entry_type' => 'post', 'taxonomy_id' => $category->id,
        'permission_prefix' => 'entries', 'sort_order' => 1,
    ]));
}

function aldLimit(User $user, Taxonomy $category): void
{
    app(Tenancy::class)->enter(1, function () use ($user, $category): void {
        MemberCategoryScope::query()->create(['user_id' => $user->id, 'taxonomy_id' => $category->id]);
        app(CategoryScopes::class)->forget();
    });
}

function aldPicture(string $slug, int $site = 1): Media
{
    return app(Tenancy::class)->enter($site, fn (): Media => StorefrontCards::media($slug));
}

function aldAddress(Media $media): string
{
    return app(EntryProseBody::class)->editorUrl($media->storage_key);
}

function aldDraft(User $writer, string $title = 'Giới thiệu', ?Taxonomy $category = null, string $slug = '', string $cover = ''): Entry
{
    return app(Tenancy::class)->enter(1, fn (): Entry => app(CreateEntryDraft::class)->handle(new EntryDraftData(
        type: $category instanceof Taxonomy ? 'post' : 'page', locale: 'vi', title: $title, slug: $slug,
        categoryUlid: $category?->ulid, coverUrl: $cover, coverAlt: $cover !== '' ? 'Ảnh tiếng Việt' : '',
    ), $writer));
}

function aldAdd(Entry $entry, User $writer, ?EntryLanguageDraftData $data = null, int $site = 1): EntryTranslation
{
    return app(Tenancy::class)->enter($site, fn (): EntryTranslation => app(AddEntryLanguageDraft::class)
        ->handle($entry, $data ?? new EntryLanguageDraftData(locale: 'en', title: 'About us'), $writer));
}

/** What the action refused with (validation: the fields named), null when it wrote. */
function aldRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (EntryLanguageRejectedException $e) {
        return $e->reason;
    } catch (ValidationException $e) {
        return 'validation:'.implode(',', array_keys($e->errors()));
    } catch (Throwable $e) {
        return $e::class.':'.$e->getMessage();
    }

    return null;
}

/** The languages an entry holds, with their titles (read past the website's scope). */
function aldLanguages(Entry $entry): array
{
    return DB::connection('pgsql_admin')->table('entry_translations')->where('entry_id', $entry->id)->orderBy('locale')->pluck('title', 'locale')->all();
}

/**
 * Everything an entry stores after a language was added that the editor and the action must agree on
 * (ids, keys, links and row times left out).
 *
 * @return array<string, mixed>
 */
function aldRow(Entry $entry): array
{
    return app(Tenancy::class)->enter(1, function () use ($entry): array {
        $plain = static fn (array $columns): array => array_diff_key($columns, array_flip(['id', 'ulid', 'entry_id', 'slug', 'position', 'created_at', 'updated_at', 'content_changed_at']));

        return [
            'entry' => $plain(($stored = Entry::query()->findOrFail($entry->id))->getAttributes()),
            'edited' => $stored->updated_at?->equalTo($entry->updated_at),
            'languages' => EntryTranslation::query()->where('entry_id', $entry->id)->orderBy('locale')->get()
                ->map(fn (EntryTranslation $t): array => ['body' => $t->body, 'marked' => $t->content_changed_at !== null] + $plain($t->getAttributes()))->all(),
            'categories' => DB::table('entry_taxonomies')->where('entry_id', $entry->id)->orderBy('position')->pluck('taxonomy_id', 'position')->all(),
            'pictures' => Mediable::query()->where('mediable_type', 'entry')->where('mediable_id', $entry->id)->orderBy('collection')->orderBy('media_id')->pluck('collection', 'media_id')->all(),
            'words' => DB::table('entry_search_words')->where('entry_id', $entry->id)->count(),
            'revisions' => EntryRevision::query()->where('entry_id', $entry->id)->count(),
            'addresses' => SiteRoute::query()->where('entry_id', $entry->id)->count(),
            'audit' => DB::connection('pgsql_admin')->table('audit_logs')->where('auditable_id', $entry->id)
                ->where('auditable_type', 'like', '%ntry%')->orderBy('id')->pluck('action')->all(),
        ];
    });
}

/** The editor's language tab: the form opened on $entry in $data's language, filled and saved. */
function aldEditorSave(Entry $entry, User $writer, EntryLanguageDraftData $data): void
{
    app(Tenancy::class)->enter(1, fn () => Livewire::withQueryParams(['locale' => $data->locale])->actingAs($writer)
        ->test(EntryEditor::class, ['ulid' => $entry->ulid, 'locale' => $data->locale])
        ->assertSet('locale', $data->locale)
        ->set('title', $data->title)->set('bodyHtml', $data->bodyHtml)->set('excerpt', $data->excerpt)
        ->set('seoTitle', $data->seoTitle)->set('seoDescription', $data->seoDescription)->set('coverAlt', $data->coverAlt)
        ->call('save')->assertHasNoErrors());
}

describe('parity with the editor\'s language tab', function (): void {
    it('stores what the editor stores for a post: columns, pictures, counts, no revision, address or audit row', function (): void {
        $writer = aldMember();
        $news = aldCategory('tin-tuc');
        aldSection($news);
        $cover = aldPicture('xuong');
        $inText = aldPicture('may-tien');
        $byEditor = aldDraft($writer, category: $news, cover: aldAddress($cover));
        $byAction = aldDraft($writer, category: $news, cover: aldAddress($cover));
        $data = new EntryLanguageDraftData(
            locale: 'en', title: "New\tworkshop", excerpt: "Short\r\nsummary", seoTitle: "New workshop\n| An Vinh",
            bodyHtml: '<h2>Open</h2><p onclick="x()">Text</p><script>alert(1)</script><img src="'.e(aldAddress($inText)).'" alt="Lathe">',
            seoDescription: "For\tGoogle", coverAlt: '  A   worker ',
        );
        $this->travel(5)->minutes();

        aldEditorSave($byEditor, $writer, $data);
        $made = aldAdd($byAction, $writer, $data);

        $row = aldRow($byAction);
        expect($row)->toBe(aldRow($byEditor))
            ->and($row['edited'])->toBeTrue()
            ->and($row['languages'])->toHaveCount(2)
            ->and($made->only(['locale', 'title', 'status', 'seo_title', 'cover_alt', 'site_id']))->toBe([
                'locale' => 'en', 'title' => 'New workshop', 'status' => 'draft', 'seo_title' => 'New workshop | An Vinh', 'cover_alt' => 'A worker', 'site_id' => 1,
            ])
            ->and(json_encode($made->body))->not->toContain('script')->not->toContain('onclick')
            ->and($row['pictures'])->toHaveCount(2)
            ->and([$row['revisions'], $row['addresses'], $row['audit']])->toBe([0, 0, []])
            // the editor's link, then the next free one
            ->and(app(Tenancy::class)->enter(1, fn (): array => EntryTranslation::query()->where('locale', 'en')->orderBy('id')->pluck('slug')->all()))
            ->toBe(['new-workshop', 'new-workshop-2']);
    });

    it('adds any number of languages to a page, one call each, never moving an approval workflow', function (): void {
        $writer = aldMember();
        $news = aldCategory('tin-tuc');
        aldSection($news);
        app(Tenancy::class)->enter(1, fn () => app(InstantiateWorkflow::class)->handle('editorial', 'posts', active: true));
        foreach ([aldDraft($writer), aldDraft($writer, category: $news)] as $entry) {
            aldAdd($entry, $writer);
            aldAdd($entry, $writer, new EntryLanguageDraftData(locale: 'ja', title: '会社案内', slug: 'kaisha'));

            expect(aldLanguages($entry))->toBe(['en' => 'About us', 'ja' => '会社案内', 'vi' => 'Giới thiệu']);
            app(Tenancy::class)->enter(1, fn () => expect(Entry::query()->findOrFail($entry->id)->only(['status', 'workflow_state']))->toBe(['status' => 'draft', 'workflow_state' => null]));
        }
    });

    it('keeps the Home page at the root in every language, whatever link was sent, unless another page holds it', function (): void {
        $writer = aldMember();
        $home = aldDraft($writer, 'Trang chủ', slug: 'home');

        aldEditorSave($home, $writer, new EntryLanguageDraftData(locale: 'ja', title: 'ホーム'));
        expect(aldAdd($home, $writer, new EntryLanguageDraftData(locale: 'en', title: 'Welcome', slug: 'welcome'))->slug)->toBe('home')
            ->and(app(Tenancy::class)->enter(1, fn (): mixed => EntryTranslation::query()->where('locale', 'ja')->value('slug')))->toBe('home');

        $second = aldDraft($writer, 'Trang chủ mới', slug: 'home');
        expect(aldAdd($second, $writer, new EntryLanguageDraftData(locale: 'en', title: 'Welcome'))->slug)->toBe('welcome');
    });

    it('does not take a post with that link for a page that holds the root', function (): void {
        $writer = aldMember();
        $post = aldDraft($writer, 'Nhà', aldCategory('tin-tuc'));
        aldAdd($post, $writer, new EntryLanguageDraftData(locale: 'en', title: 'Home', slug: 'home'));
        $home = aldDraft($writer, 'Trang chủ', slug: 'home');
        expect(aldAdd($home, $writer, new EntryLanguageDraftData(locale: 'en', title: 'Welcome'))->slug)->toBe('home');
    });

    it('keeps no cover words on an entry without a cover', function (): void {
        $writer = aldMember();

        expect(aldAdd(aldDraft($writer), $writer, new EntryLanguageDraftData(locale: 'en', title: 'About', coverAlt: 'A worker'))->cover_alt)->toBeNull();
    });
});

describe('refusals', function (): void {
    it('refuses a language already there and keeps its text', function (): void {
        $writer = aldMember();
        $entry = aldDraft($writer);
        aldAdd($entry, $writer);

        expect(aldRefusal(fn () => aldAdd($entry, $writer, new EntryLanguageDraftData(locale: 'en', title: 'Other'))))->toBe('language_exists')
            ->and(aldRefusal(fn () => aldAdd($entry, $writer, new EntryLanguageDraftData(locale: 'vi', title: 'Khác'))))->toBe('language_exists')
            ->and(aldLanguages($entry))->toBe(['en' => 'About us', 'vi' => 'Giới thiệu']);
    });

    it('refuses an entry that is no longer a new draft, judged on the row as it is now', function (string $case, string $reason): void {
        $writer = aldMember();
        $news = aldCategory('tin-tuc');
        aldSection($news);
        $entry = aldDraft($writer, category: $news);
        // the caller still holds the entry as it was: a draft
        app(Tenancy::class)->enter(1, function () use ($case, $entry, $writer): void {
            $row = Entry::query()->findOrFail($entry->id);
            $publish = fn () => app(PublishEntry::class)->handle($row, 'vi', $writer);
            $move = fn (EntryStatus $to, $at = null) => app(TransitionEntryStatus::class)->handle($row, $to, $writer, $at);
            match ($case) {
                'live' => $publish(),
                'taken back to a draft' => [$publish(), $move(EntryStatus::Draft)],
                'live once, scheduled and taken back' => [$publish(), $move(EntryStatus::Scheduled, now()->addDay()), app(TransitionEntryStatus::class)->unschedule($row, $writer)],
                'an address, with no date' => SiteRoute::query()->create(['locale' => 'vi', 'path' => '/tin-tuc/gioi-thieu', 'entry_id' => $row->id]),
                'dated, with no address' => $row->forceFill(['published_at' => now()->subDay()])->save(),
                'scheduled' => $move(EntryStatus::Scheduled, now()->addDay()),
                'taken off' => $move(EntryStatus::Archived),
                'sent for review' => [
                    app(InstantiateWorkflow::class)->handle('editorial', 'posts', active: true),
                    app(ApplyEntryWorkflowTransition::class)->handle($row, 'vi', $writer, 'submit'),
                ],
                'in the Trash' => $row->delete(),
                'deleted for good' => $row->forceDelete(),
            };
        });
        $before = aldLanguages($entry);

        expect(aldRefusal(fn () => aldAdd($entry, $writer)))->toBe($reason)
            ->and(aldLanguages($entry))->toBe($before);
    })->with([
        ['live', 'live'],
        ['taken back to a draft', 'has_address'],
        ['live once, scheduled and taken back', 'has_address'],
        ['dated, with no address', 'has_address'],
        ['an address, with no date', 'has_address'],
        ['scheduled', 'not_draft'],
        ['taken off', 'not_draft'],
        ['sent for review', 'not_draft'],
        ['in the Trash', 'trashed'],
        ['deleted for good', 'gone'],
    ]);

    it('has a sentence for every reason, in every language of the admin', function (): void {
        foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
            app()->setLocale($locale);
            foreach (EntryLanguageRejectedException::REASONS as $reason) {
                expect((new EntryLanguageRejectedException($reason))->userMessage())->not->toStartWith('entries.')->not->toBe('', $reason);
            }
        }
    });

    it('refuses a member who may not edit the entry, before saying where it stands', function (): void {
        $writer = aldMember();
        $entry = aldDraft($writer);
        $refused = AuthorizationException::class.':'.__('entries.err_update_forbidden');
        $author = aldMember(['entries.view', 'entries.create', 'entries.edit.own']);
        $own = aldDraft($author);

        expect(aldRefusal(fn () => aldAdd($entry, aldMember(['entries.view', 'entries.create']))))->toBe($refused)
            ->and(aldRefusal(fn () => aldAdd($entry, $author)))->toBe($refused)
            ->and(aldRefusal(fn () => aldAdd($own, $author)))->toBeNull();

        app(Tenancy::class)->enter(1, fn () => Entry::query()->findOrFail($entry->id)->delete());
        expect(aldRefusal(fn () => aldAdd($entry, $author)))->toBe($refused);
    });

    it('holds a limited member to their categories, as they are filed now', function (): void {
        $writer = aldMember();
        $limited = aldMember(['entries.view', 'entries.create', 'entries.edit.any']);
        $jobs = aldCategory('tuyen-dung');
        $news = aldCategory('tin-tuc');
        $inside = aldDraft($writer, category: $jobs);
        $outside = aldDraft($writer, category: $news);
        $page = aldDraft($writer);
        $moved = aldDraft($writer, category: $jobs);
        aldLimit($limited, $jobs);
        app(Tenancy::class)->enter(1, function () use ($moved, $news): void {
            $moved->load('taxonomies');                                        // the caller's copy: still inside
            Entry::query()->findOrFail($moved->id)->assignCategories([$news->id]);
        });
        $refused = AuthorizationException::class.':'.__('entries.err_update_forbidden');

        expect(aldRefusal(fn () => aldAdd($inside, $limited)))->toBeNull()
            ->and(aldRefusal(fn () => aldAdd($outside, $limited)))->toBe($refused)
            ->and(aldRefusal(fn () => aldAdd($page, $limited)))->toBe($refused)
            ->and(aldRefusal(fn () => aldAdd($moved, $limited)))->toBe($refused);
    });

    it('refuses a language that is off, bad fields, a foreign picture and a post without a category', function (): void {
        $writer = aldMember();
        $entry = aldDraft($writer);
        $loose = aldDraft($writer, category: aldCategory('tin-tuc'));
        DB::connection('pgsql_admin')->table('entry_taxonomies')->where('entry_id', $loose->id)->delete();
        DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->where('locale', 'ja')->update(['enabled' => false, 'is_public' => false]);
        app()->forgetInstance(SiteLocale::class);    // the list is remembered within one request
        $elsewhere = aldAddress(aldPicture('anh-b', site: 2));
        $try = fn (EntryLanguageDraftData $data, ?Entry $on = null): ?string => aldRefusal(fn () => aldAdd($on ?? $entry, $writer, $data));
        $bad = "\xC3\x28";

        expect([
            'off' => $try(new EntryLanguageDraftData(locale: 'ja', title: 'Kaisha')),
            'unknown' => $try(new EntryLanguageDraftData(locale: 'fr', title: 'Accueil')),
            'no title' => $try(new EntryLanguageDraftData(locale: 'en', title: ' ')),
            'bad link' => $try(new EntryLanguageDraftData(locale: 'en', title: 'A', slug: 'Not a link')),
            'long title for Google' => $try(new EntryLanguageDraftData(locale: 'en', title: 'A', seoTitle: str_repeat('a', 256))),
            'markup in the cover words' => $try(new EntryLanguageDraftData(locale: 'en', title: 'A', coverAlt: '<b>a</b>')),
            'outside picture' => $try(new EntryLanguageDraftData(locale: 'en', title: 'A', bodyHtml: '<img src="https://example.org/a.png">')),
            'picture of another website' => $try(new EntryLanguageDraftData(locale: 'en', title: 'A', bodyHtml: '<img src="'.e($elsewhere).'">')),
            'not UTF-8' => $try(new EntryLanguageDraftData($bad, $bad, $bad, $bad, $bad, $bad, $bad, $bad)),
            'no category' => $try(new EntryLanguageDraftData(locale: 'en', title: 'A'), $loose),
        ])->toBe([
            'off' => 'validation:locale',
            'unknown' => 'validation:locale',
            'no title' => 'validation:title,slug',
            'bad link' => 'validation:slug',
            'long title for Google' => 'validation:seo_title',
            'markup in the cover words' => 'validation:cover_alt',
            'outside picture' => 'validation:body',
            'picture of another website' => 'validation:body',
            'not UTF-8' => 'validation:locale,title,slug,body,excerpt,seo_title,seo_description,cover_alt',
            'no category' => 'validation:category_id',
        ])->and(aldLanguages($entry))->toBe(['vi' => 'Giới thiệu'])
            ->and(aldLanguages($loose))->toBe(['vi' => 'Giới thiệu']);
    });
});

it('does not count a language toward the plan\'s pages and posts', function (): void {
    deleteAllPlans();
    Cache::flush();
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'ald-trial', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'trial.entries_max', 'value' => json_encode(2)]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
    $writer = aldMember();

    try {
        $first = aldDraft($writer);
        aldAdd($first, $writer);
        $second = aldDraft($writer, 'Liên hệ');    // the language took no place
        aldAdd($second, $writer, new EntryLanguageDraftData(locale: 'en', title: 'Contact'));    // a full website still takes one

        expect(aldLanguages($second))->toBe(['en' => 'Contact', 'vi' => 'Liên hệ'])
            ->and(aldRefusal(fn () => aldDraft($writer, 'Ba')))->toBe(EntryCapReachedException::class.':'.__('entries.err_cap_full', ['max' => 2]));
    } finally {
        $admin->statement('truncate tenant_history restart identity cascade');
        deleteAllPlans();
        Cache::flush();
    }
});

describe('tenant isolation', function (): void {
    it('finds no entry of another website, and reads the rights of the website it runs in', function (): void {
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 2, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $writer = aldMember();
        $entry = aldDraft($writer);
        $elsewhere = aldMember(site: 2);

        // website 2's own member, handed website 1's entry
        expect(aldRefusal(fn () => aldAdd($entry, $elsewhere, site: 2)))->toBe('gone')
            // a member of website 2 only has no right on website 1
            ->and(aldRefusal(fn () => aldAdd($entry, $elsewhere)))->toBe(AuthorizationException::class.':'.__('entries.err_update_forbidden'))
            ->and(aldLanguages($entry))->toBe(['vi' => 'Giới thiệu']);
    });

    it('asks for this website by name, not by row security alone', function (): void {
        $writer = aldMember();
        $entry = aldDraft($writer);
        $found = [];
        app(Tenancy::class)->enter(1, function () use ($entry, $writer, &$found): void {
            DB::listen(function ($query) use (&$found): void {
                if (preg_match('/^(select|insert).*"(entries|entry_translations|routes)"/s', $query->sql) === 1) {
                    $found[] = str_contains($query->sql, 'site_id') ? 'named' : $query->sql;
                }
            });
            app(AddEntryLanguageDraft::class)->handle($entry, new EntryLanguageDraftData(locale: 'en', title: 'About us'), $writer);
        });

        expect(array_values(array_unique($found)))->toBe(['named']);
    });

    it('refuses a permission team forced to another website, and to run outside one', function (): void {
        $writer = aldMember();
        $entry = aldDraft($writer);

        $refusal = aldRefusal(fn () => app(Tenancy::class)->enter(1, function () use ($entry, $writer): EntryTranslation {
            app(TeamContext::class)->force(2);
            try {
                return app(AddEntryLanguageDraft::class)->handle($entry, new EntryLanguageDraftData(locale: 'en', title: 'About'), $writer);
            } finally {
                app(TeamContext::class)->forget();
            }
        }));
        app(CurrentSite::class)->clear();

        expect($refusal)->toStartWith(EntryDraftTeamMismatchException::class)
            ->and(fn () => app(AddEntryLanguageDraft::class)->handle($entry, new EntryLanguageDraftData(locale: 'en', title: 'About'), $writer))->toThrow(RuntimeException::class)
            ->and(aldLanguages($entry))->toBe(['vi' => 'Giới thiệu']);
    });
});

it('costs the same number of queries whatever the languages and pictures', function (): void {
    $writer = aldMember();
    $news = aldCategory('tin-tuc');
    aldSection($news);
    $one = aldPicture('mot');
    $two = aldPicture('hai');
    $entry = aldDraft($writer, category: $news);
    $image = fn (Media $media): string => '<img src="'.e(aldAddress($media)).'" alt="a">';

    $counts = app(Tenancy::class)->enter(1, function () use ($entry, $writer, $one, $two, $image): array {
        $writer->can('entries.edit.any');   // warm the permission cache, as a request would have
        $add = fn (string $locale, string $html): int => countQueries(fn () => app(AddEntryLanguageDraft::class)
            ->handle($entry, new EntryLanguageDraftData(locale: $locale, title: 'Title '.$locale, bodyHtml: $html), $writer));

        return [$add('en', $image($one)), $add('ja', $image($one).$image($two))];
    });

    // Measured 21: the lock, the rights read afresh, the state and language checks, the categories with
    // their names, the free link, one lookup of the pictures, the row with its search words, picture uses.
    expect($counts[1])->toBeLessThanOrEqual($counts[0])
        ->and($counts[0])->toBeLessThanOrEqual(21);
});
