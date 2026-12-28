<?php

use App\Modules\Admin\Livewire\Platform\Sites\Detail;
use App\Modules\Admin\Livewire\WorkflowSettings;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Workflow\Models\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Quy trình duyệt» on the platform plane (design 04 tab «Quy trình duyệt», design 18 embedded, and
 * the stand-alone console screen): the console picks a website by its public key, and every read and
 * write of that website's flows runs inside its own tenant context. Website A's page never reads or
 * changes website B; the key cannot be swapped on a page; no context outlives the request. Seeing the
 * tab needs platform.sites.view, changing a flow platform.workflows.manage; the old address on the
 * website's own admin sends the operator to the console.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate plans restart identity cascade');
    truncateRbac();
    seedTenancy(); // customer T1 with websites A (id 1, a.test) and B (id 2, b.test)
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi'); // Livewire::test renders outside the locale middleware
    $this->app->instance('request', Request::create(wfpHost().'/sites'));
    $admin = DB::connection('pgsql_admin');
    foreach ([1, 2] as $id) {
        $admin->table('sites')->where('id', $id)->update(['ulid' => (string) Str::ulid()]);
    }
});

function wfpHost(): string
{
    return 'http://'.config('tenancy.platform_host');
}

function wfpUlid(int $siteId): string
{
    return (string) DB::connection('pgsql_admin')->table('sites')->where('id', $siteId)->value('ulid');
}

/** A platform member holding one platform role. */
function wfpStaff(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** A governable post collection of the website $siteId: its root category + the section bound to it. */
function wfpSection(int $siteId, string $key, string $label, string $slug): ContentSection
{
    return app(Tenancy::class)->enter($siteId, function () use ($key, $label, $slug): ContentSection {
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => $label, 'slug' => $slug]);

        return ContentSection::query()->create([
            'key' => $key, 'label' => $label, 'entry_type' => 'post', 'taxonomy_id' => $category->id,
            'permission_prefix' => 'entries', 'sort_order' => 1,
        ]);
    });
}

/** A post of the website $siteId filed under the section's category, optionally mid-pipeline. */
function wfpPost(int $siteId, ContentSection $section, string $status = 'pending', ?string $state = 'pending'): int
{
    return app(Tenancy::class)->enter($siteId, function () use ($section, $status, $state): int {
        $entry = Entry::query()->create(['type' => 'post', 'status' => $status, 'workflow_state' => $state]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Bài '.$entry->id, 'slug' => 'bai-'.$entry->id, 'status' => $status, 'body' => ['blocks' => []]]);
        $entry->assignCategories([(int) $section->taxonomy_id]);

        return (int) $entry->id;
    });
}

/**
 * Everything of website $siteId the switchboard can touch: its flows (with their stage and move
 * counts) and the stage pointer of each of its posts.
 *
 * @return array{workflows: list<array<string, mixed>>, entries: array<int, string|null>}
 */
function wfpSnapshot(int $siteId): array
{
    return app(Tenancy::class)->enter($siteId, fn (): array => [
        'workflows' => Workflow::query()->orderBy('id')->get()->map(fn (Workflow $w): array => [
            'id' => $w->id, 'type' => $w->applies_to_type, 'template' => $w->template, 'active' => (bool) $w->is_active,
            'states' => $w->states()->count(), 'transitions' => $w->transitions()->count(),
        ])->all(),
        'entries' => Entry::withTrashed()->orderBy('id')->pluck('workflow_state', 'id')->all(),
    ]);
}

/** @return array{key: string, template: string|null, active: bool, from: array{template: string|null, active: bool}} */
function wfpChange(string $key, ?string $template, bool $active = true, ?string $fromTemplate = null, bool $fromActive = false): array
{
    return ['key' => $key, 'template' => $template, 'active' => $active, 'from' => ['template' => $fromTemplate, 'active' => $fromActive]];
}

it('saves, swaps and removes a flow on website A without touching website B, which has the same section', function (): void {
    $operator = wfpStaff('super_admin');
    $newsA = wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');
    $newsB = wfpSection(2, 'posts', 'Tin tức', 'tin-tuc');
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'workflow.editorial', 'value' => true]));

    // B already runs a flow with a post waiting in it
    Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(2)])
        ->call('save', [wfpChange('posts', 'admin_approval')])->assertReturned(true);
    wfpPost(2, $newsB);
    $postA = wfpPost(1, $newsA, 'pending', null);
    $before = wfpSnapshot(2);

    $page = Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1), 'embedded' => true]);
    // a new flow on A
    $page->call('save', [wfpChange('posts', 'admin_approval')])->assertReturned(true);
    app(Tenancy::class)->enter(1, fn () => Entry::query()->whereKey($postA)->update(['workflow_state' => 'pending']));
    expect(wfpSnapshot(2))->toBe($before);

    // a swap on A sends A's waiting posts back to the first stage, never B's
    $page->call('save', [wfpChange('posts', 'editorial', true, 'admin_approval', true)])->assertReturned(true);
    expect(wfpSnapshot(1)['entries'][$postA])->toBeNull()
        ->and(wfpSnapshot(2))->toBe($before);

    // taking A's flow out releases A's posts only
    app(Tenancy::class)->enter(1, fn () => Entry::query()->whereKey($postA)->update(['workflow_state' => 'reviewing']));
    $page->call('save', [wfpChange('posts', null, false, 'editorial', true)])->assertReturned(true);
    $a = wfpSnapshot(1);
    expect($a['workflows'][0])->toMatchArray(['template' => 'none', 'active' => false, 'states' => 0])
        ->and($a['entries'][$postA])->toBeNull()
        ->and(wfpSnapshot(2))->toBe($before);
});

