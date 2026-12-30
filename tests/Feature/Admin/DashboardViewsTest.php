<?php

use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Models\PageViewDaily;
use App\Modules\Storefront\Support\PageViewStart;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Lượt xem website» on "Tổng quan": who sees it, what it reads (one statement, this website only,
 * days of the website's own calendar), its four ranges, since when it counts, and its empty, failed and
 * number states.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    dviewsNoStart();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    dviewsNoStart();
    $this->travelBack();
});

/** A member of site 1 holding exactly $permissions. */
function dviewsMember(array $permissions): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'role-'.md5(implode(',', $permissions)), $permissions));

    return $user->fresh() ?? $user;
}

/** @param  array<string, int>  $days  day => views */
function dviewsRows(int $site, array $days): void
{
    app(Tenancy::class)->enter($site, function () use ($days): void {
        foreach ($days as $day => $views) {
            PageViewDaily::query()->create(['day' => $day, 'views' => $views]);
        }
    });
}

/** No run of the flush has written down when counting began (the row outlives a test's tables). */
function dviewsNoStart(): void
{
    DB::table('platform_settings')->where('group_name', PageViewStart::GROUP)->delete();
}

/** Counting began at $started, and site 1 was created at $created (both UTC). */
function dviewsStart(string $started, string $created): void
{
    DB::table('platform_settings')->insert(['group_name' => PageViewStart::GROUP, 'key' => PageViewStart::KEY, 'value' => json_encode(['at' => $started]), 'created_at' => now(), 'updated_at' => now()]);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['created_at' => $created]);
}

/** The screen as $user sees it on site 1, handed to $check inside the website's context. */
function dviewsScreen(User $user, Closure $check): void
{
    app(Tenancy::class)->enter(1, fn () => $check(Livewire::actingAs($user)->test(Dashboard::class)));
}

/** The sentence a screen reader hears for the chart. */
function dviewsSaid(Testable $page): string
{
    preg_match('/data-views-chart>.*?role="img" aria-label="([^"]*)"/s', $page->html(), $m);

    return html_entity_decode($m[1] ?? '', ENT_QUOTES);
}

/** How many statements read the table while $run runs. */
function dviewsReads(Closure $run): int
{
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'page_view_daily') ? 1 : 0;
    });
    $run();

    return $reads;
}

it('draws the card for whoever runs the settings or edits everyone\'s content, in one statement', function (string $permission): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(1, ['2026-12-24' => 40, '2026-12-20' => 100]);
    $member = dviewsMember([$permission]);

    $reads = dviewsReads(fn () => $this->actingAs($member)->get('http://a.test/admin')->assertOk()
        ->assertSee('data-views-chart', false)
        ->assertSee('18/12–24/12/2026 · đơn vị trục: lượt')
        ->assertSee('Tổng <b class="font-semibold text-text-strong">140</b> lượt', false));

    expect($reads)->toBe(1);
})->with(['settings.manage', 'entries.edit.any']);

it('gives the card the whole width when neither the shortcuts nor «Cần giúp?» stand beside it', function (): void {
    config(['support.mailbox' => '', 'mail.from.address' => '', 'support.phone' => '', 'support.zalo' => '']);
    $columns = '@min-[56.25rem]/tq:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]';

    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $c) => $c->assertSeeHtml('data-views-chart')
        ->assertDontSeeHtml('id="tq-h-help"')->assertDontSeeHtml('id="tq-h-quick"')->assertDontSeeHtml($columns));
    dviewsScreen(dviewsMember(['settings.manage', 'entries.create']), fn (Testable $c) => $c->assertSeeHtml('data-views-chart')
        ->assertSeeHtml('id="tq-h-quick"')->assertSeeHtml($columns));
});

