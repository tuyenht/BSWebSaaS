<?php

use App\Modules\Admin\Livewire\Categories\Index as CategoriesScreen;
use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Admin\Livewire\Entries\Index;
use App\Modules\Admin\Livewire\Entries\ReviewChanges;
use App\Modules\Admin\Livewire\Entries\ReviewInbox;
use App\Modules\Admin\Support\Entries\EntryBodyLines;
use App\Modules\Admin\Support\Entries\LeaveWebsiteAsk;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Cms\Actions\AddEntryLanguageDraft;
use App\Modules\Cms\Actions\ApplyEntryDraft;
use App\Modules\Cms\Actions\ApplyEntryDraftTransition;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\ApproveEntryForLater;
use App\Modules\Cms\Actions\ChangeEntryExpiry;
use App\Modules\Cms\Actions\CreateEntryDraft;
use App\Modules\Cms\Actions\DuplicateEntry;
use App\Modules\Cms\Actions\MoveEntryToSection;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\PublishScheduledEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\RestoreEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Actions\SaveEntrySeo;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\DeleteTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\MergeTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\MoveTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\SetCategoryLayoutBlocks;
use App\Modules\Cms\Actions\Taxonomies\UpdateTaxonomy;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Data\EntryDraftData;
use App\Modules\Cms\Data\EntryLanguageDraftData;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Enums\CategoryItemsOnDelete;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Ai\SeoPairAgent;
use App\Modules\Shared\Ai\TextTranslationAgent;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Livewire\Livewire;

/*
 * The content sections a website's plan does not give (PlanWrites::SECTIONS, SectionWrites), while
 * config('tenancy.writes_by_plan') is on: every post there is kept and readable, may leave the website, go
 * to the Trash, be deleted or be moved out, and none is added, changed, published or brought back, whoever
 * asks and by whichever road. Off (as shipped) every website writes as before and nothing is asked.
 *
 * Website 1: «Tin tức» (posts) is not in its plan, «Dịch vụ» (services) is, and one section is made by hand.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Storage::fake('r2');
    Mail::fake();
    Cache::flush();
    config(['tenancy.writes_by_plan' => true]);
    pscPlan(1, ['sections.services' => true]);
    $this->news = pscSection('posts');
    $this->services = pscSection('services');
    $this->hand = pscSection('su-kien-rieng');
    $this->member = pscMember();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate tenant_history, platform_settings restart identity cascade');
    deleteAllPlans();
});

/** @return mixed what $run answers inside website $site, as one new request reads its plan */
function pscIn(Closure $run, int $site = 1): mixed
{
    app()->forgetScopedInstances();

    return app(Tenancy::class)->enter($site, $run);
}

/** @param  array<string, bool|int>  $grants */
function pscPlan(int $site, array $grants): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'psc-'.$site, 'name' => 'Gói '.$site, 'is_active' => true, 'is_free' => false, 'sort_order' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ($grants as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $admin->table('sites')->where('id', $site)->update(['plan_id' => $plan]);
}

function pscCategory(string $slug, ?Taxonomy $parent = null): Taxonomy
{
    return pscIn(function () use ($slug, $parent): Taxonomy {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $parent?->id]);
        $category->translations()->create(['locale' => 'vi', 'name' => ucfirst($slug), 'slug' => $slug]);
        app(TaxonomyPaths::class)->refreshBranch($category->id);

        return $category->fresh();
    });
}

/** A section of website 1 with its own category. */
function pscSection(string $key): Taxonomy
{
    $root = pscCategory($key);
    pscIn(fn () => ContentSection::query()->create([
        'key' => $key, 'label' => 'Mục '.$key, 'entry_type' => 'post', 'taxonomy_id' => $root->id, 'permission_prefix' => 'entries', 'sort_order' => 1,
    ]));

    return $root;
}

