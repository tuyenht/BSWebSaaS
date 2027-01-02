<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Controllers\ChromePreviewController;
use App\Modules\Admin\Support\Settings\ContactDetails;
use App\Modules\Admin\Support\Settings\SetContactDetails;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteProfileTranslation;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\Rows\ChromeDraft;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\HtmlString;
use Illuminate\Testing\TestResponse;

/*
 * The preview frame of «Đầu trang & chân trang»: the website's own header and footer, drawn by the printers of its
 * public pages from rows that are not saved. Only who may open the screen gets it, it writes nothing, and only
 * in it does a part name its place (data-ch).
 */

const CPV_NONCE = '0123456789abcdef0123456789abcdef';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null): HtmlString
        {
            return new HtmlString(collect((array) $entrypoints)->map(fn (string $entry): string => '<script type="module" src="/'.$entry.'"></script>')->implode(''));
        }
    });
});

function cpvFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();
}

function cpvIn(int $site, Closure $do): mixed
{
    return app(Tenancy::class)->enter($site, $do);
}

/** A member of these websites; with $super the platform's super admin as well. */
function cpvUser(bool $super = true, array $permissions = ['settings.manage'], array $sites = [1]): User
{
    $user = User::factory()->create();
    foreach ($sites as $site) {
        cpvIn($site, fn () => grantRole($user, 'site-admin', $permissions));
    }
    if ($super) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    }
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function cpvPut(string $key, array $value, int $site = 1, string $group = 'storefront'): void
{
    cpvIn($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => $group, 'key' => $key], ['value' => $value]));
}

function cpvPost(?User $user, array|string $draft, array $fields = [], string $host = 'a.test', array $headers = []): TestResponse
{
    cpvFresh();
    $test = $user === null ? test() : test()->actingAs($user);

    return $test->withHeaders($headers)->post("http://{$host}/admin/settings/header-footer/preview", $fields + [
        'locale' => 'vi', 'nonce' => CPV_NONCE, 'draft' => is_string($draft) ? $draft : json_encode($draft, JSON_UNESCAPED_UNICODE),
    ]);
}

/** @param  list<array<string, mixed>>  $more  in the first row of the header */
function cpvHeader(array $more = []): array
{
    return [
        'rows_version' => 1,
        'rows' => [
            ['id' => 'top', 'bg' => 'dark', 'cells' => [[['id' => 'tel', 't' => 'phone'], ...$more], [], []]],
            ['id' => 'main', 'bg' => 'light', 'sticky' => true, 'cells' => [[['id' => 'logo', 't' => 'logo']], [], [['id' => 'go', 't' => 'btn', 'text' => ['vi' => 'Đặt lịch'], 'do' => ['k' => 'tel']]]]],
        ],
        'phone_row' => ['id' => 'phone', 'bg' => 'light', 'cells' => [[['id' => 'burger', 't' => 'burger']], [['id' => 'plogo', 't' => 'logo']], []]],
        'drawer' => ['items' => [['id' => 'size', 't' => 'size'], ['id' => 'dmail', 't' => 'email']]],
    ];
}

/** @param  list<array<string, mixed>>  ...$cells */
function cpvFooter(array ...$cells): array
{
    return ['rows_version' => 1, 'rows' => [['id' => 'f1', 'bg' => 'dark', 'cells' => $cells]]];
}

function cpvProfile(int $site, string $name, string $phone): void
{
    cpvIn($site, fn () => SiteProfile::query()->updateOrCreate([], ['brand_name' => $name, 'phone' => $phone, 'email' => "site{$site}@example.com"]));
}

/** The notice, the header and the footer of a page, as they are printed. */
function cpvChrome(TestResponse $response): string
{
    $html = (string) $response->assertOk()->getContent();
    preg_match('#(<div class="sf-rw sf-rw__notice".*?)?<header class="sf-header.*?</header>#s', $html, $header);
    preg_match('#<footer class="sf-rw__foot".*?</footer>#s', $html, $footer);

    return ($header[0] ?? 'no header').($footer[0] ?? 'no footer');
}

