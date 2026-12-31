<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Settings\SetConsentPolicyPage;
use App\Modules\Admin\Support\Settings\SetTermsPage;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Support\TermsPageLink;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Support\Facades\DB;

/*
 * The links at the end of the footer's copyright line: the website's privacy page and its terms, each
 * only once the website chose a page for it (site settings tracking.consent_policy_page and
 * storefront.terms_page). A website that chose none keeps its footer as it was and reads nothing more
 * for it; a page that visitors can no longer open takes its link away. «Cài đặt cookie» beside them is
 * ConsentGatingTest's.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    seedHomepage(1, 'Trang chủ Ánh Kim Hà');
    $this->actingAs(blockLibraryUser(1, 'owner'));
});

/** A published page of $site: its words and stored route in each language given (locale → slug). */
function lpfPage(array $slugs, int $site = 1, string $type = 'page', string $status = 'published'): Entry
{
    return app(Tenancy::class)->enter($site, function () use ($slugs, $type, $status): Entry {
        $entry = Entry::query()->create(['type' => $type, 'status' => $status, 'published_at' => now()]);
        foreach ($slugs as $locale => $slug) {
            $entry->translations()->create(['locale' => $locale, 'title' => 'Trang '.$slug, 'slug' => $slug, 'status' => $status, 'body' => ['blocks' => []]]);
            SiteRoute::query()->create(['locale' => $locale, 'path' => '/'.$slug, 'entry_id' => $entry->id]);
        }

        return $entry;
    });
}

function lpfChoose(string $action, ?string $ulid, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => app($action)->handle($ulid));
}

function lpfTerms(string $locale, int $site = 1): ?string
{
    app()->forgetScopedInstances();

    return app(Tenancy::class)->enter($site, fn (): ?string => app(TermsPageLink::class)->url($locale));
}

/** The footer's bottom line of the home page, as a visitor who is not signed in gets it. */
function lpfFooter(object $test): string
{
    auth()->logout();
    app()->forgetScopedInstances();
    $html = (string) $test->get('http://a.test/')->assertOk()->getContent();
    expect(preg_match('~<div class="(?:site-footer__bottom|sf-footer__bottom)">.*?</footer>~s', $html, $m))->toBe(1);

    return $m[0];
}

it('links the two chosen pages in the footer, each with its own words, without the cookie notice', function (): void {
    $privacy = lpfPage(['vi' => 'bao-mat-rieng']);
    $terms = lpfPage(['vi' => 'dieu-khoan']);
    expect(lpfFooter($this))->not->toContain('sf-cookie-links');

    $this->actingAs(blockLibraryUser(1, 'owner'));
    lpfChoose(SetTermsPage::class, $terms->ulid);
    expect(lpfFooter($this))->toMatch('~<a class="sf-cookie-links__item" href="[^"]*/dieu-khoan">Điều khoản sử dụng</a></span>~')->not->toContain('Chính sách bảo mật');

    $this->actingAs(blockLibraryUser(1, 'owner'));
    lpfChoose(SetConsentPolicyPage::class, $privacy->ulid);
    expect(lpfFooter($this))->toMatch('~/bao-mat-rieng">Chính sách bảo mật</a><a class="sf-cookie-links__item" href="[^"]*/dieu-khoan">Điều khoản sử dụng</a></span>~')
        ->not->toContain('data-sf-consent-open');
});

it('links no page the website did not choose, whatever its address', function (): void {
    lpfPage(['vi' => 'chinh-sach-bao-mat']);
    lpfPage(['vi' => 'dieu-khoan-su-dung']);

    expect(lpfFooter($this))->not->toContain('sf-cookie-links')->not->toContain('chinh-sach-bao-mat');
});

it('reads nothing for a website that chose no page, and three queries for one that did', function (): void {
    $terms = lpfPage(['vi' => 'dieu-khoan']);
    $count = function (): int {
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, function (): int {
            app(StorefrontSettings::class)->get('storefront', 'header');
            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();
            app(TermsPageLink::class)->url('vi');
            app(PrivacyPolicyLink::class)->chosenUrl('vi');
            $entries = array_filter(DB::connection()->getQueryLog(), fn (array $q): bool => preg_match('/"(entries|entry_translations|routes|site_settings)"/', $q['query']) === 1);
            DB::connection()->disableQueryLog();

            return count($entries);
        });
    };

    expect($count())->toBe(0);
    lpfChoose(SetTermsPage::class, $terms->ulid);
    expect($count())->toBe(3);
});

it('links the terms in the visitor’s language, else in the website’s default one', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]));
    lpfChoose(SetTermsPage::class, lpfPage(['vi' => 'dieu-khoan', 'en' => 'terms'])->ulid);
    expect(lpfTerms('en'))->toEndWith('/en/terms')->and(lpfTerms('vi'))->toEndWith('/dieu-khoan');

    lpfChoose(SetTermsPage::class, lpfPage(['vi' => 'quy-dinh'])->ulid);
    expect(lpfTerms('en'))->toEndWith('/quy-dinh')->not->toContain('/en/');
});

