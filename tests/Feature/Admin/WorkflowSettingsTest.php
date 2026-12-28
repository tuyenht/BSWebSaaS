<?php

use App\Modules\Admin\Livewire\WorkflowSettings;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\ContentSectionCategory;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowLog;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The approval-workflow screen (design 18 "Quy trình duyệt"), on the platform console for one website
 * chosen by its public key. Operator-only: changing a flow needs platform.workflows.manage, which no
 * tenant role template grants. The component enters the website's context itself, so the page is
 * opened and driven outside any context here, and the website's rows are written and read in wfIn().
 * The page stages picks and switches and sends them together to save(): the batch
 * is validated whole and applied in one transaction. Per section, no template takes the workflow out
 * of service (its stages go, in-flight posts are released, the trail stays), a different template
 * rebuilds it and sends in-flight posts back to its first stage, the same template only switches it.
 * The editorial template is entitlement-locked (workflow.editorial, default false).
 */

beforeEach(function (): void {
    // `plans` sits on the far side of tenants.plan_id, so seedTenancy's truncate-cascade from
    // sites/tenants never reaches it and rows would survive into the next run. Clear it first,
    // then let seedTenancy rebuild the tenant it cascades away.
    DB::connection('pgsql_admin')->statement('truncate plans restart identity cascade');
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** The public key of website A (id 1), the one the console opens. */
function wfUlid(): string
{
    return (string) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('ulid');
}

/**
 * Work inside website A's context (its rows: sections, posts, flows).
 *
 * @template T
 *
 * @param  Closure(): T  $work
 * @return T
 */
function wfIn(Closure $work): mixed
{
    return app(Tenancy::class)->enter(1, $work);
}

/** Website A's switchboard, opened on the console by $operator. */
function wfPage(User $operator): Testable
{
    return Livewire::actingAs($operator->fresh())->test(WorkflowSettings::class, ['ulid' => wfUlid()]);
}

/** A platform operator (super_admin on the platform team). */
function wfOperator(): User
{
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    return $operator;
}

/** A governable post collection: root category + the ContentSection bound to it. */
function wfSection(string $key, string $label, string $slug): ContentSection
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => $label, 'slug' => $slug]);

    return ContentSection::query()->create([
        'key' => $key,
        'label' => $label,
        'entry_type' => 'post',
        'taxonomy_id' => $category->id,
        'permission_prefix' => 'entries',
        'sort_order' => 1,
    ]);
}

/** A post filed under a category (the section's root by default), optionally mid-pipeline. */
function wfPost(ContentSection $section, string $status = 'draft', ?string $state = null, ?int $author = null, ?int $category = null): Entry
{
    $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'workflow_state' => $state, 'author_id' => $author]);
    $entry->translations()->create(['locale' => 'vi', 'title' => 'Bài '.$entry->id, 'slug' => 'bai-'.$entry->id, 'status' => $status, 'body' => ['blocks' => []]]);
    $entry->assignCategories([$category ?? (int) $section->taxonomy_id]);

    return $entry;
}

/** A sub-category under the section's own category. */
function wfChildCategory(ContentSection $section, string $slug): Taxonomy
{
    $child = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $section->taxonomy_id, 'position' => 1]);
    $child->translations()->create(['locale' => 'vi', 'name' => 'Mục con '.$slug, 'slug' => $slug]);

    return $child;
}

/** A sub-category under the section's own category that another section is bound to. */
function wfNestedSection(ContentSection $parent, string $key, string $label, string $slug): ContentSection
{
    $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $parent->taxonomy_id, 'position' => 2]);
    $category->translations()->create(['locale' => 'vi', 'name' => $label, 'slug' => $slug]);

    return ContentSection::query()->create([
        'key' => $key,
        'label' => $label,
        'entry_type' => 'post',
        'taxonomy_id' => $category->id,
        'permission_prefix' => 'entries',
        'sort_order' => 2,
    ]);
}

/** A pending change to a live post, at a stage of its workflow (null = the first stage). */
function wfPendingChange(Entry $entry, ?string $state): EntryDraft
{
    return EntryDraft::query()->create([
        'entry_id' => $entry->id,
        'workflow_state' => $state,
        'content' => ['v' => 1, 'locales' => ['vi' => ['title' => 'Bản sửa '.$entry->id]]],
    ]);
}

/**
 * One staged change as the page sends it: the pick, and the saved state the page last showed for
 * the section (`from`), which the save checks against the database.
 *
 * @return array{key: string, template: string|null, active: bool, from: array{template: string|null, active: bool}}
 */
