<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\MoveEntryToSection;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Data\EntryMoveResult;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Exceptions\EntryMoveRejectedException;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\PublishBlockedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Workflow\Actions\InstantiateWorkflow;
use App\Modules\Workflow\Models\WorkflowLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/*
 * «Chuyển sang mục khác…»: one post leaves its content section for another. Its categories become one
 * main category of the target (facet terms stay), every address it has in every language follows with
 * a 301 from the old one, and a target with an approval workflow gets it offline and sent for review.
 * Every check is judged on the locked post: the target is this website's, the post may move, the member
 * may change it where it is and file it where it goes; any refusal leaves everything as it was.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test), Vietnamese default
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    DB::connection('pgsql_admin')->table('site_locales')->insert(
        ['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    );
});

/** A post category of the current website, named in Vietnamese and English (slugs `$slug` and `$slug-en`). */
function mtsCategory(string $slug, ?Taxonomy $parent = null): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'parent_id' => $parent?->id]);
    $category->translations()->create(['locale' => 'vi', 'name' => Str::headline($slug), 'slug' => $slug]);
    $category->translations()->create(['locale' => 'en', 'name' => Str::headline($slug).' EN', 'slug' => $slug.'-en']);
    app(TaxonomyPaths::class)->refreshBranch($category->id);

    return $category->fresh() ?? $category;
}

/** A post section `$key` of the current website built on a new category; its posts under their category when $pinned. */
function mtsSection(string $key, bool $pinned = true, int $order = 1): Taxonomy
{
    $root = mtsCategory($key);
    ContentSection::query()->create([
        'key' => $key, 'label' => Str::headline($key), 'entry_type' => 'post', 'taxonomy_id' => $root->id,
        'permission_prefix' => 'entries', 'sort_order' => $order,
    ]);
    if ($pinned) {
        SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => $key, 'value' => ['pattern' => 'category']]);
    }

    return $root;
}

/** A member of the current website holding exactly $rights. */
function mtsMember(string ...$rights): User
{
    $user = User::factory()->create();
    grantRole($user, 'mts-'.substr(md5(implode(',', $rights)), 0, 10), $rights);

    return $user->fresh() ?? $user;
}

function mtsPublisher(): User
{
    return mtsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit');
}

/**
 * A draft post of the current website filed under $categories (the first the main one), written in $locales.
 *
 * @param  list<Taxonomy>  $categories
 * @param  list<string>  $locales
 */
function mtsPost(array $categories, ?User $author = null, array $locales = ['vi']): Entry
{
    $post = Entry::query()->create(['type' => 'post', 'status' => 'draft', 'author_id' => $author?->id, 'meta' => []]);
    $slug = 'bai-'.Str::lower(Str::random(6));
    foreach ($locales as $locale) {
        $post->translations()->create(['locale' => $locale, 'title' => 'Bài '.$slug.' '.$locale, 'slug' => $locale === 'vi' ? $slug : $slug.'-'.$locale,
            'status' => 'draft', 'body' => ['blocks' => []]]);
    }
    $post->assignCategories(array_map(static fn (Taxonomy $category): int => $category->id, $categories));

    return $post->fresh() ?? $post;
}

/** @param  list<string>  $locales */
function mtsPublish(Entry $post, User $publisher, array $locales = ['vi']): Entry
{
    foreach ($locales as $locale) {
        app(PublishEntry::class)->handle($post->fresh() ?? $post, $locale, $publisher);
    }

    return $post->fresh() ?? $post;
}

function mtsMove(Entry $post, string $section, Taxonomy $category, User $actor, string $locale = 'vi'): EntryMoveResult
{
    return app(MoveEntryToSection::class)->handle(Entry::withTrashed()->findOrFail($post->id), $section, $category, $actor, $locale);
}

/** The reason key of a refused move, or null when it went through. */
function mtsRefusal(Closure $move): ?string
{
    try {
        $move();
    } catch (EntryMoveRejectedException $refused) {
        return $refused->reason;
    }

    return null;
}

/** @return array<string, string> the post's languages, each with its own status */
function mtsLanguages(Entry $post): array
{
    return $post->translations()->orderBy('locale')->pluck('status', 'locale')->all();
}

/** @return list<int> the post's categories, the main one first (facet terms left out) */
function mtsCategories(Entry $post): array
{
    return array_map('intval', DB::table('entry_taxonomies')->where('entry_id', $post->id)
        ->where('position', '<', Entry::FACET_POSITION_BASE)->orderBy('position')->pluck('taxonomy_id')->all());
}

