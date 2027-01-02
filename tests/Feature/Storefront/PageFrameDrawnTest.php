<?php

declare(strict_types=1);

use App\Modules\Cms\Actions\Menus\SaveMenu;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Support\TermsPageLink;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Tests\Fixtures\StorefrontCards;

/*
 * A page drawn in a frame of its own on a real website: its header and footer come from that website's settings
 * alone, and cost no query more than the website's own.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
});

/**
 * A website with a page at /rieng and a home page; its header and footer are rows in the colour $bg, or not rows (null).
 *
 * @param  list<array<string, mixed>>  $blocks
 */
function pfdSite(string $host, string $name, ?string $phone, ?string $bg, array $blocks = []): int
{
    $id = StorefrontCards::site($name, $host);
    app(Tenancy::class)->enter($id, function () use ($name, $phone, $bg, $blocks): void {
        SiteRoute::query()->where('path', '/')->delete();
        StorefrontCards::page('/', 'Trang chủ', $blocks);
        StorefrontCards::page('/rieng', 'Trang riêng', $blocks);
        $terms = StorefrontCards::page('/dieu-khoan', 'Điều khoản', []);
        $brand = ['name' => $name] + ($phone === null ? [] : ['phone' => $phone]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => $brand]);
        SiteProfile::query()->first()?->update(['phone' => $phone, 'hotline' => null]);
        SiteSetting::query()->updateOrCreate(['group_name' => TermsPageLink::SETTING_GROUP, 'key' => TermsPageLink::SETTING_KEY], ['value' => ['ulid' => $terms->ulid]]);
        if ($bg !== null) {
            $item = static fn (string $id, string $type): array => ['id' => $id, 't' => $type];
            SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => [
                'rows_version' => 1,
                'rows' => [['id' => 'r1', 'bg' => $bg, 'sticky' => true, 'cells' => [[$item('i1', 'logo')], [], [$item('i2', 'nav'), $item('i3', 'search')]]]],
                'phone_row' => ['id' => 'p', 'bg' => $bg, 'cells' => [[$item('i4', 'burger')], [$item('i5', 'logo')], []]],
            ]]);
            SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'footer'], ['value' => [
                'rows_version' => 1, 'rows' => [['id' => 'f1', 'bg' => 'soft', 'cells' => [[$item('f2', 'hours'), $item('f3', 'address')]]]], 'copyright' => ['bg' => $bg],
            ]]);
        }
    });

    return $id;
}

/** @param  array<string, string>|null  $frame */
function pfdFrame(int $site, ?array $frame, string $path = '/rieng'): void
{
    app(Tenancy::class)->enter($site, fn () => SiteRoute::query()->where('path', $path)->firstOrFail()->entry->update(['meta' => $frame === null ? [] : ['frame' => $frame]]));
}

/** @return array{html: string, queries: int} */
function pfdGet(string $host, string $path = '/rieng'): array
{
    test()->get('http://'.$host.$path)->assertOk(); // what is kept between requests is read before the count
    DB::flushQueryLog();
    DB::enableQueryLog();
    $html = (string) test()->get('http://'.$host.$path)->assertOk()->getContent();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    return ['html' => $html, 'queries' => $queries];
}

/** Changes one website's own data. */
function pfdIn(int $site, Closure $change): void
{
    app(Tenancy::class)->enter($site, $change);
}

/** The blocks of a page that opens with a photo of the website's library. Call inside the website. */
function pfdPicture(string $path = '/rieng'): void
{
    $hero = ['type' => 'hero', 'props' => ['heading' => 'Mở đầu', 'image_url' => StorefrontCards::media('bia')->id]];
    SiteRoute::query()->where('path', $path)->firstOrFail()->entry->translations()->firstOrFail()->update(['body' => ['blocks' => [$hero]]]);
}

