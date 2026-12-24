<?php

declare(strict_types=1);

use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Storefront\EdgeCache\PageEndTime;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\TrialNotices;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
 * A free-trial website's public pages: the footer's «trial» line while its plan says so, the platform's ad
 * block from the ad day on, both from configuration and the plan, never from a setting of the website.
 */

/** The ad day of the website under test: its creation plus 15 days, midday on its clock. */
const TN_AD_DAY = '2026-11-18 05:00:00+00:00';

beforeEach(function (): void {
    seedTenancy(); // site 1 (a.test)
    deleteAllPlans();
    seedHomepage(1, 'Trang chủ thử');
    Cache::flush();
    config([
        'admin.brand.name' => 'Nền Tảng Thử',
        'admin.brand.company_url' => 'https://platform.example',
        'signup.enabled' => true,
        'signup.trial_ad.enabled' => true,
        'signup.trial_ad.url' => null,
    ]);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)
        ->update(['created_at' => CarbonImmutable::parse(TN_AD_DAY)->subDays(15)]);
    $this->travelTo(CarbonImmutable::parse(TN_AD_DAY)->subDays(5));
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->delete();
    Cache::flush();
    deleteAllPlans();
});

/** A plan: the free trial's two keys, or a paid plan with neither. */
function tnPlan(bool $free): int
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => $free ? 'tn-trial' : 'tn-paid', 'name' => $free ? 'Dùng thử' : 'Doanh nghiệp',
        'is_active' => true, 'is_free' => $free, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    if ($free) {
        foreach (['trial.footer_notice' => true, 'trial.ads_after_days' => 15] as $key => $value) {
            $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $key, 'value' => json_encode($value)]);
        }
    }

    return $plan;
}

function tnOn(int $plan): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
}

/** One visit, as a fresh worker request sees the site. */
function tnGet(object $test, string $path = '/'): object
{
    tnNewRequest();

    return $test->get('http://a.test'.$path);
}

/** What a worker drops between two requests (Octane): the controllers and the per-request instances. */
function tnNewRequest(): void
{
    foreach (Route::getRoutes() as $route) {
        $route->flushController();
    }
    app()->forgetScopedInstances();
}

function tnSmaxage(object $response): int
{
    preg_match('/s-maxage=(\d+)/', (string) $response->headers->get('Cache-Control'), $match);

    return (int) ($match[1] ?? -1);
}