function cpvRefused(TestResponse $response, int $code): void
{
    $response->assertStatus($code);
    expect((string) $response->getContent())->toContain('<meta name="bs-pb-error" content="'.$code.'"')->not->toContain('data-ch');
    cpvHeaders($response);
}

function cpvHeaders(TestResponse $response): void
{
    expect($response->headers->get('Content-Security-Policy'))->toBe(StorefrontCsp::header()."; frame-ancestors 'self'")
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer');
}

it('draws a draft equal to the saved rows as the live page has them but for data-ch, which no visitor’s page carries', function (): void {
    seedHomepage(1);
    cpvProfile(1, 'Xưởng Mẫu', '0901 234 567');
    $header = cpvHeader([['id' => 'hi', 't' => 'text', 'text' => ['vi' => 'Chào']]]);
    $footer = cpvFooter([['id' => 'about', 't' => 'contact']], [['id' => 'mail', 't' => 'email']]);
    $notice = ['on' => true, 'texts' => ['vi' => 'Nghỉ lễ']];
    cpvPut('header', $header);
    cpvPut('footer', $footer);
    cpvPut('notice', $notice);
    $admin = cpvUser();

    $live = test()->get('http://a.test/');
    $page = cpvChrome($live);
    $draft = cpvPost($admin, ['header' => $header, 'footer' => $footer, 'notice' => $notice]);
    $drawn = cpvChrome($draft);

    expect((string) $live->getContent())->not->toContain('data-ch')->not->toContain('bs-ch')->not->toContain('sf-chrome-bridge')
        ->and($page)->toContain('Chào')->toContain('Nghỉ lễ')->toContain('site1@example.com')
        ->and(preg_replace('/ data-ch="[^"]*"/', '', $drawn))->toBe($page);
    preg_match_all('/ data-ch="([^"]*)"/', $drawn, $marks);
    expect($marks[1])->toBe([
        '_notice', 'top', 'top.0', 'top.0.tel', 'top.0.hi', 'main', 'main.0', 'main.0.logo', 'main.2', 'main.2.go',
        'phone', 'phone.0', 'phone.0.burger', 'phone.1', 'phone.1.plogo', '_drawer.0.size', '_drawer.0.dmail',
        'f1', 'f1.0', 'f1.0.about', 'f1.1', 'f1.1.mail', '_last',
    ]);
    cpvHeaders($draft);
    $draft->assertSee('<meta name="bs-ch" content="'.CPV_NONCE.'">', false)->assertSee('/resources/js/sf-chrome-bridge.js', false);
});

it('draws what is not saved over a website that has saved none of it, and changes nothing stored', function (): void {
    seedHomepage(1);
    cpvProfile(1, 'Xưởng Mẫu', '0901 234 567');
    $admin = cpvUser();
    $kept = [];
    Event::listen(KeyWritten::class, static function (KeyWritten $event) use (&$kept): void {
        $kept[] = $event->key;
    });
    // the limiter counts every preview: what this empty one leaves in the cache is all a draft may leave
    cpvPost($admin, [])->assertOk();
    $counted = array_values(array_unique($kept));
    $count = static function (): array {
        $db = DB::connection('pgsql_admin');
        $out = [];
        foreach ($db->select("select relname from pg_class join pg_namespace n on n.oid = relnamespace where n.nspname = 'public' and relkind in ('r', 'p') and not relispartition order by relname") as $table) {
            if (! in_array($table->relname, ['sessions', 'cache', 'cache_locks', 'jobs'], true)) {
                $out[$table->relname] = $db->table($table->relname)->count();
            }
        }

        return [$out, $db->table('site_settings')->orderBy('id')->get()->toJson(), $db->table('site_profiles')->orderBy('id')->get()->toJson(), $db->table('site_chrome_versions')->count()];
    };
    $visitor = (string) test()->get('http://a.test/')->assertOk()->getContent();
    $before = $count();
    $kept = [];

    $drawn = cpvChrome(cpvPost($admin, [
        'header' => cpvHeader([['id' => 'get', 't' => 'app']]), 'footer' => cpvFooter([['id' => 'd', 't' => 'email'], ['id' => 'app', 't' => 'app']]), 'last_line' => ['copyright' => ['holder' => 'Công ty Nháp']],
        'notice' => ['on' => true, 'texts' => ['vi' => 'Chưa lưu']],
        'contact' => ['phone' => '0999 888 777', 'app_store' => 'https://apps.apple.com/vn/app/nhap/id1', 'google_play' => 'https://play.google.com/store/apps/details?id=vn.nhap'],
    ], ['cover' => '1']));

    expect($drawn)->toContain('Chưa lưu')->toContain('Công ty Nháp')->toContain('tel:0999888777')->not->toContain('0901')
        ->and(mb_substr_count($drawn, '<svg class="sf-rw__qr"'))->toBe(4)
        ->and($count())->toBe($before)
        ->and($counted)->not->toBe([])
        ->and(array_values(array_diff($kept, $counted)))->toBe([]);
    cpvFresh();
    expect((string) test()->get('http://a.test/')->assertOk()->getContent())->toBe($visitor);
});

