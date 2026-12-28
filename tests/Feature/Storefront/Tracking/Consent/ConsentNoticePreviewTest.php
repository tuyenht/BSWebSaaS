<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Http\Controllers\RecordConsent;
use App\Modules\Storefront\Tracking\Consent\ConsentBanner;
use App\Modules\Storefront\Tracking\Consent\ConsentNoticeDraft;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * «Xem trước trên website» of the cookie notice: the words a member is still editing are held for ten
 * minutes for that member on that website (ConsentNoticeDraft, settings.manage to write or read them),
 * and the preview draws the website's home page in the admin's preview mode with the bar in those words,
 * in the language asked for. The bar there is inert: the page says so to resources/js/sf-consent.js
 * (`i` in its config), which then sends nothing and writes no cookie (tests/js/sf-consent.test.mjs), no
 * tag runs, and a choice sent under the preview's version is refused by the website all the same. With no
 * draft (none written, or older than ten minutes) the bar shows the published words. Visitors' pages
 * stay exactly as they were.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    seedHomepage(1, 'Trang chủ Ánh Kim Hà');
    seedHomepage(2, 'Trang chủ Ước Mơ Sứ');
    cnpTool(1);
    cnpTool(2);
});

/** Switches Google Analytics 4 on for $siteId, with the tracking setting the «Tích hợp» screen saves with it. */
function cnpTool(int $siteId): void
{
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteIntegration::query()->updateOrCreate(
            ['provider' => 'ga4'],
            ['enabled' => true, 'public_id' => 'G-AAAA1111', 'load_strategy' => TrackingProviders::recommendedStrategy('ga4')],
        );
        SiteSetting::query()->updateOrCreate(
            ['group_name' => 'tracking', 'key' => 'config'],
            ['value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]],
        );
    });
}

/** A member of every site in $sites holding $permissions. */
function cnpMember(array $permissions, array $sites = [1]): User
{
    $user = User::factory()->create();
    foreach ($sites as $site) {
        app(Tenancy::class)->enter($site, fn () => grantRole($user, 'role-'.md5(implode(',', $permissions)), $permissions));
    }
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** A website manager: may manage its settings and edit (so preview) its pages. */
function cnpManager(array $sites = [1]): User
{
    return cnpMember(['settings.manage', 'entries.view', 'entries.edit.any'], $sites);
}

/** Runs $run with the draft holder of $siteId, signed in as $user. */
function cnpDrafts(User $user, int $siteId, Closure $run): mixed
{
    app()->forgetScopedInstances();
    app(TeamContext::class)->forget();

    return app(Tenancy::class)->enter($siteId, function () use ($user, $run): mixed {
        test()->actingAs($user);

        return $run(app(ConsentNoticeDraft::class));
    });
}

/** The preview of $host's home page in $locale, signed in as $user, from a clean container as each request is. */
function cnpPreview(object $test, User $user, string $locale = 'vi', string $host = 'a.test'): TestResponse
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();

    return $test->actingAs($user)->get("http://{$host}/admin/settings/integrations/consent-preview?locale={$locale}");
}

/** The config the page gives resources/js/sf-consent.js, decoded. */
function cnpConfig(string $html): ?array
{
    if (preg_match('~data-sf-consent="([^"]*)"~', $html, $m) !== 1) {
        return null;
    }

    return json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), true, 512, JSON_THROW_ON_ERROR);
}

/** Opens English on site 1 (not yet public to visitors) with a home page in it. */
function cnpEnglish(): void
{
    DB::connection('pgsql_admin')->table('site_locales')->insert([
        'site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Tenancy::class)->enter(1, function (): void {
        $home = Entry::query()->where('type', 'page')->firstOrFail();
        $home->translations()->create([
            'locale' => 'en', 'title' => 'Anh Kim Ha home', 'slug' => 'home', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Anh Kim Ha home']]]],
        ]);
    });
}

it('names no Meta or TikTok pixel in the preview, on a website whose visitors get them', function (): void {
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['kind' => 'custom']);
    app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->create(['provider' => 'meta', 'enabled' => true, 'public_id' => '123456789012345', 'load_strategy' => 'now']));

    $html = (string) cnpPreview($this, cnpManager())->assertOk()->getContent();
    expect(cnpConfig($html))->toHaveKey('i')->not->toHaveKey('x')
        ->and($html)->not->toContain('123456789012345');

    auth()->logout();
    app()->forgetScopedInstances();
    $this->flushSession();
    expect((string) $this->get('http://a.test/')->getContent())->toContain('123456789012345');
});