describe('the footer line', function (): void {
    it('closes a trial website’s footer with the platform’s name and address, under the copyright line', function (): void {
        tnOn(tnPlan(true));

        $html = tnGet($this)->assertOk()->getContent();

        expect($html)->toContain('Đang dùng thử website từ')
            ->toContain('<a class="sf-trl__link" href="https://platform.example" rel="nofollow">Nền Tảng Thử</a>')
            ->and(substr_count($html, 'class="sf-trl"'))->toBe(1)
            ->and(strpos($html, 'class="sf-trl"'))->toBeGreaterThan(strpos($html, 'site-footer__bottom'))
            ->toBeLessThan(strpos($html, '</footer>'));
    });

    it('says the name staff set on the console, not the server’s configuration', function (): void {
        DB::connection('pgsql_admin')->table('platform_settings')->insert(['group_name' => PlatformBrand::GROUP, 'key' => PlatformBrand::KEY,
            'value' => json_encode(['name' => 'Tên Mới']), 'created_at' => now(), 'updated_at' => now()]);
        tnOn(tnPlan(true));

        expect(tnGet($this)->assertOk()->getContent())->toContain('>Tên Mới</a>')->not->toContain('Nền Tảng Thử');
    });

    it('reads the platform’s name and address where the installation keeps them', function (): void {
        expect((require config_path('admin.php'))['brand'])->toHaveKeys(['name', 'company_url']);
    });

    it('prints the name as plain text when no address is configured', function (mixed $url): void {
        tnOn(tnPlan(true));
        config(['admin.brand.company_url' => $url]);

        expect(tnGet($this)->getContent())->toContain('<span class="sf-trl__name">Nền Tảng Thử</span>')->not->toContain('sf-trl__link');
    })->with(['', null, 'javascript:alert(1)']);

    it('links to the platform’s page that reports this very website, in the page’s language', function (): void {
        tnOn(tnPlan(true));

        $html = (string) tnGet($this)->assertOk()->getContent();
        expect($html)->toContain('Báo lạm dụng')
            ->and(preg_match('/<a class="sf-trl__report" href="([^"]+)" rel="nofollow">/', $html, $match))->toBe(1)
            ->and(html_entity_decode($match[1]))->toBe('https://signup.test/bao-lam-dung?website=a.test&lang=vi');

        tnNewRequest();
        $this->get(html_entity_decode($match[1]))->assertOk()->assertSee('<b>a.test</b>', false);
    });

    it('names the website by its primary address when the page is drawn off that address', function (): void {
        tnOn(tnPlan(true));
        app(Tenancy::class)->enter(1, function (): void {
            app()->instance('request', Request::create('https://b.test/'));

            expect(app(TrialNotices::class)->forPage()['line']['report'] ?? null)
                ->toBe('https://signup.test/bao-lam-dung?website=a.test&lang='.app()->getLocale());
        });
    });

    it('takes that address from the request when the page is drawn on it', function (): void {
        tnOn(tnPlan(true));
        app(Tenancy::class)->enter(1, function (): void {
            $request = Request::create('https://www.a.test/');
            $request->attributes->set(ResolvedHost::class, new ResolvedHost(1, false, true, 'www.a.test'));
            app()->instance('request', $request);

            expect(app(TrialNotices::class)->forPage()['line']['report'] ?? null)->toContain('website=www.a.test&');
        });
    });

    it('keeps the report link while sign-up is closed, as the page it leads to stays open', function (): void {
        tnOn(tnPlan(true));
        config(['signup.enabled' => false]);

        expect(preg_match('/<a class="sf-trl__report" href="([^"]+)"/', (string) tnGet($this)->getContent(), $match))->toBe(1);
        tnNewRequest();
        $this->get(html_entity_decode($match[1]))->assertOk();
    });

    it('has no report link when there is no sign-up host', function (): void {
        tnOn(tnPlan(true));
        config(['tenancy.signup_host' => null]);

        expect(tnGet($this)->getContent())->toContain('class="sf-trl"')->not->toContain('sf-trl__report');
    });

    it('has the report link in production only when the bot check of its page has both keys', function (string $site, string $secret, bool $linked): void {
        tnOn(tnPlan(true));
        config(['services.turnstile.site_key' => $site, 'services.turnstile.secret_key' => $secret]);
        app()->detectEnvironment(fn (): string => 'production');
        try {
            $line = app(Tenancy::class)->enter(1, fn (): ?array => app(TrialNotices::class)->forPage()['line']);
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }

        expect($line['name'] ?? null)->toBe('Nền Tảng Thử')->and(($line['report'] ?? null) !== null)->toBe($linked);
    })->with([['site', 'secret', true], ['site', '', false], ['', 'secret', false], ['', '', false]]);

    it('is absent on a paid website', function (): void {
        tnOn(tnPlan(false));

        expect(tnGet($this)->getContent())->not->toContain('sf-trl')->not->toContain('Đang dùng thử website từ');
    });

    it('stays under a website’s own footer settings', function (): void {
        tnOn(tnPlan(true));
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create([
            'group_name' => 'storefront', 'key' => 'footer', 'value' => ['show_contact' => false, 'about' => ['vi' => 'Giới thiệu']],
        ]));

        $html = tnGet($this)->getContent();

        expect($html)->toContain('sf-footer__bottom')->toContain('class="sf-trl"')
            ->and(strpos($html, 'class="sf-trl"'))->toBeGreaterThan(strpos($html, 'sf-footer__bottom'));
    });

    it('follows the website’s own override over its plan', function (bool $free): void {
        tnOn(tnPlan($free));
        DB::connection('pgsql_admin')->table('site_features')->insert([
            'site_id' => 1, 'feature_key' => 'trial.footer_notice', 'value' => json_encode(! $free), 'created_at' => now(), 'updated_at' => now(),
        ]);

        expect(str_contains((string) tnGet($this)->getContent(), 'class="sf-trl"'))->toBe(! $free);
    })->with([true, false]);

    it('speaks the page’s language', function (string $locale, string $notice, string $adLabel): void {
        tnOn(tnPlan(true));
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY));

        $html = tnGet($this, "/{$locale}/khong-co-trang-nay")->assertNotFound()->getContent();

        expect($html)->toContain(e($notice))->toContain('aria-label="'.e($adLabel).'"');
    })->with([
        ['en', 'Trial website by', 'Advertisement'],
        ['ja', 'お試しウェブサイト提供元：', '広告'],
        ['zh', '试用网站来自', '广告'],
    ]);
});

