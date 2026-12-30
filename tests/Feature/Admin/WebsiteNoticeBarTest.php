<?php

use App\Modules\Admin\Livewire\WebsiteAppearanceSettings;
use App\Modules\Admin\Support\Settings\SetNoticeBar;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * "Giao diện website", card "Hiển thị": the notice bar at the top of the website (`storefront.notice`:
 * the switch and one line of text per language), saved through SetNoticeBar. The website prints it above
 * the header only while it is on and the page's language has text.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    Livewire::flushState();
});

function noticeAdmin(): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

function noticeEnglish(): void
{
    app(Tenancy::class)->enter(1, fn () => SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['enabled' => true, 'is_public' => true, 'is_default' => false]));
}

/** @param  array<string, mixed>  $value */
function noticeStore(array $value, int $siteId = 1): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'notice'], ['value' => $value]));
}

/** @return array<string, mixed>|null */
function noticeStored(int $siteId = 1): ?array
{
    $value = app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'notice')->value('value'));

    return is_array($value) ? $value : null;
}

/** @param  Closure(Testable<WebsiteAppearanceSettings>): void  $steps */
function noticeScreen(User $admin, Closure $steps): void
{
    app(Tenancy::class)->enter(1, fn () => $steps(Livewire::actingAs($admin)->test(WebsiteAppearanceSettings::class)));
}

/** The home page, a post and a category of the site a.test. */
function noticePages(): void
{
    seedHomepage(1, 'Trang chủ');
    app(Tenancy::class)->enter(1, function (): void {
        $entry = Entry::query()->create(['type' => 'post', 'status' => 'published', 'published_at' => now()->subMinute(), 'meta' => []]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Bài viết', 'slug' => 'bai-viet', 'status' => 'published']);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/bai-viet', 'entry_id' => $entry->id]);
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => null, 'position' => 0]);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
        app(TaxonomyPaths::class)->refreshBranch($category->id);
        app(RouteSync::class)->syncTaxonomy($category->refresh(), 'vi', 'tin-tuc');
        $entry->assignCategories([$category->id]);
    });
}

function noticePage(string $path, int $status = 200): string
{
    app(StorefrontSettings::class)->forget();

    return (string) test()->get('http://a.test'.$path)->assertStatus($status)->getContent();
}

it('saves the switch and one text per language, reads them back and keeps the texts when switched off', function (): void {
    noticeEnglish();
    noticeStore(['on' => false, 'texts' => ['ja' => 'お知らせ']]);   // a language switched off since
    $admin = noticeAdmin();

    noticeScreen($admin, function (Testable $page): void {
        $page->assertSet('noticeOn', false)->assertDontSeeHtml('id="look-notice_text"')
            ->call('toggleNotice')->assertSeeHtml('id="look-notice_text"')
            ->set('notice.vi', "  Nghỉ lễ\n2/9 ")->call('setNoticeLang', 'en')->set('notice.en', 'Closed on 2 September')
            ->assertSeeHtml('data-unsaved-count="3"')->call('save')->assertHasNoErrors()
            ->assertSet('notice.vi', 'Nghỉ lễ 2/9')->assertSeeHtml('data-unsaved-count="0"');
    });

    expect(noticeStored())->toEqual(['on' => true, 'texts' => ['ja' => 'お知らせ', 'vi' => 'Nghỉ lễ 2/9', 'en' => 'Closed on 2 September']]);
    expect(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'settings.notice_bar.changed')->count())->toBe(1);

    noticeScreen($admin, function (Testable $page): void {
        $page->assertSet('noticeOn', true)->assertSet('notice.en', 'Closed on 2 September')->call('toggleNotice')->call('save')->assertHasNoErrors();
    });

    expect(noticeStored()['on'])->toBeFalse()
        ->and(noticeStored()['texts'])->toHaveKeys(['ja', 'vi', 'en']);
});

