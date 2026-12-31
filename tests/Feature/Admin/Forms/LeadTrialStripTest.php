<?php

use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\TrialLeadMails;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Board 16's trial strip on «Khách liên hệ»: on a plan that caps the month's lead emails (the trial's 50), an
 * info strip from 45 of 50 («Sắp hết») and a warning once the next lead would go without its email («Đã hết»).
 * Counted exactly as the lead email counts (TrialLeadMails): the website's month in its time zone, the Trash
 * included, spam left out. Only on the free trial (its words name the free emails). While
 * the platform invites upgrades, who handles the website's payments gets «Xem gói nâng cấp» as the page's locked
 * card offers it (with a support address), any other member a line saying whom to ask.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test), both in Asia/Ho_Chi_Minh
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
    $admin = DB::connection('pgsql_admin');
    $admin->table('site_features')->where('feature_key', 'trial.form_submissions_monthly')->delete();
    $admin->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'contacts', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    app(Tenancy::class)->enter(1, fn () => Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active']));
    config(['support.mailbox' => 'hotro@example.test']);
    app(UpgradeInvitation::class)->set(true);
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00', 'Asia/Ho_Chi_Minh'));
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->table('site_features')->where('feature_key', 'trial.form_submissions_monthly')->delete();
    deleteAllPlans();
    app(UpgradeInvitation::class)->set(false); // the whole platform's switch: the next file starts with it off
});

/** Website 1 alone on a plan of its own, the free one (the trial) or a paid one, with its monthly lead limit when given. */
function ltsPlan(?int $limit, bool $free = true): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'lts-'.strtolower((string) Str::ulid()), 'name' => $free ? 'Dùng thử' : 'Doanh nghiệp',
        'is_active' => true, 'is_free' => $free, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    if ($limit !== null) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'trial.form_submissions_monthly', 'value' => json_encode($limit)]);
    }
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plan]);
}

/** $n leads received by website 1 at $at (one statement), spam or in the Trash when asked. */
function ltsLeads(int $n, DateTimeInterface $at, bool $spam = false, bool $trashed = false): void
{
    static $batch = 0;
    $batch++;
    DB::connection('pgsql_admin')->statement(<<<'SQL'
        insert into form_submissions (site_id, ulid, form_id, name, status, is_spam, created_at, updated_at, deleted_at)
        select f.site_id, lpad(? || 'z' || g::text, 26, '0'), f.id, 'Khách ' || g, ?, ?, ?, ?, ?
        from forms f cross join generate_series(1, ?) g where f.site_id = 1 and f.key = 'contact'
    SQL, [(string) $batch, $spam ? 'spam' : 'new', $spam, $at, $at, $trashed ? $at : null, $n]);
}

/** Website 1's own value of the monthly lead limit, over its plan's. */
function ltsOverride(int $limit): void
{
    DB::connection('pgsql_admin')->table('site_features')->updateOrInsert(
        ['site_id' => 1, 'feature_key' => 'trial.form_submissions_monthly'],
        ['value' => json_encode($limit), 'created_at' => now(), 'updated_at' => now()],
    );
}

/** A member of website 1: the website's owner, or an editor who may see the leads. */
function ltsMember(bool $owner, bool $settings = true): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => $owner
        ? grantRole($user, 'owner', ['forms.view', 'forms.manage', 'billing.manage', ...($settings ? ['settings.manage'] : [])])
        : grantRole($user, 'editor', ['forms.view']));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

/** A member of website 1 who sees the leads and handles the payments, without being the website's owner. */
function ltsPayer(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'lts-payer', ['forms.view', 'settings.manage', 'billing.manage']));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

function ltsPage(User $user): string
{
    return (string) test()->actingAs($user)->get('http://a.test/admin/forms')->assertOk()->getContent();
}