describe('the ad block', function (): void {
    it('starts at the ad day, directly above the footer, once', function (): void {
        tnOn(tnPlan(true));

        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY)->subSecond());
        expect(tnGet($this)->getContent())->not->toContain('sf-ad');

        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY));
        $html = tnGet($this)->getContent();

        expect(substr_count($html, '<aside class="sf-ad" aria-label="Quảng cáo">'))->toBe(1)
            ->and($html)->toContain('Tạo website cho doanh nghiệp của bạn với Nền Tảng Thử')
            ->toContain('Dùng thử miễn phí, tự sửa nội dung, không cần biết kỹ thuật.')
            ->toContain('href="https://signup.test/dang-ky" rel="sponsored nofollow">Tạo website dùng thử')
            ->and((string) preg_replace('/\s+/', '', $html))->toContain('</aside><footer');
    });

    it('leads to the configured address when there is one', function (): void {
        tnOn(tnPlan(true));
        config(['signup.trial_ad.url' => 'https://platform.example/bat-dau', 'signup.enabled' => false]);
        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY));

        expect(tnGet($this)->getContent())->toContain('href="https://platform.example/bat-dau" rel="sponsored nofollow"');
    });

    it('leaves nothing behind when switched off or without an address', function (array $config): void {
        tnOn(tnPlan(true));
        config($config);
        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY)->subSeconds(100));

        // nothing is coming, so the page keeps its usual lifetime
        expect(tnSmaxage(tnGet($this)))->toBe(300);

        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY)->addDay());
        expect(tnGet($this)->getContent())->not->toContain('sf-ad')->toContain('class="sf-trl"');
    })->with([
        'switch' => [['signup.trial_ad.enabled' => false]],
        'sign-up closed, no address' => [['signup.enabled' => false]],
        'not a web address' => [['signup.trial_ad.url' => '/dang-ky']],
    ]);

    it('is absent on a paid website', function (): void {
        tnOn(tnPlan(false));
        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY)->addYear());

        expect(tnGet($this)->getContent())->not->toContain('sf-ad');
    });
});

describe('kept copies', function (): void {
    it('cuts a page drawn before the ad day to that day, with no stale window', function (): void {
        tnOn(tnPlan(true));
        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY)->subSeconds(100));

        expect(tnGet($this)->headers->get('Cache-Control'))->toBe('max-age=0, public, s-maxage=100, stale-while-revalidate=0');

        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY));
        expect(tnGet($this)->headers->get('Cache-Control'))->toBe('max-age=0, public, s-maxage=300, stale-while-revalidate=60');
    });

    it('takes the earlier of the item’s end time and the ad day', function (int $endsIn, int $kept): void {
        tnOn(tnPlan(true));
        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY)->subSeconds(100));
        app(Tenancy::class)->enter(1, fn () => Entry::query()->firstOrFail()->forceFill(['published_at' => now()->subDay(), 'expires_at' => now()->addSeconds($endsIn)])->save());

        expect(tnSmaxage(tnGet($this)))->toBe($kept);
    })->with([[50, 50], [200, 100]]);

    it('keeps the earliest moment whatever order they are given in', function (): void {
        $end = new PageEndTime;
        $end->until(now()->addSeconds(40));
        $end->until(null);
        $end->until(now()->addSeconds(90));

        expect($end->secondsLeft())->toBe(40);

        $end->until(now()->addSeconds(10));
        expect($end->secondsLeft())->toBe(10);
    });

    it('purges the website when it buys a plan, and the line and the block are gone', function (): void {
        tnOn(tnPlan(true));
        $paid = tnPlan(false);
        $this->travelTo(CarbonImmutable::parse(TN_AD_DAY));
        expect(tnGet($this)->getContent())->toContain('class="sf-trl"')->toContain('sf-ad');

        edgeCacheRecorder();
        Bus::fake([PurgeEdgeLine::class]); // the website stays in the line, to be read
        app(SetSitePlan::class)->handle(1, $paid, 'Website trả gói');

        Bus::assertDispatched(PurgeEdgeLine::class);
        expect(edgeLineSites())->toBe([1])
            ->and(tnGet($this)->getContent())->not->toContain('class="sf-trl"')->not->toContain('sf-ad');
    });
});

it('asks the database nothing more on a trial website', function (string $moment): void {
    $paid = tnPlan(false);
    $trial = tnPlan(true);
    $count = function (int $plan): int {
        tnOn($plan);
        tnNewRequest();

        return countQueries(fn () => $this->get('http://a.test/')->assertOk());
    };
    $this->travelTo(CarbonImmutable::parse($moment));
    $count($paid); // what only the first request at this moment reads is warmed
    warmPlatformBrand(); // the platform's name comes from a copy every website shares

    $onPaid = $count($paid);

    expect($count($trial))->toBe($onPaid)->and($onPaid)->toBeLessThanOrEqual(11);
})->with(['before the ad day' => ['2026-11-13 05:00:00+00:00'], 'from the ad day' => [TN_AD_DAY]]);