/** @param  list<string>  $rights */
function pscMember(array $rights = ['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.delete.any', 'entries.submit', 'entries.review', 'entries.approve', 'taxonomies.manage']): User
{
    $user = User::factory()->create();
    pscIn(fn () => grantRole($user, 'psc-'.substr(md5(implode(',', $rights)), 0, 10), $rights));
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/**
 * A post of website 1 under $category (null: none yet), written past the actions under test.
 *
 * @param  array<string, mixed>  $fields
 */
function pscPost(?Taxonomy $category, string $status = 'draft', array $fields = []): Entry
{
    return pscIn(function () use ($category, $status, $fields): Entry {
        $post = Entry::query()->create(['type' => 'post', 'status' => $status, 'meta' => [], 'published_at' => $status === 'published' ? now()->subDay() : null, ...$fields]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Bài đã có', 'slug' => 'bai-'.uniqid(), 'status' => $status === 'published' ? 'published' : 'draft', 'body' => ['blocks' => []]]);
        if ($category !== null) {
            $post->assignCategories([$category->id]);
        }

        return $post->fresh();
    });
}

/** The sentence $run is refused with in website 1, or null when it goes through. */
function pscRefusal(Closure $run): ?string
{
    try {
        pscIn(fn (): mixed => DB::transaction($run));
    } catch (SectionReadOnlyException $refused) {
        return $refused->getMessage();
    }

    return null;
}

function pscWords(string $label = 'Tin tức'): string
{
    return __('entries.err_plan_section_read_only', ['section' => $label]);
}

/** A live post of the closed section with an edit held back, sent for review or not, saved while the plans decided nothing. */
function pscHeld(Taxonomy $category, User $who, bool $sent = true): Entry
{
    config(['tenancy.writes_by_plan' => false]);
    $live = pscPost($category, 'published', ['workflow_state' => 'published']);
    pscIn(function () use ($live, $who, $sent): void {
        $change = app(SaveEntryDraft::class)->handle($live, $who, 'vi', ['title' => 'Tên chờ duyệt']);
        if ($sent) {
            app(ApplyEntryDraftTransition::class)->handle($live, 'vi', $who, 'submit', $change->version());
        }
    });
    config(['tenancy.writes_by_plan' => true]);

    return pscIn(fn (): Entry => $live->fresh());
}

/** Everything website 1 stores about its posts and categories (past RLS), so "nothing was written" is one comparison. */
function pscStored(): string
{
    $admin = DB::connection('pgsql_admin');

    return json_encode(array_map(
        static fn (string $table): array => $admin->table($table)->where('site_id', 1)->get()->map(static fn (object $row): string => (string) json_encode($row))->sort()->values()->all(),
        ['entries', 'entry_translations', 'entry_taxonomies', 'entry_drafts', 'entry_revisions', 'taxonomies', 'taxonomy_translations'],
    ), JSON_THROW_ON_ERROR);
}

/** @return array<string, Closure(Entry, User, Taxonomy): mixed> every action that adds to a section or changes a post there */
function pscWrites(): array
{
    return [
        'publish' => fn (Entry $post, User $who) => app(PublishEntry::class)->handle($post, 'vi', $who),
        'schedule' => fn (Entry $post, User $who) => app(TransitionEntryStatus::class)->handle($post, EntryStatus::Scheduled, $who, now()->addDay()),
        'Google fields' => fn (Entry $post, User $who) => app(SaveEntrySeo::class)->handle($post, $who, 'vi', 'Tiêu đề', 'Mô tả', SaveEntrySeo::print($post->translationFor('vi'))),
        'copy' => fn (Entry $post, User $who) => app(DuplicateEntry::class)->handle($post, $who),
        'new draft' => fn (Entry $post, User $who, Taxonomy $news) => app(CreateEntryDraft::class)->handle(new EntryDraftData(type: 'post', locale: 'vi', title: 'Bài từ nơi khác', categoryUlid: $news->ulid), $who),
        'one more language' => function (Entry $post, User $who): void {
            SiteLocale::query()->firstOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
            app(AddEntryLanguageDraft::class)->handle($post, new EntryLanguageDraftData(locale: 'en', title: 'News from elsewhere'), $who);
        },
        'back from the Trash' => function (Entry $post): void {
            $post->delete();
            $post->forceFill(['deleted_at' => now()->subMinutes(PlanWrites::UNDO_MINUTES + 1)])->saveQuietly();
            $post->restore();
        },
        'an older version' => function (Entry $post, User $who): void {
            app(RecordEntryRevision::class)->forLocale($post, $post->translationFor('vi'), RevisionKind::Edit, $who);
            app(RestoreEntryRevision::class)->handle(EntryRevision::query()->where('entry_id', $post->id)->firstOrFail(), $who);
        },
    ];
}

describe('what decides', function (): void {
    it('asks nothing and refuses nothing while the switch is off', function (): void {
        config(['tenancy.writes_by_plan' => false]);
        foreach (pscWrites() as $name => $write) {
            $post = pscPost($this->news);
            expect(pscRefusal(fn () => $write($post, $this->member, $this->news)))->toBeNull($name);
        }
        pscIn(function (): void {
            $asked = 0;
            DB::listen(function () use (&$asked): void {
                $asked++;
            });
            $post = Entry::query()->firstOrFail();
            $asked = 0;
            app(SectionWrites::class)->guardMove($post, new Workflow, 'submit');
            expect(app(PlanWrites::class)->closedSections())->toBe([])
                ->and(app(SectionWrites::class)->refusal($post))->toBeNull()
                ->and(app(SectionWrites::class)->savingRefusal($post, [$this->news->id]))->toBeNull()
                ->and(app(SectionWrites::class)->filingRefusal(null, [$this->news->id]))->toBeNull()
                ->and(app(SectionWrites::class)->closedAt($this->news))->toBeFalse()
                ->and($asked)->toBe(0);
        });
    });

    it('tells a member who may not edit the post nothing of its section when they add a language', function (): void {
        $post = pscPost($this->news);
        $reader = pscMember(['entries.view']);
        $before = pscStored();

        expect(fn () => pscIn(fn () => pscWrites()['one more language']($post, $reader)))
            ->toThrow(AuthorizationException::class, __('entries.err_update_forbidden'))
            ->and(pscStored())->toBe($before);
    });

    it('reads the plan once for a request, in one statement with its other answers, never another website\'s', function (): void {
        pscPlan(2, ['sections.news' => true, 'sections.jobs' => true]);
        app()->forgetScopedInstances();
        $ask = fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => app(PlanWrites::class)->closedSections());

        expect($ask(1))->toBe(['posts', 'news', 'projects', 'careers', 'jobs', 'documents'])
            ->and($ask(2))->toBe(['services', 'projects', 'documents'])
            ->and($ask(1))->toBe(['posts', 'news', 'projects', 'careers', 'jobs', 'documents']);

        pscIn(function (): void {
            $asked = 0;
            DB::listen(function () use (&$asked): void {
                $asked++;
            });
            $plan = app(PlanWrites::class);
            $plan->closedSections();
            $plan->productsWritable();
            $plan->pagesMax();
            $plan->closedSections();
            expect($asked)->toBe(1);
        });
    });

    it('reads a section\'s name and a post\'s main category once, each website and language with its own', function (): void {
        pscPlan(2, []);
        pscSection('careers');
        app(Tenancy::class)->enter(2, fn () => ContentSection::query()->create(['key' => 'careers', 'label' => 'Nghề', 'entry_type' => 'post', 'permission_prefix' => 'entries', 'sort_order' => 1]));
        $service = pscPost($this->services);
        app()->forgetScopedInstances();
        $asked = [];
        DB::listen(function ($query) use (&$asked): void {
            $asked[] = $query->sql;
        });
        $say = fn (int $site, string $key): ?string => app(Tenancy::class)->enter($site, fn (): ?string => app(SectionWrites::class)->say($key));
        expect($say(1, 'careers'))->toBe(pscWords('Mục careers'))
            ->and($say(2, 'careers'))->toBe(pscWords('Nghề'));
        $names = function () use (&$asked): int {
            return count(array_filter($asked, static fn (string $sql): bool => str_contains($sql, 'from "content_sections"')));
        };
        $first = $names();
        expect($first)->toBeGreaterThan(0)
            ->and($say(1, 'careers'))->toBe(pscWords('Mục careers'))->and($say(2, 'careers'))->toBe(pscWords('Nghề'))->and($names())->toBe($first);

        app()->setLocale('en');
        expect($say(1, 'posts'))->toBe(pscWords('News'));
        app()->setLocale('vi');
        expect($say(1, 'posts'))->toBe(pscWords());

        // one save asks for the post's section and for the one it would go to
        $asked = [];
        expect(pscIn(fn (): ?string => app(SectionWrites::class)->savingRefusal($service, [$this->news->id])))->toBe(pscWords())
            ->and(count(array_filter($asked, static fn (string $sql): bool => str_contains($sql, '"entry_taxonomies"."position" = ?'))))->toBe(1);
    });

    it('takes the website\'s own value before its plan\'s, in the next request', function (): void {
        $post = pscPost($this->news);
        $publish = fn () => app(PublishEntry::class)->handle($post, 'vi', $this->member);
        expect(pscRefusal($publish))->toBe(pscWords());

        pscIn(fn () => SiteFeature::query()->create(['feature_key' => 'sections.news', 'value' => true]));
        expect(pscRefusal($publish))->toBeNull();

        pscIn(fn () => SiteFeature::query()->create(['feature_key' => 'sections.services', 'value' => false]));
        $service = pscPost($this->services);
        expect(pscRefusal(fn () => app(PublishEntry::class)->handle($service, 'vi', $this->member)))->toBe(pscWords('Dịch vụ'));
    });

    it('goes by the section\'s key: a new name or address of it and of its categories changes nothing', function (): void {
        $post = pscPost(pscCategory('trong-nuoc', pscCategory('su-kien', $this->news)));
        pscIn(function (): void {
            ContentSection::query()->where('key', 'posts')->update(['label' => 'Chuyện khác']);
            $this->news->translations()->update(['name' => 'Chuyện khác', 'slug' => 'chuyen-khac']);
        });
        expect(pscRefusal(fn () => app(PublishEntry::class)->handle($post, 'vi', $this->member)))->toBe(pscWords());
    });

    it('leaves a section made by hand, a post filed nowhere yet and a page alone', function (): void {
        foreach ([pscPost($this->hand), pscPost(null), pscPost($this->services)] as $post) {
            expect(pscRefusal(fn () => app(PublishEntry::class)->handle($post, 'vi', $this->member)))->toBeNull();
        }
        $page = pscIn(function (): Entry {
            $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
            $page->translations()->create(['locale' => 'vi', 'title' => 'Trang', 'slug' => 'trang', 'status' => 'draft', 'body' => ['blocks' => []]]);

            return $page;
        });
        expect(pscRefusal(fn () => app(PublishEntry::class)->handle($page, 'vi', $this->member)))->toBeNull();
    });

    it('covers the five sections sold, by every key they are made with', function (): void {
        expect(array_values(array_unique(PlanWrites::SECTIONS)))->toBe(['sections.news', 'sections.services', 'sections.projects', 'sections.jobs', 'sections.documents']);
        foreach (PlanWrites::SECTIONS as $feature) {
            expect(FeatureRegistry::default($feature))->toBeFalse($feature);
        }
        $job = pscPost(pscSection('careers'));
        expect(pscRefusal(fn () => app(PublishEntry::class)->handle($job, 'vi', $this->member)))->toBe(pscWords('Mục careers'));
    });
});

describe('a post in a section the plan does not give', function (): void {
    it('is refused every write, for a member and a super_admin alike, and nothing is stored', function (string $who): void {
        $actor = $this->member;
        if ($who === 'super_admin') {
            app(PlatformAccess::class)->onPlatform(fn () => $actor->assignRole('super_admin'));
        }
        foreach (pscWrites() as $name => $write) {
            $post = pscPost($this->news);
            $before = pscStored();
            test()->actingAs($actor);
            expect(pscRefusal(fn () => $write($post, $actor, $this->news)))->toBe(pscWords(), $name)
                ->and(pscStored())->toBe($before, $name);
        }
    })->with(['member', 'super_admin']);

    it('takes no pending change, and applies none', function (): void {
        $live = pscPost($this->news, 'published');
        $before = pscStored();
        expect(pscRefusal(fn () => app(SaveEntryDraft::class)->handle($live, $this->member, 'vi', ['title' => 'Tên mới'])))->toBe(pscWords())
            ->and(pscStored())->toBe($before);

        // one saved while the plan gave the section
        config(['tenancy.writes_by_plan' => false]);
        $change = pscIn(fn (): EntryDraft => app(SaveEntryDraft::class)->handle($live->fresh(), $this->member, 'vi', ['title' => 'Tên mới']));
        config(['tenancy.writes_by_plan' => true]);
        expect(pscRefusal(fn () => app(ApplyEntryDraft::class)->handle($live->fresh(), $this->member, $change->version())))->toBe(pscWords());
        pscIn(function () use ($live): void {
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $live->ulid])
                ->call('applyChange')->assertHasErrors(['workflow' => pscWords()]);
        });
    });

    it('still leaves the website, its schedule and the list, and takes an end time', function (): void {
        $live = pscPost($this->news, 'published');
        $second = pscPost($this->news, 'published');
        $waiting = pscPost($this->news, 'scheduled', ['published_at' => now()->addDay()]);
        expect(pscRefusal(function () use ($live, $second, $waiting): void {
            app(ChangeEntryExpiry::class)->handle($live, now()->addWeek()->toImmutable(), $this->member);
            app(TransitionEntryStatus::class)->handle($live, EntryStatus::Archived, $this->member);
            app(TransitionEntryStatus::class)->handle($second, EntryStatus::Draft, $this->member);
            app(TransitionEntryStatus::class)->unschedule($waiting, $this->member);
            $second->delete();
            $second->forceDelete();
        }))->toBeNull();
        pscIn(function () use ($live, $second, $waiting): void {
            expect($live->fresh())->status->toBe('archived')->expires_at->not->toBeNull()
                ->and($waiting->fresh()->status)->toBe('draft')
                ->and(Entry::withTrashed()->whereKey($second->id)->exists())->toBeFalse();
        });
    });

    it('moves out to a section the plan gives, and none moves in', function (): void {
        $post = pscPost($this->news);
        $service = pscPost($this->services);
        $before = pscStored();
        pscIn(fn () => expect(app(MoveEntryToSection::class)->sectionsFor($service, $this->member, 'vi')['open'])->not->toContain('posts'));
        expect(pscRefusal(fn () => app(MoveEntryToSection::class)->handle($service, 'posts', $this->news, $this->member, 'vi')))->toBe(pscWords())
            // the road every filing takes, whoever files (nobody: a change folded in by the system)
            ->and(pscRefusal(fn () => app(EntryCategoryWriter::class)->assign($service, [$this->news->id], null)))->toBe(pscWords())
            // nor as a second category beside the main one
            ->and(pscRefusal(fn () => app(EntryCategoryWriter::class)->assign($service, [$this->services->id, $this->news->id], $this->member)))->toBe(pscWords())
            ->and(pscStored())->toBe($before);

        expect(pscRefusal(fn () => app(MoveEntryToSection::class)->handle($post, 'services', $this->services, $this->member, 'vi')))->toBeNull();
        // out of the closed section it is a post like any other
        expect(pscRefusal(fn () => app(PublishEntry::class)->handle($post->fresh(), 'vi', $this->member)))->toBeNull();
    });
});