function wfChange(string $key, ?string $template, bool $active = true, ?string $fromTemplate = null, bool $fromActive = false): array
{
    return ['key' => $key, 'template' => $template, 'active' => $active, 'from' => ['template' => $fromTemplate, 'active' => $fromActive]];
}

it('opens for a platform operator and stays closed to every tenant role, on mount and on save', function (): void {
    $operator = wfOperator();
    $owner = User::factory()->create();

    wfIn(function () use ($owner): void {
        grantRole($owner, 'site-owner', ['settings.manage', 'entries.publish']);
        wfSection('posts', 'Tin tức', 'tin-tuc');
    });

    $console = 'http://'.config('tenancy.platform_host').'/sites/'.wfUlid().'/workflows';
    $this->actingAs($operator->fresh())->get($console)->assertOk();
    $this->actingAs($owner->fresh())->get($console)->assertForbidden();

    // The livewire/update endpoint bypasses route middleware — boot() closes it on mount...
    Livewire::actingAs($owner->fresh())->test(WorkflowSettings::class, ['ulid' => wfUlid()])->assertForbidden();

    // ...and on every later request: a page opened by an operator, saved by someone else.
    $page = wfPage($operator);
    $this->actingAs($owner->fresh());
    $page->call('save', [wfChange('posts', 'admin_approval')])->assertForbidden();

    expect(wfIn(fn (): int => Workflow::query()->count()))->toBe(0);
});

it('saves every staged section in one call, switched on or left off', function (): void {
    $operator = wfOperator();

    wfIn(function (): void {
        wfSection('posts', 'Tin tức', 'tin-tuc');
        wfSection('jobs', 'Tuyển dụng', 'tuyen-dung');
    });

    wfPage($operator)
        ->call('save', [wfChange('posts', 'admin_approval'), wfChange('jobs', 'admin_approval', false)])
        ->assertHasNoErrors()
        ->assertReturned(true)
        ->assertSet('toast', __('admin.wf.saved'));

    wfIn(function (): void {
        expect(Workflow::query()->orderBy('applies_to_type')->get(['applies_to_type', 'key', 'template', 'is_active'])->toArray())->toBe([
            ['applies_to_type' => 'jobs', 'key' => 'jobs', 'template' => 'admin_approval', 'is_active' => false],
            ['applies_to_type' => 'posts', 'key' => 'posts', 'template' => 'admin_approval', 'is_active' => true],
        ]);
        $posts = Workflow::query()->where('applies_to_type', 'posts')->firstOrFail();
        expect($posts->states()->count())->toBe(4)
            ->and($posts->transitions()->count())->toBe(5);
    });
});

it('saves nothing when one entry of the batch is invalid', function (array $bad): void {
    $operator = wfOperator();

    wfIn(function (): void {
        wfSection('posts', 'Tin tức', 'tin-tuc');
        wfSection('jobs', 'Tuyển dụng', 'tuyen-dung');
    });

    wfPage($operator)
        ->call('save', [wfChange('posts', 'admin_approval'), $bad])
        ->assertReturned(false)
        ->assertSet('saveError', __('admin.wf.save_invalid'))
        ->assertSet('toast', '');

    expect(wfIn(fn (): int => Workflow::query()->count()))->toBe(0);
})->with([
    'unknown section' => [wfChange('khong-ton-tai', 'admin_approval')],
    'unknown template' => [wfChange('jobs', 'khong-co-template')],
    // `nullable` lets a blank string past the template list; it must not reach the builder (a 500)
    'an empty template' => [wfChange('jobs', '')],
    'an empty template it was changed from' => [['key' => 'jobs', 'template' => 'admin_approval', 'active' => true, 'from' => ['template' => '', 'active' => false]]],
    'the same section twice' => [wfChange('posts', null, false)],
    'a missing field' => [['key' => 'jobs', 'active' => true, 'from' => ['template' => null, 'active' => false]]],
    'a missing saved state' => [['key' => 'jobs', 'template' => 'admin_approval', 'active' => true]],
    'an extra field' => [[...wfChange('jobs', 'admin_approval'), 'site_id' => 2]],
    'a non-boolean switch' => [array_replace(wfChange('jobs', 'admin_approval'), ['active' => 'maybe'])],
]);