it('keeps the card, its numbers and its query from everyone else, and refuses their presses', function (): void {
    dviewsRows(1, [now('Asia/Ho_Chi_Minh')->toDateString() => 4321]);
    $member = dviewsMember(['entries.view', 'entries.create', 'entries.edit.own', 'forms.view', 'domains.manage']);

    $reads = dviewsReads(function () use ($member): void {
        $this->actingAs($member)->get('http://a.test/admin')->assertOk()
            ->assertDontSee('data-views-chart', false)->assertDontSee(__('dash.ch_title'))->assertDontSee('4.321');
        dviewsScreen($member, function (Testable $page): void {
            $page->call('setViewsRange', 'year')->assertForbidden();
        });
        dviewsScreen($member, fn (Testable $page) => $page->call('applyViewsDays', '2026-12-01', '2026-12-02')->assertForbidden());
        dviewsScreen($member, fn (Testable $page) => $page->call('retry', 'chart')->assertForbidden());
    });

    expect($reads)->toBe(0);
});

it('never counts another website\'s views, not even as «ever had one»', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(2, ['2026-12-24' => 424_242]);
    $owner = dviewsMember(['settings.manage']);

    dviewsScreen($owner, fn (Testable $page) => $page->assertSee(__('dash.ch_empty'))->assertSee(__('dash.ch_empty_sub'))->assertDontSee('424.242')->assertDontSee('bsViewsChart', false));

    dviewsRows(1, ['2026-12-01' => 1, '2026-12-23' => 9, '2026-12-24' => 5]);
    dviewsScreen($owner, fn (Testable $page) => expect(dviewsSaid($page))
        ->toBe('Lượt xem website 18/12–24/12/2026: 7 cột theo ngày, cao nhất 9 lượt vào 23/12/2026, trung bình 1,5 lượt mỗi ngày (không tính hôm nay), tổng 14 lượt. Cột cuối là hôm nay, chưa hết ngày.'));
});

it('ends every range on the website\'s own today, each side of its midnight', function (): void {
    $owner = dviewsMember(['settings.manage']);
    dviewsRows(1, ['2026-12-31' => 10, '2027-01-01' => 3]);

    // 23:30 on 31 December in Hà Nội
    $this->travelTo(CarbonImmutable::parse('2026-12-31 16:30', 'UTC'));
    dviewsScreen($owner, fn (Testable $page) => expect(dviewsSaid($page))->toStartWith('Lượt xem website 25/12–31/12/2026: 7 cột')->toContain('tổng 10 lượt.'));

    // half an hour past midnight there, still 31 December in UTC
    $this->travelTo(CarbonImmutable::parse('2026-12-31 17:30', 'UTC'));
    dviewsScreen($owner, fn (Testable $page) => expect(dviewsSaid($page))->toStartWith('Lượt xem website 26/12/2026–01/01/2027: 7 cột')->toContain('tổng 13 lượt.'));

    // the same moment on a website that lives in New York
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'timezone'], ['value' => ['tz' => 'America/New_York']]));
    app()->forgetScopedInstances();
    dviewsScreen($owner, fn (Testable $page) => expect(dviewsSaid($page))->toStartWith('Lượt xem website 25/12–31/12/2026: 7 cột')->toContain('tổng 10 lượt.'));
});

it('shows 30 days, and a year summed by calendar month over New Year', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 03:00', 'UTC'));
    dviewsRows(1, ['2026-01-31' => 9000, '2026-02-01' => 20, '2026-12-11' => 500, '2026-12-12' => 700, '2027-01-10' => 60]);

    dviewsScreen(dviewsMember(['settings.manage']), function (Testable $page): void {
        // 12 December is the first of the 30 days; the day before is out
        $page->call('setViewsRange', '30d');
        expect(dviewsSaid($page))->toBe('Lượt xem website 12/12/2026–10/01/2027: 30 cột theo ngày, cao nhất 700 lượt vào 12/12/2026, trung bình 24 lượt mỗi ngày (không tính hôm nay), tổng 760 lượt. Cột cuối là hôm nay, chưa hết ngày.');

        // February 2026 is the first of the 12 months; January of that year is out
        $page->call('setViewsRange', 'year')->assertSee('Th2')->assertSee('K = nghìn lượt')->assertSee('TB 0,1K/tháng');
        expect(dviewsSaid($page))->toBe('Lượt xem website 01/02/2026–10/01/2027: 12 cột theo tháng, cao nhất 1.200 lượt vào tháng 12/2026, trung bình 0,1K lượt mỗi tháng (không tính tháng này), tổng 1.280 lượt. Cột cuối là tháng này, chưa hết tháng.');
    });
});