describe('under an approval workflow', function (): void {
    beforeEach(function (): void {
        pscIn(fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true));
    });

    it('takes no step towards the website, and still comes off it', function (): void {
        $draft = pscPost($this->news, 'draft', ['workflow_state' => 'draft']);
        $pending = pscPost($this->news, 'pending', ['workflow_state' => 'pending']);
        $live = pscPost($this->news, 'published', ['workflow_state' => 'published']);
        $move = fn (Entry $post, string $key, ?string $note = null): Closure => fn () => app(ApplyEntryWorkflowTransition::class)->handle($post, 'vi', $this->member, $key, $note);

        expect(pscRefusal($move($draft, 'submit')))->toBe(pscWords())
            ->and(pscRefusal($move($pending, 'approve')))->toBe(pscWords())
            ->and(pscRefusal(fn () => app(ApproveEntryForLater::class)->approve($pending, 'vi', $this->member, 'approve', now()->addDay())))->toBe(pscWords())
            ->and(pscRefusal($move($live, 'retract', 'Sai số liệu')))->toBeNull();
        pscIn(fn () => expect($live->fresh()->status)->toBe('draft')->and($pending->fresh()->status)->toBe('pending'));

        // the list and the editor say the plan's words, and the editor's own move off the website needs no save
        $again = pscPost($this->news, 'published', ['workflow_state' => 'published']);
        pscIn(function () use ($draft, $again): void {
            Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])
                ->call('applyTransition', $draft->ulid, 'submit')->assertDispatched('bs-toast', text: pscWords());
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $again->ulid])
                ->set('title', 'Đang gõ dở')->call('applyTransition', 'archive')
                ->assertSet('title', 'Đang gõ dở')->assertHasErrors(['workflow' => pscWords()]);
            expect($again->fresh())->status->toBe('archived')->and($again->fresh()->translationFor('vi')?->title)->toBe('Bài đã có');
        });
    });

    it('is not a section the move dialog gives a reason for, though its workflow would refuse the post', function (): void {
        pscIn(fn () => SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]));
        $service = pscPost($this->services, 'published');
        pscIn(fn () => $service->translations()->create(['locale' => 'en', 'title' => 'A service', 'slug' => 'a-service', 'status' => 'published', 'body' => ['blocks' => []]]));
        $sections = fn (): array => pscIn(fn (): array => app(MoveEntryToSection::class)->sectionsFor($service->fresh(), $this->member, 'vi'));

        // a section the plan gives: refused by its workflow, for a reason the dialog names it with
        config(['tenancy.writes_by_plan' => false]);
        expect($sections()['refused'])->toBe(['posts'])->and($sections()['refusal'])->not->toBeNull();

        config(['tenancy.writes_by_plan' => true]);
        expect($sections())->refused->toBe([])->refusal->toBeNull()->open->not->toContain('posts');
    });

    it('comes off the website from the tab of a language it is not written in, in the one it has, and no version is made', function (string $written): void {
        pscIn(function (): void {
            foreach (['en', 'ja'] as $locale) {
                SiteLocale::query()->create(['locale' => $locale, 'is_default' => false, 'enabled' => true, 'is_public' => true]);
            }
        });
        $live = pscPost($this->news, 'published', ['workflow_state' => 'published']);
        pscIn(function () use ($live, $written): void {
            $live->translations()->update(['locale' => $written]);
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $live->ulid, 'locale' => 'en'])
                ->assertSet('locale', 'en')->call('applyTransition', 'archive')->assertHasNoErrors()->assertSet('status', 'archived');
            expect($live->fresh()->status)->toBe('archived')
                ->and(EntryTranslation::query()->where('entry_id', $live->id)->pluck('status', 'locale')->all())->toBe([$written => 'archived'])
                ->and(WorkflowLog::query()->where('entry_id', $live->id)->sole()->locale)->toBe($written);
        });
    })->with(['the website\'s own language' => 'vi', 'another one' => 'ja']);

    it('gives a waiting post back to its writer, from the editor and from the inbox, and takes no other step', function (): void {
        [$one, $two] = [pscPost($this->news, 'pending', ['workflow_state' => 'pending']), pscPost($this->news, 'pending', ['workflow_state' => 'pending'])];
        pscIn(function () use ($one, $two): void {
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $one->ulid])
                ->set('title', 'Đang gõ dở')->set('transitionNote', 'Thiếu ảnh')->call('applyTransition', 'reject')
                ->assertSet('status', 'draft')->assertSet('title', 'Đang gõ dở')->assertHasErrors(['workflow' => pscWords()]);
            expect($one->fresh())->status->toBe('draft')->workflow_state->toBe('draft')
                ->and($one->fresh()->translationFor('vi')?->title)->toBe('Bài đã có');

            $inbox = Livewire::actingAs($this->member)->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $two->ulid);
            $inbox->call('apply', 'approve')->assertHasErrors(['inbox' => pscWords()]);
            expect($two->fresh()->status)->toBe('pending');
            $inbox->call('askNote', 'reject')->set('note', 'Thiếu ảnh')->call('apply', 'reject')->assertHasNoErrors();
            expect($two->fresh())->status->toBe('draft')->workflow_state->toBe('draft');
        });
    });

    it('leaves a post approved for later as it is when a tab opened before the approval sends it back', function (): void {
        $post = pscPost($this->news, 'pending', ['workflow_state' => 'pending']);
        pscIn(function () use ($post): void {
            $tab = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $post->ulid]);
            Entry::query()->whereKey($post->id)->update(['status' => 'scheduled', 'published_at' => now()->addDay(), 'scheduled_by' => $this->member->id]);
            $before = pscStored();
            $tab->set('transitionNote', 'Thiếu ảnh')->call('applyTransition', 'reject')
                ->assertHasErrors(['workflow' => __('entries.err_approved_later')]);
            expect(pscStored())->toBe($before);
        });
    });

    it('takes no step to another stage that is not on the website, of a post or of its change', function (): void {
        pscIn(fn () => app(InstantiateWorkflow::class)->handle('editorial', 'posts', active: true));
        $pending = pscPost($this->news, 'pending', ['workflow_state' => 'pending']);
        $held = pscHeld($this->news, $this->member);
        $before = pscStored();
        $version = pscIn(fn (): string => EntryDraft::query()->where('entry_id', $held->id)->sole()->version());
        expect(pscRefusal(fn () => app(ApplyEntryWorkflowTransition::class)->handle($pending, 'vi', $this->member, 'to_review')))->toBe(pscWords())
            ->and(pscRefusal(fn () => app(ApplyEntryDraftTransition::class)->handle($held, 'vi', $this->member, 'to_review', $version)))->toBe(pscWords())
            ->and(pscStored())->toBe($before);
    });

    it('sends no pending change on, puts none on the website, and gives one back to its writer', function (): void {
        $unsent = pscHeld($this->news, $this->member, sent: false);
        $sent = pscHeld($this->news, $this->member);
        $other = pscHeld($this->news, $this->member);
        $before = pscStored();
        $stage = fn (Entry $post): ?string => EntryDraft::query()->where('entry_id', $post->id)->sole()->workflow_state;
        $version = pscIn(fn (): string => EntryDraft::query()->where('entry_id', $unsent->id)->sole()->version());
        expect(pscRefusal(fn () => app(ApplyEntryDraftTransition::class)->handle($unsent, 'vi', $this->member, 'submit', $version)))->toBe(pscWords());

        pscIn(function () use ($sent, $other, $before, $stage): void {
            $card = Livewire::actingAs($this->member)->test(ReviewChanges::class)
                ->call('openChange', $sent->ulid, 'approve')->call('confirmChange')->assertHasErrors(['changes' => pscWords()]);
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $sent->ulid])
                ->call('applyChange')->assertHasErrors(['workflow' => pscWords()]);
            expect(pscStored())->toBe($before);

            $card->call('openChange', $sent->ulid, 'return')->set('note', 'Thiếu ảnh')->call('confirmChange')->assertHasNoErrors();
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $other->ulid])
                ->call('openChangeReturn')->set('changeNote', 'Thiếu ảnh')->call('returnChange')->assertHasNoErrors();
            foreach ([$sent, $other] as $post) {
                expect($stage($post))->toBe('draft')->and($post->fresh()->translationFor('vi')?->title)->toBe('Bài đã có')
                    ->and($post->fresh()->status)->toBe('published');
            }
        });
    });

    it('says the plan\'s words in the inbox for the Google fields and for an approval for later', function (): void {
        $post = pscPost($this->news, 'pending', ['workflow_state' => 'pending']);
        $before = pscStored();
        pscIn(function () use ($post): void {
            $inbox = Livewire::actingAs($this->member)->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $post->ulid);
            $inbox->set('seoTitle', 'Tiêu đề')->call('saveSeo')->assertHasErrors(['seo' => pscWords()]);
            $inbox->call('approveLater', 'approve', now()->addDays(2)->format('Y-m-d\TH:i'))->assertHasErrors(['inbox' => pscWords()]);
        });
        expect(pscStored())->toBe($before);
    });

    it('takes a post approved for later off its schedule at its time, back to where it waited, and tells its people once', function (): void {
        $post = pscPost($this->news, 'scheduled', ['workflow_state' => 'pending', 'published_at' => now()->subMinute(), 'scheduled_by' => $this->member->id, 'author_id' => $this->member->id]);
        app()->forgetScopedInstances();
        $this->artisan('entries:publish-due')->expectsOutputToContain('1 post(s) not published because the plan')->assertSuccessful();
        app()->forgetScopedInstances();
        $this->artisan('entries:publish-due')->expectsOutputToContain('0 post(s) not published because the plan')->assertSuccessful();

        pscIn(function () use ($post): void {
            expect($post->fresh())->status->toBe('pending')->workflow_state->toBe('pending')->published_at->toBeNull()->scheduled_by->toBeNull()
                ->and(SiteNotification::query()->where('user_id', $this->member->id)->pluck('data')->pluck('sentence')->all())->toBe(['failed_plan_review']);
        });
    });
});

it('does not publish a post scheduled before the plan changed: a draft again at its time, its words as they were, told once', function (): void {
    $words = pscIn(fn (): string => (string) json_encode(pscPost($this->news)->translationFor('vi')?->only(['title', 'slug', 'body'])));
    $late = pscPost($this->news, 'scheduled', ['published_at' => now()->subMinute(), 'author_id' => $this->member->id]);
    $text = pscIn(fn (): array => EntryTranslation::query()->where('entry_id', $late->id)->sole()->only(['title', 'slug', 'body']));
    $fine = pscPost($this->services, 'scheduled', ['published_at' => now()->subMinute()]);
    expect($words)->not->toBe('')
        ->and(pscRefusal(fn () => app(PublishScheduledEntry::class)->handle($late->fresh())))->toBe(pscWords());

    foreach ([1, 0] as $told) {
        app()->forgetScopedInstances();
        $this->artisan('entries:publish-due')->expectsOutputToContain($told.' post(s) not published because the plan')->expectsOutputToContain('0 failed')->assertSuccessful();
    }
    pscIn(function () use ($late, $fine, $text): void {
        expect($late->fresh())->status->toBe('draft')->published_at->toBeNull()
            ->and(EntryTranslation::query()->where('entry_id', $late->id)->sole()->only(['title', 'slug', 'body']))->toBe($text)
            ->and($fine->fresh()->status)->toBe('published')
            ->and(SiteNotification::query()->where('user_id', $this->member->id)->pluck('data')->pluck('sentence')->all())->toBe(['failed_plan']);
        expect(__('notifications.workflow.scheduled.failed_plan', ['title' => 'Bài đã có']))->toContain('Bài đã có')->not->toContain('notifications.');
    });
});