it('takes the link away once visitors can no longer open the page', function (string $how): void {
    $terms = lpfPage(['vi' => 'dieu-khoan']);
    lpfChoose(SetTermsPage::class, $terms->ulid);
    expect(lpfTerms('vi'))->not->toBeNull();

    app(Tenancy::class)->enter(1, fn () => match ($how) {
        'unpublished' => $terms->update(['status' => 'draft']),
        'past its end time' => $terms->update(['published_at' => now()->subDay(), 'expires_at' => now()->subMinute()]),
        'deleted for good' => $terms->forceDelete(),
        default => $terms->delete(),
    });
    expect(lpfTerms('vi'))->toBeNull();
})->with(['unpublished', 'past its end time', 'in the trash', 'deleted for good']);

it('links no other privacy page in place of a chosen one visitors can no longer open', function (): void {
    lpfPage(['vi' => 'chinh-sach-bao-mat']);
    $chosen = lpfPage(['vi' => 'quy-dinh-du-lieu']);
    lpfChoose(SetConsentPolicyPage::class, $chosen->ulid);
    expect(lpfFooter($this))->toContain('href="/quy-dinh-du-lieu"');

    app(Tenancy::class)->enter(1, fn () => $chosen->update(['status' => 'draft']));
    expect(lpfFooter($this))->not->toContain('sf-cookie-links')->not->toContain('chinh-sach-bao-mat');
});

it('puts the terms between the privacy page and the cookie button where the website has the cookie notice', function (): void {
    enableTrackingIntegrations(1);
    lpfPage(['vi' => 'chinh-sach-bao-mat']);
    lpfChoose(SetTermsPage::class, lpfPage(['vi' => 'dieu-khoan'])->ulid);
    app(Tenancy::class)->enter(1, function (): void {
        SiteIntegration::query()->create(['provider' => 'ga4', 'enabled' => true, 'public_id' => 'G-ABCDE12345', 'load_strategy' => TrackingProviders::recommendedStrategy('ga4')]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]]);
    });

    $footer = lpfFooter($this);
    expect(preg_match_all('~sf-cookie-links__item"[^>]*?(?:href="([^"]*)"|data-sf-consent-open)~', $footer, $m))->toBe(3)
        ->and($m[1])->toBe(['/chinh-sach-bao-mat', '/dieu-khoan', '']);
});

it('links them in the footer with branches as well', function (): void {
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'footer', 'value' => ['about' => 'Giới thiệu.']]));
    lpfChoose(SetTermsPage::class, lpfPage(['vi' => 'dieu-khoan'])->ulid);

    expect(lpfFooter($this))->toContain('sf-footer__bottom')->toContain('href="/dieu-khoan">Điều khoản sử dụng</a>');
});

it('takes only a published page of the same website', function (): void {
    $kept = lpfPage(['vi' => 'dieu-khoan']);
    lpfChoose(SetTermsPage::class, $kept->ulid);
    foreach ([lpfPage(['vi' => 'x'], 2)->ulid, lpfPage(['vi' => 'bai'], 1, 'post')->ulid, lpfPage(['vi' => 'nhap'], 1, 'page', 'draft')->ulid, '01ARZ3NDEKTSV4RRFFQ69G5FAV', ''] as $ulid) {
        expect(fn () => lpfChoose(SetTermsPage::class, $ulid))->toThrow(SettingsChangeRejected::class);
    }
    expect(lpfTerms('vi'))->toEndWith('/dieu-khoan')->and(lpfTerms('vi', 2))->toBeNull();

    // another website's page is not linked even when its id is stored
    app(Tenancy::class)->enter(2, fn () => SiteSetting::query()->create(['group_name' => TermsPageLink::SETTING_GROUP, 'key' => TermsPageLink::SETTING_KEY, 'value' => ['ulid' => $kept->ulid]]));
    expect(lpfTerms('vi', 2))->toBeNull();
});

it('records each change of the terms page once, and none when it stays', function (): void {
    $terms = lpfPage(['vi' => 'dieu-khoan']);
    lpfChoose(SetTermsPage::class, null);
    lpfChoose(SetTermsPage::class, $terms->ulid);
    lpfChoose(SetTermsPage::class, $terms->ulid);
    lpfChoose(SetTermsPage::class, null);

    $rows = app(Tenancy::class)->enter(1, fn () => AuditLog::query()->where('action', 'settings.terms_page.changed')->orderBy('id')->pluck('meta')->all());
    expect($rows)->toEqual([['from' => null, 'to' => $terms->ulid], ['from' => $terms->ulid, 'to' => null]])
        ->and(lpfTerms('vi'))->toBeNull();
});