it('refuses the editorial flow without its entitlement even when sent directly, and opens it when granted', function (): void {
    $operator = wfOperator();

    wfIn(function (): void {
        wfSection('posts', 'Tin tức', 'tin-tuc');
        wfSection('jobs', 'Tuyển dụng', 'tuyen-dung');
    });

    // Default entitlement is false → refused with a plain message; the valid entry beside it
    // is not saved either.
    wfPage($operator)
        ->call('save', [wfChange('jobs', 'admin_approval'), wfChange('posts', 'editorial')])
        ->assertReturned(false)
        ->assertSet('saveError', __('admin.wf.locked_error'));
    expect(wfIn(fn (): int => Workflow::query()->count()))->toBe(0);

    // A per-site feature grant opens it.
    wfIn(fn () => SiteFeature::query()->create(['feature_key' => 'workflow.editorial', 'value' => true]));

    wfPage($operator)
        ->call('save', [wfChange('posts', 'editorial')])
        ->assertHasNoErrors()
        ->assertReturned(true);
    expect(wfIn(fn (): mixed => Workflow::query()->where('template', 'editorial')->value('is_active')))->toBeTrue();
});

it('takes a section back to publishing directly: the stages go, waiting posts are released, the trail stays', function (): void {
    $operator = wfOperator();

    [$news, $jobs, $child] = wfIn(function (): array {
        $news = wfSection('posts', 'Tin tức', 'tin-tuc');

        return [$news, wfSection('jobs', 'Tuyển dụng', 'tuyen-dung'), wfChildCategory($news, 'tin-noi-bo')];
    });

    $page = wfPage($operator);
    $page->call('save', [wfChange('posts', 'admin_approval'), wfChange('jobs', 'admin_approval')])->assertReturned(true);

    [$workflow, $atRoot, $inChild, $elsewhere] = wfIn(function () use ($news, $jobs, $child): array {
        $workflow = Workflow::query()->where('applies_to_type', 'posts')->firstOrFail();
        $atRoot = wfPost($news, 'pending', 'pending');
        WorkflowLog::query()->create([
            'workflow_id' => $workflow->id, 'entry_id' => $atRoot->id, 'locale' => 'vi',
            'transition_key' => 'submit', 'from_state' => 'draft', 'to_state' => 'pending',
        ]);

        return [$workflow, $atRoot, wfPost($news, 'pending', 'pending', category: $child->id), wfPost($jobs, 'pending', 'pending')];
    });

    $page->call('save', [wfChange('posts', null, false, 'admin_approval', true)])->assertHasNoErrors()->assertReturned(true);

    wfIn(function () use ($workflow, $atRoot, $inChild, $elsewhere): void {
        $workflow->refresh();
        expect($workflow->template)->toBe('none')
            ->and($workflow->is_active)->toBeFalse()
            ->and($workflow->states()->count())->toBe(0)
            ->and($workflow->transitions()->count())->toBe(0)
            ->and($atRoot->refresh()->workflow_state)->toBeNull()
            ->and($inChild->refresh()->workflow_state)->toBeNull()
            ->and($elsewhere->refresh()->workflow_state)->toBe('pending')
            ->and(WorkflowLog::query()->where('entry_id', $atRoot->id)->count())->toBe(1);
    });

    // The page shows it as having no flow at all.
    $row = collect($page->viewData('rows'))->firstWhere('key', 'posts');
    expect($row['template'])->toBeNull()
        ->and($row['active'])->toBeFalse();

    // And a flow can be picked again later.
    $page->call('save', [wfChange('posts', 'admin_approval')])->assertReturned(true);
    wfIn(function () use ($workflow): void {
        expect($workflow->refresh()->template)->toBe('admin_approval')
            ->and($workflow->is_active)->toBeTrue()
            ->and($workflow->states()->count())->toBe(4);
    });
});