it('shows the picked days, and answers with the hint when they cannot be shown', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(1, ['2026-09-26' => 30, '2026-09-27' => 5]);

    dviewsScreen(dviewsMember(['entries.edit.any']), function (Testable $page): void {
        $page->assertSee('Chọn trong 90 ngày gần nhất (26/09–24/12/2026).')
            ->call('applyViewsDays', '2026-09-26', '2026-09-27')->assertReturned('')
            ->assertSet('viewsRange', 'custom');
        expect(dviewsSaid($page))->toBe('Lượt xem website 26/09–27/09/2026: 2 cột theo ngày, cao nhất 30 lượt vào 26/09/2026, trung bình 5 lượt mỗi ngày (không tính ngày đầu chưa đủ giờ), tổng 35 lượt. Đếm từ ngày 26/09/2026.');

        foreach ([
            ['', '2026-12-24', 'Chọn đủ "Từ ngày" và "Đến ngày".'],
            ['2026-12-24', '2026-12-23', '"Từ ngày" cần trước "Đến ngày" — đổi lại một trong hai ô.'],
            ['2026-09-25', '2026-12-24', 'Chỉ xem được 90 ngày gần nhất, từ 26/09/2026.'],
            ['2026-12-24', '2026-12-25', 'Chỉ xem được 90 ngày gần nhất, từ 26/09/2026.'],
        ] as [$from, $to, $hint]) {
            $page->call('applyViewsDays', $from, $to)->assertReturned($hint)->assertSet('viewsFrom', '2026-09-26');
        }

        // another range, and the box still opens on the days picked before
        $page->call('setViewsRange', '7d')->assertSee('data-from="2026-09-26" data-to="2026-09-27"', false);
    });
});

it('falls back to 7 days for a value the screen never sends', function (string $method, array $sent): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(1, ['2026-12-24' => 5]);

    dviewsScreen(dviewsMember(['settings.manage']), function (Testable $page) use ($method, $sent): void {
        $page->call('setViewsRange', 'year')->call($method, ...$sent)->assertOk()->assertSet('viewsRange', '7d');
        expect(dviewsSaid($page))->toStartWith('Lượt xem website 18/12–24/12/2026: 7 cột');
    });
})->with([
    'a range of no name' => ['setViewsRange', ["'; drop table"]],
    'days without days' => ['setViewsRange', ['custom']],
    'a list' => ['setViewsRange', [['7d']]],
    'no dates' => ['applyViewsDays', ['0000-00-00', '9999-99-99']],
    'lists for dates' => ['applyViewsDays', [['2026-12-01'], null]],
]);

it('says that a range has no view, and draws no column, on a website that had visitors before', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(1, ['2026-11-01' => 12]);

    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => $page
        ->assertDontSee('Chưa có lượt xem nào')->assertDontSee('bsViewsChart', false)
        ->assertSee('Không có lượt xem nào trong khoảng này')
        ->assertSee('Website đã có khách trước đó. Chọn khoảng dài hơn ở trên để xem.')
        ->assertDontSee('Cột kẻ sọc')->assertSee('Số cập nhật khoảng 5 phút một lần'));
});