it('draws the small header and footer of each website in its own name, number and colour, and asks the database no more', function (?string $bg): void {
    $a = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', $bg);
    $b = pfdSite('hai.platform.test', 'Cửa hàng Nhỏ', null, $bg === null ? null : 'light');
    // the company's legal name, where the website has one
    pfdIn($a, fn () => (SiteProfile::query()->first() ?? new SiteProfile)->fill(['legal_name' => 'Công ty TNHH Gỗ Mộc'])->save());
    $own = pfdGet('mot.platform.test');
    pfdFrame($a, ['head' => 'mini', 'foot' => 'mini']);
    pfdFrame($b, ['head' => 'mini', 'foot' => 'mini']);
    $one = pfdGet('mot.platform.test');
    $two = pfdGet('hai.platform.test');

    expect($one['html'])->toContain('href="tel:0901234567"')->toContain('© Công ty TNHH Gỗ Mộc')->toContain('href="/dieu-khoan"')
        ->toContain('sf-rw--mini')->toContain('sf-rw__mini')
        ->not->toContain('data-menu-toggle')->not->toContain('sf-spanel')->not->toContain('<footer class="site-footer"')->not->toContain('Cửa hàng Nhỏ')
        ->and($one['queries'])->toBeLessThanOrEqual($own['queries'])
        ->and($two['html'])->toContain('© Cửa hàng Nhỏ')->toContain('sf-rw--mini')->not->toContain('tel:')->not->toContain('Xưởng Mẫu');
})->with(['rows' => ['brand'], 'no rows' => [null]]);

it('draws a header that waits for a scroll, and one over the picture, without a query more', function (?string $bg): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', $bg, [['type' => 'hero', 'props' => ['heading' => 'Mở đầu']]]);
    $own = pfdGet('mot.platform.test');
    pfdFrame($site, ['head' => 'scroll']);
    $late = pfdGet('mot.platform.test');
    pfdFrame($site, ['head' => 'over']);
    $flat = pfdGet('mot.platform.test');

    expect($own['html'])->not->toContain('sf-late')
        ->and($late['html'])->toContain('<div class="sf-late">')->and($late['queries'])->toBeLessThanOrEqual($own['queries'])
        // the page opens with no picture: the website's own header
        ->and($flat['html'])->not->toContain('class="sf-over"')->not->toContain('sf-rw__over')->and($flat['queries'])->toBeLessThanOrEqual($own['queries']);
})->with(['rows' => ['brand'], 'no rows' => [null]]);

it('gives the home page a small footer when it asks for one', function (): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', 'brand');
    pfdFrame($site, ['foot' => 'mini'], '/');
    $html = pfdGet('mot.platform.test', '/')['html'];

    expect($html)->toContain('sf-rw__mini')->toContain('data-menu-toggle')->not->toContain('sf-rw--mini');
});

it('writes the small footer in the language of the page', function (): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', 'brand');
    pfdFrame($site, ['head' => 'mini', 'foot' => 'mini']);
    app(Tenancy::class)->enter($site, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        $page = SiteRoute::query()->where('path', '/rieng')->firstOrFail()->entry;
        $page->translations()->create(['locale' => 'en', 'title' => 'Own page', 'slug' => 'own', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/own', 'entry_id' => $page->id]);
    });

    expect(pfdGet('mot.platform.test', '/en/own')['html'])->toContain('sf-rw--mini')->toContain('sf-rw__mini')->toContain('>Terms of use<')
        ->and(pfdGet('mot.platform.test')['html'])->toContain('>Điều khoản sử dụng<');
});

it('lays the rows of a website over the photo its page really has', function (): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', 'brand');
    pfdIn($site, fn () => pfdPicture());
    $own = pfdGet('mot.platform.test');
    pfdFrame($site, ['head' => 'over']);
    $over = pfdGet('mot.platform.test');

    expect($own['html'])->toContain('bia-')->not->toContain('sf-rw__over')
        // the row with the logo and the phone row
        ->and(substr_count($over['html'], ' sf-rw__over"'))->toBe(2)->and($over['html'])->not->toContain('class="sf-over"')
        ->and($over['queries'])->toBeLessThanOrEqual($own['queries']);
});

it('prints the logo of the small header as the website’s own header does: on a plate only in rows', function (?string $bg, bool $plate): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', $bg);
    pfdIn($site, fn () => StorefrontCards::logo());
    pfdFrame($site, ['head' => 'mini']);
    $header = strstr(strstr(pfdGet('mot.platform.test')['html'], '<header') ?: '', '</header>', true) ?: '';

    expect($header)->toContain('sf-rw--mini')->toContain('<img')->and(str_contains($header, 'sf-rw__logo--on-light'))->toBe($plate);
})->with(['rows' => ['dark', true], 'no rows' => [null, false]]);