/** @return array<string, mixed> everything a move writes, read in the current website */
function mtsState(Entry $post): array
{
    $row = Entry::withTrashed()->findOrFail($post->id);

    return [
        'pivot' => DB::table('entry_taxonomies')->where('entry_id', $post->id)->orderBy('position')->get(['taxonomy_id', 'position'])->map(fn ($r): array => (array) $r)->all(),
        'routes' => SiteRoute::query()->where('entry_id', $post->id)->orderBy('locale')->pluck('path', 'locale')->all(),
        'redirects' => Redirect::query()->withTrashed()->orderBy('id')->get(['from_path', 'to_path'])->toArray(),
        'status' => $row->status,
        'workflow_state' => $row->workflow_state,
        'published_at' => $row->published_at?->toIso8601String(),
        'scheduled_by' => $row->scheduled_by,
        'log' => WorkflowLog::query()->where('entry_id', $post->id)->count(),
    ];
}

it('moves a live post in two languages from a flat section to one under its category: one main category, every address moved with its 301, facets kept', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc', pinned: false));
        $projects = mtsSection('du-an', order: 2);
        $factories = mtsCategory('nha-may', $projects);
        $publisher = mtsPublisher();
        $post = mtsPublish(mtsPost([$news], $publisher, ['vi', 'en']), $publisher, ['vi', 'en']);
        $facet = Taxonomy::query()->create(['vocabulary' => 'sector', 'position' => 0]);
        $post->taxonomies()->attach($facet->id, ['position' => Entry::FACET_POSITION_BASE, 'site_id' => 1]);
        $before = SiteRoute::query()->where('entry_id', $post->id)->pluck('path', 'locale')->all();
        $slugs = $post->translations()->pluck('slug', 'locale')->all();

        $moved = mtsMove($post, 'du-an', $factories, $publisher);

        $after = SiteRoute::query()->where('entry_id', $post->id)->pluck('path', 'locale')->all();
        expect($moved)->toMatchArray(['section' => 'du-an', 'categoryId' => $factories->id, 'status' => 'published', 'routesMoved' => 2, 'submitted' => false])
            ->and(mtsCategories($post))->toBe([$factories->id])
            ->and(DB::table('entry_taxonomies')->where('entry_id', $post->id)->where('taxonomy_id', $facet->id)->value('position'))->toBe(Entry::FACET_POSITION_BASE)
            ->and($before)->toBe(['vi' => '/'.$slugs['vi'], 'en' => '/'.$slugs['en']])
            ->and($after['vi'])->toBe('/nha-may/'.$slugs['vi'])
            ->and($after['en'])->not->toBe($before['en'])->toEndWith('/'.$slugs['en']);
        foreach (['vi', 'en'] as $locale) {
            expect(Redirect::query()->where('locale', $locale)->where('from_path', $before[$locale])->value('to_path'))->toBe($after[$locale]);
        }
        expect(Redirect::query()->count())->toBe(2)
            ->and(AuditLog::query()->where('action', 'cms.entry.section_moved')->where('auditable_id', $post->id)->first()?->meta)
            ->toMatchArray(['from_section' => 'tin-tuc', 'to_section' => 'du-an', 'category' => $factories->id, 'routes_moved' => 2, 'submitted' => false]);
    });
});

it('moves a post between two flat sections without claiming an address change', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('thong-bao', mtsSection('tin-tuc', pinned: false));
        $services = mtsSection('dich-vu', pinned: false, order: 2);
        $publisher = mtsPublisher();
        $post = mtsPublish(mtsPost([$news], $publisher), $publisher);
        $path = SiteRoute::query()->where('entry_id', $post->id)->value('path');

        $moved = mtsMove($post, 'dich-vu', $services, $publisher);

        expect($moved->routesMoved)->toBe(0)
            ->and(mtsCategories($post))->toBe([$services->id])
            ->and(SiteRoute::query()->where('entry_id', $post->id)->value('path'))->toBe($path)
            ->and(Redirect::query()->count())->toBe(0);
    });
});

it('takes a live post into a section with an approval workflow offline and sends it for review; its old address 301s, the new one waits for the approval', function (): void {
    [$post, $approver, $oldPath, $newPath] = app(Tenancy::class)->enter(1, function (): array {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $approver = mtsMember('entries.view', 'entries.review', 'entries.approve');
        $post = mtsPublish(mtsPost([$news], $publisher), $publisher);
        $slug = $post->translations()->value('slug');

        $moved = mtsMove($post, 'tuyen-dung', $jobs, $publisher);

        $row = Entry::query()->findOrFail($post->id);
        expect($moved)->toMatchArray(['status' => 'pending', 'submitted' => true, 'routesMoved' => 1])
            ->and($row->status)->toBe('pending')
            ->and($row->workflow_state)->toBe('pending')
            ->and($row->translations()->value('status'))->toBe('pending')
            ->and(WorkflowLog::query()->where('entry_id', $post->id)->pluck('transition_key')->all())->toBe(['submit'])
            ->and(mtsCategories($post))->toBe([$jobs->id]);

        return [$post, $approver, '/su-kien/'.$slug, '/ky-thuat/'.$slug];
    });

    expect(app(Tenancy::class)->enter(1, fn () => SiteRoute::query()->where('entry_id', $post->id)->value('path')))->toBe($newPath);
    expect($this->get('http://a.test'.$oldPath)->assertStatus(301)->headers->get('Location'))->toEndWith($newPath);
    $this->get('http://a.test'.$newPath)->assertNotFound();

    app(Tenancy::class)->enter(1, fn () => app(ApplyEntryWorkflowTransition::class)->handle(Entry::query()->findOrFail($post->id), 'vi', $approver, 'approve'));

    app(Tenancy::class)->enter(1, function () use ($post, $newPath): void {
        expect(Entry::query()->findOrFail($post->id)->status)->toBe('published')
            ->and(SiteRoute::query()->where('entry_id', $post->id)->value('path'))->toBe($newPath);
    });
});