it('draws the home page with the bar in the unsaved words of the language asked for, marked inert', function (): void {
    cnpEnglish();
    $manager = cnpManager();
    cnpDrafts($manager, 1, function (ConsentNoticeDraft $drafts): void {
        $drafts->put('vi', ['title' => 'Bản nháp tiếng Việt']);
        $drafts->put('en', ['title' => 'Cookies at Anh Kim Ha', 'accept' => 'Sure, all of them', 'body' => '  ']);
    });

    $response = cnpPreview($this, $manager, 'en')->assertOk();
    $html = (string) $response->getContent();

    expect(cnpConfig($html))->toBe(['l' => 'en', 'v' => ConsentBanner::PREVIEW_VERSION, 'p' => RecordConsent::PATH, 'g' => ['analytics'], 'i' => 1])
        // the home page of that language, in the admin's preview
        ->and($html)->toContain('Anh Kim Ha home')->toContain('class="sf-preview" role="note"')
        // the bar, its early script and the dialog, in the draft's words over the platform's English defaults
        ->toContain('data-sf-consent-bar hidden>')
        ->toContain('<script data-sf-consent-boot="en:'.ConsentBanner::PREVIEW_VERSION.'">')
        ->toContain('Cookies at Anh Kim Ha')->toContain('>Sure, all of them</button>')
        ->toContain(e(__('storefront.cookie.body', [], 'en')))
        ->toContain('Google Analytics 4')
        ->not->toContain('Bản nháp tiếng Việt')
        // no tag of the website runs in a preview
        ->not->toContain('data-sf-gtag')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');

    // the default language, in its own draft
    $vi = (string) cnpPreview($this, $manager, 'vi')->assertOk()->getContent();
    expect($vi)->toContain('Bản nháp tiếng Việt')->toContain('Trang chủ Ánh Kim Hà')->not->toContain('Cookies at Anh Kim Ha')
        ->and(cnpConfig($vi)['l'] ?? null)->toBe('vi');

    // a language the website does not have answers as missing
    cnpPreview($this, $manager, 'fr')->assertNotFound();
});

it('reads a draft part holding only the spaces of any keyboard as blank, as publishing does', function (string $space): void {
    $manager = cnpManager();
    cnpDrafts($manager, 1, fn (ConsentNoticeDraft $drafts) => $drafts->put('vi', ['title' => $space, 'body' => $space.'Câu riêng'.$space]));

    $html = (string) cnpPreview($this, $manager)->assertOk()->getContent();
    expect($html)->toContain(e(__('storefront.cookie.title', [], 'vi')))
        ->toContain('Câu riêng')->not->toContain($space.'Câu riêng')->not->toContain('Câu riêng'.$space);
})->with(['no-break' => ["\u{00A0}"], 'ideographic' => ["\u{3000}"]]);

it('records no choice and sets no cookie for a preview, and the website refuses a choice made under it', function (): void {
    $manager = cnpManager();
    cnpDrafts($manager, 1, fn (ConsentNoticeDraft $drafts) => $drafts->put('vi', ['title' => 'Bản nháp']));

    $response = cnpPreview($this, $manager)->assertOk();
    $names = array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());
    expect(array_filter($names, fn (string $name): bool => str_contains($name, 'consent')))->toBe([]);

    // even a choice sent anyway under the preview's version stores nothing
    foreach (['127.0.0.1'] as $ip) {
        RateLimiter::clear('consent-ip:'.$ip);
        RateLimiter::clear('consent:1:'.$ip);
    }
    foreach ([['analytics' => true, 'ads' => false, 'functional' => false], ['analytics' => false, 'ads' => false, 'functional' => false]] as $choices) {
        $body = json_encode(['visitor_key' => 'k3y_Of-A-Visitor-0123456789', 'locale' => 'vi', 'version' => ConsentBanner::PREVIEW_VERSION, 'source' => 'banner', 'gpc' => false, 'choices' => $choices], JSON_THROW_ON_ERROR);
        app()->forgetScopedInstances();
        $this->call('POST', 'http://a.test'.RecordConsent::PATH, [], [], [], [
            'CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_LENGTH' => (string) strlen($body),
        ], $body)->assertStatus(422);
    }

    expect(DB::connection('pgsql_admin')->table('consent_records')->count())->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('consent_notices')->where('version', ConsentBanner::PREVIEW_VERSION)->count())->toBe(0);
});