it('prints no bar while off or while the language of the page has no text', function (array $stored): void {
    noticeEnglish();
    noticePages();
    noticeStore($stored);

    expect(noticePage('/'))->not->toContain('sf-notice')->not->toContain('Closed today');
})->with([
    'off' => [['on' => false, 'texts' => ['vi' => 'Hôm nay nghỉ', 'en' => 'Closed today']]],
    'on, only another language has text' => [['on' => true, 'texts' => ['en' => 'Closed today']]],
    'on, only spaces' => [['on' => true, 'texts' => ['vi' => "  \u{00A0} ", 'en' => 'Closed today']]],
]);

it('prints the bar once, escaped and before the header, on every kind of page', function (): void {
    noticePages();
    noticeStore(['on' => true, 'texts' => ['vi' => '<b>Giảm giá</b> tuần này']]);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['top_bar' => ['items' => []]]]));

    foreach (['/' => 200, '/bai-viet' => 200, '/tin-tuc' => 200, '/khong-co-trang-nay' => 404] as $path => $status) {
        $html = noticePage($path, $status);

        expect(substr_count($html, 'class="sf-notice"'))->toBe(1, $path)
            ->and($html)->toContain('&lt;b&gt;Giảm giá&lt;/b&gt; tuần này')->not->toContain('<b>Giảm giá')
            ->and(strpos($html, 'class="sf-skip"'))->toBeLessThan(strpos($html, 'class="sf-notice"'))
            ->and(strpos($html, 'class="sf-notice"'))->toBeLessThan(strpos($html, '<header'));
    }
});

it('shows a page of a second language its own text', function (): void {
    noticeEnglish();
    seedHomepage(1, 'Trang chủ');
    app(Tenancy::class)->enter(1, function (): void {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'en', 'path' => '/about', 'entry_id' => $entry->id]);
    });
    noticeStore(['on' => true, 'texts' => ['vi' => 'Hôm nay nghỉ', 'en' => 'Closed today']]);

    expect(noticePage('/en/about'))->toContain('Closed today')->not->toContain('Hôm nay nghỉ')
        ->and(noticePage('/'))->toContain('Hôm nay nghỉ')->not->toContain('Closed today');
});

it('reads the bar with the header setting, not with a query of its own', function (): void {
    noticePages();
    noticeStore(['on' => true, 'texts' => ['vi' => 'Hôm nay nghỉ']]);
    noticePage('/');   // warms what is kept between requests

    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, '"site_settings"')) {
            $reads[] = $query->sql;
        }
    });
    $html = noticePage('/');
    DB::getEventDispatcher()->forget(QueryExecuted::class);

    // Two: the settings reader's one query (the header's setting and the bar together) and the business identity's.
    expect($html)->toContain('Hôm nay nghỉ')
        ->and($reads)->toHaveCount(2);
});

it('refuses a text over 300 characters and shows it in the language it is in', function (): void {
    noticeEnglish();
    noticeScreen(noticeAdmin(), function (Testable $page): void {
        $page->call('toggleNotice')->set('notice.en', str_repeat('a', 301))
            ->assertHasErrors('notice.en')->call('save')->assertHasErrors('notice.en')
            ->assertSet('noticeLang', 'en')->assertDispatched('look-first-error')
            ->assertSee(__('admin.gs.err_long', ['max' => 300]))->assertSeeHtml('data-ferr-focus');
    });

    expect(noticeStored())->toBeNull();

    noticeScreen(noticeAdmin(), function (Testable $page): void {
        $page->call('toggleNotice')->set('notice.vi', str_repeat('ă', 300))->call('save')->assertHasNoErrors();
    });

    expect(mb_strlen(noticeStored()['texts']['vi']))->toBe(300);
});

it('answers a tampered value with a message and writes nothing', function (string $property, mixed $value, string $error): void {
    noticeScreen(noticeAdmin(), function (Testable $page) use ($property, $value, $error): void {
        $page->set($property, $value)->call('save')->assertOk()->assertHasErrors($error);
    });

    expect(noticeStored())->toBeNull();
})->with([
    'the switch as text' => ['noticeOn', 'yes', 'noticeOn'],
    'the texts as text' => ['notice', 'x', 'notice'],
    'a text as a list' => ['notice.vi', ['x'], 'notice.vi'],
    'a language the site lacks' => ['notice.fr', 'x', 'notice'],
]);