it('takes everything back when the live post it would send for review still holds an error of the check before publishing', function (): void {
    config(['cms.publish_check.enforce' => true]);
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $post = mtsPublish(mtsPost([$news], $publisher), $publisher);
        $post->translations()->update(['body' => json_encode(['blocks' => [['type' => 'cta', 'props' => ['heading' => 'MST [Mã số doanh nghiệp]']]]])]);

        expect(fn () => mtsMove($post, 'tuyen-dung', $jobs, $publisher))->toThrow(PublishBlockedException::class);

        $row = Entry::query()->findOrFail($post->id);
        expect($row->status)->toBe('published')
            ->and($row->workflow_state)->toBeNull()
            ->and(mtsCategories($post))->toBe([$news->id]);
    });
});

it('refuses a member who may not send for review into a section with an approval workflow, nothing changed', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $noSend = mtsMember('entries.view', 'entries.edit.any', 'entries.publish');
        $post = mtsPublish(mtsPost([$news], $publisher), $publisher);
        $before = mtsState($post);

        expect(mtsRefusal(fn () => mtsMove($post, 'tuyen-dung', $jobs, $noSend)))->toBe('target_forbidden')
            ->and(mtsState($post))->toBe($before);
    });
});

it('sends for review by the first send move the member\'s role holds, even when an earlier one is not theirs', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        // the bundled send move needs entries.submit; a later one into the same stage needs entries.review
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true)->transitions()->create([
            'key' => 'to_editor', 'label' => 'Gửi biên tập', 'from_state' => 'draft', 'to_state' => 'pending', 'required_permission' => 'entries.review',
        ]);
        $publisher = mtsPublisher();
        $editor = mtsMember('entries.view', 'entries.edit.any', 'entries.publish', 'entries.review');
        $post = mtsPublish(mtsPost([$news], $publisher), $publisher);

        $moved = mtsMove($post, 'tuyen-dung', $jobs, $editor);

        expect($moved)->toMatchArray(['status' => 'pending', 'submitted' => true])
            ->and(Entry::query()->findOrFail($post->id)->workflow_state)->toBe('pending')
            ->and(WorkflowLog::query()->where('entry_id', $post->id)->pluck('transition_key')->all())->toBe(['to_editor'])
            ->and(mtsCategories($post))->toBe([$jobs->id]);
    });
});

it('keeps a member limited to some categories inside them: the target category and every category the post leaves', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $newsRoot = mtsSection('tin-tuc');
        $events = mtsCategory('su-kien', $newsRoot);
        $notices = mtsCategory('thong-bao', $newsRoot);
        $projects = mtsSection('du-an', order: 2);
        $factories = mtsCategory('nha-may', $projects);
        $member = mtsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit');
        foreach ([$events] as $inside) {
            MemberCategoryScope::query()->create(['user_id' => $member->id, 'taxonomy_id' => $inside->id]);
        }
        app(CategoryScopes::class)->forget();
        $post = mtsPost([$events], $member);
        $before = mtsState($post);
        $refusal = app(CategoryScopes::class)->refusal($member);

        expect(fn () => mtsMove($post, 'du-an', $factories, $member))->toThrow(AuthorizationException::class, $refusal)
            ->and(mtsState($post))->toBe($before);

        // inside the target now, but the post also carries a category outside the member's limits
        MemberCategoryScope::query()->create(['user_id' => $member->id, 'taxonomy_id' => $factories->id]);
        app(CategoryScopes::class)->forget();
        $both = mtsPost([$events, $notices], $member);
        $kept = mtsState($both);
        $refusal = app(CategoryScopes::class)->refusal($member);

        expect(fn () => mtsMove($both, 'du-an', $factories, $member))->toThrow(AuthorizationException::class, $refusal)
            ->and(mtsState($both))->toBe($kept)
            ->and(mtsMove($post, 'du-an', $factories, $member)->categoryId)->toBe($factories->id);
    });
});