it('shows the published words when there is no draft, or the draft is older than ten minutes', function (): void {
    $this->freezeSecond();
    DB::connection('pgsql_admin')->table('consent_notices')->insert([
        'site_id' => 1, 'locale' => 'vi', 'version' => '2026-12-13',
        'text' => json_encode(['title' => 'Cookie đã xuất bản', 'tools' => ['analytics' => ['Google Analytics 4']]], JSON_THROW_ON_ERROR),
        'created_at' => now(),
    ]);
    $manager = cnpManager();

    expect(cnpPreview($this, $manager)->assertOk()->getContent())->toContain('Cookie đã xuất bản');

    cnpDrafts($manager, 1, fn (ConsentNoticeDraft $drafts) => $drafts->put('vi', ['title' => 'Bản nháp chưa lưu']));
    $this->travel(599)->seconds();
    expect(cnpPreview($this, $manager)->getContent())->toContain('Bản nháp chưa lưu')->not->toContain('Cookie đã xuất bản');

    $this->travel(2)->seconds();
    $html = (string) cnpPreview($this, $manager)->assertOk()->getContent();
    expect($html)->toContain('Cookie đã xuất bản')->not->toContain('Bản nháp chưa lưu')
        // still the preview's own, inert bar
        ->and(cnpConfig($html))->toMatchArray(['v' => ConsentBanner::PREVIEW_VERSION, 'i' => 1])
        ->and(cnpDrafts($manager, 1, fn (ConsentNoticeDraft $drafts) => $drafts->get('vi')))->toBeNull();
});

it('keeps a draft to the member who wrote it and the website it was written on', function (): void {
    $writer = cnpManager([1, 2]);
    $colleague = cnpManager();
    cnpDrafts($writer, 1, fn (ConsentNoticeDraft $drafts) => $drafts->put('vi', ['title' => 'Bản nháp của An']));

    expect(cnpDrafts($writer, 1, fn (ConsentNoticeDraft $drafts) => $drafts->get('vi')))->toBe(['title' => 'Bản nháp của An'])
        ->and(cnpDrafts($writer, 2, fn (ConsentNoticeDraft $drafts) => $drafts->get('vi')))->toBeNull()
        ->and(cnpDrafts($colleague, 1, fn (ConsentNoticeDraft $drafts) => $drafts->get('vi')))->toBeNull();

    // the colleague and the writer's other website see the published (here the default) words
    $theirs = (string) cnpPreview($this, $colleague)->assertOk()->getContent();
    $other = (string) cnpPreview($this, $writer, host: 'b.test')->assertOk()->getContent();
    expect($theirs)->not->toContain('Bản nháp của An')->toContain(e(__('storefront.cookie.title', [], 'vi')))
        ->and($other)->toContain('Trang chủ Ước Mơ Sứ')->not->toContain('Bản nháp của An')->toContain(e(__('storefront.cookie.title', [], 'vi')))
        ->and(cnpPreview($this, $writer)->getContent())->toContain('Bản nháp của An');
});

it('ignores a value held under the member’s own key that names another website or another member', function (): void {
    $reader = cnpManager();
    $other = cnpManager();
    $key = 'consent:notice-draft:1:'.$reader->id.':vi';

    // the key is the reader's: a value naming the reader and this website is read back
    Cache::put($key, ['site' => 1, 'user' => $reader->id, 'text' => ['title' => 'Bản nháp đúng chủ']], ConsentNoticeDraft::TTL);
    expect(cnpDrafts($reader, 1, fn (ConsentNoticeDraft $drafts) => $drafts->get('vi')))->toBe(['title' => 'Bản nháp đúng chủ']);

    foreach (['another website' => ['site' => 2, 'user' => $reader->id], 'another member' => ['site' => 1, 'user' => $other->id]] as $owner) {
        Cache::put($key, [...$owner, 'text' => ['title' => 'Bản nháp lạ chủ']], ConsentNoticeDraft::TTL);

        expect(cnpDrafts($reader, 1, fn (ConsentNoticeDraft $drafts) => $drafts->get('vi')))->toBeNull()
            // the preview falls back to the published (here the default) words
            ->and(cnpPreview($this, $reader)->assertOk()->getContent())->not->toContain('Bản nháp lạ chủ')->toContain(e(__('storefront.cookie.title', [], 'vi')));
    }
});