it('sends waiting posts back to the first stage when the flow is swapped, sub-categories included', function (): void {
    $operator = wfOperator();

    [$news, $services, $child] = wfIn(function (): array {
        $news = wfSection('posts', 'Tin tức', 'tin-tuc');
        $services = wfSection('services', 'Dịch vụ', 'dich-vu');
        SiteFeature::query()->create(['feature_key' => 'workflow.editorial', 'value' => true]);

        return [$news, $services, wfChildCategory($news, 'tin-noi-bo')];
    });

    $page = wfPage($operator);
    $page->call('save', [wfChange('posts', 'editorial'), wfChange('services', 'editorial')])->assertReturned(true);

    $posts = wfIn(function () use ($news, $services, $child): array {
        // admin_approval defines no `reviewing`: a post left holding it would be invisible to every
        // review inbox and stuck for its author.
        $trashed = wfPost($news, 'pending', 'reviewing');
        $trashed->delete();

        return [
            'atRoot' => wfPost($news, 'pending', 'reviewing'),
            'inChild' => wfPost($news, 'pending', 'reviewing', category: $child->id),
            'trashed' => $trashed,
            'elsewhere' => wfPost($services, 'pending', 'reviewing'),
            // a live post's pending change at the old flow's middle stage restarts with it; editorial and
            // admin_approval both define `pending`, so a pointer left behind would sit at the wrong step
            'change' => wfPendingChange(wfPost($news, 'published'), 'pending'),
            'changeElsewhere' => wfPendingChange(wfPost($services, 'published'), 'reviewing'),
        ];
    });

    $page->call('save', [wfChange('posts', 'admin_approval', true, 'editorial', true)])->assertReturned(true);

    wfIn(function () use ($posts): void {
        expect($posts['atRoot']->refresh()->workflow_state)->toBeNull()
            ->and($posts['atRoot']->status)->toBe('pending')
            ->and($posts['inChild']->refresh()->workflow_state)->toBeNull()
            ->and(Entry::withTrashed()->findOrFail($posts['trashed']->id)->workflow_state)->toBeNull()
            ->and($posts['elsewhere']->refresh()->workflow_state)->toBe('reviewing')
            ->and($posts['change']->refresh()->workflow_state)->toBeNull()
            ->and($posts['changeElsewhere']->refresh()->workflow_state)->toBe('reviewing');
    });
});

it('switches a flow on and off without rebuilding it', function (): void {
    $operator = wfOperator();

    $news = wfIn(fn (): ContentSection => wfSection('posts', 'Tin tức', 'tin-tuc'));

    $page = wfPage($operator);
    $page->call('save', [wfChange('posts', 'admin_approval')])->assertReturned(true);
    [$workflow, $stateIds, $waiting] = wfIn(function () use ($news): array {
        $workflow = Workflow::query()->where('applies_to_type', 'posts')->firstOrFail();

        return [$workflow, $workflow->states()->orderBy('id')->pluck('id')->all(), wfPost($news, 'pending', 'pending')];
    });

    $page->call('save', [wfChange('posts', 'admin_approval', false, 'admin_approval', true)])->assertReturned(true);
    expect(wfIn(fn (): bool => $workflow->refresh()->is_active))->toBeFalse();

    $page->call('save', [wfChange('posts', 'admin_approval', true, 'admin_approval', false)])->assertReturned(true);
    wfIn(function () use ($workflow, $stateIds, $waiting): void {
        expect($workflow->refresh()->is_active)->toBeTrue()
            ->and($workflow->states()->orderBy('id')->pluck('id')->all())->toBe($stateIds)
            ->and($waiting->refresh()->workflow_state)->toBe('pending');
    });
});

it('counts posts, writers and waiting posts of every section in one query', function (): void {
    $operator = wfOperator();
    $writers = User::factory()->count(2)->create();

    wfIn(function () use ($writers): void {
        $news = wfSection('posts', 'Tin tức', 'tin-tuc');
        $child = wfChildCategory($news, 'tin-noi-bo');
        wfSection('jobs', 'Tuyển dụng', 'tuyen-dung');

        wfPost($news, 'published', null, $writers[0]->id);
        wfPost($news, 'pending', 'pending', $writers[0]->id);
        wfPost($news, 'pending', 'pending', $writers[1]->id);
        // filed under a sub-category: still the section's post, as its posts list shows it
        wfPost($news, 'draft', null, $writers[1]->id, $child->id);
        // filed under a sub-category another section is built on: that section's post
        $events = wfNestedSection($news, 'events', 'Sự kiện', 'su-kien');
        wfPost($events, 'pending', 'pending', $writers[0]->id);
    });

    $page = wfPage($operator);
    $rows = collect($page->viewData('rows'))->keyBy('key');

    expect($rows['posts'])->toMatchArray(['total' => 4, 'writers' => 2, 'pending' => 2])
        ->and($rows['events'])->toMatchArray(['total' => 1, 'writers' => 1, 'pending' => 1])
        ->and($rows['jobs'])->toMatchArray(['total' => 0, 'writers' => 0, 'pending' => 0]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page->call('$refresh');
    $tallies = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'entry_taxonomies'))->values();
    DB::disableQueryLog();

    // one grouped tally for the list, one for what a change would move (every section at once)
    expect($tallies)->toHaveCount(2)
        ->and($tallies->filter(fn (string $sql): bool => str_contains($sql, 'count(distinct')))->toHaveCount(1)
        ->and($tallies->filter(fn (string $sql): bool => str_contains($sql, 'WITH RECURSIVE')))->toHaveCount(2);
});