it('needs the right to edit the post where it is, and to publish while it is live', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $projects = mtsSection('du-an', order: 2);
        $publisher = mtsPublisher();
        $ownOnly = mtsMember('entries.view', 'entries.edit.own', 'entries.publish');
        $writer = mtsMember('entries.view', 'entries.edit.any', 'entries.submit');
        $colleagues = mtsPost([$news], $publisher);
        $live = mtsPublish(mtsPost([$news], $publisher), $publisher);
        $before = [mtsState($colleagues), mtsState($live)];

        expect(fn () => mtsMove($colleagues, 'du-an', $projects, $ownOnly))->toThrow(AuthorizationException::class, __('entries.move.err_forbidden'))
            ->and(fn () => mtsMove($live, 'du-an', $projects, $writer))->toThrow(AuthorizationException::class, __('entries.move.err_forbidden'))
            ->and([mtsState($colleagues), mtsState($live)])->toBe($before)
            // a draft needs no publish right
            ->and(mtsMove($colleagues, 'du-an', $projects, $writer)->categoryId)->toBe($projects->id);
    });
});

it('refuses a post whose section runs an approval workflow, one approved for later, one in the Trash and one with an open pending change', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $governed = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        $projects = mtsSection('du-an', order: 3);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();

        $fromGoverned = mtsPost([$governed], $publisher);
        $later = mtsPost([$news], $publisher);
        $later->forceFill(['status' => 'scheduled', 'published_at' => now()->addDay(), 'scheduled_by' => $publisher->id])->save();
        $trashed = mtsPost([$news], $publisher);
        $trashed->delete();
        $changed = mtsPublish(mtsPost([$news], $publisher), $publisher);
        EntryDraft::query()->create(['entry_id' => $changed->id, 'content' => ['v' => 1, 'locales' => ['vi' => ['title' => 'Bản sửa']]]]);

        foreach (['source_governed' => $fromGoverned, 'approved_later' => $later, 'trashed' => $trashed, 'change_open' => $changed] as $reason => $post) {
            $before = mtsState($post);
            expect(mtsRefusal(fn () => mtsMove($post, 'du-an', $projects, $publisher)))->toBe($reason)
                ->and(mtsState($post))->toBe($before);
        }
    });
});

it('names without moving the refusals the move makes whatever the target, and opens only the sections it takes the member\'s post into', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $newsRoot = mtsSection('tin-tuc');
        $news = mtsCategory('su-kien', $newsRoot);
        $notices = mtsCategory('thong-bao', $newsRoot);
        $governed = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        $projects = mtsSection('du-an', order: 3);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $ownOnly = mtsMember('entries.view', 'entries.edit.own', 'entries.publish');
        $noSend = mtsMember('entries.view', 'entries.edit.any', 'entries.publish');
        $limited = mtsMember('entries.view', 'entries.create', 'entries.edit.any', 'entries.publish', 'entries.submit');
        foreach ([$news, $projects] as $inside) {
            MemberCategoryScope::query()->create(['user_id' => $limited->id, 'taxonomy_id' => $inside->id]);
        }
        app(CategoryScopes::class)->forget();

        $fromGoverned = mtsPost([$governed], $publisher);
        $later = mtsPost([$news], $publisher);
        $later->forceFill(['status' => 'scheduled', 'published_at' => now()->addDay(), 'scheduled_by' => $publisher->id])->save();
        $trashed = mtsPost([$news], $publisher);
        $trashed->delete();
        $changed = mtsPublish(mtsPost([$news], $publisher), $publisher);
        EntryDraft::query()->create(['entry_id' => $changed->id, 'content' => ['v' => 1, 'locales' => ['vi' => ['title' => 'Bản sửa']]]]);
        $colleagues = mtsPost([$news], $publisher);
        $outside = mtsPost([$news, $notices], $publisher);
        $free = mtsPost([$news], $publisher);
        $move = app(MoveEntryToSection::class);

        foreach ([['source_governed', $fromGoverned, $publisher], ['approved_later', $later, $publisher], ['trashed', $trashed, $publisher],
            ['change_open', $changed, $publisher], ['forbidden', $colleagues, $ownOnly], ['outside_limits', $outside, $limited]] as [$reason, $post, $who]) {
            $before = mtsState($post);
            $refused = null;
            try {
                mtsMove($post, 'du-an', $projects, $who);
            } catch (EntryMoveRejectedException $e) {
                $refused = $e->reason;
            } catch (AuthorizationException $e) {
                $refused = $e->getMessage() === __('entries.move.err_forbidden') ? 'forbidden' : ($e->getMessage() === app(CategoryScopes::class)->refusal($who) ? 'outside_limits' : $e->getMessage());
            }
            expect($move->refusalFor(Entry::withTrashed()->findOrFail($post->id), $who))->toBe($reason)
                ->and($refused)->toBe($reason)
                ->and(mtsState($post))->toBe($before);
        }
        expect($move->refusalFor($free, $publisher))->toBeNull()
            ->and($move->refusalFor($free, $limited))->toBeNull()
            ->and($move->sectionsFor($free, $noSend, 'vi')['open'])->toContain('du-an')->not->toContain('tuyen-dung')
            ->and($move->sectionsFor($free, $publisher, 'vi')['open'])->toContain('tuyen-dung')
            ->and(mtsRefusal(fn () => mtsMove($free, 'tuyen-dung', $governed, $noSend)))->toBe('target_forbidden')
            ->and($move->sectionsFor($free, $publisher, 'vi')['open'])->not->toContain('khong-co')->not->toContain(LegalDocumentSection::KEY);
    });
});