it('refuses the preview and the draft to a member who may not manage the website’s settings', function (): void {
    $editor = cnpMember(['entries.view', 'entries.edit.any']);
    $manager = cnpManager();
    cnpDrafts($manager, 1, fn (ConsentNoticeDraft $drafts) => $drafts->put('vi', ['title' => 'Bản nháp']));

    cnpPreview($this, $editor)->assertForbidden();
    expect(fn () => cnpDrafts($editor, 1, fn (ConsentNoticeDraft $drafts) => $drafts->put('vi', ['title' => 'X'])))->toThrow(HttpException::class)
        ->and(fn () => cnpDrafts($editor, 1, fn (ConsentNoticeDraft $drafts) => $drafts->get('vi')))->toThrow(HttpException::class);

    // a manager of another website only: not a member here
    cnpPreview($this, cnpManager([2]))->assertForbidden();
});

it('answers as missing to a member who manages the settings but may not preview the home page', function (array $permissions): void {
    $member = cnpMember($permissions);
    cnpDrafts($member, 1, fn (ConsentNoticeDraft $drafts) => $drafts->put('vi', ['title' => 'Bản nháp không được xem']));

    $response = cnpPreview($this, $member)->assertNotFound();
    expect((string) $response->getContent())->not->toContain('Bản nháp không được xem')->not->toContain('Trang chủ Ánh Kim Hà');
})->with([
    'settings only' => [['settings.manage']],
    'settings and seeing pages, without editing them' => [['settings.manage', 'entries.view']],
]);

it('refuses a draft that is not a notice’s words, or in a language the website does not have', function (array $text, string $locale): void {
    $manager = cnpManager();

    expect(fn () => cnpDrafts($manager, 1, fn (ConsentNoticeDraft $drafts) => $drafts->put($locale, $text)))->toThrow(InvalidArgumentException::class)
        ->and(cnpDrafts($manager, 1, fn (ConsentNoticeDraft $drafts) => $drafts->get($locale)))->toBeNull();
})->with([
    'a part no notice has' => [['title' => 'A', 'tools' => 'x'], 'vi'],
    'a part that is not text' => [['title' => ['A']], 'vi'],
    'a list' => [['A'], 'vi'],
    'too long' => [['body' => str_repeat('á', ConsentNotices::MAX_TEXT)], 'vi'],
    'a language the website lacks' => [['title' => 'A'], 'fr'],
]);

it('draws the preview’s bar even where visitors are not asked yet, and nothing for a site without a home page', function (): void {
    $manager = cnpManager();
    app(Tenancy::class)->enter(1, function (): void {
        SiteIntegration::query()->where('provider', 'ga4')->update(['enabled' => false]);
    });

    $html = (string) cnpPreview($this, $manager)->assertOk()->getContent();
    expect(cnpConfig($html))->toMatchArray(['g' => [], 'i' => 1])->and($html)->toContain('data-sf-consent-bar hidden>');

    DB::connection('pgsql_admin')->table('entries')->where('site_id', 1)->delete();
    cnpPreview($this, $manager)->assertNotFound();
});

it('leaves a visitor’s page and the page preview exactly as they were, whatever drafts are held', function (): void {
    $manager = cnpManager();
    cnpDrafts($manager, 1, fn (ConsentNoticeDraft $drafts) => $drafts->put('vi', ['title' => 'Bản nháp']));
    $version = ConsentNotices::defaultVersion('vi', ['analytics' => ['Google Analytics 4']]);

    app()->forgetScopedInstances();
    $this->app['auth']->forgetGuards();
    $html = (string) $this->get('http://a.test/')->assertOk()->getContent();
    expect($html)->toContain('data-sf-consent="'.e(json_encode(['l' => 'vi', 'v' => $version, 'p' => '/_consent', 'g' => ['analytics'], 's' => 1], JSON_UNESCAPED_SLASHES)).'">')
        ->toContain('<script data-sf-consent-boot="vi:'.$version.'" data-s>')
        ->not->toContain('Bản nháp');

    // the preview of the page itself still has no banner
    $ulid = app(Tenancy::class)->enter(1, fn () => Entry::query()->value('ulid'));
    app()->forgetScopedInstances();
    app(TeamContext::class)->forget();
    $preview = (string) $this->actingAs($manager)->get("http://a.test/admin/content/{$ulid}/preview")->assertOk()->getContent();
    expect($preview)->not->toContain('data-sf-consent')->not->toContain('Bản nháp');
});