it('shows the contact lines of a draft as the pages have them once it is saved', function (array $profile, array $contact): void {
    $admin = cpvUser();
    cpvIn(1, function () use ($profile): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['enabled' => true, 'is_public' => true, 'is_default' => false]);
        $row = SiteProfile::query()->updateOrCreate([], ['brand_name' => 'Xưởng Mẫu', 'phone' => null, 'hotline' => null, 'email' => 'cu@mau.test', ...$profile]);
        SiteProfileTranslation::query()->updateOrCreate(['site_profile_id' => $row->id, 'locale' => 'vi'], ['address_line' => 'Số 1', 'short_description' => 'Cũ', 'phone_label' => 'Tổng đài']);
        SiteProfileTranslation::query()->updateOrCreate(['site_profile_id' => $row->id, 'locale' => 'en'], ['address_line' => 'No. 1']);
    });
    // each language in a request of its own
    $shown = static function (string $locale): array {
        cpvFresh();

        return cpvIn(1, fn (): array => (array) app(SiteIdentity::class)->for($locale));
    };
    $lines = static function (array $identity): array {
        $identity = array_intersect_key($identity, array_flip(['phone', 'hotline', 'phone_label', 'more_phones', 'email', 'address_line', 'address', 'description', 'apps']));
        ksort($identity);

        return $identity;
    };
    $draft = ChromeDraft::of(['contact' => $contact], 'vi');
    $vi = $shown('vi');
    $drafted = ['vi' => $lines((array) $draft->identity($vi, 'vi')), 'en' => $lines((array) $draft->identity($shown('en'), 'en', $vi))];

    $this->actingAs($admin);
    cpvIn(1, fn () => app(SetContactDetails::class)->handle($contact, ContactDetails::fingerprint(app(ContactDetails::class)->read())));

    expect($drafted)->toEqual(['vi' => $lines($shown('vi')), 'en' => $lines($shown('en'))]);
})->with([
    'one number kept twice' => [['phone' => '0901 111 111', 'hotline' => '0901 111 111'], ['phone' => '0909 999 999']],
    'a hotline alone' => [['hotline' => '0901 111 111'], ['phone' => '0909 999 999']],
    'a phone alone' => [['phone' => '0901 111 111'], ['phone' => '0909 999 999']],
    'no number' => [[], ['phone' => '0909 999 999']],
    'a hotline of its own' => [['phone' => '0901 111 111', 'hotline' => '1900 1234'], ['phone' => '0909 999 999']],
    'the same number, written in another way' => [['phone' => '0901 111 111', 'hotline' => '0901.111.111'], ['phone' => '+84 901 111 111']],
    'the number emptied' => [['phone' => '0901 111 111', 'hotline' => '0901 111 111'], ['phone' => '']],
    'the number emptied beside a hotline of its own' => [['phone' => '0901 111 111', 'hotline' => '1900 1234'], ['phone' => '']],
    'an email beside a hotline alone' => [['hotline' => '0901 111 111'], ['email' => 'moi@mau.test']],
    'an app beside a hotline alone' => [['hotline' => '0901 111 111'], ['google_play' => 'https://play.google.com/store/apps/details?id=vn.mau']],
    'every other line' => [['phone' => '0901 111 111', 'hotline' => '0901 111 111'], [
        'email' => 'moi@mau.test', 'phone_label' => ['vi' => 'Bán hàng'], 'address_line' => ['vi' => 'Số 2'], 'description' => ['vi' => "Dòng một\r\nBa\tbốn", 'en' => 'New'],
        'more_phones' => [['key' => 'kd', 'number' => '0902 222 222', 'label' => ['vi' => 'Kinh doanh']]], 'app_store' => 'https://apps.apple.com/vn/app/mau/id1',
    ]],
    'the other lines emptied' => [['phone' => '0901 111 111'], ['email' => '', 'phone_label' => ['vi' => ''], 'address_line' => ['en' => ''], 'description' => ['vi' => "\u{200B}"]]],
]);