it('refuses a live post into the «Văn bản» section without a document\'s facts, taking everything back, and moves one that has them', function (): void {
    DB::connection('pgsql_admin')->table('site_features')->upsert(
        [['site_id' => 1, 'feature_key' => LegalDocumentSection::FEATURE, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'feature_key'], ['value', 'updated_at'],
    );
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $decrees = mtsCategory('nghi-dinh', mtsSection(LegalDocumentSection::KEY, order: 2));
        $publisher = mtsPublisher();
        $bare = mtsPublish(mtsPost([$news], $publisher), $publisher);
        $before = mtsState($bare);

        expect(fn () => mtsMove($bare, LegalDocumentSection::KEY, $decrees, $publisher))->toThrow(IncompleteLegalDocumentException::class)
            ->and(mtsState($bare))->toBe($before);

        $document = mtsPublish(mtsPost([$news], $publisher), $publisher);
        $facts = new LegalDocumentDetail(['entry_id' => $document->id, 'doc_number' => '15/2026/NĐ-CP', 'issued_on' => '2026-03-01', 'issuer' => 'Chính phủ']);
        $facts->site_id = 1;
        $facts->save();

        expect(mtsMove($document, LegalDocumentSection::KEY, $decrees, $publisher)->status)->toBe('published')
            ->and(mtsCategories($document))->toBe([$decrees->id]);
    });
});

it('refuses the «Văn bản» section while the website does not have it, and a page', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $decrees = mtsCategory('nghi-dinh', mtsSection(LegalDocumentSection::KEY, order: 2));
        $projects = mtsSection('du-an', order: 3);
        $publisher = mtsPublisher();
        $post = mtsPost([$news], $publisher);
        $page = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'author_id' => $publisher->id, 'meta' => []]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'draft', 'body' => ['blocks' => []]]);

        expect(mtsRefusal(fn () => mtsMove($post, LegalDocumentSection::KEY, $decrees, $publisher)))->toBe('section_unavailable')
            ->and(mtsRefusal(fn () => mtsMove($page, 'du-an', $projects, $publisher)))->toBe('not_post')
            // the section it is in already, and a category of another section than the one named
            ->and(mtsRefusal(fn () => mtsMove($post, 'tin-tuc', $news, $publisher)))->toBe('section_unavailable')
            ->and(mtsRefusal(fn () => mtsMove($post, 'du-an', $news, $publisher)))->toBe('category_invalid')
            ->and(mtsCategories($post))->toBe([$news->id]);
    });
});

it('never reaches another website: its category, its section or its post, nothing written on either side', function (): void {
    $count = fn (int $site): array => app(Tenancy::class)->enter($site, fn (): array => [
        'pivot' => DB::table('entry_taxonomies')->count(),
        'routes' => SiteRoute::query()->count(),
        'redirects' => Redirect::query()->withTrashed()->count(),
        'logs' => WorkflowLog::query()->count(),
    ]);
    [$theirCategory, $theirPost] = app(Tenancy::class)->enter(2, function (): array {
        $category = mtsCategory('khach-b', mtsSection('chi-b'));
        $publisher = mtsPublisher();

        return [$category, mtsPublish(mtsPost([$category], $publisher), $publisher)];
    });
    [$post, $publisher] = app(Tenancy::class)->enter(1, function (): array {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        mtsSection('du-an', order: 2);
        $publisher = mtsPublisher();

        return [mtsPublish(mtsPost([$news], $publisher), $publisher), $publisher];
    });
    $before = [$count(1), $count(2)];

    app(Tenancy::class)->enter(1, function () use ($post, $publisher, $theirCategory, $theirPost): void {
        expect(mtsRefusal(fn () => mtsMove($post, 'du-an', $theirCategory, $publisher)))->toBe('category_invalid')
            ->and(mtsRefusal(fn () => mtsMove($post, 'chi-b', $theirCategory, $publisher)))->toBe('section_unavailable')
            ->and(fn () => app(MoveEntryToSection::class)->handle($theirPost, 'du-an', Taxonomy::query()->where('vocabulary', 'post_cat')->firstOrFail(), $publisher, 'vi'))
            ->toThrow(ModelNotFoundException::class);
    });

    expect([$count(1), $count(2)])->toBe($before);
});