describe('the editor', function (): void {
    it('refuses a save in words, once, with everything typed kept', function (string $button): void {
        $draft = pscPost($this->news);
        $before = pscStored();
        pscIn(function () use ($draft, $button): void {
            $editor = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $draft->ulid])
                ->set('title', 'Tên đang gõ')->set('excerpt', 'Tóm tắt đang gõ')->call($button)
                ->assertHasErrors(['workflow' => pscWords()])->assertSee(pscWords())
                ->assertSet('title', 'Tên đang gõ')->assertSet('excerpt', 'Tóm tắt đang gõ')->assertSet('saveFailed', true);
            expect($editor->errors()->all())->toBe([pscWords()]);
            // a save by itself after that writes nothing and says it no second time
            $editor->call('autosave')->assertSet('title', 'Tên đang gõ');
            expect(count($editor->errors()->all()))->toBeLessThanOrEqual(1);
        });
        expect(pscStored())->toBe($before);
    })->with(['save', 'publish']);

    it('makes no new post there, and keeps the form', function (): void {
        $before = pscStored();
        pscIn(function (): void {
            Livewire::actingAs($this->member)->test(Editor::class, ['section' => 'posts'])
                ->set('categoryId', $this->news->id)->set('title', 'Bài mới')->call('save')
                ->assertHasErrors(['workflow' => pscWords()])->assertSet('title', 'Bài mới')->assertSet('ulid', null);
        });
        expect(pscStored())->toBe($before);
        pscIn(function (): void {
            Livewire::actingAs($this->member)->test(Editor::class, ['section' => 'services'])
                ->set('categoryId', $this->services->id)->set('title', 'Dịch vụ mới')->call('save')->assertHasNoErrors();
        });
    });

    it('still takes a post off the website or changes its end time, without writing what is typed', function (): void {
        $live = pscPost($this->news, 'published');
        pscIn(function () use ($live): void {
            $time = now()->addMonth()->format('Y-m-d\TH:i');
            $editor = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $live->ulid])
                ->set('expiresAt', $time)->call('save')->assertHasNoErrors();
            expect($live->fresh()->expires_at)->not->toBeNull();
            $editor->set('title', 'Tên đang gõ')->set('statusTo', 'archived')->call('save')
                ->assertHasErrors(['workflow' => pscWords()])->assertSet('title', 'Tên đang gõ')->assertSet('status', 'archived');
            expect($live->fresh()->status)->toBe('archived')
                ->and($live->fresh()->translationFor('vi')?->title)->toBe('Bài đã có');
        });
    });

    it('spends no AI words on a post it cannot save', function (): void {
        resetAiLedger();
        config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
        TextTranslationAgent::fake(static fn (string $prompt): array => ['translations' => array_map(static fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))]);
        $draft = pscPost($this->news);
        pscIn(function (): void {
            SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
            SiteFeature::query()->create(['feature_key' => 'ai.words_monthly', 'value' => 1000]);
        });
        $before = pscStored();
        pscIn(function () use ($draft): void {
            $open = fn () => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $draft->ulid]);
            $open()->call('aiTranslate', 'en')->assertDispatched('bs-toast', text: pscWords());
            foreach ([['aiTranslatePlan', ['en']], ['aiTranslatePart', 'en']] as [$call, $with]) {
                expect($open()->call($call, $with)->effects['returns'][0] ?? null)->toMatchArray(['ok' => false, 'message' => pscWords()], $call);
            }
        });
        TextTranslationAgent::assertNeverPrompted();
        expect(pscStored())->toBe($before);
    });

    it('asks no Google title of the AI for a post it cannot save, stored or not', function (): void {
        resetAiLedger();
        config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
        SeoPairAgent::fake(fn (): array => ['title' => 'Tiêu đề AI', 'description' => 'Mô tả AI']);
        $draft = pscPost($this->news);
        pscIn(function () use ($draft): void {
            SiteFeature::query()->create(['feature_key' => 'ai.words_monthly', 'value' => 1000]);
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $draft->ulid])
                ->set('excerpt', 'Tóm tắt đủ dài để gợi ý')->call('suggestSeo')->assertDispatched('bs-toast', text: pscWords())->assertSet('seoProposal', null);
            Livewire::actingAs($this->member)->test(Editor::class, ['section' => 'posts'])
                ->set('categoryId', $this->news->id)->set('title', 'Bài mới')->set('excerpt', 'Tóm tắt đủ dài để gợi ý')
                ->call('suggestSeo')->assertDispatched('bs-toast', text: pscWords())->assertSet('seoProposal', null);
        });
        SeoPairAgent::assertNeverPrompted();
    });

    it('refuses the writing panel its suggestion for Google, asked for or used, with the plan\'s words and no charge', function (): void {
        resetAiLedger();
        config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'tenancy.writes_by_plan' => false]);
        $asked = 0;
        SeoPairAgent::fake(function () use (&$asked): array {
            $asked++;

            return ['title' => 'Chọn thép làm nhà xưởng đúng tải trọng', 'description' => 'Cách chọn thép cho nhà xưởng: đọc tải trọng, so các loại thép hình và tính chi phí trước khi đặt hàng.'];
        });
        $used = fn (): int => (int) DB::connection('pgsql_admin')->table('ai_usage_events')->sum('units_charged');
        $draft = pscPost($this->news);

        // asked for while the plan gave the section
        $form = pscIn(function () use ($draft) {
            SiteFeature::query()->create(['feature_key' => 'ai.words_monthly', 'value' => 1000]);

            return Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $draft->ulid])
                ->set('bodyHtml', '<p>Chọn thép theo tải trọng, khẩu độ và cách liên kết của nhà xưởng.</p>')->call('suggestSeoInWriter', null)->assertReturned(['ok' => true, 'said' => '']);
        });
        $charged = $used();
        $pair = $form->get('seoProposal');
        expect($asked)->toBe(1)->and($charged)->toBeGreaterThan(0);

        config(['tenancy.writes_by_plan' => true]);
        $refused = ['ok' => false, 'said' => pscWords()];
        pscIn(fn () => $form->call('acceptSeoInWriter', '')->assertReturned($refused)->assertSet('seoTitle', '')
            ->call('suggestSeoInWriter', md5($pair['title']."\n".$pair['description']))->assertReturned($refused)->assertSet('seoProposal', $pair));
        expect($asked)->toBe(1)->and($used())->toBe($charged);
    });

    it('writes no AI version, and charges none, when the plan stops giving the section while the AI answers', function (): void {
        resetAiLedger();
        config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key']);
        pscIn(function (): void {
            SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
            SiteFeature::query()->create(['feature_key' => 'ai.words_monthly', 'value' => 1000]);
            SiteFeature::query()->create(['feature_key' => 'sections.news', 'value' => true]);
        });
        $asked = 0;
        TextTranslationAgent::fake(function (string $prompt) use (&$asked): array {
            $asked++;
            SiteFeature::query()->where('feature_key', 'sections.news')->delete();
            app()->forgetInstance(PlanWrites::class);   // the write is asked of the plan as it stands then

            return ['translations' => array_map(static fn (string $text): string => 'EN: '.$text, json_decode($prompt, true))];
        });
        $draft = pscPost($this->news);
        $before = pscStored();
        pscIn(function () use ($draft): void {
            $said = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $draft->ulid])->call('aiTranslatePart', 'en')->effects['returns'][0] ?? null;
            expect($said)->toMatchArray(['ok' => false, 'message' => pscWords()]);
        });
        expect($asked)->toBe(1)->and(pscStored())->toBe($before);
    });
});

describe('the list', function (): void {
    it('says the plan\'s words on every row action that would write, and writes nothing', function (string $call, array $with, string $status): void {
        $post = pscPost($this->news, $status);
        $before = pscStored();
        pscIn(function () use ($post, $call, $with): void {
            Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])
                ->call($call, $post->ulid, ...array_map(static fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $with))
                ->assertDispatched('bs-toast', text: pscWords());
        });
        expect(pscStored())->toBe($before);
    })->with([
        'publish' => ['changeStatus', ['published'], 'draft'],
        'schedule' => ['scheduleEntry', [fn (): string => now()->addDays(2)->format('Y-m-d\TH:i')], 'draft'],
        'rename' => ['saveTitle', ['Tên mới'], 'draft'],
        'new link' => ['saveSlug', ['duong-dan-moi'], 'draft'],
        'rename live' => ['saveTitle', ['Tên mới'], 'published'],
        'copy' => ['duplicate', [], 'draft'],
    ]);

    it('brings nothing back from the Trash there, and still deletes for good', function (): void {
        $gone = pscPost($this->news);
        pscIn(fn () => $gone->delete());
        $this->travel(PlanWrites::UNDO_MINUTES + 1)->minutes();
        pscIn(function () use ($gone): void {
            $list = Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])
                ->call('restore', $gone->ulid)->assertDispatched('bs-toast', text: pscWords())
                ->set('selected', [$gone->ulid])->call('bulkRestore');
            $list->assertDispatched('bs-toast', fn (string $event, array $with): bool => str_starts_with($with['text'], __('entries.bulk_restored', ['count' => 0])) && substr_count($with['text'], pscWords()) === 1);
            expect($gone->fresh()->trashed())->toBeTrue();
            Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])->call('forceDelete', $gone->ulid);
            expect(Entry::withTrashed()->whereKey($gone->id)->exists())->toBeFalse();
        });
    });

    it('takes a slip back: a post moved to the Trash a moment ago returns to the closed section as it was', function (): void {
        $post = pscPost($this->news, 'published');
        pscIn(function () use ($post): void {
            $list = Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts']);
            $list->call('trash', $post->ulid)->assertSet('trashUndo', [$post->ulid])->call('undoTrash')
                ->assertSet('toastMsg', __('entries.undo_trash_done', ['count' => 1, 'noun' => __('entries.noun_post')]));
            expect(Entry::query()->whereKey($post->id)->value('status'))->toBe('published');

            // from the Trash too, once the message is gone
            $list->call('trash', $post->ulid)->call('restore', $post->ulid);
            expect(Entry::query()->whereKey($post->id)->value('status'))->toBe('published');
        });
    });

    it('undoes a late move to the Trash for the posts the plan takes back, and says how many with why the others stay', function (): void {
        $stays = pscPost($this->news);
        $back = pscPost($this->news);
        $last = pscPost($this->news);
        pscIn(function () use ($stays, $back, $last): void {
            $list = Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])
                ->call('trash', $stays->ulid)->call('trash', $back->ulid)->assertSet('trashUndo', [$stays->ulid, $back->ulid]);
            // one of them goes to a section the plan gives before «Hoàn tác»
            DB::table('entry_taxonomies')->where('entry_id', $back->id)->update(['taxonomy_id' => $this->services->id]);
            $done = __('entries.undo_trash_done', ['count' => 1, 'noun' => __('entries.noun_post')]);
            $this->travel(PlanWrites::UNDO_MINUTES + 1)->minutes();
            $list->call('undoTrash')->assertDispatched('bs-toast', text: $done.' · '.pscWords())->assertSet('trashUndo', null);
            expect(Entry::query()->whereKey([$stays->id, $back->id])->pluck('id')->all())->toBe([$back->id]);

            // nothing came back: only why
            $list->call('trash', $last->ulid);
            $this->travel(PlanWrites::UNDO_MINUTES + 1)->minutes();
            $list->call('undoTrash')->assertDispatched('bs-toast', text: pscWords());
        });
    });

    it('says why once for a bulk run, whatever the number of posts, and takes ticked posts off the website', function (): void {
        $drafts = [pscPost($this->news)->ulid, pscPost($this->news)->ulid];
        $live = pscPost($this->news, 'published');
        pscIn(function () use ($drafts, $live): void {
            foreach (['bulkPublish', 'bulkDuplicate'] as $run) {
                $list = Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])->set('selected', $drafts)->call($run);
                $list->assertDispatched('bs-toast', fn (string $event, array $with): bool => substr_count($with['text'], pscWords()) === 1);
            }
            expect(Entry::query()->where('status', 'draft')->count())->toBe(2);
            Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])->set('selected', [$live->ulid])->call('bulkUnpublish');
            expect($live->fresh()->status)->toBe('archived');
        });
    });
});

it('keeps the categories of the section as they are: none added, changed or taken in, and one may be deleted or moved out', function (): void {
    test()->actingAs($this->member);
    $inside = pscCategory('su-kien', $this->news);
    $spare = pscCategory('khac', $this->news);
    $outside = pscCategory('bao-tri', $this->services);
    $before = pscStored();
    $refused = function (Closure $run): ?string {
        try {
            pscIn(fn (): mixed => DB::transaction($run));
        } catch (TaxonomyChangeRejectedException $e) {
            return $e->reason;
        }

        return null;
    };
    $named = fn (string $name): TaxonomyData => new TaxonomyData(names: ['vi' => $name]);

    expect($refused(fn () => app(CreateTaxonomy::class)->handle('post_cat', $this->news, $named('Mới'))))->toBe('section_read_only')
        ->and($refused(fn () => app(UpdateTaxonomy::class)->handle($inside, $named('Tên khác'))))->toBe('section_read_only')
        ->and($refused(fn () => app(SetCategoryLayoutBlocks::class)->handle($inside, ['after_post' => 'none'])))->toBe('section_read_only')
        ->and($refused(fn () => app(MoveTaxonomy::class)->handle($outside, $this->news, 0, true)))->toBe('section_read_only')
        ->and($refused(fn () => app(DeleteTaxonomy::class)->handle($outside, CategoryItemsOnDelete::Reassign, $inside)))->toBe('section_read_only')
        ->and(pscStored())->toBe($before)
        ->and(__('categories.reason_section_read_only'))->not->toBe('categories.reason_section_read_only');

    expect($refused(fn () => app(MoveTaxonomy::class)->handle($inside, $this->services, 0, true)))->toBeNull()
        ->and($refused(fn () => app(DeleteTaxonomy::class)->handle($spare)))->toBeNull()
        ->and($refused(fn () => app(SetCategoryLayoutBlocks::class)->handle($outside, ['after_post' => 'none'])))->toBeNull()
        ->and($refused(fn () => app(CreateTaxonomy::class)->handle('post_cat', $this->services, $named('Mới'))))->toBeNull();

    // the same write goes through while the plans decide nothing
    config(['tenancy.writes_by_plan' => false]);
    expect($refused(fn () => app(CreateTaxonomy::class)->handle('post_cat', $this->news, $named('Mới nữa'))))->toBeNull();
});