it('reads only the chosen website: its sections, its counts, its name', function (): void {
    $operator = wfpStaff('super_admin');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['name' => 'Cơ khí An Vinh']);
    $newsA = wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');
    $onlyB = wfpSection(2, 'only-b', 'Chuyên mục của B', 'chi-cua-b');
    $newsB = wfpSection(2, 'posts', 'Tin tức', 'tin-tuc');
    wfpPost(1, $newsA);
    foreach (range(1, 3) as $n) {
        wfpPost(2, $newsB);
        wfpPost(2, $onlyB);
    }

    $page = Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1)])
        ->assertSee('Cơ khí An Vinh')
        ->assertDontSee('Chuyên mục của B');
    $rows = collect($page->viewData('rows'));

    expect($rows->pluck('key')->all())->toBe(['posts'])
        ->and($rows->first())->toMatchArray(['total' => 1, 'pending' => 1]);
});

it('keeps the website key and the embedded mode locked, and answers an unknown key with not found', function (): void {
    $operator = wfpStaff('super_admin');
    wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');
    $page = Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1), 'embedded' => true]);

    expect(fn () => $page->set('siteUlid', wfpUlid(2)))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $page->set('embedded', false))->toThrow(CannotUpdateLockedPropertyException::class);
    $page->call('save', [wfpChange('posts', 'admin_approval')])->assertReturned(true);
    expect(wfpSnapshot(2)['workflows'])->toBe([])
        ->and(wfpSnapshot(1)['workflows'])->toHaveCount(1);

    $this->actingAs($operator)->get(wfpHost().'/sites/'.Str::ulid().'/workflows')->assertNotFound();
    // the browser only ever carries the public key
    $this->actingAs($operator)->get(wfpHost().'/sites/'.wfpUlid(1).'/workflows')->assertOk()
        ->assertSee('"site":"'.wfpUlid(1).'"', false);
});

it('leaves no website context behind after a page, a save and a refused save', function (): void {
    $operator = wfpStaff('super_admin');
    wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');
    $outside = fn (): array => [
        app(CurrentSite::class)->hasId(),
        DB::selectOne("select coalesce(current_setting('app.current_site_id', true), '') as id")->id,
    ];

    $page = Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1)]);
    expect($outside())->toBe([false, '']);
    $page->call('save', [wfpChange('posts', 'admin_approval')])->assertReturned(true);
    expect($outside())->toBe([false, '']);
    $page->call('save', [wfpChange('posts', 'editorial')])->assertReturned(false);
    expect($outside())->toBe([false, '']);
    $page->call('staged', 'posts', 'admin_approval');
    expect($outside())->toBe([false, '']);

    $this->actingAs($operator)->get(wfpHost().'/sites/'.wfpUlid(1).'?tab=quy-trinh')->assertOk();
    expect($outside())->toBe([false, '']);
});

it('refuses the screen inside a website context: it belongs to the console', function (): void {
    $operator = wfpStaff('super_admin');

    app(Tenancy::class)->enter(1, function () use ($operator): void {
        Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1)])->assertNotFound();
    });
});

it('forbids a website member on the console, on the page, the tab and every update', function (): void {
    $owner = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($owner, 'site-owner', ['settings.manage', 'entries.publish']));
    wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');

    $this->actingAs($owner)->get(wfpHost().'/sites/'.wfpUlid(1).'/workflows')->assertForbidden();
    $this->actingAs($owner)->get(wfpHost().'/sites/'.wfpUlid(1).'?tab=quy-trinh')->assertForbidden();
    Livewire::actingAs($owner)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1)])->assertForbidden();

    // a page opened by an operator, then sent by the member
    $page = Livewire::actingAs(wfpStaff('super_admin'))->test(WorkflowSettings::class, ['ulid' => wfpUlid(1)]);
    $this->actingAs($owner);
    $page->call('save', [wfpChange('posts', 'admin_approval')])->assertForbidden();
    expect(wfpSnapshot(1)['workflows'])->toBe([]);
});