it('refuses a move whose new address another item holds, taking everything back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $factories = mtsCategory('nha-may', mtsSection('du-an', order: 2));
        $publisher = mtsPublisher();
        $post = mtsPublish(mtsPost([$news], $publisher), $publisher);
        $slug = $post->translations()->value('slug');
        $holder = mtsPost([$factories], $publisher);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/nha-may/'.$slug, 'entry_id' => $holder->id]);
        $before = mtsState($post);

        expect(mtsRefusal(fn () => mtsMove($post, 'du-an', $factories, $publisher)))->toBe('path_taken')
            ->and(mtsState($post))->toBe($before);
    });
});

it('moves a live post within its query budget: a fixed number, and a fixed few more per language', function (): void {
    [$one, $two, $factories, $publisher] = app(Tenancy::class)->enter(1, function (): array {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $factories = mtsCategory('nha-may', mtsSection('du-an', order: 2));
        $publisher = mtsPublisher();

        return [
            mtsPublish(mtsPost([$news], $publisher), $publisher),
            mtsPublish(mtsPost([$news], $publisher, ['vi', 'en']), $publisher, ['vi', 'en']),
            $factories, $publisher,
        ];
    });
    $measure = function (Entry $post) use ($factories, $publisher): int {
        app()->forgetScopedInstances();   // nothing remembered from the set-up or the other move: a request of its own
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return app(Tenancy::class)->enter(1, function () use ($post, $factories, $publisher): int {
            $fresh = Entry::query()->findOrFail($post->id);

            return countQueries(fn () => app(MoveEntryToSection::class)->handle($fresh, 'du-an', $factories, $publisher, 'vi'));
        });
    };

    $inOne = $measure($one);
    $inTwo = $measure($two);

    // as measured: 42 queries in one language, 54 in two — a fixed 30 (the locked read, the checks, the
    // re-filing and its counts, the audit row) and 12 per language (its address, its 301, its category totals)
    [$fixed, $perLanguage] = [30, 12];
    expect($inOne)->toBeLessThanOrEqual($fixed + $perLanguage)
        ->and($inTwo)->toBeLessThanOrEqual($fixed + 2 * $perLanguage)
        ->and(app(Tenancy::class)->enter(1, fn (): array => [mtsCategories($one), mtsCategories($two)]))->toBe([[$factories->id], [$factories->id]]);
});

it('refuses into a section with an approval workflow a post with another language published, which its approval would put live unreviewed; nothing changed, not offered', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $both = mtsPublish(mtsPost([$news], $publisher, ['vi', 'en']), $publisher, ['vi', 'en']);
        // both published, then the post taken back to a draft: each language keeps its status
        $drafted = mtsPublish(mtsPost([$news], $publisher, ['vi', 'en']), $publisher, ['vi', 'en']);
        app(TransitionEntryStatus::class)->handle($drafted, EntryStatus::Draft, $publisher);
        $move = app(MoveEntryToSection::class);

        foreach ([$both, $drafted] as $post) {
            $before = [mtsState($post), mtsLanguages($post), mtsCategories($post)];
            expect(mtsLanguages($post))->toBe(['en' => 'published', 'vi' => 'published'])
                ->and(mtsRefusal(fn () => mtsMove($post, 'tuyen-dung', $jobs, $publisher)))->toBe('languages_live')
                ->and([mtsState($post), mtsLanguages($post), mtsCategories($post)])->toBe($before)
                ->and($move->sectionsFor($post, $publisher, 'vi'))->toBe(['open' => ['tin-tuc'], 'refused' => ['tuyen-dung'], 'refusal' => 'languages_live']);
        }
    });
});

it('refuses into a section with an approval workflow a post taken off the website, or in a retired status, while a language of it is still marked published; once each language is saved it moves and stays off', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        // Vietnamese published, then the post taken off the website: its Vietnamese version keeps its status
        $archived = mtsPublish(mtsPost([$news], $publisher, ['vi', 'en']), $publisher, ['vi']);
        app(TransitionEntryStatus::class)->handle($archived, EntryStatus::Archived, $publisher);
        // a row left in the retired status no screen sets any more
        $retired = mtsPublish(mtsPost([$news], $publisher, ['vi', 'en']), $publisher, ['vi']);
        $retired->forceFill(['status' => EntryStatus::Private->value])->save();
        $move = app(MoveEntryToSection::class);

        foreach ([$archived, $retired] as $post) {
            $before = [mtsState($post), mtsLanguages($post), mtsCategories($post)];
            expect(mtsLanguages($post))->toBe(['en' => 'draft', 'vi' => 'published'])
                ->and(mtsRefusal(fn () => mtsMove($post, 'tuyen-dung', $jobs, $publisher)))->toBe('languages_live')
                ->and([mtsState($post), mtsLanguages($post), mtsCategories($post)])->toBe($before)
                ->and($move->sectionsFor($post, $publisher, 'vi')['open'])->toBe(['tin-tuc'])
                ->and($move->sectionsFor($post, $publisher, 'en')['open'])->toBe(['tin-tuc']);
        }

        // the editor's save gives the language it saves the post's status (draft, waiting, published or taken off)
        $archived->translations()->where('locale', 'vi')->update(['status' => EntryStatus::Archived->value]);
        expect($move->sectionsFor($archived, $publisher, 'vi')['open'])->toBe(['tin-tuc', 'tuyen-dung'])
            ->and(mtsMove($archived, 'tuyen-dung', $jobs, $publisher))->toMatchArray(['status' => 'archived', 'submitted' => false])
            ->and(mtsLanguages($archived))->toBe(['en' => 'draft', 'vi' => 'archived'])
            ->and(WorkflowLog::query()->where('entry_id', $archived->id)->count())->toBe(0);
    });
});