it('counts no one as editing a post whose section the plan does not give: its form cannot be saved', function (): void {
    [$closed, $open] = [pscPost($this->news), pscPost($this->services)];
    pscIn(function () use ($closed, $open): void {
        $form = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $closed->ulid])->assertDontSeeHtml('data-edit-presence');
        Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $open->ulid])->assertSeeHtml('data-edit-presence');

        // another write since: the save is refused with the plan's words, never with the overwrite question
        $closed->translations()->update(['title' => 'Tên khác']);
        $form->call('savedByAnother')->assertReturned(null);
    });
});

it('lets a post of a closed section go to the Trash or off the website while a form left open on it still beats', function (): void {
    $other = pscMember();
    [$live, $draft, $open] = [pscPost($this->news, 'published'), pscPost($this->news), pscPost($this->services)];
    pscIn(function () use ($other, $live, $draft, $open): void {
        foreach ([$live, $draft, $open] as $post) {
            app(EditPresence::class)->touch(EditTargetKind::Entry, $post->id, $other);
        }
    });

    pscIn(fn () => Livewire::actingAs($this->member)->test(Index::class, ['section' => 'services'])->assertSeeHtml('data-guide="row-lock"')
        ->call('trash', $open->ulid));
    pscIn(fn () => Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])->assertDontSeeHtml('data-guide="row-lock"')
        ->call('changeStatus', $live->ulid, 'draft')->call('trash', $draft->ulid));

    $rows = DB::connection('pgsql_admin')->table('entries')->get(['id', 'status', 'deleted_at'])->keyBy('id');
    expect($rows[$open->id]->deleted_at)->toBeNull()
        ->and($rows[$live->id]->status)->toBe('draft')
        ->and($rows[$draft->id]->deleted_at)->not->toBeNull();
});

it('judges a post somebody has open by the section it is filed in, in a list of every post', function (): void {
    $other = pscMember();
    [$shut, $open] = [pscPost($this->news), pscPost($this->services)];
    pscIn(function () use ($other, $shut, $open): void {
        ContentSection::query()->create(['key' => 'moi-bai', 'label' => 'Mọi bài', 'entry_type' => 'post', 'taxonomy_id' => null, 'permission_prefix' => 'entries', 'sort_order' => 3]);
        foreach ([$shut, $open] as $post) {
            app(EditPresence::class)->touch(EditTargetKind::Entry, $post->id, $other);
        }
    });
    pscIn(fn () => Livewire::actingAs($this->member)->test(Index::class, ['section' => 'moi-bai'])
        ->assertViewHas('rowLock', fn (array $held): bool => array_keys($held) === [$open->ulid])
        ->tap(fn ($screen) => expect(substr_count($screen->html(), 'data-guide="row-lock"'))->toBe(1))
        ->call('trash', $open->ulid)->call('trash', $shut->ulid));

    $gone = DB::connection('pgsql_admin')->table('entries')->whereIn('id', [$shut->id, $open->id])->whereNotNull('deleted_at')->pluck('id')->all();
    expect($gone)->toBe([$shut->id]);
});

it('redraws a form in a closed section without reading the post or its categories again', function (): void {
    $post = pscPost($this->news);
    $form = pscIn(fn () => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $post->ulid])->assertSet('sectionShut', 'Tin tức'));
    $reads = fn (): array => pscIn(function () use ($form): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $form->refresh()->assertDontSeeHtml('data-edit-presence');
        DB::disableQueryLog();

        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'from "entries"') || str_contains($sql, '"entry_taxonomies"')));
    });
    $closed = $reads();
    config(['tenancy.writes_by_plan' => false]);   // no section is closed: nothing is asked of one

    expect($closed)->toBe($reads());
});

it('looks again whether the section is closed with a save that files the post anew', function (): void {
    $post = pscPost($this->news);
    $under = pscCategory('noi-bo', $this->news);
    $form = pscIn(fn () => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $post->ulid])->assertSet('sectionShut', 'Tin tức'));

    config(['tenancy.writes_by_plan' => false]);   // the plan gives the section again while the form is open
    pscIn(function () use ($form, $under): void {
        $form->set('categoryId', $under->id)->call('save')->assertHasNoErrors()
            ->assertSet('sectionShut', null)->assertSeeHtml('data-edit-presence');
    });
});

it('keeps the product categories as they are while the plan takes no products: none added, changed or moved, and one may be merged or deleted', function (): void {
    test()->actingAs(pscMember(['catalog.view', 'catalog.manage', 'taxonomies.manage']));
    [$one, $two, $three] = pscIn(fn (): array => array_map(function (string $slug): Taxonomy {
        $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => ucfirst($slug), 'slug' => $slug]);
        app(TaxonomyPaths::class)->refreshBranch($category->id);

        return $category->fresh();
    }, ['dao', 'mui', 'khoan']));
    $before = pscStored();
    $refused = function (Closure $run): ?string {
        try {
            pscIn(fn (): mixed => DB::transaction($run));
        } catch (TaxonomyChangeRejectedException $e) {
            return $e->reason;
        }

        return null;
    };
    $named = fn (string $name): TaxonomyData => new TaxonomyData(names: ['vi' => $name]);
    $writes = [
        fn () => app(CreateTaxonomy::class)->handle('product_cat', null, $named('Mới')),
        fn () => app(CreateTaxonomy::class)->handle('product_cat', $one, $named('Mới')),
        fn () => app(UpdateTaxonomy::class)->handle($one, $named('Tên khác')),
        fn () => app(MoveTaxonomy::class)->handle($one, null, 2, true),
        fn () => app(MoveTaxonomy::class)->handle($one, $two, 0, true),
    ];

    expect(array_map($refused, $writes))->toBe(array_fill(0, 5, 'products_read_only'))
        ->and(__('categories.reason_products_read_only'))->not->toBe('categories.reason_products_read_only')
        ->and(pscStored())->toBe($before)
        ->and(pscRefusal(fn () => app(SectionWrites::class)->guardCategory($one)))->toBe(__('catalog.err_plan_read_only'));

    expect($refused(fn () => app(MergeTaxonomy::class)->handle($three, $two, true)))->toBeNull()
        ->and($refused(fn () => app(DeleteTaxonomy::class)->handle($two)))->toBeNull();

    // the plan's sections say nothing about them, and the same writes go through with products in the plan
    config(['tenancy.writes_by_plan' => false]);
    expect($refused($writes[2]))->toBeNull()->and($refused($writes[0]))->toBeNull();
});

describe('the categories screen', function (): void {
    it('locks adding and changing in a closed section only, and keeps moving out, merging and deleting', function (): void {
        pscCategory('tin-con', $this->news);

        pscIn(function (): void {
            $open = fn (string $section) => Livewire::withQueryParams(['section' => $section])->actingAs($this->member)->test(CategoriesScreen::class);

            $open('posts')
                ->assertViewHas('closed', true)
                ->assertSeeHtml('data-read-only-strip')
                ->assertSee(__('categories.reason_section_read_only'))
                ->assertDontSeeHtml('x-on:click="visit(')   // their pages are off the website
                ->assertSeeHtml('openMv(')
                ->assertSeeHtml('openDel(');
            $open('services')
                ->assertViewHas('closed', false)
                ->assertSeeHtml('x-on:click="visit(')
                ->assertDontSeeHtml('data-read-only-strip')
                ->assertDontSee(__('categories.reason_section_read_only'));
        });

        // what the dialogs offer is what the server takes: nothing goes into the closed section, its own may be merged there
        $from = pscCategory('dich-vu-con', $this->services);
        $own = pscCategory('tin-khac', $this->news);
        pscIn(function () use ($from, $own): void {
            $ok = fn (string $section, string $call, Taxonomy $category, mixed ...$with): array => collect(Livewire::withQueryParams(['section' => $section])->actingAs($this->member)
                ->test(CategoriesScreen::class)->instance()->{$call}($section, $category->ulid, ...$with)[$call === 'moveTargets' ? 'groups' : 'targets'])
                ->mapWithKeys(fn (array $group): array => [$group['section'] => collect($group['options'])->reject(fn (array $o): bool => $o['current'] ?? false)->pluck('reason')->unique()->values()->all()])->all();
            $shut = ['section_read_only'];
            expect($ok('services', 'moveTargets', $from)['posts'])->toBe($shut)
                ->and($ok('posts', 'moveTargets', $own))->toMatchArray(['posts' => $shut, 'services' => [null]])
                ->and($ok('services', 'deletePreview', $from, 'lift', null, true))->toMatchArray(['posts' => $shut, 'services' => [null]])
                ->and($ok('posts', 'deletePreview', $own, 'lift', null, true))->toMatchArray(['posts' => [null], 'services' => [null]]);
        });

        // each place is judged by its nearest section, as the server does: a closed one kept under an open one stays closed
        $nested = pscCategory('du-an', $this->services);
        pscIn(fn () => ContentSection::query()->create(['key' => 'projects', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $nested->id, 'permission_prefix' => 'entries', 'sort_order' => 2]));
        $under = pscCategory('du-an-con', $nested);
        pscIn(function () use ($from, $nested, $under): void {
            $screen = Livewire::withQueryParams(['section' => 'services'])->actingAs($this->member)->test(CategoriesScreen::class)->instance();
            $why = fn (array $groups, Taxonomy $place): array => collect($groups)->flatMap(fn (array $group): array => $group['options'])
                ->where('key', $place->ulid)->pluck('reason')->unique()->values()->all();
            foreach ([$screen->moveTargets('services', $from->ulid)['groups'], $screen->deletePreview('services', $from->ulid, 'lift', null, true)['targets']] as $groups) {
                expect($why($groups, $nested))->toBe(['section_read_only'])
                    ->and($why($groups, $under))->toBe(['section_read_only']);
            }
        });
        expect(fn () => pscIn(fn () => app(MoveTaxonomy::class)->handle($from->fresh(), $under->fresh(), 0, true)))->toThrow(TaxonomyChangeRejectedException::class, 'section_read_only');

        // product categories: in the products' words, and with no other section to be moved to
        enableCatalog(1);   // the website has a shop, its plan no longer gives products
        $seller = pscMember(['catalog.view', 'catalog.manage', 'taxonomies.manage']);
        pscIn(function () use ($seller): void {
            [$category, $other] = array_map(function (string $slug): Taxonomy {
                $made = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
                $made->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => $slug]);
                app(TaxonomyPaths::class)->refreshBranch($made->id);

                return $made;
            }, ['do-ga', 'do-ga-khac']);
            $screen = Livewire::withQueryParams(['section' => 'catalog'])->actingAs($seller)->test(CategoriesScreen::class);
            $places = collect($screen->instance()->moveTargets('catalog', $category->ulid)['groups'])->flatMap(fn (array $group): array => $group['options'])->keyBy('key');
            expect($places[$other->ulid]['reason'])->toBe('products_read_only')
                ->and($places[$other->ulid]['message'])->toBe(__('categories.reason_products_read_only'));
            $screen
                ->assertViewHas('closed', true)
                ->assertSee(__('catalog.ro_title'))
                ->assertSee(__('categories.ui_ro_text_products'))
                ->assertSee(__('categories.reason_products_read_only'))
                ->assertSeeHtml('openDel(');
        });

        config(['tenancy.writes_by_plan' => false]);
        pscIn(fn () => Livewire::withQueryParams(['section' => 'posts'])->actingAs($this->member)->test(CategoriesScreen::class)
            ->assertViewHas('closed', false)
            ->assertDontSeeHtml('data-read-only-strip'));
    });
});