it('marks the days before the first counted one, and says since when it counts', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(1, ['2026-12-21' => 4, '2026-12-23' => 5, '2026-12-24' => 1]);

    dviewsScreen(dviewsMember(['settings.manage']), function (Testable $page): void {
        $page->assertSee('title="20/12/2026: chưa đếm"', false)
            ->assertSee('title="22/12/2026: 0 lượt"', false)
            ->assertSee('title="24/12/2026: 1 lượt (chưa hết ngày)"', false)
            ->assertSee('Đếm từ ngày 21/12/2026. Trước ngày này chưa có số theo ngày (vạch gạch đứt) — không phải website không có khách.')
            ->assertSee('Cột kẻ sọc là hôm nay, chưa hết ngày nên còn thấp; trung bình không tính cột này.');
        expect(substr_count($page->html(), 'data-k="pre"'))->toBe(3)
            ->and(substr_count($page->html(), 'data-k="part"'))->toBe(1)
            ->and(dviewsSaid($page))->toBe('Lượt xem website 18/12–24/12/2026: 7 cột theo ngày, cao nhất 5 lượt vào 23/12/2026, trung bình 2,5 lượt mỗi ngày (không tính hôm nay và ngày đầu chưa đủ giờ), tổng 10 lượt. Đếm từ ngày 21/12/2026. Cột cuối là hôm nay, chưa hết ngày.');

        // days that end before today have only the first counted day to leave out
        $page->call('applyViewsDays', '2026-12-20', '2026-12-23')->assertSee('(không tính ngày đầu chưa đủ giờ)')->assertDontSee('không tính hôm nay');

        $page->call('setViewsRange', 'year')->assertSee('title="tháng 11/2026: chưa đếm"', false)
            ->assertSee('title="tháng 12/2026: 10 lượt (chưa hết tháng)"', false)
            ->assertSee('Cột kẻ sọc là tháng này, chưa hết tháng nên còn thấp.')->assertDontSee('không tính tháng này');

        $page->call('applyViewsDays', '2026-12-01', '2026-12-20')
            ->assertSee('Khoảng này nằm trước ngày bắt đầu đếm')
            ->assertSee('Website đếm lượt xem theo ngày từ 21/12/2026. Chọn khoảng từ ngày đó trở đi.')
            ->assertDontSee('vạch gạch đứt')->assertDontSee('bsViewsChart', false);

        $page->call('applyViewsDays', '2026-12-20', '2026-12-22')->assertDontSee('data-k="part"', false)->assertDontSee('Cột kẻ sọc');
    });
});

it('says from which day it counts when nothing came between that day and the end of the range', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsStart('2026-12-10T03:00:00Z', '2026-03-01 03:00:00+00');
    dviewsRows(1, ['2026-12-20' => 3]);

    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => $page->call('applyViewsDays', '2026-12-08', '2026-12-12')
        ->assertSee('Website đếm lượt xem theo ngày từ 10/12/2026; từ ngày đó tới hết khoảng này chưa có lượt nào.')
        // counted all along, and the first view came after these days
        ->call('applyViewsDays', '2026-12-12', '2026-12-15')
        ->assertSee('Website có lượt xem ở những ngày khác. Chọn khoảng khác ở trên để xem.')->assertDontSee('đã có khách trước đó'));
});

it('counts the quiet days before the first visitor, from the day counting began', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-12 03:00', 'UTC'));
    dviewsStart('2026-12-24T03:00:00Z', '2026-03-01 03:00:00+00');
    dviewsRows(1, ['2027-01-10' => 6, '2027-01-11' => 6]);

    dviewsScreen(dviewsMember(['settings.manage']), function (Testable $page): void {
        $page->assertDontSee('chưa đếm')->assertDontSee('Đếm từ ngày')->assertSee('title="09/01/2027: 0 lượt"', false);
        expect(dviewsSaid($page))->toContain('trung bình 2 lượt mỗi ngày (không tính hôm nay)');

        $page->call('applyViewsDays', '2027-01-01', '2027-01-09')->assertDontSee('trước ngày bắt đầu đếm')
            ->call('applyViewsDays', '2026-12-01', '2026-12-23')->assertSee('Khoảng này nằm trước ngày bắt đầu đếm')->assertSee('từ 24/12/2026.')
            ->call('setViewsRange', '30d')->assertSee('Đếm từ ngày 24/12/2026.')->assertSee('title="23/12/2026: chưa đếm"', false);
    });
});

it('counts a website created later from its own first day', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-12 03:00', 'UTC'));
    // half past midnight on 9 January in Hà Nội
    dviewsStart('2026-12-24T03:00:00Z', '2027-01-08 17:30:00+00');
    dviewsRows(1, ['2027-01-11' => 6]);

    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => $page
        ->assertSee('Website được tạo ngày 09/01/2027, lượt xem được đếm từ ngày đó. Trước ngày này (vạch gạch đứt) website chưa được tạo.')
        ->assertDontSee('không phải website không có khách')
        ->assertSee('title="08/01/2027: chưa đếm"', false)->assertSee('title="09/01/2027: 0 lượt"', false)
        // a year from the month before it was created
        ->call('setViewsRange', 'year')->assertSee('Website được tạo ngày 09/01/2027,')
        // a range from its first day has no day before it to speak of
        ->call('applyViewsDays', '2027-01-09', '2027-01-11')
        ->assertSee('Website được tạo ngày 09/01/2027, lượt xem được đếm từ ngày đó.</li>', false)->assertDontSee('website chưa được tạo'));
});