it('sends the one language a post has published whichever language the move is made from, also once the post is back to a draft', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $live = mtsPublish(mtsPost([$news], $publisher, ['vi', 'en']), $publisher, ['vi']);
        // both published, then the post taken back to a draft and its Vietnamese text rewritten: English keeps its status
        $drafted = mtsPublish(mtsPost([$news], $publisher, ['vi', 'en']), $publisher, ['en']);
        app(TransitionEntryStatus::class)->handle($drafted, EntryStatus::Draft, $publisher);
        $drafted->translations()->where('locale', 'vi')->update(['status' => 'draft']);
        $move = app(MoveEntryToSection::class);

        expect($move->sectionsFor($live, $publisher, 'en')['open'])->toBe(['tin-tuc', 'tuyen-dung'])
            ->and(mtsMove($live, 'tuyen-dung', $jobs, $publisher, 'en'))->toMatchArray(['status' => 'pending', 'submitted' => true])
            ->and(mtsLanguages($live))->toBe(['en' => 'draft', 'vi' => 'pending'])
            ->and($move->sectionsFor($drafted, $publisher, 'vi')['open'])->toBe(['tin-tuc', 'tuyen-dung'])
            ->and(mtsMove($drafted, 'tuyen-dung', $jobs, $publisher, 'vi'))->toMatchArray(['status' => 'pending', 'submitted' => true])
            ->and(mtsLanguages($drafted))->toBe(['en' => 'pending', 'vi' => 'draft']);
    });
});

it('sends the default language along for review when its text was never on the website', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $post = mtsPost([$news], $publisher, ['vi', 'en']);

        expect(mtsMove($post, 'tuyen-dung', $jobs, $publisher, 'en'))->toMatchArray(['status' => 'pending', 'submitted' => true])
            ->and(mtsLanguages($post))->toBe(['en' => 'pending', 'vi' => 'pending']);
    });
});

it('refuses into a section with an approval workflow a post with another language waiting for approval, from either language; nothing changed, not offered', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $writer = mtsMember('entries.view', 'entries.edit.any', 'entries.submit');
        $post = mtsPost([$news], $publisher, ['vi', 'en']);
        // English sent for review by a member who may not publish, then Vietnamese published
        app(PublishEntry::class)->handle($post, 'en', $writer);
        $post = mtsPublish($post, $publisher, ['vi']);
        $move = app(MoveEntryToSection::class);
        $before = [mtsState($post), mtsLanguages($post), mtsCategories($post)];

        expect(mtsLanguages($post))->toBe(['en' => 'pending', 'vi' => 'published']);
        foreach (['vi', 'en'] as $locale) {
            expect(mtsRefusal(fn () => mtsMove($post, 'tuyen-dung', $jobs, $publisher, $locale)))->toBe('languages_live')
                ->and([mtsState($post), mtsLanguages($post), mtsCategories($post)])->toBe($before)
                ->and($move->sectionsFor($post, $publisher, $locale)['open'])->toBe(['tin-tuc']);
        }
    });
});

it('sends the one language a post has published into a section with an approval workflow; its approval leaves the language never published off the website', function (): void {
    [$post, $approver] = app(Tenancy::class)->enter(1, function (): array {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $post = mtsPublish(mtsPost([$news], $publisher, ['vi', 'en']), $publisher, ['vi']);

        expect(app(MoveEntryToSection::class)->sectionsFor($post, $publisher, 'vi')['open'])->toBe(['tin-tuc', 'tuyen-dung'])
            ->and(mtsMove($post, 'tuyen-dung', $jobs, $publisher))->toMatchArray(['status' => 'pending', 'submitted' => true])
            ->and(mtsLanguages($post))->toBe(['en' => 'draft', 'vi' => 'pending']);

        return [$post, mtsMember('entries.view', 'entries.review', 'entries.approve')];
    });

    app(Tenancy::class)->enter(1, fn () => app(ApplyEntryWorkflowTransition::class)->handle(Entry::query()->findOrFail($post->id), 'vi', $approver, 'approve'));

    [$vi, $en] = app(Tenancy::class)->enter(1, function () use ($post): array {
        expect(mtsLanguages($post))->toBe(['en' => 'draft', 'vi' => 'published'])
            ->and(SiteRoute::query()->where('entry_id', $post->id)->where('locale', 'en')->exists())->toBeFalse();
        $slugs = $post->translations()->pluck('slug', 'locale')->all();

        return ['/ky-thuat/'.$slugs['vi'], '/en/ky-thuat-en/'.$slugs['en']];
    });
    $this->get('http://a.test'.$vi)->assertOk();
    $this->get('http://a.test'.$en)->assertNotFound();
});