it('keeps the page at a flat query count however many sections the site has', function (): void {
    $operator = wfOperator();

    $measure = function () use ($operator): int {
        $page = wfPage($operator);

        return countQueries(fn () => $page->call('$refresh'));
    };

    wfIn(fn () => wfSection('posts', 'Tin tức', 'tin-tuc'));
    $one = $measure();

    wfIn(function (): void {
        foreach (['jobs' => 'Tuyển dụng', 'services' => 'Dịch vụ', 'projects' => 'Dự án'] as $key => $label) {
            wfSection($key, $label, $key);
        }
    });
    $four = $measure();

    expect($four)->toBe($one);
});

it('shows the site, its plan and how many sections have a flow', function (): void {
    $operator = wfOperator();
    $pro = Plan::query()->create(['key' => 'pro', 'name' => 'Chuyên nghiệp', 'is_active' => true, 'sort_order' => 2]);
    DB::table('tenants')->where('id', 1)->update(['plan_id' => $pro->id]);
    DB::table('sites')->where('id', 1)->update(['name' => 'Cơ khí An Vinh']);

    wfIn(function (): void {
        wfSection('posts', 'Tin tức', 'tin-tuc');
        wfSection('jobs', 'Tuyển dụng', 'tuyen-dung');
    });

    $page = wfPage($operator);
    $page->call('save', [wfChange('posts', 'admin_approval'), wfChange('jobs', 'admin_approval', false)]);

    $page->assertSee('Cơ khí An Vinh')
        ->assertSee(__('admin.wf.plan_line', ['plan' => 'Chuyên nghiệp']))
        ->assertSee(__('admin.wf.summary', ['on' => 1, 'total' => 2]))
        ->assertSee(__('admin.wf.save'))
        ->assertSee('role="switch"', false);
});

it('names the plan the website carries when its customer is on another', function (): void {
    $operator = wfOperator();
    $pro = Plan::query()->create(['key' => 'pro', 'name' => 'Chuyên nghiệp', 'is_active' => true, 'sort_order' => 2]);
    $own = Plan::query()->create(['key' => 'own', 'name' => 'Gói riêng', 'is_active' => true, 'sort_order' => 3]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $pro->id]);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => $own->id]);

    wfIn(fn () => wfSection('posts', 'Tin tức', 'tin-tuc'));

    wfPage($operator)
        ->assertSee(__('admin.wf.plan_line', ['plan' => 'Gói riêng']))
        ->assertDontSee(__('admin.wf.plan_line', ['plan' => 'Chuyên nghiệp']));
});

it('points a locked flow at the plan that opens it, from real plan rows', function (): void {
    $operator = wfOperator();

    $starter = Plan::query()->create(['key' => 'starter', 'name' => 'Khởi đầu', 'is_active' => true, 'sort_order' => 1]);
    $pro = Plan::query()->create(['key' => 'pro', 'name' => 'Chuyên nghiệp', 'is_active' => true, 'sort_order' => 2]);
    PlanFeature::query()->create(['plan_id' => $pro->id, 'feature_key' => 'workflow.editorial', 'value' => true]);
    // A plan that lists the feature as NOT granted must not be advertised as the way out.
    PlanFeature::query()->create(['plan_id' => $starter->id, 'feature_key' => 'workflow.editorial', 'value' => false]);
    DB::table('tenants')->where('id', 1)->update(['plan_id' => $starter->id]);

    wfIn(fn () => wfSection('posts', 'Tin tức', 'tin-tuc'));

    $page = wfPage($operator)
        ->assertViewHas('editorialLocked', true)
        ->assertViewHas('upgradeUrl', route('platform.tenants.show', DB::table('tenants')->where('id', 1)->value('ulid')))
        ->assertSee(__('admin.wf.up_current', ['plan' => 'Khởi đầu']))
        ->assertSee(__('admin.wf.up_go', ['plan' => 'Chuyên nghiệp']));

    $editorial = collect($page->viewData('templates'))->firstWhere('key', 'editorial');
    expect($editorial)->toMatchArray(['locked' => true, 'need' => 'Chuyên nghiệp']);
});