it('shows no strip below 45 of 50, on a paid plan, or with no plan', function (): void {
    $owner = ltsMember(true);
    ltsLeads(44, now());

    ltsPlan(50);
    expect(ltsPage($owner))->not->toContain('data-state="trial-mail"');

    ltsLeads(30, now()); // 74 leads this month, far past 50
    ltsPlan(null, free: false);
    expect(ltsPage($owner))->not->toContain('data-state="trial-mail"');

    deleteAllPlans();
    expect(ltsPage($owner))->not->toContain('data-state="trial-mail"');
});

it('shows the near strip from 45 of 50 with «Xem gói nâng cấp» for who handles the payments and the line saying whom to ask for others', function (int $sent): void {
    ltsPlan(50);
    ltsLeads($sent, now());

    foreach ([ltsMember(true), ltsPayer()] as $payer) {
        expect(ltsPage($payer))->toContain('data-state="trial-mail"', 'data-k="near"', 'data-plan-lock-cta', e(__('admin.plan_lock.cta')),
            e(__('leads.trial_near_title', ['used' => $sent, 'cap' => 50, 'month' => 12])),
            e(__('leads.trial_near_text', ['left' => 50 - $sent, 'date' => '01/01'])))
            ->not->toContain(e(__('leads.trial_ask')));
    }

    $editor = ltsPage(ltsMember(false));
    expect($editor)->toContain('data-k="near"', e(__('leads.trial_ask')))
        ->not->toContain('data-plan-lock-cta');
})->with([45, 49]);

it('says the board\'s words at 45 of 50 in December', function (): void {
    ltsPlan(50);
    ltsLeads(45, now());

    expect(ltsPage(ltsMember(true)))
        ->toContain('Đã gửi 45/50 thư báo miễn phí của tháng 12.')
        ->toContain('Còn 5 thư. Khi hết, khách liên hệ mới vẫn được lưu và hiện ở đây, chỉ thư báo về email tạm dừng đến ngày 01/01.');
});

it('shows the used-up warning at 50 of 50 for the owner and for another member', function (): void {
    ltsPlan(50);
    ltsLeads(50, now());

    $owner = ltsPage(ltsMember(true));
    expect($owner)->toContain('data-state="trial-mail"', 'data-k="out"', 'data-plan-lock-cta',
        'Đã dùng hết 50 thư báo miễn phí của tháng 12.',
        'Khách liên hệ mới vẫn được lưu đủ và hiện ở danh sách này, chỉ thư báo về email tạm dừng đến ngày 01/01. Ghé đây thường xuyên để không bỏ sót khách.')
        ->not->toContain('data-k="near"');

    $editor = ltsPage(ltsMember(false));
    expect($editor)->toContain('data-k="out"', 'Muốn nhận thư báo ngay, nhờ người quản lý thanh toán của website nâng gói.')
        ->not->toContain('data-plan-lock-cta');
});

it('turns to «Đã hết» exactly when the lead email stops: the Trash counts, spam does not', function (): void {
    ltsPlan(50);
    ltsLeads(47, now());
    ltsLeads(2, now(), trashed: true);
    ltsLeads(6, now(), spam: true);
    ltsLeads(10, now()->subMonthNoOverflow()); // last month's
    $owner = ltsMember(true);
    $lead = fn (): bool => app(Tenancy::class)->enter(1, fn (): bool => app(TrialLeadMails::class)->allows(
        FormSubmission::query()->create(['form_id' => Form::query()->value('id'), 'data' => ['message' => 'x'], 'name' => 'Khách mới', 'status' => 'new']),
    ));

    expect(ltsPage($owner))->toContain('data-k="near"', e(__('leads.trial_near_title', ['used' => 49, 'cap' => 50, 'month' => 12])));
    expect($lead())->toBeTrue(); // the 50th is emailed
    expect(ltsPage($owner))->toContain('data-k="out"')->not->toContain('data-k="near"');
    expect($lead())->toBeFalse(); // the 51st is kept without its email
});