describe('the posts screens over a section the plan does not give', function (): void {
    it('list it read only, and leave an open section and the switch off as they were', function (): void {
        $live = pscPost($this->news, 'published');
        $draft = pscPost($this->news);
        pscPost($this->services);

        pscIn(function () use ($live, $draft): void {
            $open = fn (string $section) => Livewire::actingAs($this->member)->test(Index::class, ['section' => $section]);

            $open('posts')
                ->assertViewHas('closed', 'Tin tức')
                ->assertViewHas('canCreate', false)
                ->assertViewHas('rowCan', fn (array $rows): bool => collect($rows)->every(fn (array $can): bool => ! $can['duplicate'] && ! $can['send'] && $can['delete']))
                ->assertSee(__('entries.ro_title', ['section' => 'Tin tức']))
                ->assertSeeHtml(route('admin.entries.edit', ['ulid' => $draft->ulid]))   // its name: the way to the read-only form
                ->assertDontSeeHtml('data-guide="row-edit"')
                ->assertDontSeeHtml('data-guide="add"')
                ->set('selected', [$live->ulid, $draft->ulid])
                ->assertViewHas('bulk', fn (array $bulk): bool => array_column($bulk, 'key') === ['unpublish', 'trash']);
            $open('services')
                ->assertViewHas('closed', fn (mixed $value): bool => $value === null)
                ->assertViewHas('canCreate', true)
                ->assertDontSeeHtml('data-read-only-strip');
        });

        config(['tenancy.writes_by_plan' => false]);
        pscIn(fn () => Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])
            ->assertViewHas('closed', fn (mixed $value): bool => $value === null)->assertViewHas('canCreate', true)->assertDontSeeHtml('data-read-only-strip'));
    });

    it('lead to the preview of a live post, not to its page the plan took off the website', function (): void {
        $live = pscPost($this->news, 'published');
        $shown = pscPost($this->services, 'published');
        pscIn(fn () => array_map(fn (Entry $post): string => app(RouteSync::class)->sync($post->fresh(), 'vi', 'bai-'.$post->id), [$live, $shown]));
        $list = fn (string $section) => pscIn(fn () => Livewire::actingAs($this->member)->test(Index::class, ['section' => $section]));
        $form = fn (Entry $post) => pscIn(fn () => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $post->ulid]));
        $preview = fn (Entry $post): string => route('admin.entries.preview', ['ulid' => $post->ulid]);

        $list('posts')->assertSeeHtml($preview($live));
        $list('services')->assertDontSeeHtml($preview($shown));
        $form($live)->assertViewHas('publicUrl', fn (mixed $value): bool => $value === null)->assertDontSee(__('entries.ed.pub_link'))->assertSeeHtml('data-opens="0"');
        $form($shown)->assertViewHas('publicUrl', fn (?string $url): bool => $url !== null)->assertSee(__('entries.ed.pub_link'))->assertSeeHtml('data-opens="1"');

        // a section that covers no category lists every post: each is judged by the section it is filed in
        pscIn(fn () => ContentSection::query()->create(['key' => 'moi-bai', 'label' => 'Mọi bài', 'entry_type' => 'post', 'taxonomy_id' => null, 'permission_prefix' => 'entries', 'sort_order' => 3]));
        $list('moi-bai')->assertViewHas('closed', fn (mixed $value): bool => $value === null)->assertSeeHtml($preview($live))->assertDontSeeHtml('href="/bai-'.$live->id.'"')
            ->assertDontSeeHtml($preview($shown))->assertSeeHtml('href="/bai-'.$shown->id.'"')
            ->assertViewHas('rowCan', fn (array $rows): bool => ! $rows[$live->ulid]['duplicate'] && $rows[$shown->ulid]['duplicate'])
            // quick edit and the status menu: on the open one alone; both may still go to the Trash
            ->tap(fn ($screen) => expect(substr_count($screen->html(), 'data-guide="row-title-qe"'))->toBe(1)
                ->and(substr_count($screen->html(), 'title="'.__('entries.status_menu_label').'"'))->toBe(1))
            ->assertViewHas('rowCan', fn (array $rows): bool => $rows[$live->ulid]['delete'] && $rows[$shown->ulid]['delete']);

        // a member who may only read the list has neither: the name is no link there, and one in an open section
        $this->member = pscMember(['entries.view']);
        $list('posts')->assertSee('Bài đã có')->assertDontSeeHtml('href="/bai-'.$live->id.'"')->assertDontSeeHtml($preview($live));
        foreach (['services', 'moi-bai'] as $section) {
            $list($section)->assertDontSeeHtml('href="/bai-'.$live->id.'"')->assertSeeHtml('href="/bai-'.$shown->id.'"');
        }
        $this->member = pscMember();

        config(['tenancy.writes_by_plan' => false]);
        $list('posts')->assertDontSeeHtml($preview($live));
        $form($live)->assertViewHas('publicUrl', fn (?string $url): bool => $url !== null);
    });

    it('open in the form to read, never in the builder', function (): void {
        $open = fn (Entry $post) => pscIn(fn () => Livewire::withQueryParams(['builder' => '1'])->actingAs($this->member)->test(Editor::class, ['ulid' => $post->ulid]));
        [$shut, $free] = [pscPost($this->news), pscPost($this->services)];
        pscIn(fn () => array_map(fn (Entry $post): bool => $post->translations()->firstOrFail()->update(['body' => ['blocks' => [['type' => 'hero', 'props' => ['title' => 'Chào mừng']]]]]), [$shut, $free]));

        // the browser opens whatever builder the page holds, so a closed section's page holds none
        $form = $open($shut)->assertSet('builderOpen', false)->assertSet('prose', false)->assertDontSeeHtml('data-pb-host');
        pscIn(fn () => $form->call('openBuilder')->assertReturned(null)->assertSet('builderOpen', false));
        $open($free)->assertSet('builderOpen', true)->assertSeeHtml('data-pb-host');
    });

    it('bring back from the Trash only what went there a moment ago', function (): void {
        $slip = pscPost($this->news);
        $old = pscPost($this->news);
        pscIn(function () use ($slip, $old): void {
            $slip->delete();
            $old->delete();
        });
        DB::connection('pgsql_admin')->table('entries')->where('id', $old->id)->update(['deleted_at' => now()->subHour()]);

        pscIn(function () use ($slip, $old): void {
            Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])
                ->call('setTab', 'trash')
                ->assertSeeHtml("restore('{$slip->ulid}')")
                ->assertDontSeeHtml("restore('{$old->ulid}')")
                ->set('selected', [$slip->ulid, $old->ulid])
                ->assertViewHas('bulk', fn (array $bulk): bool => $bulk[0]['key'] === 'restore' && $bulk[0]['ok'] === 1)
                ->assertViewHas('bulkSkip', fn (?string $skip): bool => str_contains((string) $skip, __('entries.ro_skip_late')))
                ->call('bulkRestore');
            expect(Entry::query()->whereKey($slip->id)->exists())->toBeTrue()
                ->and(Entry::onlyTrashed()->whereKey($old->id)->exists())->toBeTrue();
        });
    });

    it('open its post read only, and still take it off the website', function (): void {
        $live = pscPost($this->news, 'published');

        pscIn(function () use ($live): void {
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $live->ulid])
                ->assertViewHas('closed', 'Tin tức')
                ->assertViewHas('actions', fn (array $actions): bool => $actions['primary'] === null && $actions['secondary'] === null)
                ->assertSeeHtml('data-read-only-strip')
                ->assertSeeHtml('data-status-btn')
                ->assertViewHas('statusPanel', fn (array $panel): bool => array_column(array_filter($panel['options'], fn (array $option): bool => $option['why'] === ''), 'key') === ['published', 'archived'])
                ->call('takeOffline')
                ->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === __('entries.ro_toast_off'));
            expect($live->fresh()->status)->toBe('archived');
        });
    });

    it('still take it off when the plan gives the section again while the form is open, and write nothing the form read', function (): void {
        [$live, $flowed] = [pscPost($this->news, 'published'), pscPost($this->news, 'published')];
        $form = fn (Entry $post) => pscIn(fn () => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $post->ulid])->assertSeeHtml('takeOffline()'));
        [$first, $second] = [$form($live), $form($flowed)];

        config(['tenancy.writes_by_plan' => false]);
        pscIn(function () use ($live, $first): void {
            $live->translationFor('vi')->update(['title' => 'Tên đồng nghiệp vừa lưu']);
            // kept text put back into the read-only form is not written, and nothing untrue is said about it
            $first->set('title', 'Bản nháp cũ')->call('takeOffline')->assertHasNoErrors()->assertSet('status', 'archived')->assertSet('statusTo', '')->assertSet('stale', null);
            expect($live->fresh()->status)->toBe('archived')
                ->and($live->translationFor('vi')->fresh()->title)->toBe('Tên đồng nghiệp vừa lưu');
        });

        // an approval workflow switched on meanwhile: said, and no pick left waiting
        pscIn(fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true));
        pscIn(fn () => $second->call('takeOffline')->assertHasErrors('workflow')->assertSet('statusTo', ''));
        expect(pscIn(fn (): string => $flowed->fresh()->status))->toBe('published');
    });

    it('take nothing off the website by that way where the member or the section does not allow it', function (): void {
        $live = pscPost($this->news, 'published');
        $open = pscPost($this->services, 'published');
        $writer = pscMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.submit']);
        pscIn(fn () => SiteLocale::query()->firstOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]));

        pscIn(function () use ($live, $open, $writer): void {
            Livewire::actingAs($writer)->test(Editor::class, ['ulid' => $live->ulid])->call('takeOffline');
            Livewire::withQueryParams(['locale' => 'en'])->actingAs($this->member)->test(Editor::class, ['ulid' => $live->ulid])->call('takeOffline');
            Livewire::withQueryParams([])->actingAs($this->member)->test(Editor::class, ['ulid' => $open->ulid])->call('takeOffline');
            expect($live->fresh()->status)->toBe('published')->and($open->fresh()->status)->toBe('published');
        });

        // the right to publish taken away while the form is open: refused in words, and no pick is left waiting for a save
        $was = pscMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'catalog.view']);
        $form = pscIn(fn () => Livewire::actingAs($was)->test(Editor::class, ['ulid' => $live->ulid]));
        pscIn(fn () => $was->roles()->firstOrFail()->revokePermissionTo('entries.publish'));
        app(TeamContext::class)->forget();
        test()->actingAs($was->fresh());
        pscIn(fn () => $form->call('takeOffline')->assertHasErrors('statusTo')->assertSet('statusTo', ''));
        expect(pscIn(fn (): string => $live->fresh()->status))->toBe('published');
    });

    it('offer neither the AI nor an older version in the read-only form, and still show the languages', function (): void {
        $draft = pscPost($this->news);
        $open = pscPost($this->services);
        pscIn(function () use ($draft, $open): void {
            SiteLocale::query()->firstOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
            foreach ([$draft, $open] as $post) {
                foreach (['Bản một', 'Bản hai'] as $title) {
                    $post->translationFor('vi')->update(['title' => $title]);
                    app(RecordEntryRevision::class)->forLocale($post, $post->translationFor('vi')->fresh(), RevisionKind::Edit, $this->member);
                }
            }

            $closed = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $draft->ulid])->call('loadRevisions');
            expect($closed->get('aiBar'))->toBe([])->and($closed->get('langBar'))->toHaveCount(2);
            $closed->assertSeeHtml('viewRevision(')->assertDontSeeHtml('askRestore(');

            $free = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $open->ulid])->call('loadRevisions');
            expect($free->get('aiBar'))->not->toBe([]);
            $free->assertSeeHtml('askRestore(');
        });
    });

    it('cost no more queries for more posts', function (): void {
        $list = fn (): int => pscIn(fn (): int => countQueries(fn () => Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])));
        pscPost($this->news);
        $list();   // what a first run alone reads
        $one = $list();
        foreach (range(1, 5) as $n) {
            pscPost($this->news, $n % 2 === 0 ? 'published' : 'draft');
        }
        expect($list())->toBeLessThanOrEqual($one);
    });

    it('ask for no edit of a live post under an approval workflow', function (): void {
        pscIn(fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true));
        $live = pscPost($this->news, 'published', ['workflow_state' => 'published']);
        $form = fn () => pscIn(fn () => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $live->ulid]));

        $form()->assertViewHas('changeBand', fn (mixed $value): bool => $value === null)->assertDontSeeHtml('data-change-band');
        config(['tenancy.writes_by_plan' => false]);
        $form()->assertSeeHtml('data-change-band')->assertSee(__('entries.chg.sub_editing_wf', ['noun' => __('entries.chg.noun_post')]));
    });

    it('offer of a waiting change only reading, giving back and dropping it, and say why', function (): void {
        pscIn(fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true));
        $mine = pscHeld($this->news, $this->member, sent: false);
        $sent = pscHeld($this->news, $this->member);
        $band = fn (Entry $post): array => pscIn(fn (): array => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $post->ulid])->viewData('changeBand'));

        expect(array_column($band($mine)['acts'], 'do'))->toBe(['diff', 'discard'])
            ->and($band($mine)['sub'])->toStartWith(__('entries.chg.sub_old'))->not->toContain(__('entries.chg.btn_send'))
            ->and(array_column($band($sent)['acts'], 'do'))->toBe(['diff', 'return', 'discard']);

        $rows = fn () => pscIn(fn () => Livewire::actingAs($this->member)->test(ReviewChanges::class));
        $rows()->assertSee(pscWords())->assertSeeHtml('data-chg-view')->assertSeeHtml('data-chg-return')->assertDontSeeHtml('data-chg-approve');
        pscIn(fn () => Livewire::actingAs($this->member)->test(ReviewChanges::class)->call('openChange', $sent->ulid, 'view')
            ->assertSeeHtml('data-chg-dlg-return')->assertDontSeeHtml('data-chg-dlg-approve'));
        config(['tenancy.writes_by_plan' => false]);
        $rows()->assertDontSee(pscWords())->assertSeeHtml('data-chg-approve')->assertSeeHtml('data-chg-return');
        expect(array_column($band($sent)['acts'], 'do'))->toContain('apply');
    });

    it('ask before a post leaves the website, which this plan cannot undo, and only there', function (): void {
        $live = pscPost($this->news, 'published');
        $open = pscPost($this->services, 'published');
        $ask = LeaveWebsiteAsk::js('Tin tức', false);
        expect($ask)->toStartWith('$bsConfirm(')->and(__('entries.ro_off_text', ['section' => 'Tin tức']))->toContain('«Tin tức»');

        pscIn(function () use ($live, $open, $ask): void {
            Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])->assertSeeHtml(e($ask))->assertSeeHtml('title="'.e(__('entries.ro_open_title')).'"');
            Livewire::actingAs($this->member)->test(Index::class, ['section' => 'services'])->assertDontSee(__('entries.ro_off_title'))->assertDontSee(__('entries.ro_open_title'));
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $live->ulid])->assertSeeHtml('this.'.e($ask));
            Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $open->ulid])->assertDontSeeHtml('takeOffline()');
        });
    });

    it('ask it safely whatever the section is called', function (): void {
        $name = 'Tin "mới" <b>&\\ của \'mình\'';
        $js = LeaveWebsiteAsk::js($name, false);
        expect(preg_match("/^\\\$bsConfirm\\(JSON\\.parse\\('(.*)'\\)\\)$/s", $js, $in))->toBe(1)
            ->and($in[1])->not->toContain('<')->not->toContain('&')->not->toContain("'")->not->toContain('"')
            ->and(json_decode((string) json_decode('"'.$in[1].'"'), true)['text'])->toBe(__('entries.ro_off_text', ['section' => $name]));
    });

    it('ask once for the ticked posts, about those visitors see now', function (): void {
        $live = [pscPost($this->news, 'published'), pscPost($this->news, 'published')];
        $draft = pscPost($this->news);
        $unpublish = fn (array $bulk): ?array => collect($bulk)->firstWhere('key', 'unpublish');

        pscIn(function () use ($live, $draft, $unpublish): void {
            $list = Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])
                ->set('selected', [$live[0]->ulid, $live[1]->ulid, $draft->ulid]);
            expect(array_column($list->viewData('bulk'), 'key'))->toBe(['unpublish', 'trash'])
                ->and($unpublish($list->viewData('bulk')))->toMatchArray(['ok' => 2, 'confirm' => LeaveWebsiteAsk::ask('Tin tức', false, 2)]);
            $list->call('bulkUnpublish')
                ->assertDispatched('bs-toast', fn (string $event, array $params): bool => str_starts_with($params['text'], __('entries.ro_toast_off_bulk', ['count' => 2])));
            expect($live[0]->fresh()->status)->toBe('archived')->and($live[1]->fresh()->status)->toBe('archived')->and($draft->fresh()->status)->toBe('draft');
        });

        // one post: in the words of one; elsewhere the plan gives the section, so nothing is asked
        $one = pscPost($this->news, 'published');
        $open = pscPost($this->services, 'published');
        pscIn(function () use ($one, $open, $unpublish): void {
            $list = Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])->set('selected', [$one->ulid]);
            expect($unpublish($list->viewData('bulk'))['confirm']['title'])->toBe(__('entries.ro_off_title'));
            $list = Livewire::actingAs($this->member)->test(Index::class, ['section' => 'services'])->set('selected', [$open->ulid]);
            expect($unpublish($list->viewData('bulk'))['confirm'])->toBeNull();
        });
    });

    it('say it too where a workflow asks for the reason a live post comes down', function (): void {
        pscIn(fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true));
        $live = pscPost($this->news, 'published', ['workflow_state' => 'published']);
        $words = LeaveWebsiteAsk::text('Tin tức', false);
        $list = fn () => pscIn(fn () => Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts']));
        $form = fn () => pscIn(fn () => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $live->ulid]));

        $list()->assertSeeHtml('data-wf="retract" data-row="'.$live->ulid.'" data-note')->assertSeeHtml('data-off-warn')
            ->assertSeeHtml(e(substr((string) Js::from(['warn' => $words]), strlen("JSON.parse('{"), -strlen("}')"))))
            ->assertSeeHtml('data-wf="archive" data-row="'.$live->ulid.'" data-off')->assertSeeHtml(e(LeaveWebsiteAsk::js('Tin tức', false)));
        $form()->assertSee('— '.$words)->assertDontSee(__('admin.wfb.modal_retract'))->assertDontSee(__('admin.wfb.tip_offline'))->assertSeeHtml('data-off-ask');

        // a post not on the website offers no step here; ticked with a live one, the bar has only the steps off the website
        $waiting = pscPost($this->news, 'pending', ['workflow_state' => 'pending']);
        $draft = pscPost($this->news, 'draft', ['workflow_state' => 'draft']);
        $list()->assertDontSeeHtml('data-row="'.$waiting->ulid.'" data-note')
            ->assertViewHas('rowMoves', fn (array $moves): bool => $moves[$waiting->ulid] === [] && array_column($moves[$live->ulid], 'key') === ['retract', 'archive']);
        pscIn(function () use ($live, $waiting, $draft): void {
            $keys = fn (): array => array_column(Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])
                ->set('selected', [$live->ulid, $waiting->ulid, $draft->ulid])->viewData('bulk'), 'key');
            expect($keys())->toBe(['tr-archive', 'trash']);
            // a step back to the first stage that asks for no reason is one of them
            $back = Workflow::query()->firstOrFail()->transitions()->where('key', 'retract');
            $back->update(['requires_note' => false]);
            expect($keys())->toBe(['tr-retract', 'tr-archive', 'trash']);
            $back->update(['requires_note' => true]);
        });
        config(['tenancy.writes_by_plan' => false]);
        $list()->assertDontSee($words);
        $form()->assertDontSee($words)->assertSee(__('admin.wfb.modal_retract'))->assertDontSeeHtml('data-off-ask');
    });

    it('give a waiting change back by the step that leads to its writer, in a flow with two ways back', function (): void {
        pscIn(fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true));
        $sent = pscHeld($this->news, $this->member);
        $second = pscHeld($this->news, $this->member);
        pscIn(function (): void {
            $flow = Workflow::query()->firstOrFail();
            $flow->states()->create(['key' => 'recheck', 'label' => 'Xem lại', 'sort_order' => 9]);
            $back = $flow->transitions()->where('from_state', 'pending')->where('requires_note', true)->firstOrFail();
            $flow->transitions()->create(['key' => 'give_back', 'label' => 'Trả người viết', 'from_state' => 'pending', 'to_state' => $back->to_state, 'required_permission' => $back->required_permission, 'requires_note' => true]);
            $back->update(['to_state' => 'recheck']);
        });
        pscIn(fn () => Livewire::actingAs($this->member)->test(ReviewChanges::class)->call('openChange', $sent->ulid, 'return')
            ->assertHasNoErrors()->assertSet('moveKey', 'give_back'));
        pscIn(fn () => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $second->ulid])
            ->set('changeNote', 'Sai số liệu')->call('returnChange')->assertHasNoErrors());
        pscIn(fn () => expect(EntryDraft::query()->where('entry_id', $second->id)->firstOrFail()->workflow_state)->toBe('draft'));
    });

    it('open no form from a name in the Trash or for a member who may not edit it', function (): void {
        $gone = pscPost($this->news);
        $live = pscPost($this->news, 'published');
        $reader = pscMember(['entries.view', 'entries.create']);
        pscIn(function () use ($gone, $live, $reader): void {
            $gone->delete();
            Livewire::actingAs($this->member)->test(Index::class, ['section' => 'posts'])->set('tab', 'trash')
                ->assertDontSeeHtml(route('admin.entries.edit', ['ulid' => $gone->ulid]));
            Livewire::actingAs($reader)->test(Index::class, ['section' => 'posts'])
                ->assertDontSeeHtml(route('admin.entries.edit', ['ulid' => $live->ulid]))->assertDontSee(__('entries.ro_open_title'));
        });
    });

    it('read a post made of blocks out in full', function (): void {
        $long = trim(str_repeat('chữ dài ', 40)).' hết.';
        $words = app(EntryBodyLines::class)->words([
            ['type' => 'richtext_html', 'props' => ['html' => '<h2>Đầu</h2><p>Một &amp; hai</p>']],
            ['type' => 'richtext_html', 'props' => ['html' => '<p>'.$long.'</p>']],
        ]);
        expect($words)->toBe('Đầu Một & hai '.$long);
    });

    it('name on their button the screen it opens, in every language', function (string $locale): void {
        expect(__('admin.ro_strip.cta', locale: $locale))->toContain(__('admin.pu.title', locale: $locale));
    })->with(['vi', 'en', 'ja', 'zh']);

    it('lead to a higher plan only while the platform invites to one', function (): void {
        $list = fn (?User $as = null) => pscIn(fn () => Livewire::actingAs($as ?? $this->member)->test(Index::class, ['section' => 'posts']));
        $live = pscPost($this->news, 'published');
        $form = fn (?User $as = null) => pscIn(fn () => Livewire::actingAs($as ?? $this->member)->test(Editor::class, ['ulid' => $live->ulid]));
        $tree = fn (?User $as = null) => pscIn(fn () => Livewire::withQueryParams(['section' => 'posts'])->actingAs($as ?? $this->member)->test(CategoriesScreen::class));
        foreach ([$list, $form, $tree] as $screen) {
            $screen()->assertSeeHtml('data-read-only-strip')->assertDontSee(__('admin.ro_strip.cta'))->assertDontSee('âng gói');
        }
        expect(pscWords())->not->toContain('âng gói');   // a refusal says what the plan lacks, never an offer

        app(UpgradeInvitation::class)->set(true);
        // the offer, in words and as a button, is for who handles the payments; anyone else, the member who runs the settings too, reads whom to ask
        $keeper = pscMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'taxonomies.manage', 'settings.manage', 'billing.manage']);
        $settings = pscMember(['entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'taxonomies.manage', 'settings.manage']);
        foreach ([$list, $form, $tree] as $screen) {
            foreach ([$this->member, $settings] as $other) {
                $screen($other)->assertSeeHtml('data-read-only-strip')->assertDontSee(__('admin.ro_strip.cta'))->assertDontSeeHtml('#pu-plans')
                    ->assertSee(__('admin.plan_lock.ask'))->assertDontSee(__('entries.ro_text_up'))->assertDontSee(__('categories.ui_ro_text_up'));
            }
            $screen($keeper)->assertSee(__('admin.ro_strip.cta'))->assertSeeHtml('href="'.route('admin.settings.plan-usage').'#pu-plans"');
        }
        $list($keeper)->assertSee(__('entries.ro_text_up'))->assertSeeHtml(e(LeaveWebsiteAsk::js('Tin tức', true)));
        $form($keeper)->assertSee(__('entries.ro_text_up'))->assertSeeHtml('this.'.e(LeaveWebsiteAsk::js('Tin tức', true)));
        $tree($keeper)->assertSee(__('categories.ui_ro_text_up'))->assertSee(__('categories.reason_section_read_only_up'));
        Livewire::withQueryParams([]);
    });

    it('keep approving for publishing out of the inbox, and keep giving a post back', function (): void {
        pscIn(fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true));
        $post = pscPost($this->news, 'pending', ['workflow_state' => 'pending']);

        pscIn(function () use ($post): void {
            Livewire::actingAs($this->member)->test(ReviewInbox::class)->set('tab', 'queue')->call('open', $post->ulid)
                ->assertSeeHtml('data-inbox-read-only')
                ->assertSee(__('admin.inbox.ro_head'))
                ->assertDontSeeHtml('data-inbox-act="approve"')
                ->assertDontSeeHtml('data-inbox-missing')   // «Duyệt đăng vẫn được…» is not true here
                ->assertSeeHtml('data-inbox-act="reject"')
                ->call('togglePick', $post->ulid)
                ->assertViewHas('bulk', fn (array $bulk): bool => $bulk['ready'] === 0);
        });
    });
});