it('offers no plan page when no plan opens the flow, and none once the site has it', function (): void {
    $operator = wfOperator();

    wfIn(fn () => wfSection('posts', 'Tin tức', 'tin-tuc'));

    // No plan catalog at all → nothing to point at; the dialog says so instead.
    wfPage($operator)
        ->assertViewHas('upgradeUrl', fn (mixed $value): bool => $value === null)
        ->assertSee(__('admin.wf.up_current_none'))
        ->assertSee(__('admin.wf.up_need_none'));

    wfIn(fn () => SiteFeature::query()->create(['feature_key' => 'workflow.editorial', 'value' => true]));

    $page = wfPage($operator)
        ->assertViewHas('editorialLocked', false)
        ->assertViewHas('upgradeUrl', fn (mixed $value): bool => $value === null);
    expect(collect($page->viewData('templates'))->firstWhere('key', 'editorial'))->toMatchArray(['locked' => false, 'need' => null]);
});

it('only notes a staged pick, writing nothing', function (): void {
    $operator = wfOperator();

    $name = wfIn(fn (): string => wfSection('posts', 'Tin tức', 'tin-tuc')->localizedLabel());

    $page = wfPage($operator);
    $page->call('staged', 'posts', 'admin_approval')
        ->assertSet('toast', __('admin.wf.staged_pick', ['name' => $name, 'wf' => __('workflow.template_admin_approval')]));
    $page->call('staged', 'posts')
        ->assertSet('toast', __('admin.wf.staged_none', ['name' => $name]));
    $page->call('staged', 'khong-ton-tai', 'admin_approval')
        ->assertSet('toast', __('admin.wf.staged_none', ['name' => $name]));

    $seq = $page->get('toastSeq');
    $page->call('dismissToast', $seq)->assertSet('toast', '');

    expect(wfIn(fn (): int => Workflow::query()->count()))->toBe(0);
});

it('warns with the posts a change will move: in-flight posts of the section and its sub-categories, and pending changes', function (): void {
    $operator = wfOperator();

    [$news, $child, $archive] = wfIn(function (): array {
        $news = wfSection('posts', 'Tin tức', 'tin-tuc');
        $child = wfChildCategory($news, 'tin-noi-bo');
        // a sub-category with a section of its own belongs to that section, not to "Tin tức"
        $archive = wfNestedSection($news, 'archive', 'Lưu trữ', 'luu-tru');
        wfSection('jobs', 'Tuyển dụng', 'tuyen-dung');

        return [$news, $child, $archive];
    });

    $page = wfPage($operator);
    $page->call('save', [wfChange('posts', 'admin_approval'), wfChange('archive', 'admin_approval')])->assertReturned(true);

    $posts = wfIn(function () use ($news, $child, $archive): array {
        $made = [
            'atRoot' => wfPost($news, 'pending', 'pending'),
            'inChild' => wfPost($news, 'pending', 'pending', category: $child->id),
            'liveChange' => wfPendingChange(wfPost($news, 'published'), 'pending'),
            // not moved: a change still at the first stage, a draft, a post in the trash, the nested section
            'firstStage' => wfPendingChange(wfPost($news, 'published'), null),
        ];
        wfPost($news);
        wfPost($news, 'pending', 'pending')->delete();

        return $made + ['nested' => wfPost($archive, 'pending', 'pending')];
    });

    $page->call('$refresh');
    $rows = collect($page->viewData('rows'))->keyBy('key');

    // the list counts the section's branch as its posts list does; the warning counts what moves
    expect($rows['posts'])->toMatchArray(['total' => 5, 'pending' => 2, 'movable' => 3])
        ->and($rows['archive'])->toMatchArray(['movable' => 1])
        ->and($rows['jobs'])->toMatchArray(['movable' => 0]);
    // the page script reads it from the state block, next to the list's own waiting count
    $page->assertSee('"key":"posts","label":'.json_encode($news->localizedLabel(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT).',"pending":2,"movable":3', false);

    // and exactly those are the posts that move when the section drops its flow
    $page->call('save', [wfChange('posts', null, false, 'admin_approval', true)])->assertReturned(true);

    wfIn(function () use ($posts): void {
        expect($posts['atRoot']->refresh()->workflow_state)->toBeNull()
            ->and($posts['inChild']->refresh()->workflow_state)->toBeNull()
            ->and($posts['liveChange']->refresh()->workflow_state)->toBeNull()
            ->and($posts['firstStage']->refresh()->workflow_state)->toBeNull()
            ->and($posts['nested']->refresh()->workflow_state)->toBe('pending');
    });
    $page->call('$refresh');
    expect(collect($page->viewData('rows'))->keyBy('key')['posts']['movable'])->toBe(0);
});

it('counts and moves the posts under a second category the section covers, side by side with its first', function (): void {
    $operator = wfOperator();

    [$news, $jobs, $hanoi] = wfIn(function (): array {
        $news = wfSection('posts', 'Tin tức', 'tin-tuc');
        // «Tuyển dụng» sits at the top of the tree beside «Tin tức», and «Tin tức» covers it too
        $jobs = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 1]);
        $jobs->translations()->create(['locale' => 'vi', 'name' => 'Tuyển dụng', 'slug' => 'tuyen-dung']);
        ContentSectionCategory::query()->create(['site_id' => 1, 'content_section_id' => $news->id, 'taxonomy_id' => $jobs->id]);
        $hanoi = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $jobs->id, 'position' => 1]);
        $hanoi->translations()->create(['locale' => 'vi', 'name' => 'Hà Nội', 'slug' => 'ha-noi']);

        return [$news, $jobs, $hanoi];
    });

    $page = wfPage($operator);
    $page->call('save', [wfChange('posts', 'admin_approval')])->assertReturned(true);

    $posts = wfIn(function () use ($news, $jobs, $hanoi): array {
        $made = [
            'atFirst' => wfPost($news, 'pending', 'pending'),
            'atSecond' => wfPost($news, 'pending', 'pending', category: $jobs->id),
            'below' => wfPost($news, 'pending', 'pending', category: $hanoi->id),
            'change' => wfPendingChange(wfPost($news, 'published', category: $jobs->id), 'pending'),
        ];
        wfPost($news, category: $jobs->id);

        return $made;
    });

    $page->call('$refresh');
    expect(collect($page->viewData('rows'))->keyBy('key')['posts'])->toMatchArray(['total' => 5, 'pending' => 3, 'movable' => 4]);

    $page->call('save', [wfChange('posts', null, false, 'admin_approval', true)])->assertReturned(true);

    wfIn(function () use ($posts): void {
        expect($posts['atFirst']->refresh()->workflow_state)->toBeNull()
            ->and($posts['atSecond']->refresh()->workflow_state)->toBeNull()
            ->and($posts['below']->refresh()->workflow_state)->toBeNull()
            ->and($posts['change']->refresh()->workflow_state)->toBeNull();
    });
});