it('counts the month in the website\'s time zone and starts afresh at its next month', function (): void {
    ltsPlan(50);
    $owner = ltsMember(true);
    ltsLeads(50, CarbonImmutable::parse('2026-11-30 23:30', 'Asia/Ho_Chi_Minh')->utc());
    // the first moment of December in Hồ Chí Minh, still 30 November in UTC
    ltsLeads(45, CarbonImmutable::parse('2026-12-01 00:00', 'Asia/Ho_Chi_Minh')->utc());

    $this->travelTo(CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Ho_Chi_Minh'));
    expect(ltsPage($owner))->toContain('data-k="out"', 'Đã dùng hết 50 thư báo miễn phí của tháng 11.', 'tạm dừng đến ngày 01/12.');

    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Ho_Chi_Minh'));
    expect(ltsPage($owner))->toContain('data-k="near"', 'Đã gửi 45/50 thư báo miễn phí của tháng 12.', 'tạm dừng đến ngày 01/01.')
        ->not->toContain('data-k="out"');
});

it('adds at most two bounded counts to the page on a trial website, and one read of the payment permission with the strip, never one per lead', function (): void {
    $viewer = ltsMember(false);
    ltsLeads(5, now());
    ltsPage($viewer); // a first visit fills the request-wide lookups the way a warm worker has them
    $noCap = countQueries(fn () => ltsPage($viewer));

    ltsPlan(50);
    $few = countQueries(fn () => ltsPage($viewer));
    ltsLeads(40, now()); // 45: the strip shows
    $near = countQueries(fn () => expect(ltsPage($viewer))->toContain('data-k="near"'));
    ltsLeads(40, now()); // 85, past the cap
    $out = countQueries(fn () => expect(ltsPage($viewer))->toContain('data-k="out"'));

    expect($few)->toBeLessThanOrEqual($noCap + 2)
        ->and(max($near, $out))->toBeLessThanOrEqual($noCap + 3);
});

it('offers the owner «Xem gói nâng cấp» only as the locked card does: the upgrade invitation on and a support address', function (): void {
    ltsPlan(50);
    ltsLeads(50, now());
    $owner = ltsMember(true);
    $ask = 'Muốn nhận thư báo ngay, nhờ người quản lý thanh toán của website nâng gói.';

    expect(ltsPage($owner))->toContain('data-k="out"', 'data-plan-lock-cta', 'href="http://a.test/admin/settings/plan-usage#pu-plans"', e(__('admin.plan_lock.cta')))->not->toContain($ask)
        // an owner who may not open the plans' screen writes to the support mailbox, and the button says so
        ->and(ltsPage(ltsMember(true, settings: false)))->toContain('data-plan-lock-cta', 'href="mailto:hotro@example.test"', e(__('admin.pu.contact')))
        ->not->toContain(e(__('admin.plan_lock.cta')))->not->toContain('#pu-plans');

    // the switch off: the strip stays, with no button and without the line meant for the other members
    app(UpgradeInvitation::class)->set(false);
    expect(ltsPage($owner))->toContain('data-k="out"', 'Đã dùng hết 50 thư báo miễn phí của tháng 12.')
        ->not->toContain('data-plan-lock-cta')->not->toContain($ask);

    // on again, but no address to write to
    app(UpgradeInvitation::class)->set(true);
    config(['support.mailbox' => '', 'mail.from.address' => '']);
    expect(ltsPage($owner))->toContain('data-k="out"', 'Đã dùng hết 50 thư báo miễn phí của tháng 12.')
        ->not->toContain('data-plan-lock-cta')->not->toContain($ask);

    // another member is told whom to ask while the platform invites upgrades, and of no plan once it does not
    $editor = ltsMember(false);
    expect(ltsPage($editor))->toContain('data-k="out"', $ask)->not->toContain('data-plan-lock-cta');
    app(UpgradeInvitation::class)->set(false);
    expect(ltsPage($editor))->toContain('data-k="out"')->not->toContain($ask)->not->toContain('data-plan-lock-cta');
});

it('treats the owner of another website as a member here', function (): void {
    ltsPlan(50);
    ltsLeads(46, now());
    $user = User::factory()->create();
    app(Tenancy::class)->enter(2, fn () => grantRole($user, 'owner', ['forms.view', 'forms.manage', 'billing.manage']));
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['forms.view']));
    app(TeamContext::class)->forget();

    expect(ltsPage($user->fresh() ?? $user))->toContain('data-k="near"', 'Muốn nhận thư báo ngay, nhờ người quản lý thanh toán của website nâng gói.')
        ->not->toContain('data-plan-lock-cta');
});

