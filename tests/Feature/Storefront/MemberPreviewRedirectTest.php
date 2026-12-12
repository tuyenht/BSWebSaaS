<?php

use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * A public address that answers 404 only because what it names is not on the website yet — its
 * language is switched on for editors but not open to visitors, or the page, post or product is not
 * published — sends a signed-in member of the website who may preview it to the admin's preview
 * (302, addressed by ulid, with the language, never kept at the edge). Everyone else keeps the same
 * 404: a visitor, a session cookie with no one behind it, a member of another website, a member
 * without the right, a member whose session the admin would no longer let on (ended, or from an
 * address the website's admin refuses). A visitor with no session cookie costs not one query more.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog(1);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    seedHomepage(1, 'Trang chủ A');
    seedHomepage(2, 'Trang chủ B');
    // English is switched on for the editors of website A, not open to its visitors yet
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => false, 'created_at' => now(), 'updated_at' => now()]);
});

/**
 * Website A's published post with a published English version at /en/cnc-machine-operator, a draft
 * page at /ban-nhap (it was published once: its route stays) and a draft product at /may-han-tig.
 *
 * @return array{post: Entry, draft: Entry, product: Product}
 */
function mprSeed(): array
{
    return app(Tenancy::class)->enter(1, function (): array {
        $post = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subDay(), 'meta' => []]);
        $post->translations()->create(['locale' => 'vi', 'title' => 'Thợ vận hành máy CNC', 'slug' => 'tho-van-hanh-may-cnc', 'status' => 'published', 'body' => ['blocks' => []]]);
        $post->translations()->create(['locale' => 'en', 'title' => 'CNC machine operator', 'slug' => 'cnc-machine-operator', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/tho-van-hanh-may-cnc', 'entry_id' => $post->id]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/cnc-machine-operator', 'entry_id' => $post->id]);

        $draft = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => []]);
        $draft->translations()->create(['locale' => 'vi', 'title' => 'Trang nháp', 'slug' => 'ban-nhap', 'status' => 'draft', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/ban-nhap', 'entry_id' => $draft->id]);

        $product = Product::query()->create(['status' => 'draft']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Máy hàn TIG', 'slug' => 'may-han-tig']);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/may-han-tig', 'product_id' => $product->id]);

        return ['post' => $post->fresh() ?? $post, 'draft' => $draft->fresh() ?? $draft, 'product' => $product->fresh() ?? $product];
    });
}

/** A member of $site holding $permissions. */
function mprMember(int $site, array $permissions): User
{
    return blockLibraryUser($site, 'mpr-'.md5(implode(',', $permissions)), $permissions);
}

/** A request that brings the session cookie, signed in as $user when one is given. */
function mprGet(mixed $test, string $url, ?User $user = null): TestResponse
{
    if ($user !== null) {
        $test->actingAs($user);
    }

    return $test->withCookie((string) config('session.cookie'), 'session')->get($url);
}

/** A fresh request cycle in the same test (scoped bindings and cached controllers forgotten). */
function mprFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();
}

/** Website A's admin opens only from 203.0.113.0/24 («Giới hạn nơi được vào trang quản trị»). */
function mprLimitAdmin(): void
{
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => AdminAddressLimit::GROUP, 'key' => AdminAddressLimit::KEY],
        ['value' => ['on' => true, 'entries' => [['address' => '203.0.113.0/24', 'note' => '']]]],
    ));
}

/** The next requests come from $ip (the address the app sees, as Caddy hands it over). */
function mprFrom(mixed $test, string $ip): mixed
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip]);
}

/** The 404 page without what differs from one request to the next (the script nonce). */
function mpr404(TestResponse $response): string
{
    $response->assertNotFound();
    expect($response->headers->has('Location'))->toBeFalse();

    return (string) preg_replace('/nonce="[^"]*"/', 'nonce=""', (string) $response->getContent());
}

it('sends a member who may preview it to the preview of a language not open to visitors', function (): void {
    ['post' => $post] = mprSeed();
    $member = mprMember(1, ['entries.view', 'entries.edit.any']);

    $response = mprGet($this, 'http://a.test/en/cnc-machine-operator', $member);

    $response->assertStatus(302)->assertRedirect('/admin/content/'.$post->ulid.'/preview?locale=en');
    expect((string) $response->headers->get('Location'))->not->toContain('/'.$post->id.'/')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    // the preview opens the English version for that member
    mprFresh();
    $this->actingAs($member)->get((string) $response->headers->get('Location'))->assertOk()->assertSee('CNC machine operator');
});

