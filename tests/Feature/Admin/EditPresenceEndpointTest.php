<?php

use App\Modules\Admin\Http\Controllers\EditPresenceController;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MemberCategoryScope;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * The open editor's sign of life and its goodbye (EditPresenceController): the browser names the item by
 * kind and ulid and nothing else; the website is the address's, the person whoever is signed in; the
 * right to change the item is asked on every beat; whatever is refused is the same empty 404.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->travelTo('2026-12-24 03:42:00');
});

/** Start the next request from a clean container, as every request does in production. */
function epeFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
}

/** Give $user one role on $site holding $permissions and no other there; none at all for []. */
function epeRights(User $user, array $permissions, int $site = 1): void
{
    app(Tenancy::class)->enter($site, function () use ($user, $permissions): void {
        $user->syncRoles([]);
        if ($permissions !== []) {
            grantRole($user, 'role-'.md5(implode(',', $permissions)), $permissions);
        }
    });
    epeFresh();
}

function epeMember(string $name, array $permissions = ['entries.view', 'entries.edit.any'], int $site = 1): User
{
    $user = User::factory()->create(['name' => $name]);
    epeRights($user, $permissions, $site);

    return $user->fresh() ?? $user;
}

function epePage(int $site = 1, ?User $author = null): Entry
{
    return app(Tenancy::class)->enter($site, fn (): Entry => Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => [], 'author_id' => $author?->id]));
}

function epeProducts(int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteModule::query()->create(['module_key' => 'catalog', 'enabled' => true]));
}

/** A page, a post or a product, a post or a product filed under $category when one is given. */
function epeItem(string $what, int $site = 1, ?Taxonomy $category = null): Entry|Product
{
    return app(Tenancy::class)->enter($site, function () use ($what, $category): Entry|Product {
        $item = $what === 'product'
            ? Product::query()->create(['status' => 'draft'])
            : Entry::query()->create(['type' => $what, 'status' => 'draft', 'meta' => []]);
        if ($category !== null) {
            $item->assignCategories([$category->id]);
        }

        return $item->fresh() ?? $item;
    });
}

function epeCategory(string $vocabulary, string $name, ?Taxonomy $parent = null): Taxonomy
{
    return app(Tenancy::class)->enter(1, fn (): Taxonomy => app(CreateTaxonomy::class)->handle($vocabulary, $parent, new TaxonomyData(names: ['vi' => $name])));
}

/** From now on $user may change only what is filed under $category or below it. */
function epeLimit(User $user, Taxonomy $category): void
{
    app(Tenancy::class)->enter(1, fn () => MemberCategoryScope::query()->create(['user_id' => $user->id, 'taxonomy_id' => $category->id]));
}

/** What the browser calls the item's kind. */
function epeKind(Entry|Product $item): string
{
    return $item instanceof Product ? 'product' : 'entry';
}

/** Somebody who may change every page, post and product of website $site. */
function epeEditorOfAll(string $name, int $site = 1): User
{
    return epeMember($name, ['entries.view', 'entries.edit.any', 'catalog.view', 'catalog.manage'], $site);
}

/** @param  array<string, mixed>  $fields */
function epeSend(string $what, User $user, array $fields): TestResponse
{
    epeFresh();

    return test()->actingAs($user->fresh() ?? $user)->post('http://a.test/admin/edit-presence'.($what === 'leave' ? '/leave' : ''), $fields, ['Accept' => 'application/json']);
}

function epeBeat(User $user, string $ulid, string $kind = 'entry'): TestResponse
{
    return epeSend('beat', $user, ['kind' => $kind, 'ulid' => $ulid]);
}

/** @return list<int> the people with a row, read past the row security */
function epePeople(): array
{
    return DB::connection('pgsql_admin')->table('edit_sessions')->orderBy('id')->pluck('user_id')->all();
}

function epeRefused(TestResponse $response): void
{
    $response->assertNotFound();
    expect((string) $response->getContent())->toBe('');
}

/**
 * The answer to a beat on a page or a post: these others, the mark of what is stored, and nothing more.
 *
 * @param  list<array{name: string, since: string}>  $others
 */
function epeOthers(TestResponse $response, array $others): void
{
    $answer = $response->assertOk()->json();
    expect(array_keys($answer))->toBe(['others', 'mark'])
        ->and($answer['others'])->toBe($others)
        ->and($answer['mark'])->toMatch('/^[0-9a-f]{20}$/');
}