it('reads the website\'s own limit over its plan\'s, and says nothing off the free trial', function (): void {
    $owner = ltsMember(true);
    ltsPlan(50);
    ltsLeads(18, now());
    ltsOverride(20);
    expect(ltsPage($owner))->toContain('data-k="near"', 'Đã gửi 18/20 thư báo miễn phí của tháng 12.');

    ltsLeads(42, now()); // 60, past the plan's 50
    ltsOverride(FeatureRegistry::LIMIT_MAX);
    expect(ltsPage($owner))->not->toContain('data-state="trial-mail"');

    // a trial plan without a cap of its own, the website's 50 over it
    ltsPlan(null);
    ltsOverride(50);
    expect(ltsPage($owner))->toContain('data-k="out"', 'Đã dùng hết 50 thư báo miễn phí của tháng 12.');

    // a paid plan with a cap (its own or the website's): its emails stop, but the strip's words are the trial's
    ltsPlan(50, free: false);
    expect(ltsPage($owner))->not->toContain('data-state="trial-mail"');
    ltsPlan(null, free: false);
    expect(ltsPage($owner))->not->toContain('data-state="trial-mail"');
});

it('prints the day the emails come back as day and month, in the reader\'s language', function (): void {
    ltsPlan(50);
    $owner = ltsMember(true);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Asia/Ho_Chi_Minh'));
    ltsLeads(50, now());

    expect(ltsPage($owner))->toContain('tạm dừng đến ngày 01/12.');
    $owner->forceFill(['preferences' => ['locale' => 'en']])->save();
    expect(ltsPage($owner->fresh() ?? $owner))->toContain('pause until Dec 1.')->not->toContain('01/12');
    foreach (['ja', 'zh'] as $locale) {
        $owner->forceFill(['preferences' => ['locale' => $locale]])->save();
        expect(ltsPage($owner->fresh() ?? $owner))->toContain('12月1日')->not->toContain('01/12');
    }
});

it('keeps the owner\'s page on a trial website within the inbox budget, warm and cold', function (): void {
    $owner = ltsMember(true);
    ltsLeads(5, now());
    ltsPage($owner);
    $noCap = countQueries(fn () => ltsPage($owner));

    ltsPlan(50);
    ltsLeads(42, now()); // 47: the strip and its button show
    Cache::flush();
    app()->forgetScopedInstances();
    $cold = countQueries(fn () => expect(ltsPage($owner))->toContain('data-k="near"', 'data-plan-lock-cta'));
    $warm = countQueries(fn () => expect(ltsPage($owner))->toContain('data-k="near"', 'data-plan-lock-cta'));

    // LeadInboxTest's limits for a website without a cap (cold ≤ 28, warm ≤ 16, the read of the open contact's
    // source included), plus the strip's two counts stopped at the cap: the plan's cap, the trial and the upgrade
    // invitation ride on the tab counts' statement. Whether the member handles the payments is one read more, asked
    // only while the strip shows and the platform invites upgrades
    expect($noCap)->toBeLessThanOrEqual(16) // +1: the payment band under the top bar, one read
        ->and($cold)->toBeLessThanOrEqual(28)
        ->and($warm)->toBeLessThanOrEqual(16 + 3)
        ->and($warm)->toBeLessThanOrEqual($noCap + 3);
});