it('sends a member who may preview it to the preview of an unpublished page', function (): void {
    ['draft' => $draft] = mprSeed();
    $member = mprMember(1, ['entries.view', 'entries.edit.any']);

    mprGet($this, 'http://a.test/ban-nhap', $member)
        ->assertStatus(302)->assertRedirect('/admin/content/'.$draft->ulid.'/preview?locale=vi');
});

it('sends a member who manages products to the preview of an unpublished product', function (): void {
    ['product' => $product] = mprSeed();
    $member = mprMember(1, ['catalog.view', 'catalog.manage']);

    $response = mprGet($this, 'http://a.test/may-han-tig', $member);

    $response->assertStatus(302)->assertRedirect('/admin/catalog/'.$product->ulid.'/preview?locale=vi');
    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('gives everyone else the same 404 a visitor gets', function (string $url, Closure $as): void {
    mprSeed();
    $visitor = mpr404($this->get($url));
    mprFresh();

    expect(mpr404($as($this, $url)))->toBe($visitor);
})->with([
    'a language not open to visitors' => ['http://a.test/en/cnc-machine-operator'],
    'an unpublished page' => ['http://a.test/ban-nhap'],
    'an unpublished product' => ['http://a.test/may-han-tig'],
])->with([
    'a session cookie with no one signed in' => [fn ($test, string $url) => mprGet($test, $url)],
    'an account with no role here' => [fn ($test, string $url) => mprGet($test, $url, User::factory()->create())],
    'a member of another website' => [fn ($test, string $url) => mprGet($test, $url, mprMember(2, ['entries.view', 'entries.edit.any', 'catalog.view', 'catalog.manage']))],
    'a member without the right to preview' => [fn ($test, string $url) => mprGet($test, $url, mprMember(1, ['media.view']))],
    'a member who may only view' => [fn ($test, string $url) => mprGet($test, $url, mprMember(1, ['entries.view', 'catalog.view']))],
]);

it('keeps the 404 for a member who may see entries but not products, and the reverse', function (): void {
    mprSeed();

    mpr404(mprGet($this, 'http://a.test/may-han-tig', mprMember(1, ['entries.view', 'entries.edit.any'])));
    mprFresh();
    mpr404(mprGet($this, 'http://a.test/ban-nhap', mprMember(1, ['catalog.view', 'catalog.manage'])));
});

it('never resolves another website\'s item for a member of this one', function (): void {
    mprSeed();
    $member = mprMember(2, ['entries.view', 'entries.edit.any', 'catalog.view', 'catalog.manage']);

    // website B has neither the address nor the language: its member gets its 404
    mpr404(mprGet($this, 'http://b.test/ban-nhap', $member));
    mprFresh();
    mpr404(mprGet($this, 'http://b.test/en/cnc-machine-operator', $member));
});

it('keeps a published page as it is for a member, and a missing address a 404', function (): void {
    mprSeed();
    $member = mprMember(1, ['entries.view', 'entries.edit.any']);

    mprGet($this, 'http://a.test/tho-van-hanh-may-cnc', $member)->assertOk()->assertSee('Thợ vận hành máy CNC');
    mprFresh();
    mpr404(mprGet($this, 'http://a.test/en/khong-co-trang-nay', $member));
});

it('reads nothing more for a visitor with no session cookie', function (): void {
    mprSeed();
    $this->get('http://a.test/khong-co-trang-nay')->assertNotFound();   // warm the per-process caches

    $run = function (string $url): array {
        mprFresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->get($url)->assertNotFound();

            return array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    $missing = $run('http://a.test/khong-co-trang-nay');
    $hidden = $run('http://a.test/en/cnc-machine-operator');

    // the same reads as an address that names nothing, and no account, role or second route lookup
    expect(count($hidden))->toBe(count($missing))
        ->and(collect($hidden)->filter(fn (string $sql): bool => str_contains($sql, '"users"') || str_contains($sql, 'roles'))->all())->toBe([]);
});

it('keeps the 404 for an item in the Trash', function (string $url, array $permissions, string $item): void {
    $seeded = mprSeed();
    app(Tenancy::class)->enter(1, fn () => $seeded[$item]->delete());

    mpr404(mprGet($this, $url, mprMember(1, $permissions)));
})->with([
    'a page' => ['http://a.test/ban-nhap', ['entries.view', 'entries.edit.any'], 'draft'],
    'a product' => ['http://a.test/may-han-tig', ['catalog.view', 'catalog.manage'], 'product'],
]);

it('keeps the 404 for a product when the website\'s plan has no catalog', function (): void {
    mprSeed();
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->where('module_key', 'catalog')->update(['enabled' => false]);

    mpr404(mprGet($this, 'http://a.test/may-han-tig', mprMember(1, ['catalog.view', 'catalog.manage'])));
});

it('sends a member limited to some product categories only to the preview of a product inside them', function (): void {
    ['product' => $outside] = mprSeed();
    [$inside, $limit] = app(Tenancy::class)->enter(1, function () use ($outside): array {
        $limit = app(CreateTaxonomy::class)->handle('product_cat', null, new TaxonomyData(names: ['vi' => 'Máy cắt']));
        $product = Product::query()->create(['status' => 'draft']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Máy cắt plasma', 'slug' => 'may-cat-plasma']);
        $product->assignCategories([$limit->id]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/may-cat-plasma', 'product_id' => $product->id]);
        // the draft welder sits in a category outside the member's limit
        $outside->assignCategories([app(CreateTaxonomy::class)->handle('product_cat', null, new TaxonomyData(names: ['vi' => 'Máy hàn']))->id]);

        return [$product->fresh() ?? $product, $limit->id];
    });
    $member = mprMember(1, ['catalog.view', 'catalog.manage']);
    DB::connection('pgsql_admin')->table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $member->id, 'taxonomy_id' => $limit]);

    mprGet($this, 'http://a.test/may-cat-plasma', $member)
        ->assertStatus(302)->assertRedirect('/admin/catalog/'.$inside->ulid.'/preview?locale=vi');
    mprFresh();
    mpr404(mprGet($this, 'http://a.test/may-han-tig', $member));
});

it('keeps the 404 for a member whose session has ended', function (Closure $ended): void {
    ['draft' => $draft] = mprSeed();
    $member = mprMember(1, ['entries.view', 'entries.edit.any']);
    $sid = Str::random(40);

    // the same session, still valid, is sent to the preview
    $this->actingAs($member)->withCookie((string) config('session.cookie'), $sid)->get('http://a.test/ban-nhap')
        ->assertStatus(302)->assertRedirect('/admin/content/'.$draft->ulid.'/preview?locale=vi');
    mprFresh();

    $ended($this, $member, $sid);

    mpr404($this->actingAs($member->fresh() ?? $member)->withCookie((string) config('session.cookie'), $sid)->get('http://a.test/ban-nhap'));
})->with([
    'its password changed after it signed in' => [function ($test, User $member): void {
        $test->withSession(['password_hash_web' => $member->getAuthPassword()]);
        $member->forceFill(['password' => Hash::make('mat-khau-moi-123')])->save();
    }],
    'signed out from another device' => [fn ($test, User $member, string $sid) => app(SignedInDevices::class)->forget($member->id, SignedInDevices::keyOf($sid))],
    'a support session whose time is up' => [fn ($test, User $member) => $test->withSession(['support_session' => [
        'staff_id' => User::factory()->create()->id, 'staff_label' => 'Nhân viên', 'member_id' => $member->id, 'reason' => 'Hỗ trợ',
        'site_id' => 1, 'expires_at' => now()->subMinute()->getTimestamp(), 'session_ulid' => null,
    ]])],
]);

it('answers a cookie holder who may not preview it exactly as a visitor with no cookie, headers included', function (Closure $as): void {
    mprSeed();
    /** Status, headers and page, without what differs from one request to the next (the date, the nonce, the session cookie itself). */
    $seen = function (TestResponse $response): array {
        $page = mpr404($response);
        $headers = collect($response->headers->all())
            ->except(['date', 'set-cookie'])
            ->map(fn (array $values): array => array_map(fn (?string $value): string => (string) preg_replace("/'nonce-[^']*'/", "'nonce-'", (string) $value), $values))
            // the same directives, in whichever order the session middleware wrote them
            ->map(fn (array $values, string $name): array => $name === 'cache-control' ? array_map(fn (string $value): string => collect(explode(',', $value))->map(fn (string $d): string => trim($d))->sort()->implode(', '), $values) : $values)
            ->sortKeys()->all();

        return ['status' => $response->getStatusCode(), 'headers' => $headers, 'page' => $page];
    };

    $visitor = $seen($this->get('http://a.test/en/cnc-machine-operator'));
    mprFresh();
    $holder = $as($this, 'http://a.test/en/cnc-machine-operator');

    expect($seen($holder))->toBe($visitor);
})->with([
    'a session cookie with no one signed in' => [fn ($test, string $url) => mprGet($test, $url)],
    'an account with no role here' => [fn ($test, string $url) => mprGet($test, $url, User::factory()->create())],
    'a member of another website' => [fn ($test, string $url) => mprGet($test, $url, mprMember(2, ['entries.view', 'entries.edit.any', 'catalog.view', 'catalog.manage']))],
    'a member without the right to preview' => [fn ($test, string $url) => mprGet($test, $url, mprMember(1, ['media.view']))],
    'a member from an address the website\'s admin refuses' => [function ($test, string $url) {
        mprLimitAdmin();

        return mprGet(mprFrom($test, '198.51.100.8'), $url, mprMember(1, ['entries.view', 'entries.edit.any']));
    }],
]);

it('sends a member to the preview only from an address the website\'s admin lets in', function (): void {
    ['post' => $post, 'draft' => $draft, 'product' => $product] = mprSeed();
    mprLimitAdmin();
    $member = mprMember(1, ['entries.view', 'entries.edit.any', 'catalog.view', 'catalog.manage']);
    $previews = [
        'http://a.test/en/cnc-machine-operator' => '/admin/content/'.$post->ulid.'/preview?locale=en',
        'http://a.test/ban-nhap' => '/admin/content/'.$draft->ulid.'/preview?locale=vi',
        'http://a.test/may-han-tig' => '/admin/catalog/'.$product->ulid.'/preview?locale=vi',
    ];

    foreach ($previews as $url => $preview) {
        // from a listed address: the preview, as the admin would open it
        mprGet(mprFrom($this, '203.0.113.24'), $url, $member)->assertStatus(302)->assertRedirect($preview);
        mprFresh();

        // from anywhere else: the visitor's 404, nothing of the item
        $page = mpr404(mprGet(mprFrom($this, '198.51.100.8'), $url, $member));
        expect($page)->not->toContain($post->ulid)->not->toContain($draft->ulid)->not->toContain($product->ulid);
        mprFresh();
    }
});

it('sends a platform operator to the preview, and keeps the 404 from an address the website\'s admin refuses', function (): void {
    ['draft' => $draft] = mprSeed();
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $operator = $operator->fresh() ?? $operator;

    mprGet($this, 'http://a.test/ban-nhap', $operator)
        ->assertStatus(302)->assertRedirect('/admin/content/'.$draft->ulid.'/preview?locale=vi');
    mprFresh();

    // the admin's address limit holds for a platform account outside a support session too
    mprLimitAdmin();
    mpr404(mprGet(mprFrom($this, '198.51.100.8'), 'http://a.test/ban-nhap', $operator));
});

it('sends a member signed in by «remember me» to the preview while the cookie names their password, and keeps the 404 once it does not', function (): void {
    ['draft' => $draft] = mprSeed();
    $member = mprMember(1, ['entries.view', 'entries.edit.any']);
    $member->forceFill(['remember_token' => Str::random(60)])->save();
    $guard = Auth::guard('web');
    $recaller = fn (User $user): string => $user->id.'|'.$user->getRememberToken().'|'.$guard->hashPasswordForCookie($user->getAuthPassword());
    $get = fn (User $user): TestResponse => $this->withCookie((string) config('session.cookie'), Str::random(40))
        ->withCookie($guard->getRecallerName(), $recaller($user))->get('http://a.test/ban-nhap');

    // signed in from the cookie alone (no one in the session): the preview
    $response = $get($member);
    $response->assertStatus(302)->assertRedirect('/admin/content/'.$draft->ulid.'/preview?locale=vi');
    // the next request starts from the cookie alone again (the test's session store keeps what the sign-in put in it)
    mprFresh();
    Auth::forgetGuards();
    $this->flushSession();

    // the password changed since the cookie was written: the visitor's 404
    $old = $recaller($member);
    $member->forceFill(['password' => Hash::make('mat-khau-moi-123')])->save();
    mpr404($this->withCookie((string) config('session.cookie'), Str::random(40))
        ->withCookie($guard->getRecallerName(), $old)->get('http://a.test/ban-nhap'));
});
