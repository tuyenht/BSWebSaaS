<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\MenuItemTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Media\Models\Media;
use App\Modules\Provisioning\Actions\SeedMeasurementSite;
use App\Modules\Provisioning\Support\FirstOwner;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Str;
use Tests\Fixtures\StorefrontCards;

/*
 * site:seed-measurement fills a measurement site with the pages the CI speed and accessibility job
 * measures (a slider page and the news card grid). It runs only on a platform subdomain and never
 * in production, writes nothing to another site, and running it twice changes nothing.
 */

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig('static');
});

/** @return array<string, int> */
function measurementCounts(int $siteId): array
{
    return app(Tenancy::class)->enter($siteId, fn (): array => [
        'entries' => Entry::query()->count(),
        'taxonomies' => Taxonomy::query()->count(),
        'products' => Product::query()->count(),
        'media' => Media::query()->count(),
        'settings' => SiteSetting::query()->count(),
        'menu_items' => MenuItem::withTrashed()->count(),
        'menu_item_translations' => MenuItemTranslation::query()->count(),
    ]);
}

it('seeds the measurement page and the news card grid', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');

    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();

    // The CI job serves the fixture files from the site's own origin (the serving steps set this).
    config(['media.cloudflare.base' => 'http://cwv.platform.test/cwv-media']);
    $page = $this->get('http://cwv.platform.test/do-kiem')->assertOk()->getContent();
    expect($page)->toContain('data-sf-slider')
        ->and(substr_count($page, 'role="group" aria-roledescription="slide"'))->toBe(3)
        // every slide holds its own two buttons
        ->and(preg_match_all('#<a class="sf-slide__cta[^"]*" href="/lien-he"[^>]*>Nhận báo giá</a>#', $page))->toBe(3)
        ->and(preg_match_all('#<a class="sf-slide__cta[^"]*" href="'.SeedMeasurementSite::NEWS_PATH.'"[^>]*>Xem tin tức</a>#', $page))->toBe(3)
        ->and($page)->toContain('src="http://cwv.platform.test/cwv-media/'.siteCode($siteId).'/slide-1.webp"')
        ->and($page)->toContain('sf-cards--icon')
        ->and($page)->toContain('sf-cards--product-overlay')
        ->and($page)->toContain('sf-features')
        ->and($page)->toContain('cta--rounded')
        ->and(substr_count($page, '<li class="sf-contact-card">'))->toBe(3)
        ->and(substr_count($page, '<h1'))->toBe(1)
        // Two card rails with their arrows: the cwv job taps those arrows on a phone (tap-check.mjs).
        ->and(substr_count($page, 'data-sf-rail '))->toBe(2)
        ->and(substr_count($page, 'data-sf-rail-prev'))->toBe(2);

    $news = $this->get('http://cwv.platform.test'.SeedMeasurementSite::NEWS_PATH)->assertOk()->getContent();
    expect(substr_count($news, '<article class="sf-card sf-card--news '))->toBeGreaterThanOrEqual(6)
        ->and($news)->toContain('<a class="sf-chips__chip" href="/tin-cong-ty">Tin công ty</a>')
        ->and($news)->toContain('<a class="sf-chips__chip" href="/tin-nganh">Tin ngành</a>');
    $this->get('http://cwv.platform.test/tin-cong-ty')->assertOk();

    // Lighthouse asks SEO 100 of the list of titles, so it holds posts and is offered to search engines;
    // the empty category is what axe and the tap check read of the empty state.
    $titles = $this->get('http://cwv.platform.test'.SeedMeasurementSite::TITLES_PATH)->assertOk()->getContent();
    $empty = $this->get('http://cwv.platform.test'.SeedMeasurementSite::EMPTY_PATH)->assertOk()->getContent();
    expect($titles)->toContain('Lịch bảo dưỡng máy quý bốn')->not->toContain('noindex')
        ->and($empty)->toContain('noindex,follow')->toContain('sf-empty-state');

    // The measured post and product pages: a post in a child category marks that category current in
    // the tinted side box (brand text on the tint, the contrast that failed on a live post, 08/12).
    $post = $this->get('http://cwv.platform.test'.SeedMeasurementSite::CHILD_POST_PATH)->assertOk()->getContent();
    expect($post)->toMatch('#<section class="slot-categories[^"]*".*?aria-current="page"><span class="slot-categories__name">Tin công ty</span>#s');
    $this->get('http://cwv.platform.test'.SeedMeasurementSite::PRODUCT_PATH)->assertOk()->assertSee('Đồ gá kiểm bảng táp-lô');

    // The list of official documents and one document's page, on the section switched on for this site.
    $documents = $this->get('http://cwv.platform.test'.SeedMeasurementSite::DOCUMENTS_PATH)->assertOk()->getContent();
    expect($documents)->toContain('href="'.SeedMeasurementSite::DOCUMENT_PATH.'"')
        ->and(substr_count($documents, '<li class="sf-legal__card">'))->toBe(4);
    $this->get('http://cwv.platform.test'.SeedMeasurementSite::DOCUMENT_PATH)->assertOk()->assertSee('15/2026/QĐ-TP');

    // The main menu has a parent with two sub-links: the phone-menu contrast pass needs them (tap-check.mjs).
    $home = $this->get('http://cwv.platform.test/')->assertOk()->getContent();
    expect($home)->toMatch('#<div class="sf-nav__panel" id="msm-\\d+">.*?<a class="sf-nav__sublink"\\s+href="/thiet-ke-do-ga"\\s*>(?:<span class="sf-nav__t">)?Thiết kế đồ gá(?:</span>)?</a>.*?<a class="sf-nav__sublink"\\s+href="/gia-cong-cnc"\\s*>(?:<span class="sf-nav__t">)?Gia công CNC(?:</span>)?</a>#s');
    expectProductSearchWordsCurrent($siteId);
    expectSiteSearchWordsCurrent($siteId);
});