it('prints the number of a draft in place of the one the website has as its phone and its hotline', function (array $numbers): void {
    cpvIn(1, fn () => SiteProfile::query()->updateOrCreate([], ['brand_name' => 'Xưởng Mẫu', ...$numbers]));

    expect(cpvChrome(cpvPost(cpvUser(), ['header' => cpvHeader(), 'contact' => ['phone' => '0909 999 999']])))
        ->toContain('tel:0909999999')->not->toContain('0901');
})->with(['both' => [['phone' => '0901 111 111', 'hotline' => '0901 111 111']], 'the hotline alone' => [['phone' => null, 'hotline' => '0901 111 111']]]);

it('lies over the picture only in a preview that asks for one', function (): void {
    $header = cpvHeader();
    $header['rows'][1]['over'] = true;
    cpvProfile(1, 'Xưởng Mẫu', '0901 234 567');
    $admin = cpvUser();

    expect(cpvChrome(cpvPost($admin, ['header' => $header], ['cover' => '1'])))->toContain('sf-rw__over')
        ->and(cpvChrome(cpvPost($admin, ['header' => $header])))->not->toContain('sf-rw__over');
});

it('shows each website its own colours, name and number, and nothing another website’s ids point at', function (): void {
    $things = [];
    foreach ([1 => ['Xưởng Một', '0901 111 111', '#aa1122'], 2 => ['Cửa hàng Hai', '0902 222 222', '#117744']] as $site => [$name, $phone, $color]) {
        cpvProfile($site, $name, $phone);
        seedHomepage($site, "Trang {$site}", "/trang-{$site}");
        cpvPut('tokens', ['primary' => $color], $site, 'theme');
        $things[$site] = cpvIn($site, function () use ($site): array {
            $page = Entry::query()->sole();
            $picture = static fn (string $name): Media => Media::query()->create([
                'collection' => 'library', 'slug' => "{$name}-{$site}", 'hash' => hash('sha256', $name.$site), 'storage_key' => ($site === 1 ? 'aaaaaa' : 'bbbbbb')."/{$name}-{$site}", 'disk' => 'r2',
                'original_filename' => "{$name}.png", 'mime' => 'image/png', 'size' => 10, 'width' => 100, 'height' => 50,
            ])->refresh();
            $logo = $picture('dau-hieu');
            SiteProfile::query()->firstOrFail()->forceFill(['logo_media_id' => $logo->id])->save();
            $block = ContentBlock::query()->create(['key' => 'khoi', 'name' => 'khoi', 'region' => 'inline', 'status' => 'published'])->refresh();
            ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => "Khối của {$site}"]]]]]);

            return [
                'block' => $block->ulid,
                'form' => Form::query()->create(['key' => 'mau', 'name' => ['vi' => "Mẫu {$site}"], 'status' => 'active'])->refresh()->ulid,
                'media' => $picture('anh')->ulid,
                'page' => $page->refresh()->ulid,
            ];
        });
    }
    $admin = cpvUser(sites: [1, 2]);
    $pointing = static fn (array $at): array => ['header' => cpvHeader([['id' => 'p', 't' => 'link', 'text' => ['vi' => 'Xem trang'], 'do' => ['k' => 'page', 'page' => $at['page']]]]), 'footer' => cpvFooter(
        [['id' => 'b', 't' => 'block', 'pick' => $at['block']], ['id' => 'f', 't' => 'form', 'pick' => $at['form']]],
        [['id' => 'i', 't' => 'img', 'text' => ['vi' => 'Ảnh kho'], 'pics' => [$at['media']]], ['id' => 'm', 't' => 'email']],
    )];

    $own = (string) cpvPost($admin, $pointing($things[1]))->assertOk()->getContent();
    $foreign = (string) cpvPost($admin, $pointing($things[1]), host: 'b.test')->assertOk()->getContent();

    expect($own)->toContain('Xưởng Một')->toContain('0901 111 111')->toContain('#aa1122')->toContain('anh-1')->toContain('Xem trang')
        ->toContain('data-ch="f1.0.f"')->toContain('Khối của 1')->toContain('data-ch="f1.1.i"')->toContain('dau-hieu-1')->not->toContain('dau-hieu-2')->not->toContain('Cửa hàng Hai')->not->toContain('#117744')
        ->and($foreign)->toContain('Cửa hàng Hai')->toContain('0902 222 222')->toContain('#117744')->toContain('data-ch="f1.1.m"')->toContain('dau-hieu-2')->not->toContain('dau-hieu-1')
        ->not->toContain('Xưởng Một')->not->toContain('0901 111 111')->not->toContain('#aa1122')
        ->not->toContain('anh-1')->not->toContain('Khối của 1')->not->toContain('Xem trang')->not->toContain('trang-1')
        ->not->toContain('data-ch="f1.0')->not->toContain('data-ch="f1.1.i"')->not->toContain($things[1]['form']);
});