it('shows support the lock card with the count of switched-on types, and refuses every change', function (): void {
    $news = wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');
    wfpSection(1, 'jobs', 'Tuyển dụng', 'tuyen-dung');
    Livewire::actingAs(wfpStaff('super_admin'))->test(WorkflowSettings::class, ['ulid' => wfpUlid(1)])
        ->call('save', [wfpChange('posts', 'admin_approval'), wfpChange('jobs', 'admin_approval', false)])->assertReturned(true);
    $support = wfpStaff('support');
    $body = __('admin.psites.wf_lock_body', ['role' => __('admin.customers_role_support'), 'types' => trans_choice('admin.psites.wf_types', 1, ['count' => 1])]);

    $this->actingAs($support)->get(wfpHost().'/sites/'.wfpUlid(1).'?tab=quy-trinh')->assertOk()
        ->assertSee(__('admin.psites.tab_quy_trinh'))
        ->assertSee(__('admin.psites.wf_lock_title'))
        ->assertSee($body)
        ->assertDontSee('data-wf-state', false);
    $this->actingAs($support)->get(wfpHost().'/sites/'.wfpUlid(1).'/workflows')->assertOk()
        ->assertSee(__('admin.psites.wf_lock_title'));

    // every public method refuses on its own (a fresh page each time: a refused call leaves no usable state)
    $page = fn (): Testable => Livewire::actingAs($support)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1), 'embedded' => true])
        ->assertSee(__('admin.psites.wf_lock_title'));
    $page()->call('save', [wfpChange('jobs', null, false, 'admin_approval', false)])->assertForbidden();
    $page()->call('staged', 'jobs', 'admin_approval')->assertForbidden();
    $page()->call('dismissSaveError')->assertForbidden();
    $page()->call('dismissToast', 0)->assertForbidden();

    app(Tenancy::class)->enter(1, function () use ($news): void {
        expect(Workflow::query()->where('applies_to_type', $news->key)->value('is_active'))->toBeTrue();
    });

    // a website with nothing switched on says so
    Livewire::actingAs($support)->test(WorkflowSettings::class, ['ulid' => wfpUlid(2), 'embedded' => true])
        ->assertSee(__('admin.psites.wf_lock_body', ['role' => __('admin.customers_role_support'), 'types' => __('admin.psites.wf_types_none')]));
});

it('forbids billing staff, who may not see websites at all', function (): void {
    $billing = wfpStaff('billing');

    $this->actingAs($billing)->get(wfpHost().'/sites/'.wfpUlid(1).'/workflows')->assertForbidden();
    Livewire::actingAs($billing)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1)])->assertForbidden();
});

it('resolves the plan lock per chosen website: editorial on A, refused on B', function (): void {
    $operator = wfpStaff('super_admin');
    wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');
    wfpSection(2, 'posts', 'Tin tức', 'tin-tuc');
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'workflow.editorial', 'value' => true]));

    Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1)])
        ->assertViewHas('editorialLocked', false)
        ->call('save', [wfpChange('posts', 'editorial')])->assertReturned(true);
    Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(2)])
        ->assertViewHas('editorialLocked', true)
        ->call('save', [wfpChange('posts', 'editorial')])
        ->assertReturned(false)
        ->assertSet('saveError', __('admin.wf.locked_error'));

    expect(wfpSnapshot(1)['workflows'][0]['template'])->toBe('editorial')
        ->and(wfpSnapshot(2)['workflows'])->toBe([]);
});

it('draws the switchboard in the website page tab: no header of its own, the language note, the save bar', function (): void {
    $operator = wfpStaff('super_admin');
    wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');

    $this->actingAs($operator)->get(wfpHost().'/sites/'.wfpUlid(1).'?tab=quy-trinh')->assertOk()
        ->assertSee(__('admin.psites.tab_quy_trinh'))
        ->assertSee(__('admin.psites.wf_lang_note', ['lang' => 'Tiếng Việt']))
        ->assertSee('aria-label="'.__('admin.psites.wf_save_region').'"', false)
        ->assertSee(__('admin.psites.wf_dirty'))
        ->assertSee(__('admin.psites.wf_tab_blocked'))
        ->assertSee('data-wf-state', false)
        // the website page has the title; the embedded screen draws no head, «Tải lại» or guide
        ->assertDontSee(__('admin.wf.desc'))
        ->assertDontSee(__('admin.wf.reload'))
        // the platform's own pages have no website that could close under them
        ->assertDontSee('bsSiteClosed', false);

    Livewire::actingAs($operator)->test(Detail::class, ['ulid' => wfpUlid(1)])
        ->set('tab', 'quy-trinh')->assertSet('tab', 'quy-trinh')->assertSee(__('admin.wf.list_title'));
});