it('refuses the whole batch when a section was saved meanwhile, and keeps the message until dismissed or saved', function (): void {
    $operator = wfOperator();

    $jobs = wfIn(function (): ContentSection {
        wfSection('posts', 'Tin tức', 'tin-tuc');

        return wfSection('jobs', 'Tuyển dụng', 'tuyen-dung');
    });

    $mine = wfPage($operator);
    $mine->call('save', [wfChange('jobs', 'admin_approval')])->assertReturned(true);

    // someone else switches "Tuyển dụng" off after this page last read it
    wfPage($operator)
        ->call('save', [wfChange('jobs', 'admin_approval', false, 'admin_approval', true)])
        ->assertReturned(true);

    // this page still believes it is on; its batch is refused whole, "Tin tức" included
    $stale = __('admin.wf.save_stale', ['name' => $jobs->localizedLabel()]);
    $mine->call('save', [wfChange('posts', 'admin_approval'), wfChange('jobs', null, false, 'admin_approval', true)])
        ->assertReturned(false)
        ->assertSet('saveError', $stale)
        ->assertSee($stale);

    wfIn(function (): void {
        expect(Workflow::query()->where('applies_to_type', 'posts')->exists())->toBeFalse()
            ->and(Workflow::query()->where('applies_to_type', 'jobs')->first(['template', 'is_active'])?->toArray())
            ->toBe(['template' => 'admin_approval', 'is_active' => false]);
    });

    // the message survives the next request (a reload, a staged-pick note)...
    $mine->call('$refresh')->assertSet('saveError', $stale)->assertSee($stale);
    $mine->call('staged', 'posts', 'admin_approval')->assertSet('saveError', $stale);

    // ...until it is closed
    $mine->call('dismissSaveError')->assertSet('saveError', '')->assertDontSee($stale);

    // or a save goes through
    $mine->call('save', [wfChange('jobs', null, false, 'admin_approval', true)])->assertSet('saveError', $stale);
    $mine->call('save', [wfChange('jobs', null, false, 'admin_approval', false)])
        ->assertReturned(true)
        ->assertSet('saveError', '');

    // the page cannot clear or set it itself
    expect(fn () => $mine->set('saveError', 'x'))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('lets only the first of two first saves of a section through, under one lock per site', function (): void {
    $operator = wfOperator();

    $news = wfIn(function (): ContentSection {
        SiteFeature::query()->create(['feature_key' => 'workflow.editorial', 'value' => true]);

        return wfSection('posts', 'Tin tức', 'tin-tuc');
    });

    // two pages opened while "Tin tức" had no flow at all
    $first = wfPage($operator);
    $second = wfPage($operator);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $first->call('save', [wfChange('posts', 'admin_approval')])->assertReturned(true);
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    // the row the second page never saw exists now: refused, not a unique-key error
    $second->call('save', [wfChange('posts', 'editorial')])
        ->assertReturned(false)
        ->assertSet('saveError', __('admin.wf.save_stale', ['name' => $news->localizedLabel()]));

    expect(wfIn(fn (): array => Workflow::query()->where('applies_to_type', 'posts')->pluck('template')->all()))->toBe(['admin_approval'])
        // saves of one site queue on one lock, so the second one reads the first one's row
        ->and($queries->filter(fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock')))->toHaveCount(1)
        ->and($queries->filter(fn (string $sql): bool => str_contains($sql, 'for update')))->toHaveCount(1);
});

it('rolls the whole batch back when a later change fails while it is being applied', function (): void {
    $operator = wfOperator();

    [$news, $jobs] = wfIn(fn (): array => [wfSection('posts', 'Tin tức', 'tin-tuc'), wfSection('jobs', 'Tuyển dụng', 'tuyen-dung')]);

    $page = wfPage($operator);
    $page->call('save', [wfChange('posts', 'admin_approval'), wfChange('jobs', 'admin_approval')])->assertReturned(true);
    [$workflow, $stateIds, $waiting, $change] = wfIn(function () use ($news): array {
        $workflow = Workflow::query()->where('applies_to_type', 'posts')->firstOrFail();

        return [
            $workflow,
            $workflow->states()->orderBy('id')->pluck('id')->all(),
            wfPost($news, 'pending', 'pending'),
            wfPendingChange(wfPost($news, 'published'), 'pending'),
        ];
    });

    // "Tin tức" goes first and is valid (its stages are removed, its posts released); "Tuyển
    // dụng" then fails its check against the saved state: nothing of the first may remain
    $page->call('save', [
        wfChange('posts', null, false, 'admin_approval', true),
        wfChange('jobs', null, false, 'admin_approval', false),
    ])->assertReturned(false)->assertSet('saveError', __('admin.wf.save_stale', ['name' => $jobs->localizedLabel()]));

    wfIn(function () use ($workflow, $stateIds, $waiting, $change): void {
        expect($workflow->refresh()->template)->toBe('admin_approval')
            ->and($workflow->is_active)->toBeTrue()
            ->and($workflow->states()->orderBy('id')->pluck('id')->all())->toBe($stateIds)
            ->and($workflow->transitions()->count())->toBe(5)
            ->and($waiting->refresh()->workflow_state)->toBe('pending')
            ->and($change->refresh()->workflow_state)->toBe('pending')
            ->and(Workflow::query()->where('applies_to_type', 'jobs')->value('is_active'))->toBeTrue();
    });
});

it('saves a batch of three sections on a bounded query budget', function (): void {
    $operator = wfOperator();

    wfIn(function (): void {
        foreach (['posts' => 'Tin tức', 'jobs' => 'Tuyển dụng', 'services' => 'Dịch vụ'] as $key => $label) {
            $section = wfSection($key, $label, $key);
            wfPost($section, 'pending', 'pending');
        }
    });

    $page = wfPage($operator);
    $page->call('save', [wfChange('posts', 'admin_approval'), wfChange('jobs', 'admin_approval')])->assertReturned(true);

    // one of each kind: a flow taken out, a new flow built, a switch flipped — plus the re-render
    $count = countQueries(fn () => $page->call('save', [
        wfChange('posts', null, false, 'admin_approval', true),
        wfChange('jobs', 'admin_approval', false, 'admin_approval', true),
        wfChange('services', 'admin_approval'),
    ])->assertReturned(true));

    // 36 measured (31 before the screen moved to the platform console, where the request carries no
    // website context). Building a flow writes its 4 stages and 5 moves row by row (InstantiateWorkflow,
    // 14 queries); the rest is flat: the sections, the lock, ONE locked read of the batch's rows, two
    // releases per flow taken out, one update per switch, and the page's flat render (sections, flows,
    // the two tallies, customer and plan — the site's own key and name come from the row already read).
    // The five added: the website looked up by its public key (1, without its addresses), and the save
    // and the render each entering that website's context (set the context + check it, 2 each).
    expect($count)->toBeLessThanOrEqual(36);
});