it('tells an editor who else is there and since when, in the website\'s own time, and nothing more', function (): void {
    [$hoa, $minh] = [epeMember('Lê Hoa'), epeMember('Trần Minh')];
    $page = epePage();
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'general', 'key' => 'timezone', 'value' => ['tz' => 'Asia/Tokyo']]));

    epeOthers(epeBeat($hoa, $page->ulid), []);
    $this->travel(20)->seconds();
    epeOthers(epeBeat($minh, $page->ulid), [['name' => 'Lê Hoa', 'since' => '2026-12-24T12:42:00+09:00']]);
    epeOthers(epeBeat($hoa, $page->ulid), [['name' => 'Trần Minh', 'since' => '2026-12-24T12:42:20+09:00']]);
});

it('takes the website from the address and the person from the sign-in, whatever else is sent', function (): void {
    [$hoa, $minh] = [epeMember('Lê Hoa'), epeMember('Trần Minh')];
    $page = epePage();

    epeSend('beat', $hoa, ['kind' => 'entry', 'ulid' => $page->ulid, 'user_id' => $minh->id, 'site_id' => 2])->assertOk();

    $row = DB::connection('pgsql_admin')->table('edit_sessions')->sole();
    expect([$row->site_id, $row->entry_id, $row->product_id, $row->user_id])->toBe([1, $page->id, null, $hoa->id]);
});

it('writes one row a beat and nothing else', function (): void {
    $hoa = epeMember('Lê Hoa');
    $page = epePage();
    epeBeat($hoa, $page->ulid)->assertOk();
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = Str::before($query->sql, ' (');
        }
    });

    $this->travel(30)->seconds();
    epeBeat($hoa, $page->ulid)->assertOk();

    expect($writes)->toBe(['insert into "edit_sessions"']);
});

it('refuses whoever may only look, and an author on a colleague\'s page', function (): void {
    $hoa = epeMember('Lê Hoa');
    $page = epePage(author: $hoa);

    epeRefused(epeBeat(epeMember('Chỉ Xem', ['entries.view']), $page->ulid));
    $author = epeMember('Tác Giả', ['entries.view', 'entries.edit.own']);
    epeRefused(epeBeat($author, $page->ulid));
    expect(epePeople())->toBe([]);

    epeBeat($author, epePage(author: $author)->ulid)->assertOk();
});

it('stops counting a member at the beat after they lose the right to edit', function (): void {
    [$hoa, $minh] = [epeMember('Lê Hoa'), epeMember('Trần Minh')];
    $page = epePage();
    epeBeat($hoa, $page->ulid)->assertOk();
    epeRights($hoa, ['entries.view']);

    epeRefused(epeBeat($hoa, $page->ulid));

    expect(epePeople())->toBe([]);
    epeOthers(epeBeat($minh, $page->ulid), []);
});

it('stops naming a member removed from the website at once, and lets none of their beats in', function (): void {
    [$hoa, $minh] = [epeMember('Lê Hoa'), epeMember('Trần Minh')];
    $page = epePage();
    epeBeat($hoa, $page->ulid)->assertOk();
    epeRights($hoa, []);

    epeOthers(epeBeat($minh, $page->ulid), []);
    epeBeat($hoa, $page->ulid)->assertForbidden();
});

it('answers one same empty 404 for an item it does not find', function (Closure $fields): void {
    epeProducts();
    epeRefused(epeSend('beat', epeEditorOfAll('Lê Hoa'), $fields()));
    expect(epePeople())->toBe([]);
})->with([
    'a page said to be a product' => [fn (): array => ['kind' => 'product', 'ulid' => epePage()->ulid]],
    'a ulid nobody has' => [fn (): array => ['kind' => 'entry', 'ulid' => (string) Str::ulid()]],
    'a number' => [fn (): array => ['kind' => 'entry', 'ulid' => (string) epePage()->id]],
    'a list for a ulid' => [fn (): array => ['kind' => 'entry', 'ulid' => [epePage()->ulid]]],
    'a ulid with a zero byte' => [fn (): array => ['kind' => 'entry', 'ulid' => epePage()->ulid."\0x"]],
    'a kind there is not' => [fn (): array => ['kind' => 'media', 'ulid' => epePage()->ulid]],
    'a list for a kind' => [fn (): array => ['kind' => ['entry'], 'ulid' => epePage()->ulid]],
    'nothing' => [fn (): array => []],
]);