it('refuses a guest, a customer’s admin and a member without the right', function (): void {
    cpvRefused(cpvPost(null, ['header' => cpvHeader()]), 419);
    cpvRefused(cpvPost(cpvUser(super: false), ['header' => cpvHeader()]), 403);
    cpvRefused(cpvPost(cpvUser(super: false, permissions: ['entries.view']), ['header' => cpvHeader()]), 403);
    cpvRefused(cpvPost(cpvUser(super: false), ['header' => cpvHeader()], host: 'b.test'), 403);
});

it('lets a super admin in through a support session, as a member who may change settings, and no other staff', function (string $role, array $permissions, int $code): void {
    Notification::fake();
    Mail::fake();
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();
    $agent = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0'];
    $token = app(SupportSignIn::class)->issue($staff->fresh(), Site::query()->findOrFail(1), cpvUser(super: false, permissions: $permissions), 'Khách nhờ', 30, $agent['User-Agent']);
    test()->get('http://a.test/admin/support/enter?token='.$token, $agent)->assertStatus(303);

    cpvPost(null, ['header' => cpvHeader()], headers: $agent)->assertStatus($code);
})->with([['super_admin', ['settings.manage'], 200], ['support', ['settings.manage'], 403], ['super_admin', ['entries.view'], 403]]);

it('ends a support session that is over with the frame’s own page, which cannot follow a redirect', function (): void {
    Notification::fake();
    Mail::fake();
    $staff = cpvUser(sites: []);
    $agent = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0'];
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), cpvUser(super: false), 'Khách nhờ', 15, $agent['User-Agent']);
    test()->get('http://a.test/admin/support/enter?token='.$token, $agent)->assertStatus(303);
    $this->travel(16)->minutes();

    cpvRefused(cpvPost(null, ['header' => cpvHeader()], headers: $agent), 403);
    $this->assertGuest();
});