it('leaves the partly counted first month of a year out of the average, and always says since when it counts', function (string $today, bool $dashed): void {
    $this->travelTo(CarbonImmutable::parse($today, 'UTC'));
    dviewsStart('2026-12-24T03:00:00Z', '2026-03-01 03:00:00+00');
    dviewsRows(1, ['2026-12-30' => 80, '2027-01-15' => 310, '2027-02-01' => 5]);

    dviewsScreen(dviewsMember(['settings.manage']), function (Testable $page) use ($dashed): void {
        $page->call('setViewsRange', 'year')->assertSee('(không tính tháng này và tháng đầu chưa đủ ngày)')
            ->assertSee($dashed ? 'Đếm từ ngày 24/12/2026. Trước ngày này chưa có số theo ngày (vạch gạch đứt)' : 'Đếm từ ngày 24/12/2026. Trước ngày này chưa có số theo ngày — không phải');
        expect(dviewsSaid($page))->toContain('Đếm từ ngày 24/12/2026.')
            ->and(str_contains($page->html(), 'data-k="pre"'))->toBe($dashed);
        if ($dashed) {
            expect(dviewsSaid($page))->toContain('trung bình 310 lượt mỗi tháng');
        }
    });
})->with([
    'two months later' => ['2027-02-10 03:00', true],
    'when it is the first of the twelve' => ['2027-11-10 03:00', false],
]);

it('does not advise a longer range than a year', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(1, [CarbonImmutable::parse('2026-12-24')->subDays(380)->toDateString() => 8]);

    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => $page->call('setViewsRange', 'year')
        ->assertSee('Website đã có khách trước đó, nhưng 12 tháng gần đây không có lượt xem nào.')->assertDontSee('Chọn khoảng dài hơn'));
});

it('says «not one view yet» only while every day since counting began is still kept', function (int $ago, string $title): void {
    $this->travelTo(CarbonImmutable::parse('2028-06-24 03:00', 'UTC'));
    dviewsStart(CarbonImmutable::parse('2028-06-24 03:00', 'UTC')->subDays($ago)->toIso8601ZuluString(), '2026-03-01 03:00:00+00');

    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => $page->assertSee($title)->assertDontSee('data-views-zero', false));
})->with([
    'the first day is the oldest kept' => [PageViewDaily::KEEP_DAYS - 1, 'Chưa có lượt xem nào'],
    'the first day is removed' => [PageViewDaily::KEEP_DAYS, 'Không có lượt xem nào trong 400 ngày gần nhất'],
]);

it('says nothing of stripes on a day without a view so far', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(1, ['2026-12-01' => 2, '2026-12-23' => 5]);

    dviewsScreen(dviewsMember(['settings.manage']), function (Testable $page): void {
        $page->assertSee('bsViewsChart', false)->assertDontSee('Cột kẻ sọc')->assertSee('(không tính hôm nay)');
        expect(dviewsSaid($page))->toEndWith('lượt.')->not->toContain('Cột cuối');
    });
});

it('writes one view in the singular in English', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(1, ['2026-12-01' => 2, '2026-12-23' => 1]);
    app()->setLocale('en');

    dviewsScreen(dviewsMember(['settings.manage']), function (Testable $page): void {
        $page->assertSee('title="12/23/2026: 1 view"', false)->assertSee('title="12/22/2026: 0 views"', false)
            ->assertSee('title="12/24/2026: 0 views (day not over yet)"', false)
            ->assertSee('Highest <b class="font-semibold text-text-strong">1</b> view (12/23/2026)', false)
            ->assertSee('Total <b class="font-semibold text-text-strong">1</b> view<', false);

        $page->call('applyViewsDays', '2026-12-23', '2026-12-23');
        expect(dviewsSaid($page))->toBe('Website views 12/23–12/23/2026: 1 column by day, highest 1 on 12/23/2026, average 1 per day, 1 in total.');
    });
});