it('stops counting the editors of an item in the Trash, each at their own next beat or leave', function (string $what): void {
    epeProducts();
    [$hoa, $minh, $ha] = [epeEditorOfAll('Lê Hoa'), epeEditorOfAll('Trần Minh'), epeEditorOfAll('Vũ Hà')];
    $item = epeItem($what);
    foreach ([$hoa, $minh, $ha] as $user) {
        epeBeat($user, $item->ulid, epeKind($item))->assertOk();
    }
    app(Tenancy::class)->enter(1, fn () => $item->delete());

    epeRefused(epeBeat($hoa, $item->ulid, epeKind($item)));
    expect(epePeople())->toBe([$minh->id, $ha->id]);
    epeSend('leave', $minh, ['kind' => epeKind($item), 'ulid' => $item->ulid])->assertNoContent();
    expect(epePeople())->toBe([$ha->id]);

    // taken back out of it, the item can be worked on again
    app(Tenancy::class)->enter(1, fn () => $item->restore());
    epeBeat($hoa, $item->ulid, epeKind($item))->assertOk()->assertJsonPath('others', [['name' => 'Vũ Hà', 'since' => '2026-12-24T10:42:00+07:00']]);
})->with(['page', 'post', 'product']);

it('refuses an item of another website, and leaves the caller\'s own row there alone', function (string $what, bool $trashed): void {
    epeProducts();
    $hoa = epeEditorOfAll('Lê Hoa');
    app(Tenancy::class)->enter(2, fn () => grantRole($hoa, 'editor-there', ['entries.view', 'entries.edit.any', 'catalog.view', 'catalog.manage']));
    $item = epeItem($what, 2);
    app(Tenancy::class)->enter(2, function () use ($item, $hoa, $trashed): void {
        app(EditPresence::class)->touch($item instanceof Product ? EditTargetKind::Product : EditTargetKind::Entry, $item->id, $hoa);
        if ($trashed) {
            $item->delete();
        }
    });

    epeRefused(epeBeat($hoa, $item->ulid, epeKind($item)));
    epeSend('leave', $hoa, ['kind' => epeKind($item), 'ulid' => $item->ulid])->assertNoContent();
    expect(epePeople())->toBe([$hoa->id]);
})->with(['page', 'post', 'product'])->with(['there' => false, 'in the Trash there' => true]);

it('counts a member limited to some categories only on what is filed inside them', function (string $what, string $vocabulary): void {
    epeProducts();
    $inside = epeCategory($vocabulary, 'Khuôn');
    $below = epeCategory($vocabulary, 'Khuôn nhỏ', $inside);
    $outside = epeCategory($vocabulary, 'Đồ gá');
    $hoa = epeEditorOfAll('Lê Hoa');
    epeLimit($hoa, $inside);

    foreach ([$outside, null] as $category) {
        epeRefused(epeBeat($hoa, epeItem($what, category: $category)->ulid, $what === 'product' ? 'product' : 'entry'));
    }
    expect(epePeople())->toBe([]);

    $item = epeItem($what, category: $below);
    epeBeat($hoa, $item->ulid, epeKind($item))->assertOk();
    expect(epePeople())->toBe([$hoa->id]);

    // filed elsewhere by a colleague while it is open
    app(Tenancy::class)->enter(1, fn () => $item->assignCategories([$outside->id]));
    epeRefused(epeBeat($hoa, $item->ulid, epeKind($item)));
    expect(epePeople())->toBe([]);
})->with(['posts' => ['post', CategoryScopes::POSTS], 'products' => ['product', CategoryScopes::PRODUCTS]]);

it('refuses a page to a member limited to some categories: a page is filed under none', function (): void {
    $hoa = epeEditorOfAll('Lê Hoa');
    epeLimit($hoa, epeCategory(CategoryScopes::POSTS, 'Tin tức'));

    epeRefused(epeBeat($hoa, epeItem('page')->ulid));
});

