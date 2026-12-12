<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * A public address that answers 404 only because what it names is not on the website yet — its
 * language is switched on for editors but not open to visitors, or the page, post or product is not
 * published — sends a signed-in member of the website who may preview it to the admin's preview
 * (302, addressed by ulid, with the language, never kept at the edge). Everyone else keeps the same
 * 404: a visitor, a session cookie with no one behind it, a member of another website, a member
 * without the right. A visitor with no session cookie costs not one query more.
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