it('refuses what is too long before reading it, what is no draft, a malformed nonce and a language the website does not have on', function (): void {
    $admin = cpvUser();
    $good = ['header' => cpvHeader()];

    cpvRefused(cpvPost($admin, '{"x":"'.str_repeat('a', ChromeDraft::MAX_BYTES).'"}'), 413);
    cpvRefused(cpvPost($admin, $good, headers: ['Content-Length' => (string) (ChromePreviewController::MAX_REQUEST_BYTES + 1)]), 413);
    test()->flushHeaders();
    cpvRefused(cpvPost($admin, '{"header":'), 422);
    cpvRefused(cpvPost($admin, ['header' => 'x']), 422);
    cpvRefused(cpvPost($admin, $good, ['draft' => ['header' => 'x']]), 422);
    cpvRefused(cpvPost($admin, $good, ['locale' => 'fr']), 422);
    cpvRefused(cpvPost($admin, $good, ['locale' => ['vi']]), 422);
    $bad = cpvPost($admin, $good, ['nonce' => '"><script>']);
    cpvRefused($bad, 422);
    $bad->assertDontSee('"><script>', false);
});

it('answers 429 past the most previews a minute, each member counted apart', function (): void {
    $admin = cpvUser();
    for ($i = 0; $i < ChromePreviewController::PER_MINUTE; $i++) {
        cpvPost($admin, '{')->assertStatus(422);
    }

    cpvRefused(cpvPost($admin, '{'), 429);
    cpvPost(cpvUser(), '{')->assertStatus(422);
});

it('draws a footer full of blocks and links for as many queries as one of each', function (): void {
    cpvProfile(1, 'Xưởng Mẫu', '0901 234 567');
    foreach (range(1, 6) as $i) {
        seedHomepage(1, "Trang {$i}", "/trang-{$i}");
    }
    [$blocks, $pages] = cpvIn(1, fn (): array => [
        array_map(function (int $i): string {
            $block = ContentBlock::query()->create(['key' => "khoi{$i}", 'name' => "khoi{$i}", 'region' => 'inline', 'status' => 'published'])->refresh();
            ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [['type' => 'cta', 'props' => ['heading' => "Khối số {$i}"]]]]]);

            return $block->ulid;
        }, range(1, 3)),
        Entry::query()->orderBy('id')->pluck('ulid')->all(),
    ]);
    $draft = static fn (int $b, int $p): array => ['header' => cpvHeader(), 'footer' => cpvFooter(
        array_map(static fn (int $i): array => ['id' => "b{$i}", 't' => 'block', 'pick' => $blocks[$i]], range(0, $b - 1)),
        array_map(static fn (int $i): array => ['id' => "p{$i}", 't' => 'link', 'text' => ['vi' => "Trang {$i}"], 'do' => ['k' => 'page', 'page' => $pages[$i]]], range(0, $p - 1)),
    )];
    $admin = cpvUser();
    cpvPost($admin, $draft(1, 1))->assertOk();
    $one = countQueries(fn () => cpvPost($admin, $draft(1, 1))->assertOk());
    $drawn = null;
    $many = countQueries(function () use (&$drawn, $admin, $draft): void {
        $drawn = cpvPost($admin, $draft(3, 6))->assertOk();
    });

    // counted with every block and every page found: one that is not there costs nothing
    expect(cpvChrome($drawn))->toContain('Khối số 1')->toContain('Khối số 2')->toContain('Khối số 3')
        ->toContain('/trang-1"')->toContain('/trang-2"')->toContain('/trang-3"')->toContain('/trang-4"')->toContain('/trang-5"')->toContain('/trang-6"');

    expect($many)->toBe($one, "{$many} queries")->and($one)->toBeGreaterThan(5)->toBeLessThanOrEqual(10);
});

it('counts the previews of a support session apart from those of the member it is signed in as', function (): void {
    Notification::fake();
    Mail::fake();
    $staff = cpvUser(sites: []);
    $member = cpvUser(super: false);
    for ($i = 0; $i < ChromePreviewController::PER_MINUTE; $i++) {
        cpvPost($member, '{');
    }
    cpvRefused(cpvPost($member, '{'), 429);

    app('auth')->forgetGuards();
    test()->flushSession();
    $agent = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/130.0'];
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $member, 'Khách nhờ', 15, $agent['User-Agent']);
    test()->get('http://a.test/admin/support/enter?token='.$token, $agent)->assertStatus(303);

    cpvPost(null, '{', headers: $agent)->assertStatus(422);
});