it('offers only a legal page at the plan\'s number of pages, and locks the add button once those are used too', function (): void {
    $page = pscIn(function (): Entry {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $page;
    });

    // the plan of website 1 names no number of pages, so the default holds: one
    pscIn(fn () => Livewire::actingAs($this->member)->test(Index::class)
        ->assertViewHas('pagesFull', 1)
        ->assertViewHas('closed', fn (mixed $value): bool => $value === null)
        ->assertSee(__('entries.ro_pages_title', ['max' => 1]))
        ->assertSee(__('entries.ro_legal_too'))
        ->assertSee(__('entries.ro_legal_add'))
        ->assertSeeHtml('kind=legal')
        ->assertDontSee(__('entries.err_pages_full', ['max' => 1, 'legal' => 10]))
        ->assertViewHas('rowCan', fn (array $rows): bool => $rows[$page->ulid]['child'] === null && ! $rows[$page->ulid]['duplicate'])
        ->set('selected', [$page->ulid])
        ->assertViewHas('bulk', fn (array $bulk): bool => ! in_array('duplicate', array_column($bulk, 'key'), true))
        ->assertSeeHtml(route('admin.entries.edit', ['ulid' => $page->ulid])));

    // the form opens on that kind, and only for a page
    pscIn(function (): void {
        Livewire::withQueryParams(['kind' => 'legal'])->actingAs($this->member)->test(Editor::class)->assertSet('pageKind', 'legal')->assertSet('pageKindLoaded', 'standard')
            ->set('title', 'Chính sách bảo mật')->call('save')->assertHasNoErrors();
        expect(Entry::query()->where('page_kind', 'legal')->count())->toBe(1);
        Livewire::withQueryParams(['kind' => 'home'])->actingAs($this->member)->test(Editor::class)->assertSet('pageKind', 'standard');
        Livewire::withQueryParams([]);
    });

    pscIn(function (): void {
        foreach (range(2, 10) as $n) {
            Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => [], 'page_kind' => 'legal']);
        }
        Livewire::actingAs($this->member)->test(Index::class)->assertViewHas('pagesFull', 1)
            ->assertSee(__('entries.err_pages_full', ['max' => 1, 'legal' => 10]))
            ->assertDontSee(__('entries.ro_legal_add'))->assertDontSee(__('entries.ro_legal_too'));
    });

    config(['tenancy.writes_by_plan' => false]);
    pscIn(fn () => Livewire::actingAs($this->member)->test(Index::class)
        ->assertViewHas('pagesFull', fn (mixed $value): bool => $value === null)->assertDontSeeHtml('data-read-only-strip')
        ->assertViewHas('rowCan', fn (array $rows): bool => $rows[$page->ulid]['duplicate'])
        ->set('selected', [$page->ulid])
        ->assertViewHas('bulk', fn (array $bulk): bool => in_array('duplicate', array_column($bulk, 'key'), true)));
});