it('opens a page with a small header in the text size the visitor chose, without the button for it', function (bool $offered): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', null);
    pfdIn($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['sticky' => true, 'text_size' => $offered]]));
    pfdFrame($site, ['head' => 'mini']);
    $html = pfdGet('mot.platform.test')['html'];

    expect($html)->toContain('sf-rw--mini')->not->toContain('data-fs-toggle')->not->toContain('sf-drawer__fs"')
        ->and(str_contains($html, '<script>'.StorefrontChrome::TEXT_SIZE_BOOT.'</script>'))->toBe($offered);
})->with(['offered' => [true], 'not offered' => [false]]);

it('leaves out the scripts of the menu’s large panels with a small header, which has no menu', function (): void {
    $this->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null): HtmlString
        {
            return new HtmlString(collect((array) $entrypoints)->map(fn (string $entry): string => '<script type="module" src="/'.$entry.'"></script>')->implode(''));
        }

        public function asset($asset, $buildDirectory = null): string
        {
            return '';
        }

        public function content($asset, $buildDirectory = null): string
        {
            return '';
        }

        public function preloadedAssets(): array
        {
            return [];
        }
    });
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', 'brand');
    pfdIn($site, function (): void {
        $block = ContentBlock::query()->create(['key' => 'so-lieu', 'name' => 'Số liệu', 'region' => 'menu', 'status' => 'published']);
        ContentBlockTranslation::query()->create(['content_block_id' => $block->id, 'locale' => 'vi', 'body' => ['blocks' => [['type' => 'stats', 'props' => ['items' => [['value' => 15, 'label' => 'Năm']]]]]]]);
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        MenuAssignment::query()->updateOrCreate(['region_key' => 'primary', 'locale' => 'vi'], ['menu_id' => $menu->id, 'same_as_region' => null]);
        MenuItem::query()->create(['menu_id' => $menu->id, 'position' => 0, 'link_type' => 'url', 'url' => 'https://example.com/nang-luc', 'meta' => ['mega' => ['type' => 'block', 'block' => $block->ulid]]])
            ->translations()->create(['locale' => 'vi', 'label' => 'Năng lực']);
    });
    $own = pfdGet('mot.platform.test')['html'];
    pfdFrame($site, ['head' => 'mini']);
    $mini = pfdGet('mot.platform.test')['html'];

    expect($own)->toContain('sf-stats.js')->toContain('data-count="15"')
        ->and($mini)->toContain('sf-rw--mini')->not->toContain('sf-stats.js')->not->toContain('data-count="15"');
});

it('sends the script of a header that waits for a scroll with the one policy that lets it run', function (): void {
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', 'brand');
    pfdFrame($site, ['head' => 'scroll']);
    $page = $this->get('http://mot.platform.test/rieng')->assertOk();

    // the hash of what the browser receives, not of the constant
    expect(preg_match('~<div class="sf-late">\s*<script>(.*?)</script>~s', (string) $page->getContent(), $script))->toBe(1)
        ->and((string) $page->headers->get('Content-Security-Policy'))->toContain("'sha256-".base64_encode(hash('sha256', $script[1], true))."'");
});

it('draws an editor’s preview in the frame of the page', function (): void {
    $this->artisan('rbac:sync')->assertSuccessful();
    $site = pfdSite('mot.platform.test', 'Xưởng Mẫu', '0901 234 567', 'brand');
    $user = User::factory()->create();
    $ulid = '';
    pfdIn($site, function () use ($user, &$ulid): void {
        grantRole($user, 'pfd-editor', ['entries.view', 'entries.edit.any']);
        pfdPicture();
        $ulid = SiteRoute::query()->where('path', '/rieng')->firstOrFail()->entry->ulid;
    });
    app(TeamContext::class)->forget();
    $preview = function (array $frame) use ($site, $user, &$ulid): string {
        pfdFrame($site, $frame);
        app()->forgetScopedInstances();
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }

        return (string) $this->actingAs($user->fresh())->get("http://mot.platform.test/admin/content/{$ulid}/preview")->assertOk()->getContent();
    };

    expect($preview(['head' => 'mini', 'foot' => 'mini']))->toContain('sf-preview')->toContain('sf-rw--mini')->toContain('sf-rw__mini')
        ->and($preview(['head' => 'scroll']))->toContain('<div class="sf-late">')->not->toContain('sf-rw__mini')
        ->and(substr_count($preview(['head' => 'over']), ' sf-rw__over"'))->toBe(2);
});