it('refuses the save to a member without settings.manage', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($member): void {
        grantRole($member, 'editor', ['entries.view']);
        Livewire::actingAs($member->fresh())->test(WebsiteAppearanceSettings::class)->assertForbidden();
        $this->actingAs($member->fresh());
        expect(fn () => app(SetNoticeBar::class)->handle(true, ['vi' => 'x']))->toThrow(AuthorizationException::class);
    });

    expect(noticeStored())->toBeNull();
});

it('saves a text of digits corrected to a numerically equal one', function (string $old, string $new): void {
    noticeStore(['on' => true, 'texts' => ['vi' => $old]]);

    noticeScreen(noticeAdmin(), function (Testable $page) use ($new): void {
        $page->set('notice.vi', $new)->call('save')->assertHasNoErrors()->assertSet('notice.vi', $new);
    });

    expect(noticeStored()['texts']['vi'])->toBe($new);
})->with([
    'the leading zero dropped' => ['0901234567', '901234567'],
    'a country sign added' => ['0901234567', '+0901234567'],
    'a decimal added' => ['0901234567', '0901234567.0'],
]);

it('writes only what the screen changed, over newer values left alone', function (): void {
    noticeEnglish();
    noticeStore(['on' => true, 'texts' => ['vi' => 'Cũ', 'en' => 'Old']]);

    noticeScreen(noticeAdmin(), function (Testable $page): void {
        $page->set('notice.vi', 'Mới');
        // another tab's save, inside this request's own site context
        SiteSetting::query()->where('group_name', 'storefront')->where('key', 'notice')->firstOrFail()->update(['value' => ['on' => false, 'texts' => ['vi' => 'Cũ', 'en' => 'Newer']]]);
        $page->call('save')->assertHasNoErrors();
    });

    expect(noticeStored())->toEqual(['on' => false, 'texts' => ['vi' => 'Mới', 'en' => 'Newer']]);
});

it('leaves another website alone', function (): void {
    noticeStore(['on' => true, 'texts' => ['vi' => 'Của website khác']], 2);

    noticeScreen(noticeAdmin(), function (Testable $page): void {
        $page->assertSet('noticeOn', false)->assertSet('notice.vi', '')->call('toggleNotice')->set('notice.vi', 'Của tôi')->call('save')->assertHasNoErrors();
    });

    expect(noticeStored(2))->toEqual(['on' => true, 'texts' => ['vi' => 'Của website khác']]);
    noticePages();
    expect(noticePage('/'))->toContain('Của tôi')->not->toContain('Của website khác');
});

it('is switched off by restore defaults, its texts kept, and back on by undo', function (): void {
    noticeStore(['on' => true, 'texts' => ['vi' => 'Hôm nay nghỉ']]);

    noticeScreen(noticeAdmin(), function (Testable $page): void {
        $page->call('restoreDefaults')->assertSet('noticeOn', false)->assertSet('notice.vi', 'Hôm nay nghỉ');
        expect(SiteSetting::query()->where('group_name', 'storefront')->where('key', 'notice')->value('value'))->toEqual(['texts' => ['vi' => 'Hôm nay nghỉ']]);
        $page->call('undoRestore')->assertSet('noticeOn', true);
    });

    expect(noticeStored())->toEqual(['on' => true, 'texts' => ['vi' => 'Hôm nay nghỉ']]);
});

it('rounds the foot of the header button too while the card that clips nothing is closed', function (): void {
    noticeScreen(noticeAdmin(), function (Testable $page): void {
        $page->assertSeeHtml('rounded-t-[8px] aria-[expanded=false]:rounded-b-[8px]');
    });
});

it('paints the bar with the fitted pair and lets it scroll away', function (): void {
    preg_match_all('~^\.sf-notice[^{]*\{[^}]*\}~m', (string) file_get_contents(resource_path('css/storefront.css')), $rules);
    $css = implode("\n", $rules[0]);

    expect($css)->toContain('background: var(--color-primary);', 'color: var(--color-on-primary);', 'text-wrap: balance;', 'overflow-wrap: break-word;')
        ->not->toContain('sticky')->not->toContain('fixed')->not->toContain('#');
});