it('points every photo row at a fixture file the CI job copies', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');
    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();

    $keys = app(Tenancy::class)->enter($siteId, fn () => Media::query()->orderBy('storage_key')->pluck('storage_key')->all());
    $files = array_map(fn (string $name): string => siteCode($siteId).'/'.$name.'.webp', array_keys(SeedMeasurementSite::PHOTOS));
    sort($files);

    expect($keys)->toBe($files);
    foreach (array_keys(SeedMeasurementSite::PHOTOS) as $name) {
        expect(base_path("tests/Fixtures/cwv/{$name}.webp"))->toBeFile();
    }
});

it('prints the folder of the photos\' keys for the CI job, and seeds nothing then', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');

    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test', '--photo-folder' => true])
        ->expectsOutput(siteCode($siteId).'/')
        ->assertSuccessful();

    expect(measurementCounts($siteId)['media'])->toBe(0);
});

it('changes nothing when run again', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');
    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();
    $first = measurementCounts($siteId);
    $page = $this->get('http://cwv.platform.test/do-kiem')->getContent();

    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();

    expect(measurementCounts($siteId))->toBe($first)
        ->and($this->get('http://cwv.platform.test/do-kiem')->getContent())->toBe($page)
        ->and(categoryCountDrift($siteId))->toBe([]);   // the category totals follow every seeded post and product
});

it('with --consent-bar switches on one tool that waits for consent, so the home asks a first-time visitor, and loads nothing from Google', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv-consent.platform.test');
    StorefrontCards::site('Đo tốc độ chính', 'cwv.platform.test');
    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();

    $this->artisan('site:seed-measurement', ['--host' => 'cwv-consent.platform.test', '--consent-bar' => true])->assertSuccessful();
    $first = measurementCounts($siteId);
    $this->artisan('site:seed-measurement', ['--host' => 'cwv-consent.platform.test', '--consent-bar' => true])->assertSuccessful();

    $tools = app(Tenancy::class)->enter($siteId, fn (): array => SiteIntegration::query()->where('enabled', true)->pluck('public_id', 'provider')->all());
    expect($tools)->toBe(['gads' => SeedMeasurementSite::CONSENT_TOOL_ID])
        ->and(measurementCounts($siteId))->toBe($first);

    app()->forgetScopedInstances();
    $home = (string) $this->get('http://cwv-consent.platform.test/')->assertOk()->getContent();
    expect($home)->toContain('data-sf-consent-bar hidden>')->toContain('data-sf-consent-boot=')
        // Ads waits for a grant: the held init script alone, no Google script tag on the measured page
        ->toContain('>'.GoogleTag::INIT.'</script>')
        ->not->toMatch('#<script[^>]*\ssrc="https://[^"]*google#')->not->toContain('googleadservices');

    // the measurement site without the option has no bar
    app()->forgetScopedInstances();
    expect((string) $this->get('http://cwv.platform.test/')->assertOk()->getContent())->not->toContain('data-sf-consent');
});