it('judges the right to edit by nothing it has not read', function (string $what, ?string $vocabulary, array $rights): void {
    epeProducts();
    $category = $vocabulary === null ? null : epeCategory($vocabulary, 'Khuôn');
    $hoa = epeMember('Lê Hoa', $rights);
    if ($category !== null) {
        epeLimit($hoa, $category);
    }
    $item = epeItem($what, category: $category);
    if (in_array('entries.edit.own', $rights, true)) {
        app(Tenancy::class)->enter(1, fn () => $item->update(['author_id' => $hoa->id]));
    }

    // a column the beat does not read is null to the policies: none of them may ask for one
    $unread = [];
    Model::preventAccessingMissingAttributes();
    Model::handleMissingAttributeViolationUsing(function (Model $model, string $key) use (&$unread): mixed {
        if ($model instanceof Entry || $model instanceof Product) {
            $unread[] = $key;
        }

        return null;
    });
    try {
        epeBeat($hoa, $item->ulid, epeKind($item))->assertOk();
    } finally {
        Model::preventAccessingMissingAttributes(false);
        Model::handleMissingAttributeViolationUsing(null);
    }
    expect($unread)->toBe([]);
})->with([
    'their own post' => ['post', CategoryScopes::POSTS, ['entries.view', 'entries.edit.own']],
    'anyone\'s post' => ['post', CategoryScopes::POSTS, ['entries.view', 'entries.edit.any']],
    'anyone\'s page' => ['page', null, ['entries.view', 'entries.edit.any']],
    'a product' => ['product', CategoryScopes::PRODUCTS, ['catalog.view', 'catalog.manage']],
]);

it('costs a flat number of queries, however many people have the item open', function (string $what, string $vocabulary, int $most): void {
    epeProducts();
    $category = epeCategory($vocabulary, 'Khuôn');
    $hoa = epeEditorOfAll('Lê Hoa');
    epeLimit($hoa, $category);      // the longest way: the item's category and the member's limits are read too
    $item = epeItem($what, category: $category);
    $beat = function () use ($hoa, $item): int {
        epeFresh();
        $this->actingAs($hoa->fresh() ?? $hoa);

        return countQueries(fn () => $this->post('http://a.test/admin/edit-presence', ['kind' => epeKind($item), 'ulid' => $item->ulid], ['Accept' => 'application/json'])->assertOk());
    };
    $beat();    // the day's first visit is noted once
    epeBeat(epeEditorOfAll('Trần Minh'), $item->ulid, epeKind($item))->assertOk();
    $withOne = $beat();

    foreach (['Vũ Hà', 'Bùi An', 'Đỗ Lan'] as $name) {
        epeBeat(epeEditorOfAll($name), $item->ulid, epeKind($item))->assertOk();
    }

    expect($beat())->toBe($withOne)
        ->and($withOne)->toBeLessThanOrEqual($most);
})->with(['a post' => ['post', CategoryScopes::POSTS, 15], 'a product' => ['product', CategoryScopes::PRODUCTS, 17]]);

it('counts the editors of a product for whoever manages products, while the plan has them', function (): void {
    [$hoa, $minh] = [epeMember('Lê Hoa', ['catalog.view', 'catalog.manage']), epeMember('Trần Minh', ['catalog.view', 'catalog.manage'])];
    $product = app(Tenancy::class)->enter(1, fn (): Product => Product::query()->create(['status' => 'draft']));

    epeRefused(epeBeat($hoa, $product->ulid, 'product'));

    app(Tenancy::class)->enter(1, fn () => SiteModule::query()->create(['module_key' => 'catalog', 'enabled' => true]));
    epeBeat($hoa, $product->ulid, 'product')->assertOk();
    epeBeat($minh, $product->ulid, 'product')->assertExactJson(['others' => [['name' => 'Lê Hoa', 'since' => '2026-12-24T10:42:00+07:00']]]);
    epeRefused(epeBeat(epeMember('Chỉ Xem', ['catalog.view', 'entries.edit.any']), $product->ulid, 'product'));
});

it('takes away the caller\'s own row on leave, also when they may no longer edit, and says the same whatever is sent', function (): void {
    [$hoa, $minh] = [epeMember('Lê Hoa'), epeMember('Trần Minh')];
    $page = epePage();
    epeBeat($hoa, $page->ulid)->assertOk();
    epeBeat($minh, $page->ulid)->assertOk();

    foreach ([['kind' => 'entry', 'ulid' => epePage(2)->ulid], ['kind' => 'x', 'ulid' => ['x']], []] as $fields) {
        epeSend('leave', $hoa, $fields)->assertNoContent();
    }
    expect(epePeople())->toBe([$hoa->id, $minh->id]);

    epeRights($hoa, ['entries.view']);
    epeSend('leave', $hoa, ['kind' => 'entry', 'ulid' => $page->ulid])->assertNoContent();
    expect(epePeople())->toBe([$minh->id]);
});