it('does not offer text kept on the device back in a form that is only read', function (): void {
    [$shut, $free] = [pscPost($this->news), pscPost($this->services)];
    pscIn(function () use ($shut, $free): void {
        Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $free->ulid])->assertSet('sectionShut', null)->assertSeeHtml('data-entry-kept');
        $form = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $shut->ulid])->assertDontSeeHtml('data-entry-kept');
        expect($form->get('sectionShut'))->not->toBeNull();
    });

    // closed while the form was open: taking the newer version says the form is only read, not where to find the kept text
    config(['tenancy.writes_by_plan' => false]);
    $open = pscIn(fn () => Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $shut->ulid])->assertSet('sectionShut', null)->set('title', 'Tên đang gõ'));
    config(['tenancy.writes_by_plan' => true]);
    pscIn(fn () => $open->call('takeNewer')->assertDispatched('bs-toast', text: pscWords()));
});

it('says a post is gone, and writes nothing, when a colleague took it away as a step the read-only form still takes was made', function (string $act, string $how): void {
    if (in_array($act, ['step', 'change'], true)) {
        pscIn(fn () => app(InstantiateWorkflow::class)->handle('admin_approval', 'posts', active: true));
    }
    $post = match ($act) {
        'step' => pscPost($this->news, 'pending', ['workflow_state' => 'pending']),
        'change' => pscHeld($this->news, $this->member),
        default => pscPost($this->news, 'published'),
    };
    pscIn(function () use ($post, $act, $how): void {
        $form = Livewire::actingAs($this->member)->test(Editor::class, ['ulid' => $post->ulid]);
        match ($act) {
            'end time' => $form->set('expiresAt', now()->addMonth()->format('Y-m-d\TH:i')),
            'step' => $form->set('transitionNote', 'Thiếu ảnh'),
            'change' => $form->set('changeNote', 'Thiếu ảnh'),
            default => null,
        };
        $records = DB::table('audit_logs')->count();
        $met = false;
        // every read of the form has found the post; the step asks for its row now, for the first time
        DB::connection()->beforeExecuting(function (string $sql) use ($post, $how, &$met): void {
            if (! $met && preg_match('/\bfrom "?entries"?\s.*\bfor update\b/is', $sql) === 1) {
                $met = true;
                DB::connection('pgsql_admin')->transaction(function () use ($post, $how): void {
                    DB::connection('pgsql_admin')->statement("SET LOCAL lock_timeout = '3s'");   // fails instead of hanging should the step hold the row already
                    $row = DB::connection('pgsql_admin')->table('entries')->where('id', $post->id);
                    $how === 'trashed' ? $row->update(['deleted_at' => now()]) : $row->delete();
                });
            }
        });
        match ($act) {
            'status' => $form->call('takeOffline'),
            'end time' => $form->call('save'),
            'step' => $form->call('applyTransition', 'reject'),
            'change' => $form->call('returnChange'),
        };

        expect($met)->toBeTrue();
        $form->assertOk()->assertHasNoErrors()->assertDispatched('bs-toast', fn (string $name, array $params): bool => $params['text'] === __('admin.editor.gone'));
        expect(Entry::withTrashed()->whereKey($post->id)->value('status'))->toBe($how === 'trashed' ? 'published' : null)
            ->and(Entry::withTrashed()->whereKey($post->id)->whereNotNull('expires_at')->exists())->toBeFalse()
            ->and(DB::table('audit_logs')->count())->toBe($records);
    });
})->with([['status', 'trashed'], ['status', 'deleted'], ['end time', 'trashed'], ['end time', 'deleted'], ['step', 'deleted'], ['change', 'deleted']]);