it('with --rows prints a header and a footer made of rows, and is the same when run again', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv-consent.platform.test');
    $this->artisan('site:seed-measurement', ['--host' => 'cwv-consent.platform.test', '--rows' => true])->assertSuccessful();
    $first = measurementCounts($siteId);
    $home = (string) $this->get('http://cwv-consent.platform.test/')->assertOk()->getContent();

    // the numbers in the header, the places in the footer
    $header = Str::before(Str::after($home, '<header'), '</header>');
    $footer = Str::before(Str::after($home, '<footer'), '</footer>');
    expect($header)->toContain('sf-rw__head')->not->toContain('sf-rw__foot')
        ->toContain('tel:0900000000')->toContain('tel:0900000001')->toContain('tel:0900000002')
        ->and($footer)->toContain('sf-rw__foot')->not->toContain('sf-rw__head')
        ->toContain('Nhà máy')->toContain('Xưởng hai')->toContain('Cửa hàng')
        ->toContain('tel:0900000011')->toContain('tel:0900000012')->toContain('tel:0900000013')
        ->and($home)->toContain('lienhe@example.test');

    $this->artisan('site:seed-measurement', ['--host' => 'cwv-consent.platform.test', '--rows' => true])->assertSuccessful();
    expect(measurementCounts($siteId))->toBe($first)
        ->and((string) $this->get('http://cwv-consent.platform.test/')->assertOk()->getContent())->toBe($home);

    // the measurement site without the option keeps the older header
    StorefrontCards::site('Đo tốc độ chính', 'cwv.platform.test');
    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();
    app()->forgetScopedInstances();
    expect((string) $this->get('http://cwv.platform.test/')->assertOk()->getContent())->not->toContain('sf-rw');
});

it('writes nothing to another site', function (): void {
    $other = StorefrontCards::site('Site khác', 'khac.platform.test');
    $before = measurementCounts($other);
    StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');

    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();

    expect(measurementCounts($other))->toBe($before);
    $this->get('http://khac.platform.test/do-kiem')->assertNotFound();
});

it('refuses a host outside the platform base domains, an unknown site and production', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');
    $before = measurementCounts($siteId);

    $this->artisan('site:seed-measurement', ['--host' => 'shop.example.com'])->assertFailed();
    $this->artisan('site:seed-measurement', ['--host' => ''])->assertFailed();
    $this->artisan('site:seed-measurement', ['--host' => 'khong-co.platform.test'])->assertFailed();

    $this->app->detectEnvironment(fn (): string => 'production');
    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertFailed();

    expect(measurementCounts($siteId))->toBe($before);
});

it('names the website\'s owner as the creator of every page and post it seeds', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');

    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();

    app(Tenancy::class)->enter($siteId, function (): void {
        $owner = app(FirstOwner::class)->id();

        expect($owner)->not->toBeNull()
            ->and(Entry::query()->count())->toBeGreaterThan(2)
            ->and(Entry::query()->where(fn ($q) => $q->whereNull('author_id')->orWhere('author_id', '!=', $owner))->count())->toBe(0);
    });
});

it('stores each seeded post photo cover as its picture row, with no storage key left in meta', function (): void {
    $siteId = StorefrontCards::site('Đo tốc độ', 'cwv.platform.test');

    $this->artisan('site:seed-measurement', ['--host' => 'cwv.platform.test'])->assertSuccessful();

    app(Tenancy::class)->enter($siteId, function (): void {
        $posts = Entry::query()->where('type', 'post')->get(['id', 'cover_media_id', 'meta']);
        $photos = $posts->filter(fn (Entry $post): bool => $post->cover_media_id !== null);

        // a photo cover is its row; an icon cover (a glyph name, no slash) stays a word in meta
        expect($photos)->not->toBeEmpty();
        foreach ($posts as $post) {
            $word = (string) data_get($post->meta, 'image_url');
            if ($post->cover_media_id !== null) {
                expect(Media::query()->whereKey($post->cover_media_id)->exists())->toBeTrue()
                    ->and($word)->toBe('');
            } else {
                expect($word)->not->toContain('/');
            }
        }
    });
});