it('keeps a member with many tabs under its limit, and its limit apart from the others', function (): void {
    [$hoa, $minh] = [epeMember('Lê Hoa'), epeMember('Trần Minh')];
    $page = epePage();
    $key = md5(EditPresenceController::LIMITER.$hoa->id);
    RateLimiter::clear($key);

    // twenty tabs, each beating twice a minute and closed in the same minute
    foreach (range(1, 20 * 3) as $_) {
        RateLimiter::hit($key);
    }
    epeBeat($hoa, $page->ulid)->assertOk();
    expect(RateLimiter::attempts($key))->toBe(61);
    foreach (range(62, EditPresenceController::PER_MINUTE) as $_) {
        RateLimiter::hit($key);
    }

    epeBeat($hoa, $page->ulid)->assertStatus(429);
    epeSend('leave', $hoa, ['kind' => 'entry', 'ulid' => $page->ulid])->assertStatus(429);
    epeBeat($minh, $page->ulid)->assertOk();
    // the unnamed limits (throttle:20,1 …) share one count per member; the beats are not in it
    expect(RateLimiter::attempts(sha1((string) $hoa->id)))->toBe(0);
});

it('needs a sign-in, membership and the form token', function (): void {
    $page = epePage();
    $this->post('http://a.test/admin/edit-presence', ['kind' => 'entry', 'ulid' => $page->ulid], ['Accept' => 'application/json'])->assertRedirect(route('admin.login'));
    epeSend('beat', epeMember('Bình', site: 2), ['kind' => 'entry', 'ulid' => $page->ulid])->assertForbidden();

    foreach (['admin.edit-presence.beat', 'admin.edit-presence.leave'] as $name) {
        $route = Route::getRoutes()->getByName($name);
        expect($route?->gatherMiddleware())->toContain('web', 'auth', 'tenant.member', 'throttle:'.EditPresenceController::LIMITER)
            ->and($route?->excludedMiddleware())->toBe([])
            ->and($route?->methods())->toBe(['POST']);
    }
    expect(epePeople())->toBe([]);
});

it('leaves the message kept for the next page to that page', function (string $what): void {
    $hoa = epeMember('Lê Hoa');
    $page = epePage();
    $this->withSession(['admin.notice' => 'Đã lưu', '_flash' => ['old' => ['admin.notice'], 'new' => []]]);

    epeSend($what, $hoa, ['kind' => 'entry', 'ulid' => $page->ulid])->assertSuccessful();

    expect(session('admin.notice'))->toBe('Đã lưu')->and(session('_flash.old'))->toBe(['admin.notice']);
})->with(['beat', 'leave']);

it('answers 404 when the page is deleted for good between finding it and writing the row', function (): void {
    $hoa = epeMember('Lê Hoa');
    $page = epePage();
    Entry::retrieved(function (Entry $entry): void {
        DB::connection('pgsql_admin')->table('entries')->where('id', $entry->id)->delete();
    });

    epeRefused(epeBeat($hoa, $page->ulid));
    expect(epePeople())->toBe([]);
});

it('shows a support session as the platform\'s staff, beside the member it is signed in as', function (): void {
    Notification::fake();
    Mail::fake();
    [$owner, $minh] = [epeMember('Chủ Website', ['entries.view', 'entries.edit.any', 'users.manage']), epeMember('Trần Minh')];
    $staff = User::factory()->create(['name' => 'Phúc Kỹ Thuật']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    epeFresh();
    $page = epePage();

    // the member has the page open on their own computer
    app(Tenancy::class)->enter(1, fn () => app(EditPresence::class)->touch(EditTargetKind::Entry, $page->id, $owner));
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $owner, 'Khách nhờ sửa trang chủ', 30, 'Mozilla/5.0 (support desk)');
    epeFresh();
    $this->withHeader('User-Agent', 'Mozilla/5.0 (support desk)')->get("http://a.test/admin/support/enter?token={$token}")->assertStatus(303);

    epeFresh();
    $this->post('http://a.test/admin/edit-presence', ['kind' => 'entry', 'ulid' => $page->ulid], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('others.*.name', ['Chủ Website']);
    expect(epePeople())->toBe([$owner->id, $staff->id]);

    // the goodbye takes the staff member's row, never the member's
    epeFresh();
    $this->post('http://a.test/admin/edit-presence/leave', ['kind' => 'entry', 'ulid' => $page->ulid])->assertNoContent();
    expect(epePeople())->toBe([$owner->id]);

    epeFresh();
    $this->post('http://a.test/admin/edit-presence', ['kind' => 'entry', 'ulid' => $page->ulid], ['Accept' => 'application/json'])->assertOk();
    $this->flushSession();
    $names = epeBeat($minh, $page->ulid)->assertOk()->json('others.*.name');
    expect($names)->toBe(['Chủ Website', __('admin.support.staff')]);
});