it('takes a range only through its two actions', function (string $property): void {
    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => expect(fn () => $page->set($property, 'year'))
        ->toThrow(CannotUpdateLockedPropertyException::class));
})->with(['viewsRange', 'viewsFrom', 'viewsTo']);

it('closes the box of days on a press outside it, and tells it what to say without the server', function (): void {
    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => $page
        ->assertSee('x-on:click.outside="leave($event)"', false)->assertSee('x-ref="btn"', false)
        ->assertSee('x-trap.noreturn="$drawn(open && !away)"', false)
        // only a press that may end in a click lets go of the focus; one that turns into a scroll or a menu,
        // and coming back into the box, take it up again
        ->assertSee('x-on:pointerdown.outside="open && $event.button === 0 && (away = true)"', false)
        ->assertSee('x-on:pointercancel.outside="away = false"', false)->assertSee('x-on:contextmenu.outside="away = false"', false)
        ->assertSee('x-on:focusin="away = false"', false)->assertSee('data-close="'.e(__('admin.close')).'"', false)
        ->assertSee('data-both="'.e(__('dash.ch_err_both')).'"', false)->assertSee('data-order="'.e(__('dash.ch_err_order')).'"', false)
        ->assertSee('data-lost="'.e(__('admin.nav_loading.failed_text')).'"', false)->assertSeeHtmlInOrder(['data-lost-icon="', '&lt;svg', 'data-close="']));
    // the icon stays inside its attribute: the box keeps its own attributes and nothing of it is printed as text
    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => expect($page->html())
        ->toMatch('~data-lost-icon="[^"<>]*&lt;svg[^"<>]*" data-close="~')->not->toContain('Blade::render'));
});

it('does not claim that counting began with the oldest day still kept', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    $oldest = CarbonImmutable::parse('2026-12-24')->subDays(PageViewDaily::KEEP_DAYS - 1)->toDateString();
    dviewsRows(1, [$oldest => 8, '2026-12-23' => 5]);

    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => $page->call('setViewsRange', 'year')
        ->assertDontSee('Đếm từ ngày')->assertDontSee('chưa đếm')->assertSee('trung bình không tính cột này'));
});

it('hides the grey block until a range is on its way', function (): void {
    dviewsRows(1, [now('Asia/Ho_Chi_Minh')->toDateString() => 5]);

    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => expect($page->html())->toMatch('/<div wire:loading[^>]* class="hidden"[^>]* data-views-wait>/'));
});

it('has no view ever while its rows hold none', function (): void {
    dviewsRows(1, [now('Asia/Ho_Chi_Minh')->toDateString() => 0]);

    dviewsScreen(dviewsMember(['settings.manage']), fn (Testable $page) => $page->assertSee(__('dash.ch_empty')));
});

it('keeps the page up when the views cannot be read, and reads the chosen range again on «Thử lại»', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00', 'UTC'));
    dviewsRows(1, ['2026-12-24' => 5]);
    $member = dviewsMember(['settings.manage', 'entries.view']);

    $broken = true;
    DB::listen(function ($query) use (&$broken): void {
        if ($broken && str_contains($query->sql, 'page_view_daily')) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });

    $this->actingAs($member)->get('http://a.test/admin')->assertOk()
        ->assertSee(__('dash.ch_error'))->assertDontSee(__('dash.ch_empty'))
        ->assertSee(__('dash.rec_title_view'))->assertDontSee(__('dash.card_error'));

    dviewsScreen($member, function (Testable $page) use (&$broken): void {
        $page->call('setViewsRange', '30d')->assertSee(__('dash.ch_error'))->assertSee(__('dash.ch_loading'))
            ->call('retry', 'chart')->assertSee(__('dash.retry_failed', ['card' => __('dash.ch_title')]))->assertNotDispatched('dash-focus');

        $broken = false;
        $page->call('retry', 'chart')->assertDontSee(__('dash.ch_error'))
            ->assertSee(__('dash.retry_done', ['card' => __('dash.ch_title')]))
            ->assertDispatched('dash-focus', id: 'tq-h-chart');
        expect(dviewsSaid($page))->toStartWith('Lượt xem website 25/11–24/12/2026: 30 cột');
    });
});