it('draws the stand-alone console screen with its own head, under «Website»', function (): void {
    $operator = wfpStaff('super_admin');
    wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');

    $this->actingAs($operator)->get(wfpHost().'/sites/'.wfpUlid(1).'/workflows')->assertOk()
        ->assertSee(__('admin.wf.desc'))
        ->assertSee(__('admin.wf.reload'))
        ->assertSee('href="'.route('platform.sites.index').'"', false)
        ->assertDontSee(__('admin.psites.wf_lang_note', ['lang' => 'Tiếng Việt']));
});

it('shows the waiting posts as plain text on the console, with no link to the website’s own address', function (): void {
    // the review inbox lives on the website's admin, where a platform operator has no session:
    // a link there would end on a sign-in page or a refusal
    $operator = wfpStaff('super_admin');
    $news = wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');
    Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1)])
        ->call('save', [wfpChange('posts', 'admin_approval')])->assertReturned(true);
    wfpPost(1, $news);

    foreach ([false, true] as $embedded) {
        Livewire::actingAs($operator)->test(WorkflowSettings::class, ['ulid' => wfpUlid(1), 'embedded' => $embedded])
            ->assertSee(__('admin.wf.pending_line', ['count' => 1]))
            ->assertDontSee('https://a.test', false)
            ->assertDontSee(route('admin.entries.review', ['type' => 'posts'], false), false);
    }
});

it('puts focus back on the open tab when unsaved changes refuse a switch, on the website page only', function (): void {
    $operator = wfpStaff('super_admin');
    wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');
    $refocus = "\$el.querySelector('[role=tab][aria-selected=true]')?.focus()";

    $html = $this->actingAs($operator)->get(wfpHost().'/sites/'.wfpUlid(1).'?tab=quy-trinh')->assertOk()->getContent();
    // the refusal (in the tab row's click guard) prevents the switch, then refocuses, then says why
    preg_match('/<div role="tablist"[^>]*x-on:click\.capture="([^"]*)"/s', (string) $html, $guard);
    expect(html_entity_decode($guard[1] ?? ''))
        ->toContain('$event.preventDefault()')
        ->toContain($refocus)
        ->toMatch('/preventDefault\(\).*querySelector\(\'\[role=tab\]\[aria-selected=true\]\'\)\?\.focus\(\).*bs-toast/s');

    // the shared tab row keeps its own behaviour on every other screen
    expect((string) file_get_contents(app_path('Modules/Admin/resources/views/components/kind-tabs.blade.php')))
        ->not->toContain('aria-selected=true]')
        ->and((string) file_get_contents(app_path('Modules/Admin/resources/views/livewire/users/index.blade.php')))
        ->not->toContain($refocus);
});

it('reads the website page tab in a fixed number of queries, however many sections the website has', function (): void {
    $operator = wfpStaff('super_admin');
    $url = wfpHost().'/sites/'.wfpUlid(1).'?tab=quy-trinh';
    $measure = function () use ($operator, $url): int {
        $this->actingAs($operator)->get($url)->assertOk(); // warm up: grants, settings

        return countQueries(fn () => $this->actingAs($operator)->get($url)->assertOk());
    };

    wfpSection(1, 'posts', 'Tin tức', 'tin-tuc');
    $one = $measure();
    foreach (['jobs' => 'Tuyển dụng', 'services' => 'Dịch vụ', 'projects' => 'Dự án'] as $key => $label) {
        wfpPost(1, wfpSection(1, $key, $label, $key));
    }

    expect($measure())->toBe($one)
        // 16 measured: the console page (operator, website, tabs) plus the switchboard's flat read in the
        // website's context (sections, flows, the two tallies, customer and plan, language). The website
        // itself is read once, by its public key, without its addresses (the console links to none of them)
        ->and($one)->toBeLessThanOrEqual(18); // +1 each: the account menu's security reminder (one passkey lookup on this address) and the bell's unread count
});

it('sends the operator from the old website address to the console tab of that website, and keeps members out', function (): void {
    $operator = wfpStaff('super_admin');
    $owner = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($owner, 'site-owner', ['settings.manage', 'entries.publish']));

    $this->actingAs($operator)->get('http://a.test/admin/settings/workflows')
        ->assertStatus(302)
        ->assertRedirect(route('platform.sites.show', ['ulid' => wfpUlid(1), 'tab' => 'quy-trinh']));
    $this->actingAs($operator)->get('http://b.test/admin/settings/workflows')
        ->assertRedirect(route('platform.sites.show', ['ulid' => wfpUlid(2), 'tab' => 'quy-trinh']));
    $this->actingAs($owner)->get('http://a.test/admin/settings/workflows')->assertForbidden();
});