it('never takes a move to an end of the line for a send-for-review move: a member whose role holds only that one may not move into the section', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true)->transitions()->create([
            'key' => 'shelve', 'label' => 'Lưu trữ ngay', 'from_state' => 'draft', 'to_state' => 'archived', 'required_permission' => 'entries.review',
        ]);
        $publisher = mtsPublisher();
        $shelver = mtsMember('entries.view', 'entries.edit.any', 'entries.publish', 'entries.review');
        $post = mtsPost([$news], $publisher);
        $before = mtsState($post);

        expect(app(MoveEntryToSection::class)->sectionsFor($post, $shelver, 'vi'))->toBe(['open' => ['tin-tuc'], 'refused' => [], 'refusal' => null])
            ->and(mtsRefusal(fn () => mtsMove($post, 'tuyen-dung', $jobs, $shelver)))->toBe('target_forbidden')
            ->and(mtsState($post))->toBe($before);
    });
});

it('needs the publish right to take a waiting post into a section with an approval workflow, and not into one without', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        $projects = mtsSection('du-an', order: 3);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $writer = mtsMember('entries.view', 'entries.edit.any', 'entries.submit');
        $waiting = mtsPost([$news], $publisher);
        $waiting->forceFill(['status' => 'pending'])->save();
        $move = app(MoveEntryToSection::class);

        $before = mtsState($waiting);
        expect($move->refusalFor($waiting, $writer))->toBeNull()
            ->and($move->sectionsFor($waiting, $writer, 'vi'))->toBe(['open' => ['tin-tuc', 'du-an'], 'refused' => ['tuyen-dung'], 'refusal' => 'forbidden'])
            ->and(fn () => mtsMove($waiting, 'tuyen-dung', $jobs, $writer))->toThrow(AuthorizationException::class, __('entries.move.err_forbidden'))
            ->and(mtsState($waiting))->toBe($before)
            ->and($move->sectionsFor($waiting, $publisher, 'vi')['open'])->toBe(['tin-tuc', 'tuyen-dung', 'du-an'])
            ->and(mtsMove($waiting, 'du-an', $projects, $writer)->categoryId)->toBe($projects->id);
    });
});

it('keeps a scheduled post in its section for a member who may not publish it, whatever the section it would go to', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        $jobs = mtsCategory('ky-thuat', mtsSection('tuyen-dung', order: 2));
        $projects = mtsSection('du-an', order: 3);
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $writer = mtsMember('entries.view', 'entries.edit.any', 'entries.submit');
        $scheduled = mtsPost([$news], $publisher);
        $scheduled->forceFill(['status' => 'scheduled', 'published_at' => now()->addDay()])->save();
        $move = app(MoveEntryToSection::class);

        $before = mtsState($scheduled);
        expect($move->refusalFor($scheduled, $writer))->toBe('scheduled_later')
            ->and(mtsRefusal(fn () => mtsMove($scheduled, 'tuyen-dung', $jobs, $writer)))->toBe('scheduled_later')
            ->and(mtsRefusal(fn () => mtsMove($scheduled, 'du-an', $projects, $writer)))->toBe('scheduled_later')
            ->and(mtsState($scheduled))->toBe($before)
            ->and($move->sectionsFor($scheduled, $publisher, 'vi')['open'])->toBe(['tin-tuc', 'tuyen-dung', 'du-an'])
            ->and(mtsMove($scheduled, 'du-an', $projects, $publisher)->categoryId)->toBe($projects->id)
            ->and($scheduled->fresh()?->status)->toBe('scheduled');
    });
});

it('reads the website\'s sections once for the sections a post may go to, however many there are', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $news = mtsCategory('su-kien', mtsSection('tin-tuc'));
        foreach (['du-an', 'dich-vu', 'tuyen-dung'] as $i => $key) {
            mtsSection($key, order: $i + 2);
        }
        app(InstantiateWorkflow::class)->handle('admin_approval', 'tuyen-dung', active: true);
        $publisher = mtsPublisher();
        $post = mtsPost([$news], $publisher);
        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            $reads += (int) str_contains($query->sql, 'from "content_sections"');
        });

        expect(app(MoveEntryToSection::class)->sectionsFor($post, $publisher, 'vi')['open'])->toBe(['tin-tuc', 'du-an', 'dich-vu', 'tuyen-dung'])
            ->and($reads)->toBe(1);
    });
});
