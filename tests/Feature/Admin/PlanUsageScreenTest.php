<?php

use App\Modules\Admin\Livewire\Settings\PlanUsage;
use App\Modules\Admin\Livewire\Settings\PlanUsageLog;
use App\Modules\Admin\Navigation\SettingsMenu;
use App\Modules\Admin\Support\Ai\AiAttempt;
use App\Modules\Admin\Support\Ai\AiBookMeter;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Admin\Support\Ai\AiUsageLog;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Plans\WebsitePlanUsage;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use App\Modules\Tenancy\Services\SiteCounters;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * «Gói & mức dùng»: who opens it and who sees the number of websites, what each limit and the AI words
 * meter read (the customer's shared words, the current website's own storage, languages and domains), and
 * what the page never carries: another website's name, another customer's figures, a cost or an id. Then what
 * this website spent its words on, the plans on sale, the notices, and «Nhật ký sử dụng» page by page.
 * seedTenancy: customer 1 owns websites 1 (a.test) and 2 (b.test). Here customer 2 owns website 3.
 */

const PUS_URL = 'http://a.test/admin/settings/plan-usage';

/** What the page asks on the free plan for the account owner, while customers may not order a website themselves. */
const PUS_FREE_QUERIES = 29;
const PUS_LOG_URL = PUS_URL.'/log';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    resetAiLedger();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['ai.providers.anthropic.key' => 'test-placeholder-not-a-key', 'support.mailbox' => 'hotro@nentang.test', 'support.phone' => '1900 1234']);
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('sites')->where('id', 2)->update(['name' => 'Website anh em']);
    $admin->table('domains')->where('site_id', 2)->update(['hostname' => 'website-anh-em.test']);
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    pusPlan(['ai.words_monthly' => 1000]);
    pusPlan(['ai.words_monthly' => 1000], tenant: 2);
});

afterEach(function (): void {
    Carbon::setTestNow();
    resetAiLedger();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

/** @param array<string, int|bool> $features the plan of customer $tenant and, unless $websites is false, of all its websites */
function pusPlan(array $features, int $tenant = 1, string $name = 'Khởi nghiệp', bool $websites = true): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'pus-'.strtolower((string) Str::ulid()), 'name' => $name, 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ($features as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $admin->table('tenants')->where('id', $tenant)->update(['plan_id' => $plan]);
    if ($websites) {
        $admin->table('sites')->where('tenant_id', $tenant)->update(['plan_id' => $plan]);
    }
}

/** @param array<string, int|bool> $values the own values of website $site, over its plan's */
function pusOwn(int $site, array $values): void
{
    foreach ($values as $key => $value) {
        DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => $site, 'feature_key' => $key, 'value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** @param list<string> $permissions */
function pusMember(string $role = 'admin', array $permissions = ['settings.manage', 'entries.view']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, $permissions));

    return $user->fresh();
}

/** The owner by default holds what an admin does and the customer's billing. */
function pusOwner(): User
{
    return pusMember('owner', ['settings.manage', 'entries.view', 'billing.manage']);
}

/** Charges $words to the customer of website $site through the ledger, as a finished AI job does. */
function pusCharge(int $words, int $site = 1, int $limit = 1000): void
{
    app(Tenancy::class)->enter($site, function () use ($words, $limit): void {
        $ulid = (string) Str::ulid();
        app(AiUsageLedger::class)->settle(new AiAttempt(
            ulid: $ulid, requestUlid: $ulid, attempt: 1, task: 'translate', channelId: 0, keyId: null, status: 'ok',
            period: app(AiWordQuota::class)->period(), book: 'words', units: $words, limit: $limit, costMicroUsd: 987654321,
        ));
    });
}

/** A lot of $total words of customer $tenant with $left of them unspent, on an order of its own. */
function pusLot(int $total, ?int $left = null, int $tenant = 1, ?Carbon $expiresAt = null): void
{
    $admin = DB::connection('pgsql_admin');
    $expiresAt ??= now()->addMonths(3);
    $admin->transaction(function () use ($admin, $total, $left, $tenant, $expiresAt): void {
        $ulid = (string) Str::ulid();
        $item = $admin->table('billing_items')->insertGetId([
            'code' => 'pus.'.Str::lower(Str::random(12)), 'kind' => 'ai_pack', 'recurrence' => 'once', 'scope' => 'account',
            'book' => 'words', 'units' => $total, 'valid_months' => 12,
        ]);
        $checkout = $admin->table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => Str::upper(Str::random(10)), 'tenant_id' => $tenant, 'site_id' => null, 'purpose' => 'topup',
            'net_vnd' => 765_000, 'vat_vnd' => 0, 'amount_vnd' => 765_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        $admin->table('billing_checkout_lines')->insert([
            'checkout_id' => $checkout, 'item_id' => $item, 'label' => 'Gói AI', 'quantity' => 1, 'unit_price_vnd' => 765_000, 'net_vnd' => 765_000, 'tax_code' => 'none', 'vat_rate_bp' => 0,
        ]);
        $admin->table('ai_credit_lots')->insert([
            'ulid' => $ulid, 'tenant_id' => $tenant, 'checkout_id' => $checkout, 'book' => 'words', 'units_total' => $total, 'units_left' => $left ?? $total,
            'expires_at' => $expiresAt->format('Y-m-d H:i:s.uP'), 'created_at' => $expiresAt->copy()->subMonths(12)->format('Y-m-d H:i:s.uP'),
        ]);
    });
}

/** Library bytes of website $site. */
function pusBytes(int $site, int $megabytes): void
{
    app(Tenancy::class)->enter($site, fn () => app(SiteCounters::class)->add(MediaStorage::BYTES, $megabytes * 1048576));
}

/** @param list<string> $hosts */
function pusDomains(int $site, array $hosts, bool $verified = true): void
{
    foreach ($hosts as $host) {
        DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => $site, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => false, 'verified_at' => $verified ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** @param list<string> $locales */
function pusLocales(int $site, array $locales, bool $enabled = true): void
{
    foreach ($locales as $locale) {
        DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => $site, 'locale' => $locale, 'is_default' => false, 'enabled' => $enabled, 'is_public' => $enabled, 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** Puts customer 1 on its plan as the free one. */
function pusTrial(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->where('id', $admin->table('tenants')->where('id', 1)->value('plan_id'))->update(['is_free' => true]);
}

/** The account owner of customer 1, on the free plan ($trial) with $places websites, while customers may order one themselves ($on). */
function pusMayOrder(int $places = 2, bool $on = true, bool $trial = true): User
{
    pusPlan(['sites.max' => $places]);
    if ($trial) {
        pusTrial();
    }
    $owner = pusOwner();
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    $admin->table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]);

    return $owner;
}

/** Where the button of the websites' row leads, and its words; null when there is none. */
function pusNewWebsite(string $html): ?array
{
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $button = $page->querySelector('li[data-pu-limit="trial"] > :last-child[data-pu-new-website]');
    expect($page->querySelectorAll('[data-pu-new-website]')->length)->toBe($button === null ? 0 : 1);

    return $button === null ? null : [$button->getAttribute('href'), trim((string) $button->textContent)];
}

/** The row of a paid plan for a further website: what it offers, its words, and where its button leads; null when there is none. */
function pusFurther(string $html): ?array
{
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $rows = $page->querySelectorAll('[data-pu-further]');
    $buttons = $page->querySelectorAll('[data-pu-new-website]');
    expect($rows->length)->toBeLessThan(2);
    $row = $rows->item(0);
    if ($row === null) {
        expect($buttons->length)->toBe(0);

        return null;
    }
    expect($row->previousElementSibling?->hasAttribute('data-pu-limit'))->toBeTrue()
        ->and($buttons->length)->toBe($row->querySelectorAll('[data-pu-new-website]')->length);

    return [$row->getAttribute('data-pu-further'), trim((string) preg_replace('/\s+/u', ' ', (string) $row->textContent)), $buttons->item(0)?->getAttribute('href')];
}

/** One charge (or a run that charged nothing) of website $site at $at, written as the ledger stores it. Returns its ulid. */
function pusEvent(DateTimeInterface|string $at, int $units = 10, string $task = 'translate', int $site = 1, array $with = []): string
{
    $ulid = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('ai_usage_events')->insert([
        'ulid' => $ulid, 'site_id' => $site, 'tenant_id' => $site === 3 ? 2 : 1, 'request_ulid' => $ulid, 'attempt' => 1, 'task' => $task, 'channel_id' => 0,
        'status' => $units > 0 ? 'ok' : 'failed', 'book' => 'words', 'units_charged' => $units, 'cost_micro_usd' => 987654321,
        'created_at' => is_string($at) ? $at : $at->format('Y-m-d H:i:s.uP'), ...$with,
    ]);

    return $ulid;
}

/** A plan of the catalog with its list price; $plan names an existing plan. Returns the plan's id. */
function pusSold(string $name, ?int $vnd, ?int $yearly = 10, int $words = 20000, int $images = 0, bool $active = true, bool $soon = false, bool $free = false, ?int $plan = null, int $order = 0): int
{
    $admin = DB::connection('pgsql_admin');
    $plan ??= (int) $admin->table('plans')->insertGetId([
        'key' => 'pus-'.strtolower((string) Str::ulid()), 'name' => $name, 'is_active' => $active, 'is_free' => $free, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $item = (int) $admin->table('billing_items')->insertGetId([
        'code' => 'pus.'.Str::lower(Str::random(12)), 'kind' => 'plan', 'plan_id' => $plan, 'recurrence' => 'monthly', 'scope' => 'site',
        'is_coming_soon' => $soon, 'sort_order' => $order, 'ai_words_monthly' => $words, 'ai_images_monthly' => $images,
    ]);
    $admin->table('billing_item_translations')->insert(['item_id' => $item, 'locale' => 'vi', 'name' => $name, 'fit' => 'Hợp với '.$name, 'status' => 'source']);
    if ($vnd !== null) {
        $admin->table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now()->subYear(), 'price_vnd' => $vnd, 'yearly_months' => $yearly]);
        $admin->table('billing_item_costs')->insert(['item_id' => $item, 'effective_from' => now()->subYear(), 'cost_vnd' => 5_432]);
    }

    return $plan;
}

/** The page once the blocks read after the first paint are there. */
function pusLoaded(User $user): string
{
    return app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($user)->test(PlanUsage::class)->call('load')->assertOk()->html());
}

/**
 * The log screen after $steps (a method and its arguments each).
 *
 * @param  array<string, string>  $query
 */
function pusLog(User $user, array $query = [], array ...$steps): string
{
    return app(Tenancy::class)->enter(1, function () use ($user, $query, $steps): string {
        $screen = Livewire::withQueryParams($query)->actingAs($user)->test(PlanUsageLog::class);
        foreach ($steps as $step) {
            $screen->call(...$step);
        }

        return $screen->assertOk()->html();
    });
}

/** @return list<string> the words of every match of $selector, spaces squeezed */
function pusTexts(string $html, string $selector): array
{
    $texts = [];
    foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll($selector) as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->textContent));
    }

    return $texts;
}

/** A clock whose last 40 days all lie in months the usage log has a partition for: day 20 of the next month. */
function pusLaterClock(): CarbonImmutable
{
    $now = CarbonImmutable::now('UTC')->startOfMonth()->addMonth()->addDays(19)->setTime(8, 0);
    Carbon::setTestNow($now);

    return $now;
}

function pusHtml(User $user): string
{
    return (string) test()->actingAs($user)->withSession(['locale' => 'vi'])->get(PUS_URL)->assertOk()->getContent();
}

/** The words of $selector's first match on the page, spaces squeezed; null when nothing matches. */
function pusText(string $html, string $selector): ?string
{
    $node = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector($selector);

    return $node === null ? null : trim((string) preg_replace('/\s+/u', ' ', (string) $node->textContent));
}

/** @return array{0: string|null, 1: string|null, 2: string|null} a limit row's figure, state chip and bar width */
function pusLimit(string $html, string $key): array
{
    $row = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-pu-limit="'.$key.'"]');
    $bar = $row?->querySelector('[aria-hidden="true"] > span[style]');

    return [
        $row === null ? null : trim((string) $row->querySelector('[data-pu-text]')?->textContent),
        $row?->querySelector('[data-pu-state]') instanceof Element ? trim((string) $row->querySelector('[data-pu-state]')->textContent) : null,
        $bar?->getAttribute('style'),
    ];
}

it('opens for a member who manages the settings and refuses any other, on the page and on a Livewire request', function (): void {
    $owner = pusOwner();
    $admin = pusMember();
    $author = pusMember('author', ['entries.view']);

    $this->actingAs($owner)->get(PUS_URL)->assertOk();
    $this->actingAs($admin)->get(PUS_URL)->assertOk()->assertSee('Gói & mức dùng');
    $this->actingAs($author)->get(PUS_URL)->assertForbidden();

    app(Tenancy::class)->enter(1, function () use ($admin, $author): void {
        Livewire::actingAs($author)->test(PlanUsage::class)->assertForbidden();
        // the page was opened by someone who may; the next request comes from someone who may not
        $open = Livewire::actingAs($admin)->test(PlanUsage::class)->assertOk();
        $this->actingAs($author);
        $open->call('$refresh')->assertForbidden();
    });
});

it('is the last entry of «Hệ thống», found by the admin search, and left out without the right to the settings', function (): void {
    $admin = pusMember();
    $author = pusMember('author', ['entries.view']);
    $system = static fn (): array => array_column(collect(SettingsMenu::groups())->firstWhere('key', 'system')['items'] ?? [], 'key');

    $this->actingAs($admin);
    expect(app(Tenancy::class)->enter(1, $system))->toContain('social')
        ->and(array_slice(app(Tenancy::class)->enter(1, $system), -1))->toBe(['quota']);
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore(['site_id' => 1, 'module_key' => 'settings', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->withSession(['locale' => 'vi'])->get('http://a.test/admin/search?q='.urlencode('muc dung'))->assertOk()->assertSee(PUS_URL, false);

    $this->actingAs($author);
    expect(app(Tenancy::class)->enter(1, $system))->not->toContain('quota');
});

it('shows the words the customer’s websites share, and never which other website used them', function (): void {
    $admin = pusMember();
    pusCharge(100);
    expect(pusText(pusHtml($admin), '[data-pu-left]'))->toBe('900');

    pusCharge(350, site: 2);
    $html = pusHtml($admin);

    expect(pusText($html, '[data-pu-left]'))->toBe('550')
        ->and(pusText($html, '[data-pu-plan-line]'))->toBe('Gói tháng: 550/1.000 từ')
        ->and($html)->not->toContain('Website anh em')->not->toContain('website-anh-em')->not->toContain('bbbbbb')->not->toContain('SITEB0000');
});

it('gives the same words left as the figure that stops an AI job', function (): void {
    pusLot(500, 300);
    pusCharge(940);
    // a running job holds 40 words: held, not used, for both
    app(Tenancy::class)->enter(1, fn () => app(AiUsageLedger::class)->hold((string) Str::ulid(), app(AiWordQuota::class)->period(), 'words', 40, 1000, 60));

    [$state, $meter] = app(Tenancy::class)->enter(1, fn (): array => [app(AiWordQuota::class)->state(), app(AiBookMeter::class)->meter('words')]);

    expect($state)->toBe(['used' => 940, 'limit' => 1000, 'left' => 360, 'from_lots' => 0, 'lots_left' => 300])
        ->and($meter)->toBe([...$state, 'lots_total' => 500])
        ->and(pusText(pusHtml(pusMember()), '[data-pu-left]'))->toBe('360');
});

it('is not moved by another customer’s use, lots, storage, languages or domains, nor by a sibling’s own', function (): void {
    pusPlan(['ai.words_monthly' => 1000, 'sites.max' => 9, 'media.storage_mb' => 100, 'custom_domains.max' => 10, 'locales.max' => 10]);
    pusTrial();
    $owner = pusOwner();
    $read = static fn (string $html): array => [
        pusText($html, '[data-pu-left]'), pusText($html, '[data-pu-lots-line]'),
        ...array_map(static fn (string $key): array => pusLimit($html, $key), ['trial', 'storage', 'locales', 'domains']),
    ];
    $before = $read(pusHtml($owner));

    pusCharge(700, site: 3);
    pusLot(5000, tenant: 2);
    foreach ([2, 3] as $other) {
        pusBytes($other, 60);
        pusLocales($other, ['en', 'ja']);
        pusDomains($other, ["rieng{$other}.test"]);
    }

    expect($read(pusHtml($owner)))->toBe($before)
        ->and($before[2][0])->toBe('2 / 9')
        ->and($before[3][0])->toBe('0 MB / 100 MB');
});

it('counts the trial websites only on the free plan, only for who may read the billing, and never as a limit used up', function (): void {
    $admin = pusMember();
    $owner = pusOwner();

    expect(pusLimit(pusHtml($owner), 'trial')[0])->toBeNull(); // a paid plan is one website: nothing to count

    pusTrial();
    $html = pusHtml($owner);
    expect(pusLimit($html, 'trial'))->toMatchArray([0 => '2 / 1', 1 => null])
        ->and($html)->toContain('Website dùng thử')->toContain('Mỗi người một website dùng thử')->not->toContain('Số website')
        ->and($html)->not->toContain('Website anh em')->not->toContain('website-anh-em')
        ->and(pusLimit(pusHtml($admin), 'trial')[0])->toBeNull();

    // the right to the billing held on another website of the same customer says nothing on this one
    $elsewhere = pusMember();
    app(Tenancy::class)->enter(2, fn () => grantRole($elsewhere, 'owner', ['settings.manage', 'billing.manage']));
    $html = pusHtml($elsewhere->fresh());
    expect(pusLimit($html, 'trial')[0])->toBeNull()
        ->and($html)->not->toContain('Mỗi người một website dùng thử'); // the words above; «Website dùng thử» alone also opens a line of the closed-website box
});

it('leads the account owner from the row of the websites to a new one, and nobody a new one would be refused to', function (): void {
    $owner = pusMayOrder();
    expect(pusNewWebsite(pusHtml($owner)))->toBe([route('admin.websites.new'), 'Tạo website mới']);

    // another member who may pay on this website, but whose websites the customer's are not
    expect(pusNewWebsite(pusHtml(pusOwner())))->toBeNull();

    // the two websites take both places, and the one past the limit that a payment waits for
    pusMayOrder(1);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    $html = pusHtml($owner);
    expect(pusLimit($html, 'trial')[0])->toBe('2 / 1')->and(pusNewWebsite($html))->toBeNull();
});

it('has a row for a further website on a paid plan: the button for the account owner, who to ask for any other', function (): void {
    $owner = pusMayOrder(trial: false);
    $lead = 'Thêm website Mỗi website có một gói riêng. Từ AI của mọi gói cộng chung cho cả tài khoản. ';
    $ask = $lead.'Tạo website mới phát sinh thanh toán, nên chỉ chủ tài khoản làm được. Hãy nhờ chủ tài khoản tạo.';
    expect(pusFurther(pusHtml($owner)))->toBe(['order', $lead.'Tạo website mới', route('admin.websites.new')]);

    // one who may pay on this website, and one who manages its settings alone
    expect(pusFurther(pusHtml(pusOwner())))->toBe(['owner_only', $ask, null])
        ->and(pusFurther(pusHtml(pusMember())))->toBe(['owner_only', $ask, null]);

    // the free plan keeps its own row, whoever looks
    pusTrial();
    expect(pusHtml($owner))->not->toContain('data-pu-further')
        ->and(pusHtml(pusMember()))->not->toContain('data-pu-further');
});

it('has no row for a further website without a plan, or while none can be ordered whoever asks', function (): void {
    $owner = pusMayOrder(trial: false);
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    app()->instance(PaidWebsiteStarter::class, $starter);
    $reasons = [PaidWebsiteRefused::RUNNING, PaidWebsiteRefused::WAITING, PaidWebsiteRefused::OVER_LIMIT, PaidWebsiteRefused::NO_OWNER, PaidWebsiteRefused::SUPPORT_SESSION, PaidWebsiteRefused::CHECKOUT_OFF];
    $starter->shouldReceive('orderRefusal')->times(count($reasons))->andReturn(...$reasons);
    foreach ($reasons as $reason) {
        expect(pusFurther(pusHtml($owner)))->toBeNull($reason);
    }

    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->shouldReceive('orderRefusal')->once()->andReturnUsing(static fn () => DB::select('select no_such_column from sites'));
    app()->instance(PaidWebsiteStarter::class, $starter);
    $html = pusHtml($owner);
    expect(pusFurther($html))->toBeNull()
        ->and(pusLimit($html, 'domains')[0])->not->toBeNull()
        ->and($html)->not->toContain('data-pu-notice="failed-');

    // no plan, then ordering off: not even asked
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->shouldNotReceive('orderRefusal');
    app()->instance(PaidWebsiteStarter::class, $starter);
    $admin = DB::connection('pgsql_admin');
    $plans = [$admin->table('tenants')->where('id', 1)->value('plan_id'), $admin->table('sites')->where('id', 1)->value('plan_id')];
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => null]);
    expect(pusFurther(pusHtml($owner)))->toBeNull();
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plans[0]]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $plans[1]]);
    pusMayOrder(on: false, trial: false);
    $admin->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    expect(pusFurther(pusHtml($owner)))->toBeNull();
});

it('leads nobody to a new website in a support session', function (): void {
    $owner = pusMayOrder();
    $draw = static fn (): string => app(Tenancy::class)->enter(1, static fn (): string => Livewire::actingAs($owner)->test(PlanUsage::class)->html());
    expect(pusNewWebsite($draw()))->not->toBeNull();

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($owner);
    app(SupportSession::class)->start(User::factory()->create(), $owner, 1, 'Hỗ trợ kiểm tra gói', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    expect(pusNewWebsite($draw()))->toBeNull();
});

it('shows the row of the websites without the button when that cannot be read, a failed query included', function (): void {
    $owner = pusMayOrder();
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->shouldReceive('orderRefusal')->once()->andReturnUsing(static fn () => DB::select('select no_such_column from sites'));
    app()->instance(PaidWebsiteStarter::class, $starter);

    $html = pusHtml($owner);
    expect(pusNewWebsite($html))->toBeNull()
        ->and(pusLimit($html, 'trial')[0])->toBe('2 / 2')
        ->and(pusLimit($html, 'domains')[0])->not->toBeNull()
        ->and($html)->not->toContain('data-pu-notice="failed-');
});

it('asks nothing more and adds nothing to the row while customers may not order a website themselves', function (): void {
    $owner = pusMayOrder(on: false);
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->shouldNotReceive('orderRefusal');
    app()->instance(PaidWebsiteStarter::class, $starter);

    pusHtml($owner);
    $html = '';
    $off = countQueries(static function () use ($owner, &$html): void {
        $html = pusHtml($owner);
    });
    // as many as with the switch never read for the row: it rides the statement that reads the website's plan
    fwrite(STDERR, "\nplan-usage queries, free plan, ordering off: {$off}\n");
    expect($off)->toBe(PUS_FREE_QUERIES)
        ->and(pusNewWebsite($html))->toBeNull();

    // not even the marker a redraw needs for a part that comes and goes
    preg_match('/<li[^>]+data-pu-limit="trial".*?<\/li>/s', $html, $row);
    expect(substr_count($row[0], '<!--[if'))->toBe(4);
});

it('reads the words meter in each state', function (int $limit, int $used, ?array $lot, array $expected): void {
    if ($lot !== null) {
        pusLot(...$lot); // on the database's own clock, before the page's clock is set
    }
    Carbon::setTestNow(CarbonImmutable::parse(app(AiWordQuota::class)->period(), 'Asia/Ho_Chi_Minh')->addDays(9)->setTime(12, 0));
    if ($used > 0) {
        pusCharge($used, limit: 1000);
    }
    pusPlan(['ai.words_monthly' => $limit]);

    $html = pusHtml(pusOwner());
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect([
        $dom->querySelector('[data-pu-words]')?->getAttribute('data-pu-words'),
        pusText($html, '[data-pu-left]'),
        pusText($html, '[data-pu-plan-line]'),
        pusText($html, '[data-pu-lots-line]'),
        pusText($html, '[data-pu-note]'),
    ])->toBe($expected);
})->with([
    'enough' => [1000, 799, null, ['ok', '201', 'Gói tháng: 201/1.000 từ', 'Đã mua thêm: chưa mua', null]],
    // 800 words in 10 days: 80 a day, so 200 last 2.5 days, said as 3
    'low, with the pace of the month' => [1000, 800, null, ['low', '200', 'Gói tháng: 200/1.000 từ', 'Đã mua thêm: chưa mua', 'Với nhịp hiện tại, phần còn lại đủ khoảng 3 ngày.']],
    'used up' => [1000, 1000, null, ['out', '0', 'Gói tháng: 0/1.000 từ', 'Đã mua thêm: chưa mua', 'Việc dịch và viết tiêu đề, mô tả Google tạm dừng tới ngày 1 tháng sau. Cần thêm ngay, hãy liên hệ hỗ trợ. Bài đã viết vẫn còn nguyên.']],
    'the allowance lowered below the use' => [500, 700, null, ['out', '0', 'Gói tháng: 0/500 từ', 'Đã mua thêm: chưa mua', 'Việc dịch và viết tiêu đề, mô tả Google tạm dừng tới ngày 1 tháng sau. Cần thêm ngay, hãy liên hệ hỗ trợ. Bài đã viết vẫn còn nguyên.']],
    'a plan with no words at all' => [0, 0, null, ['none', '0', 'Gói tháng: 0/0 từ', 'Đã mua thêm: chưa mua', null]],
    'only bought words' => [0, 0, [400], ['ok', '400', 'Gói tháng: 0/0 từ', 'Đã mua thêm: 400/400 từ', null]],
    'the allowance and a part-spent lot' => [1000, 600, [500, 450], ['ok', '850', 'Gói tháng: 400/1.000 từ', 'Đã mua thêm: 450/500 từ', null]],
    'a lot spent in an earlier month does not make this one low' => [1000, 0, [4000, 0], ['ok', '1.000', 'Gói tháng: 1.000/1.000 từ', 'Đã mua thêm: 0/4.000 từ', null]],
    // the plan gives no words, so the 1st brings none either: nothing says «until the 1st»
    'only bought words, all spent' => [0, 0, [400, 0], ['out', '0', 'Gói tháng: 0/0 từ', 'Đã mua thêm: 0/400 từ', 'Việc dịch và viết tiêu đề, mô tả Google đang tạm dừng. Cần thêm, hãy liên hệ hỗ trợ. Bài đã viết vẫn còn nguyên.']],
    // 700 of the 1,700 words came from the lot: 300 left of the 2,000 the month had
    'low counts the bought words this month spent' => [1000, 1700, [1000], ['low', '300', 'Gói tháng: 0/1.000 từ', 'Đã mua thêm: 300/1.000 từ', 'Với nhịp hiện tại, phần còn lại đủ khoảng 2 ngày.']],
    'low with nothing used this month: no pace to speak of' => [0, 0, [1000, 40], ['low', '40', 'Gói tháng: 0/0 từ', 'Đã mua thêm: 40/1.000 từ', null]],
]);

it('tells a member who does not handle the payments whom to ask for more words', function (int $limit, string $note): void {
    pusLot(400, 0);
    pusPlan(['ai.words_monthly' => $limit]);
    if ($limit > 0) {
        pusCharge($limit, limit: $limit);
    }

    expect(pusText(pusHtml(pusMember()), '[data-pu-note]'))->toBe($note);
})->with([
    'until the 1st' => [1000, 'Việc dịch và viết tiêu đề, mô tả Google tạm dừng tới ngày 1 tháng sau. Cần thêm ngay, hãy nhờ người quản lý thanh toán của website mua thêm từ AI. Bài đã viết vẫn còn nguyên.'],
    'a plan with no words' => [0, 'Việc dịch và viết tiêu đề, mô tả Google đang tạm dừng. Cần thêm, hãy nhờ người quản lý thanh toán của website mua thêm từ AI. Bài đã viết vẫn còn nguyên.'],
]);

it('gives the pace only when the words would run out before the month ends', function (int $daysToGo, int $perDay, int $more, ?string $note): void {
    // the running month, whatever its length: 5 allowances of a day are left with $daysToGo days to go
    $month = CarbonImmutable::parse(app(AiWordQuota::class)->period(), 'Asia/Ho_Chi_Minh');
    $gone = $month->daysInMonth - $daysToGo;
    Carbon::setTestNow($month->addDays($gone - 1)->setTime(12, 0));
    $used = $gone * $perDay;
    pusPlan(['ai.words_monthly' => $used + 5 * $perDay + $more]);
    pusCharge($used, limit: $used);

    $html = pusHtml(pusMember());

    expect(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-pu-words]')?->getAttribute('data-pu-words'))->toBe('low')
        ->and(pusText($html, '[data-pu-note]'))->toBe($note);
})->with([
    'gone the day before the last one' => [6, 100, 0, 'Với nhịp hiện tại, phần còn lại đủ khoảng 5 ngày.'],
    'gone on the last day' => [5, 100, 0, 'Với nhịp hiện tại, phần còn lại đủ khoảng 5 ngày.'],
    'one word more than the month needs' => [5, 100, 1, null],
    'past the end of the month' => [3, 100, 0, null],
    'on the last day' => [0, 100, 0, null],
]);

it('says which words are used first to the pointer, the keyboard and a screen reader alike', function (): void {
    pusLot(500, 450);
    pusCharge(600);
    $dom = HTMLDocument::createFromString(pusHtml(pusMember()), LIBXML_NOERROR);
    $bar = $dom->querySelector('[data-pu-bar]');
    $bubble = $bar?->querySelector('[x-show="tip"]');
    $text = 'Còn 850/1.500 từ AI · gói tháng 400 · mua thêm 450 · trừ hạn ngạch gói trước, phần mua thêm sau';

    expect($bar?->getAttribute('role'))->toBe('img')
        ->and($bar?->getAttribute('aria-label'))->toBe($text)
        ->and($bar?->getAttribute('tabindex'))->toBe('0')
        ->and($bar?->getAttribute('x-on:focus'))->toBe('tip = true')
        ->and($bar?->querySelector('[title]')?->getAttribute('title'))->toBe($text)
        // hidden until the keyboard is on the bar
        ->and(trim((string) $bubble?->textContent))->toBe($text)
        ->and($bubble?->hasAttribute('x-cloak'))->toBeTrue();
});

it('leaves an expired lot out of the words', function (): void {
    pusLot(5000, expiresAt: now()->subDay());

    $html = pusHtml(pusMember());
    expect(pusText($html, '[data-pu-left]'))->toBe('1.000')
        ->and(pusText($html, '[data-pu-lots-line]'))->toBe('Đã mua thêm: chưa mua');
});

it('marks a limit from 80 %, when full, past it, and when the plan gives none', function (int $limit, int $usedMb, array $expected): void {
    pusPlan(['media.storage_mb' => $limit]);
    if ($usedMb > 0) {
        pusBytes(1, $usedMb);
    }

    expect(pusLimit(pusHtml(pusMember()), 'storage'))->toBe($expected);
})->with([
    'room left' => [100, 79, ['79 MB / 100 MB', null, 'width: 79%']],
    'from 80 %' => [100, 80, ['80 MB / 100 MB', 'Sắp hết', 'width: 80%']],
    'full' => [100, 100, ['100 MB / 100 MB', 'Đã dùng hết', 'width: 100%']],
    'past the limit: the real figure, the bar full' => [100, 150, ['150 MB / 100 MB', 'Đã dùng hết', 'width: 100%']],
    'gigabytes from a thousand megabytes' => [2000, 1200, ['1,2 GB / 2 GB', null, 'width: 60%']],
    'none in the plan' => [0, 0, ['—', 'Không có trong gói', 'width: 0%']],
    'none in the plan, some used' => [0, 5, ['5 MB / 0 MB', 'Không có trong gói', 'width: 100%']],
]);

it('says in words that the plan sets no limit', function (): void {
    pusPlan(['media.storage_mb' => FeatureRegistry::LIMIT_MAX, 'locales.max' => FeatureRegistry::LIMIT_MAX]);
    pusOwn(1, ['locales.gift' => 2]);

    $html = pusHtml(pusMember());
    expect(pusLimit($html, 'storage')[0])->toEndWith(' / Không giới hạn')
        ->and(pusLimit($html, 'locales')[0])->toBe('1 / Không giới hạn');
});

it('names the storage as the overview does, for it counts the pages and posts too', function (string $locale, string $name): void {
    expect(__('admin.pu.lim.storage', locale: $locale))->toBe($name)->toBe(__('dash.st_label', locale: $locale));
})->with([['vi', 'Dung lượng đã dùng'], ['en', 'Storage used'], ['ja', '使用中の容量'], ['zh', '已用容量']]);

it('counts languages against the plan’s, bought and given ones, and a domain with and without www once', function (): void {
    pusPlan(['locales.max' => 2, 'custom_domains.max' => 3]);
    pusLocales(1, ['en', 'ja']);
    pusDomains(1, ['congty.test', 'www.congty.test', 'shop.congty.test']);
    pusOwn(1, ['locales.extra' => 1, 'locales.gift' => 2]);

    $html = pusHtml(pusMember());
    expect(pusLimit($html, 'locales'))->toBe(['3 / 5', null, 'width: 60%'])
        ->and(pusLimit($html, 'domains'))->toBe(['2 / 3', null, 'width: 66%']);
});

it('counts a domain still waiting to be pointed, and leaves out a language switched off', function (): void {
    pusPlan(['locales.max' => 5, 'custom_domains.max' => 5]);
    pusLocales(1, ['en']);
    pusLocales(1, ['ja'], enabled: false);
    pusDomains(1, ['congty.test']);
    pusDomains(1, ['dang-cho.test', 'www.dang-cho.test'], verified: false);

    $html = pusHtml(pusMember());
    expect(pusLimit($html, 'locales')[0])->toBe('2 / 5')
        ->and(pusLimit($html, 'domains')[0])->toBe('2 / 5');
});

it('reads the plan the website carries before its customer’s, and the customer’s when it carries none', function (): void {
    pusPlan(['media.storage_mb' => 100, 'custom_domains.max' => 3, 'workflow.editorial' => true]);
    pusPlan(['media.storage_mb' => 700, 'custom_domains.max' => 9, 'rbac.custom_roles' => true], name: 'Của khách', websites: false);
    $admin = pusMember();
    $read = static fn (string $html): array => [
        pusText($html, '#pu-plan-h'), pusLimit($html, 'storage')[0], pusLimit($html, 'domains')[0],
        pusText($html, '[data-pu-switch="workflow"]'), pusText($html, '[data-pu-switch="roles"]'),
    ];

    expect($read(pusHtml($admin)))->toBe([
        'Gói Khởi nghiệp', '0 MB / 100 MB', '0 / 3', 'Quy trình biên tập nhiều bước Có trong gói', 'Tự tạo nhóm quyền Không có trong gói',
    ]);

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => null]);
    expect($read(pusHtml($admin)))->toBe([
        'Gói Của khách', '0 MB / 700 MB', '0 / 9', 'Quy trình biên tập nhiều bước Không có trong gói', 'Tự tạo nhóm quyền Có trong gói',
    ]);
});

it('reads the website’s own storage, domain limit and switches over its plan’s, and never a sibling’s', function (): void {
    pusPlan(['media.storage_mb' => 100, 'custom_domains.max' => 3, 'workflow.editorial' => true]);
    $admin = pusMember();
    $read = static fn (string $html): array => [
        pusLimit($html, 'storage')[0], pusLimit($html, 'domains')[0],
        pusText($html, '[data-pu-switch="workflow"]'), pusText($html, '[data-pu-switch="roles"]'),
    ];
    $own = ['media.storage_mb' => 250, 'custom_domains.max' => 7, 'workflow.editorial' => false, 'rbac.custom_roles' => true];

    pusOwn(2, $own);
    expect($read(pusHtml($admin)))->toBe([
        '0 MB / 100 MB', '0 / 3', 'Quy trình biên tập nhiều bước Có trong gói', 'Tự tạo nhóm quyền Không có trong gói',
    ]);

    pusOwn(1, $own);
    expect($read(pusHtml($admin)))->toBe([
        '0 MB / 250 MB', '0 / 7', 'Quy trình biên tập nhiều bước Không có trong gói', 'Tự tạo nhóm quyền Có trong gói',
    ]);
});

it('says whether the plan gives each switch, and names the plan or its absence', function (): void {
    $admin = pusMember();
    pusPlan(['workflow.editorial' => true], name: 'Bán <b>hàng</b>');
    $html = pusHtml($admin);

    expect(pusText($html, '[data-pu-switch="workflow"]'))->toBe('Quy trình biên tập nhiều bước Có trong gói')
        ->and(pusText($html, '[data-pu-switch="roles"]'))->toBe('Tự tạo nhóm quyền Không có trong gói')
        ->and(pusText($html, '#pu-plan-h'))->toBe('Gói Bán <b>hàng</b>')
        ->and($html)->not->toContain('<b>hàng</b>');

    DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->update(['plan_id' => null]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    $html = pusHtml($admin);
    expect(pusText($html, '#pu-plan-h'))->toBe('Chưa có gói')
        ->and(pusText($html, '[data-pu-plan]'))->toBeNull();
});

it('carries no cost, price, provider, channel or numeric id', function (): void {
    pusLot(500);
    pusCharge(100);
    pusTrial();
    $owner = pusOwner();
    $html = pusHtml($owner);
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $page = (string) $dom->querySelector('[data-pu-words]')?->closest('[wire\:id]')?->outerHTML;

    expect($page)->toContain('data-pu-limit="trial"')
        ->not->toContain('987654321')->not->toContain('987.654')->not->toContain('765000')->not->toContain('765.000')
        ->not->toContain('₫')->not->toContain('/tháng')->not->toMatch('/micro_usd|channel|tokens|anthropic|claude|tenant_id|site_id|plan_id/i');

    // nothing public on the component: a Livewire request can neither read nor send a figure
    expect(app(Tenancy::class)->enter(1, fn (): array => Livewire::actingAs($owner)->test(PlanUsage::class)->instance()->all()))->toBe([]);
});

it('hides the words while no AI job is set up, and draws no image card', function (): void {
    $admin = pusMember();
    expect(pusHtml($admin))->toContain('data-pu-words')->not->toContain('Ảnh AI');

    config(['ai.providers.anthropic.key' => null]);
    expect(pusHtml($admin))->not->toContain('data-pu-words')->toContain('data-pu-limit="storage"');
});

it('leads to support by mail, else by phone, else shows no button', function (): void {
    $admin = pusMember();
    $href = static fn (): ?string => HTMLDocument::createFromString(pusHtml($admin), LIBXML_NOERROR)->querySelector('[data-pu-contact]')?->getAttribute('href');

    expect($href())->toBe('mailto:hotro@nentang.test');
    config(['support.mailbox' => '', 'mail.from.address' => '']);
    expect($href())->toBe('tel:19001234');
    config(['support.phone' => '']);
    expect($href())->toBeNull();
});

it('reads the page on a flat query budget, whatever the websites, AI jobs, lots, languages and domains', function (): void {
    $owner = pusOwner();
    pusCharge(5);
    pusHtml($owner);
    $open = fn (): int => countQueries(fn () => app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(PlanUsage::class)->assertOk()));
    $page = fn (): int => countQueries(fn () => pusHtml($owner));
    $open();
    [$component, $whole] = [$open(), $page()];

    foreach (range(1, 6) as $i) {
        DB::connection('pgsql_admin')->table('sites')->insert(['ulid' => 'SITEX00000000000000000000'.$i, 'tenant_id' => 1, 'code' => 'xxxxx'.$i, 'name' => 'X'.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        pusCharge(3, site: $i % 2 + 1);
        pusLot(100);
        pusDomains(1, ["them{$i}.test"]);
    }
    pusLocales(1, ['en', 'ja', 'zh']);

    fwrite(STDERR, "\nplan-usage queries: component {$component}, page {$whole}\n");
    expect($open())->toBe($component)
        ->and($page())->toBe($whole);
});

it('refuses the log and every Livewire call of both screens without the right to the settings', function (): void {
    $author = pusMember('author', ['entries.view']);
    $this->actingAs($author)->get(PUS_LOG_URL)->assertForbidden();
    auth()->logout();
    $this->get(PUS_LOG_URL)->assertRedirect();

    app(Tenancy::class)->enter(1, function () use ($author): void {
        Livewire::actingAs($author)->test(PlanUsageLog::class)->assertForbidden();
    });
    foreach ([[PlanUsage::class, 'load', []], [PlanUsageLog::class, 'pick', ['translate']], [PlanUsageLog::class, 'older', ['x']], [PlanUsageLog::class, 'newer', ['x']], [PlanUsageLog::class, 'reload', []]] as [$class, $method, $arguments]) {
        $member = pusMember();
        app(Tenancy::class)->enter(1, function () use ($member, $author, $class, $method, $arguments): void {
            $screen = Livewire::actingAs($member)->test($class)->assertOk();
            $this->actingAs($author); // the screen was opened by someone who may; the call comes from someone who may not
            $screen->call($method, ...$arguments)->assertForbidden();
        });
    }
});

it('reads what the words were spent on after the first paint, this website’s own only', function (): void {
    $now = pusLaterClock();
    pusEvent($now->subDays(29), 300);
    pusEvent($now->subDays(2), 100);
    pusEvent($now->subHour(), 38, 'seo_pair');
    pusEvent($now->subHours(2), 42, 'seo_pair');
    pusEvent($now->subHours(3), 0, 'seo_pair');
    pusEvent($now->subDays(31), 5000);          // before the 30 days
    pusEvent($now->subHour(), 777, site: 2);    // a sibling website of the same customer
    pusEvent($now->subHour(), 888, site: 3);    // another customer
    pusEvent($now->subHour(), 9, 'image_generate', with: ['book' => 'images']);
    $member = pusMember();

    $first = pusHtml($member);
    expect($first)->toContain('wire:init="load"')->toContain('Đang tải mức dùng…')->not->toContain('data-pu-uses')
        ->and(pusText($first, '[data-pu-enough]'))->toBe('Đủ khoảng 22 lần viết tiêu đề và mô tả Google, hoặc dịch 1.000 từ bản gốc.');

    $html = pusLoaded($member);
    expect($html)->not->toContain('wire:init')->not->toContain('-777 từ')->not->toContain('-888 từ')->not->toContain('Website anh em')
        ->and(pusText($html, '[data-pu-uses-total]'))->toBe('480 từ AI')
        ->and(pusTexts($html, '[data-pu-use]'))->toBe(['Dịch 400 từ 2 lần dịch · trung bình 200 từ mỗi lần', 'Viết tiêu đề và mô tả Google 80 từ 2 lần chạy · trung bình 40 từ mỗi lần'])
        ->and(pusTexts($html, '[data-pu-charge]'))->toHaveCount(4)
        // this website's own average, 40 words a run, and the pace with the work it mostly went to
        ->and(pusText($html, '[data-pu-enough]'))->toBe('Đủ khoảng 25 lần viết tiêu đề và mô tả Google, hoặc dịch 1.000 từ bản gốc — theo mức dùng thật của website này.')
        ->and(pusText($html, '[data-pu-note]'))->toBe('Nhịp 30 ngày qua 480 từ, chủ yếu cho dịch.');
});

it('says so when nothing was spent in 30 days, with no pace and no «plan still fits»', function (): void {
    $now = pusLaterClock();
    pusEvent($now->subDays(31), 500);
    pusEvent($now->subDay(), 0);
    pusSold('Doanh nghiệp', 290_000);
    $html = pusLoaded(pusMember());

    expect(pusText($html, '[data-pu-uses-empty]'))->toBe('30 ngày qua website này chưa dùng từ AI nào. Từ AI chỉ bị trừ khi bạn bấm dịch bằng AI hoặc «Gợi ý tiêu đề & mô tả».')
        ->and(pusText($html, '[data-pu-latest-empty]'))->toBe('Chưa có lần trừ nào trong 30 ngày qua.')
        ->and(pusText($html, '[data-pu-uses-total]'))->toBe('0 từ AI')
        ->and(pusText($html, '[data-pu-note]'))->toBeNull()
        ->and(pusText($html, '[data-pu-fits]'))->toBeNull();
});

it('reads a kind of work it has no name for as one neutral word, never as its key', function (): void {
    $now = pusLaterClock();
    pusEvent($now->subHours(2), 30, 'label');
    pusEvent($now->subHours(3), 20, 'email_template');
    $member = pusMember();

    $html = pusLoaded($member);
    expect(pusTexts($html, '[data-pu-use]'))->toBe(['Khác 50 từ 2 lần chạy · trung bình 25 từ mỗi lần'])
        ->and(pusText($html, '[data-pu-note]'))->toBe('Nhịp 30 ngày qua 50 từ.');
    $log = pusLog($member);
    expect(pusTexts($log, '[data-pu-charge]'))->toHaveCount(2)->each->toContain('Khác')
        ->and(pusTexts($log, '[role="radio"]'))->toBe(['Tất cả', 'Dịch', 'Viết tiêu đề và mô tả Google', 'Viết bài', 'Sửa bài viết, trang'])
        ->and($html.$log)->not->toContain('email_template')->not->toContain('admin.pu.');
});

it('prints a charge’s day and time in the website’s time zone', function (): void {
    $now = pusLaterClock(); // 08:00 UTC, 15:00 in Ho Chi Minh City
    pusEvent($now->setTime(2, 12), 1010);
    pusEvent($now->subDay()->setTime(17, 30), 264);  // 00:30 today there
    pusEvent($now->subDay()->setTime(7, 5), 41, 'seo_pair');
    pusEvent($now->subDays(9)->setTime(3, 31), 880);

    expect(pusTexts(pusLoaded(pusMember()), '[data-pu-charge]'))->toBe([
        'Hôm nay 09:12 Dịch -1.010 từ',
        'Hôm nay 00:30 Dịch -264 từ',
        'Hôm qua 14:05 Viết tiêu đề và mô tả Google -41 từ',
        $now->subDays(9)->format('d/m/Y').' 10:31 Dịch -880 từ',
    ]);
});

it('says why a website with no plan has no words, and keeps the meter when it does have some', function (): void {
    $admin = DB::connection('pgsql_admin');
    pusSold('Doanh nghiệp', 290_000);
    $admin->table('sites')->where('tenant_id', 1)->update(['plan_id' => null]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    $member = pusOwner();

    config(['bs-ai.words_monthly' => 0]);
    $html = pusHtml($member);
    expect(pusText($html, '[data-pu-notice="none"]'))->toBe('Website này chưa có gói Chưa có gói nên chưa có từ AI để dịch hay viết tiêu đề, mô tả Google. Chọn một gói ở bảng dưới, hoặc liên hệ hỗ trợ để được tư vấn. Xem các gói')
        ->and($html)->not->toContain('data-pu-words')->not->toContain('Gói gắn với website này');

    config(['bs-ai.words_monthly' => 700]);
    $html = pusHtml($member);
    expect(pusText($html, '[data-pu-notice="none"]'))->not->toContain('chưa có từ AI')->toContain('Website này chưa có gói')
        ->and($html)->toContain('data-pu-words="ok"');
});

it('says a plan has no AI images only while its words work, and never beside images it has', function (int $words, int $images, bool $said): void {
    pusPlan(['ai.words_monthly' => $words, 'ai.images_monthly' => $images]);

    expect(pusText(pusHtml(pusMember()), '[data-pu-notice="no-images"]') !== null)->toBe($said);
})->with(['none' => [1000, 0, true], 'some' => [1000, 5, false], 'no words either' => [0, 0, false]]);

it('says a month’s use is past the plan’s allowance, with the real figures and no guess at why', function (?int $lot, string $left): void {
    if ($lot !== null) {
        pusLot($lot);
    }
    pusCharge(900);
    pusPlan(['ai.words_monthly' => 500]);
    $html = pusHtml(pusMember());

    expect(pusText($html, '[data-pu-notice="over"]'))->toBe('Tháng này đã dùng nhiều hơn mức của gói Số từ đã dùng trong tháng lớn hơn mức gói hiện tại cho. Bài đã viết không mất. '
        // true with bought words left and without: neither «paused» nor «nothing more is charged» is said flatly
        .'Việc dịch và viết tiêu đề, mô tả Google dùng từ mua thêm nếu còn, nếu không thì tạm dừng tới ngày 1 tháng sau. Liên hệ hỗ trợ')
        ->and(pusText($html, '[data-pu-left]'))->toBe($left)
        ->and(pusText($html, '[data-pu-plan-line]'))->toBe('Gói tháng: 0/500 từ')
        ->and(pusTexts($html, '[data-pu-notice]'))->toHaveCount(1);
})->with(['nothing left' => [null, '0'], 'bought words left' => [300, '300']]);

it('does not speak of an allowance passed on a plan that gives no words', function (): void {
    pusCharge(100);
    pusPlan(['ai.words_monthly' => 0]);

    expect(pusHtml(pusMember()))->toContain('data-pu-words="none"')->not->toContain('data-pu-notice="over"');
});

it('does not call a month used to the last word past the allowance', function (): void {
    pusCharge(1000);

    expect(pusHtml(pusMember()))->toContain('data-pu-words="out"')->not->toContain('data-pu-notice="over"');
});

it('marks the words low when one more title and description may not fit', function (int $used, string $state): void {
    pusPlan(['ai.words_monthly' => 100]);
    pusCharge($used, limit: 100);

    expect(pusHtml(pusMember()))->toContain('data-pu-words="'.$state.'"');
})->with(['45 left' => [55, 'ok'], '44 left' => [56, 'low']]);

it('leaves the other blocks standing when one cannot be read, a failed query included', function (string $service, string $key, array $still): void {
    pusSold('Doanh nghiệp', 290_000);
    $member = pusMember();
    // a query PostgreSQL refuses: the transaction it ran in accepts nothing more until it is rolled back
    app()->bind($service, fn (): array => DB::select('select 1 / 0'));

    $html = pusLoaded($member);
    expect(pusText($html, '[data-pu-notice="failed-'.$key.'"]'))->toStartWith('Chưa tải được phần «')->toEndWith('Tải lại');
    foreach ($still as $mark) {
        expect($html)->toContain($mark);
    }
})->with([
    'the plan' => [WebsitePlanUsage::class, 'plan', ['data-pu-words', 'data-pu-uses', 'data-pu-latest', 'data-pu-plans']],
    'the words' => [AiBookMeter::class, 'words', ['data-pu-limit', 'data-pu-uses', 'data-pu-latest', 'data-pu-plans']],
    'the 30 days' => [AiUsageLog::class, 'uses', ['data-pu-limit', 'data-pu-words', 'data-pu-plans', 'Số từ AI còn lại ở trên vẫn đúng.']],
    'the latest charges' => [AiUsageLog::class, 'latest', ['data-pu-limit', 'data-pu-words', 'data-pu-plans']],
]);

it('says the log could not be read, inside its own frame', function (): void {
    $member = pusMember();
    app()->bind(AiUsageLog::class, fn (): array => DB::select('select 1 / 0'));

    expect(pusText(pusLog($member), '[data-pu-notice="failed-log"]'))->toBe('Chưa tải được phần «Nhật ký sử dụng» Bấm tải lại, hoặc thử lại sau ít phút. Tải lại');
});

it('lists the plans on sale at their public price, month by month or a year ahead', function (): void {
    $admin = DB::connection('pgsql_admin');
    $own = (int) $admin->table('sites')->where('id', 1)->value('plan_id');
    pusSold('Dùng thử', null, free: true, order: 1);
    pusSold('Khởi nghiệp', 290_000, plan: $own, order: 2);
    pusSold('Sản phẩm', 399_000, words: 50_000, images: 12, order: 3);
    pusSold('Đặt hàng', 590_000, active: false, soon: true, order: 4);
    pusSold('Đã ngừng bán', 111_000, active: false, order: 5);
    pusSold('Chưa có giá', null, order: 6);
    $rows = pusTexts($html = pusHtml(pusOwner()), '[data-pu-sold]');

    expect($rows)->toHaveCount(4)
        ->and($rows[0])->toBe('Dùng thử 20.000 từ AI mỗi tháng 0 ₫ không cần thẻ Hợp với Dùng thử')
        ->and($rows[1])->toBe('Khởi nghiệp Gói hiện tại 20.000 từ AI mỗi tháng')
        ->and($rows[2])->toContain('50.000 từ AI mỗi tháng 12 lượt tạo ảnh AI mỗi tháng, dùng khi tính năng tạo ảnh mở')
        ->toContain('399.000 ₫ mỗi tháng thanh toán mỗi tháng · chưa gồm VAT')
        // ten months of twelve: the total is exact, the month's share rounded to the thousand
        ->toContain('333.000 ₫ mỗi tháng trả trước 3.990.000 ₫ cho 12 tháng · chưa gồm VAT')->toEndWith('Hợp với Sản phẩm Liên hệ hỗ trợ')
        ->and($rows[3])->toEndWith('Sắp có')
        ->and(pusTexts($html, '[data-pu-pay]'))->toBe(['Trả hằng tháng', 'Trả trước 12 tháng · giảm 17%'])
        // the cost as a number of its own: a page's random tokens may hold the same four digits
        ->and($html)->not->toMatch('/(?<![0-9a-z])5\.?432(?![0-9a-z])/i')->not->toContain('Đã ngừng bán')->not->toContain('Chưa có giá');
});

it('offers no year ahead when no plan sells one, and no table when no plan is on sale', function (): void {
    $member = pusOwner();
    expect(pusHtml($member))->not->toContain('data-pu-plans')->not->toContain('data-pu-upgrade');

    // a plan not on sale yet is listed, and nothing sends the reader there to choose
    $soon = pusSold('Đặt hàng', 590_000, yearly: null, active: false, soon: true);
    expect(pusHtml($member))->toContain('data-pu-plans')->not->toContain('data-pu-upgrade');
    DB::connection('pgsql_admin')->table('billing_items')->where('plan_id', $soon)->update(['is_coming_soon' => false]);
    DB::connection('pgsql_admin')->table('plans')->where('id', $soon)->update(['is_active' => true]);
    expect(pusHtml($member))->toContain('data-pu-plans')->toContain('href="#pu-plans"')->not->toContain('data-pu-pay');
});

it('pages the log twenty at a time past charges of the same instant, both ways, with no gap and no repeat', function (): void {
    $now = pusLaterClock();
    // 45 charges, 1 to 45 words so each is told apart; the middle thirty share one instant
    foreach (range(1, 45) as $n) {
        pusEvent($n <= 8 ? $now->subHours(60 - $n) : ($n <= 38 ? $now->subHours(40)->addMicroseconds(123456) : $now->subHours(45 - $n)), $n);
        pusEvent($now->subHours(60 - $n), 0);
        pusEvent($now->subHours(40)->addMicroseconds(123456), 500 + $n, site: 2);
    }
    $member = pusMember();
    $words = fn (string $html): array => array_map(static fn (string $row): int => (int) preg_replace('/^.* -(\d+) từ$/u', '$1', $row), pusTexts($html, '[data-pu-charge]'));
    $cursor = static function (string $html, string $way): ?string {
        $button = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-pu-'.$way.']');
        preg_match('/[0-9A-Z]{26}/', (string) $button?->getAttribute('wire:click'), $m);

        return $button?->hasAttribute('disabled') === false ? $m[0] : null;
    };

    $one = pusLog($member);
    $two = pusLog($member, [], ['older', (string) $cursor($one, 'older')]);
    $three = pusLog($member, [], ['older', (string) $cursor($two, 'older')]);
    expect([$words($one), $words($two), $words($three)])->toBe([range(45, 26), range(25, 6), range(5, 1)])
        ->and($cursor($one, 'newer'))->toBeNull()
        ->and($cursor($three, 'older'))->toBeNull();

    // back up: the page before, then the first page again
    $back = pusLog($member, ['truoc' => (string) $cursor($two, 'older')], ['newer', (string) $cursor($three, 'newer')]);
    expect($words($back))->toBe(range(25, 6))
        ->and($words(pusLog($member, [], ['newer', (string) $cursor($back, 'newer')])))->toBe(range(45, 26));
});

it('filters the log by kind, from the address too, and starts again at the first page', function (): void {
    $now = pusLaterClock();
    foreach (range(1, 25) as $n) {
        $last = pusEvent($now->subHours($n), $n);
    }
    $foreign = pusEvent($now->subHours(3), 700, site: 2);
    $member = pusMember();

    expect(pusTexts(pusLog($member, ['viec' => 'translate']), '[data-pu-charge]'))->toHaveCount(20)
        ->and(pusText(pusLog($member, [], ['pick', 'seo_pair']), '[data-pu-empty]'))->toBe('Chưa có lần trừ nào Không có lần nào khớp bộ lọc này. Chọn «Tất cả» để xem mọi lần.')
        ->and(pusTexts(pusLog($member, [], ['older', $last], ['pick', 'translate']), '[data-pu-charge]'))->toHaveCount(20);
    // not a kind, not a cursor, another website's charge: every kind and the first page
    $first = pusTexts(pusLog($member), '[data-pu-charge]');
    foreach ([['viec' => 'label'], ['truoc' => "' or 1=1"], ['truoc' => $foreign], ['sau' => $foreign]] as $query) {
        expect(pusTexts(pusLog($member, $query), '[data-pu-charge]'))->toBe($first);
    }
});

it('says the log is empty when the website never spent a word, whatever its siblings did', function (): void {
    pusEvent(now(), 700, site: 2);

    expect(pusText(pusLog(pusMember()), '[data-pu-empty]'))->toStartWith('Chưa có lần trừ nào Từ AI chỉ bị trừ khi bạn bấm dịch bằng AI');
});

it('carries no id, cost or key of a charge on either screen', function (): void {
    pusEvent(now(), 12, with: ['key_id' => 424242, 'user_id' => 535353, 'error_code' => 'secret_code', 'input_tokens' => 646464]);
    $member = pusMember();
    pusSold('Doanh nghiệp', 290_000);

    expect(pusLoaded($member).pusLog($member))->not->toMatch('/424242|535353|646464|secret_code|987654321|micro_usd|channel_id|units_charged|site_id|tenant_id|plan_id/');
});

it('reads both screens in a fixed number of queries, whatever the charges and the catalog', function (): void {
    $member = pusMember();
    pusEvent(now(), 5);
    pusSold('Một', 100_000);
    pusLoaded($member);
    $counts = fn (): array => array_map(fn (Closure $read): int => countQueries($read), [
        fn () => pusLoaded($member),
        fn () => pusLog($member),
        fn () => pusLog($member, ['truoc' => $GLOBALS['pusCursor']]),
    ]);
    $GLOBALS['pusCursor'] = pusEvent(now(), 5);
    $before = $counts();

    foreach (range(1, 45) as $n) {
        pusEvent(now(), $n, ['translate', 'seo_pair', 'label'][$n % 3]);
    }
    foreach (range(1, 5) as $n) {
        pusSold('Gói '.$n, 100_000 + $n);
    }
    fwrite(STDERR, "\nplan-usage queries (page twice, log, log after a cursor): ".implode(', ', $before)."\n");
    expect($counts())->toBe($before);
    unset($GLOBALS['pusCursor']);
});

it('names the words of written posts in the list and in the filter, in every language', function (): void {
    pusEvent(now(), 7, 'write_post');
    expect(AiUsageLog::KINDS)->toContain('write_post')
        ->and(pusLog(pusMember(), ['viec' => 'write_post']))->toContain(e(__('admin.pu.kind.write_post')))->not->toContain('admin.pu.kind');
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        foreach (AiUsageLog::KINDS as $kind) {
            expect(Lang::has('admin.pu.kind.'.$kind, $locale, false))->toBeTrue()->and(Lang::has('admin.pu.kind_in.'.$kind, $locale, false))->toBeTrue();
        }
    }
});

it('says the plan still fits only when 30 days take at most four fifths of what it gives a month', function (int $limit, int $spent, ?int $lot, ?string $said): void {
    $now = pusLaterClock();
    pusPlan(['ai.words_monthly' => $limit]);
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'suspended']); // the customer's only running website
    pusSold('Doanh nghiệp', 290_000);
    if ($lot !== null) {
        pusLot($lot);
    }
    // spent last month: the running month has used nothing, so the words themselves are «ok» in every case
    pusEvent($now->subDays(25), $spent);
    $html = pusLoaded(pusMember());

    expect($html)->toContain('data-pu-words="ok"')
        ->and(pusText($html, '[data-pu-fits]'))->toBe($said);
})->with([
    'four fifths' => [1000, 800, null, 'Với mức dùng 30 ngày qua (800 từ), gói Khởi nghiệp vẫn vừa.'],
    'one word more' => [1000, 801, null, null],
    'the month just turned, the last one used up' => [1000, 1000, null, null],
    'a small plan and a large live lot' => [1000, 1200, 5000, null],
    'bought words only' => [0, 100, 5000, null],
]);

it('does not say the plan fits when several websites share its words once', function (): void {
    $now = pusLaterClock();
    pusSold('Doanh nghiệp', 290_000); // the sentence stands above the plans on sale
    pusEvent($now->subDays(25), 800);
    $html = pusLoaded(pusMember());

    expect(pusText($html, '[data-pu-plan-line]'))->toBe('Gói tháng: 1.000/1.000 từ')
        ->and($html)->toContain('id="pu-plans-h"')
        ->and(pusText($html, '[data-pu-fits]'))->toBeNull();
});

it('compares the 30 days with this website’s own plan, not with what all the customer’s websites get', function (int $spent, ?string $said): void {
    $now = pusLaterClock();
    // each website of the customer brings its plan’s words: two of them share 2,000
    pusPlan(['ai.words_monthly' => 1000, FeatureRegistry::pooled('ai.words_monthly') => true]);
    pusSold('Doanh nghiệp', 290_000);
    pusEvent($now->subDays(25), $spent);
    $html = pusLoaded(pusMember());

    expect(pusText($html, '[data-pu-plan-line]'))->toBe('Gói tháng: 2.000/2.000 từ')
        ->and($html)->toContain('id="pu-plans-h"')
        ->and(pusText($html, '[data-pu-fits]'))->toBe($said);
})->with([
    'fits the one plan' => [800, 'Với mức dùng 30 ngày qua (800 từ), gói Khởi nghiệp vẫn vừa.'],
    'fits only the two together' => [1500, null],
]);

it('prints no price on the customer’s own plan unless it is the free one, where a new buyer’s price may differ from what it pays', function (): void {
    $admin = DB::connection('pgsql_admin');
    $own = (int) $admin->table('sites')->where('id', 1)->value('plan_id');
    pusSold('Khởi nghiệp', 290_000, plan: $own);
    $item = $admin->table('billing_items')->where('plan_id', $own)->value('id');
    $admin->table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now()->subDay(), 'price_vnd' => 399_000, 'yearly_months' => 10, 'apply_to' => 'new_only']);
    $member = pusMember();

    $html = pusHtml($member);
    expect(pusTexts($html, '[data-pu-sold]'))->toBe(['Khởi nghiệp Gói hiện tại 20.000 từ AI mỗi tháng'])
        ->and(pusText($html, '[data-pu-plans]'))->not->toContain('₫')
        // the only plan listed has no price here, so no yearly saving is offered on it
        ->and($html)->not->toContain('data-pu-pay')->not->toContain('399.000')->not->toContain('290.000')->not->toContain('3.990.000');

    $trial = pusSold('Dùng thử', null, free: true, order: 1);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $trial]);
    expect(pusTexts(pusHtml($member), '[data-pu-sold]'))->toContain('Dùng thử Gói hiện tại 20.000 từ AI mỗi tháng 0 ₫ không cần thẻ');
});

it('counts only the words that can still be translated when a title and description would be refused', function (): void {
    // 40 bought words left, nothing used this month; this website’s own average is 30 words a run
    pusPlan(['ai.words_monthly' => 0]);
    pusLot(1000, 40);
    pusEvent(now(), 30, 'seo_pair');
    $member = pusMember();
    $text = 'Còn dịch được 40 từ bản gốc. Chưa đủ cho một lần viết tiêu đề và mô tả Google.';

    expect(pusText(pusHtml($member), '[data-pu-enough]'))->toBe($text)
        ->and($html = pusLoaded($member))->toContain('data-pu-use="seo_pair"')->not->toContain('Mọi câu “đủ khoảng')
        ->and(pusText($html, '[data-pu-enough]'))->toBe($text);

    // at exactly what the job asks for, one run is counted
    pusLot(5);
    expect(pusText(pusLoaded($member), '[data-pu-enough]'))->toStartWith('Đủ khoảng 1 lần viết tiêu đề và mô tả Google, hoặc dịch 45 từ');
});

it('gives the customer’s plan one name everywhere, on sale or not: the approved text, else the source', function (): void {
    $admin = DB::connection('pgsql_admin');
    $now = pusLaterClock();
    pusEvent($now->subDays(2), 100);
    $admin->table('sites')->where('id', 2)->update(['status' => 'suspended']); // the customer's only running website
    $own = (int) $admin->table('sites')->where('id', 1)->value('plan_id');
    pusSold('Khởi nghiệp mới', 290_000, plan: $own);
    pusSold('Doanh nghiệp', 590_000, order: 1);
    $item = $admin->table('billing_items')->where('plan_id', $own)->value('id');
    $member = pusMember();
    $names = static function () use ($member): array {
        app()->setLocale('en');
        $html = pusLoaded($member);

        return [pusText($html, '[data-pu-plan]'), pusText($html, '#pu-plan-h'), pusText($html, '[data-pu-fits]'), pusText($html, '[data-pu-sold]:has([data-pu-current])')];
    };

    // the item’s source text, not the plan’s own column
    expect(array_slice($names(), 0, 2))->toBe(['Khởi nghiệp mới plan', 'Khởi nghiệp mới plan']);
    $admin->table('billing_item_translations')->insert(['item_id' => $item, 'locale' => 'en', 'name' => 'Startup', 'fit' => 'For a start', 'status' => 'approved']);
    expect($names())->toBe(['Startup plan', 'Startup plan', 'At the last 30 days’ use (100 words), the Startup plan still fits.', 'Startup Current plan 20,000 AI words a month']);

    // no longer sold: not in the table, the same name above it
    $admin->table('plans')->where('id', $own)->update(['is_active' => false]);
    expect($names())->toBe(['Startup plan', 'Startup plan', 'At the last 30 days’ use (100 words), the Startup plan still fits.', null]);

    // no item in the catalog: the plan’s own column
    pusPlan(['ai.words_monthly' => 1000], name: 'Riêng');
    expect($names()[0])->toBe('Riêng plan');
});

it('leads only who handles the billing to another plan or to more words, and tells anyone else whom to ask', function (): void {
    $ask = 'Nhờ người quản lý thanh toán của website nâng gói hoặc mua thêm từ AI.';
    pusSold('Doanh nghiệp', 290_000);
    $shown = static fn (string $html): array => array_values(array_filter(
        ['data-pu-upgrade', 'data-pu-buy', 'data-pu-ask-more', 'data-pu-ask', 'data-pu-ask-billing'],
        static fn (string $mark): bool => pusText($html, "[{$mark}]") !== null,
    ));

    expect($shown(pusHtml(pusOwner())))->toBe(['data-pu-upgrade', 'data-pu-buy', 'data-pu-ask-more', 'data-pu-ask']);

    $member = pusMember();
    $html = pusHtml($member);
    expect($shown($html))->toBe(['data-pu-ask-billing'])
        ->and(pusText($html, '[data-pu-words] [data-pu-ask-billing]'))->toBe($ask)
        // the plans and their prices stay, and so does the way to support
        ->and(pusText($html, '[data-pu-sold]'))->toContain('290.000 ₫ mỗi tháng')->toEndWith('Hợp với Doanh nghiệp')
        ->and(pusText($html, '[data-pu-contact]'))->toBe('Liên hệ hỗ trợ');

    // no plan and no words: the notice led to the table of plans
    $admin = DB::connection('pgsql_admin');
    $admin->table('sites')->where('tenant_id', 1)->update(['plan_id' => null]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    config(['bs-ai.words_monthly' => 0]);
    $html = pusHtml($member);
    expect(pusText($html, '[data-pu-notice="none"]'))->toEndWith($ask.' Liên hệ hỗ trợ')
        ->and($html)->not->toContain('href="#pu-plans"');
});

it('tells once whom to ask where the words card is not drawn or the notice says it already', function (Closure $given, string $has, string $where): void {
    $ask = 'Nhờ người quản lý thanh toán của website nâng gói hoặc mua thêm từ AI.';
    pusSold('Doanh nghiệp', 290_000);
    [$owner, $member] = [pusOwner(), pusMember()];
    $given();

    $html = pusHtml($member);
    expect($html)->toContain($has)
        ->and(substr_count($html, $ask))->toBe(1)
        ->and(pusText($html, $where))->toContain($ask)
        ->and(pusHtml($owner))->not->toContain($ask);
})->with([
    'no AI job is set up' => [fn () => config(['ai.providers.anthropic.key' => null]), 'data-pu-plans', '[data-pu-ask-billing]'],
    'the words cannot be read' => [fn () => app()->bind(AiBookMeter::class, fn (): array => DB::select('select 1 / 0')), 'data-pu-notice="failed-words"', '[data-pu-ask-billing]'],
    'no plan, and words all the same' => [function (): void {
        DB::connection('pgsql_admin')->table('sites')->where('tenant_id', 1)->update(['plan_id' => null]);
        DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => null]);
        config(['bs-ai.words_monthly' => 700]);
    }, 'data-pu-words="ok"', '[data-pu-notice="none"]'],
]);

it('sends nobody to the plan table when the only other plan is the free one, or support cannot be reached', function (): void {
    $admin = DB::connection('pgsql_admin');
    $own = (int) $admin->table('sites')->where('id', 1)->value('plan_id');
    pusSold('Khởi nghiệp', 290_000, plan: $own);
    pusSold('Dùng thử', null, free: true, order: 1);
    $member = pusOwner();
    expect(pusHtml($member))->toContain('data-pu-plans')->not->toContain('data-pu-upgrade');

    $admin->table('sites')->where('tenant_id', 1)->update(['plan_id' => null]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    $admin->table('plans')->where('id', $own)->update(['is_active' => false]);
    $html = pusHtml($member);
    expect(pusTexts($html, '[data-pu-sold]'))->toHaveCount(1)
        ->and(pusText($html, '[data-pu-notice="none"]'))->not->toContain('Chọn một gói ở bảng dưới')
        ->and($html)->not->toContain('href="#pu-plans"');

    // a plan to ask for, first with a way to ask, then with none
    $admin->table('plans')->where('id', $own)->update(['is_active' => true]);
    expect(pusHtml($member))->toContain('href="#pu-plans"');
    config(['support.mailbox' => '', 'mail.from.address' => '', 'support.phone' => '']);
    expect(pusHtml($member))->toContain('data-pu-plans')->not->toContain('href="#pu-plans"');
});

it('reads out that the use is there, and takes the focus to the block asked for again', function (): void {
    $member = pusMember();
    pusEvent(now(), 12);
    expect(pusText(pusHtml($member), '[data-pu-live][role="status"][aria-live="polite"]'))->toBe('')
        ->and(pusText($html = pusLoaded($member), '[data-pu-live]'))->toBe('Đã tải xong mức dùng.')
        ->and(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('#pu-uses-h')?->getAttribute('tabindex'))->toBe('-1');

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member)->test(PlanUsage::class)
            ->call('load')->assertNotDispatched('pu-focus')
            ->call('load', 'x')->assertNotDispatched('pu-focus')
            ->call('load', 'uses')->assertDispatched('pu-focus', id: 'pu-uses-h');
    });

    // while a block cannot be read its alert speaks, not this line, and its button asks for that block
    app()->bind(AiUsageLog::class, fn (): array => DB::select('select 1 / 0'));
    $html = pusLoaded($member);
    expect(pusText($html, '[data-pu-live]'))->toBe('')
        ->and(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-pu-notice="failed-uses"] button')?->getAttribute('wire:click'))->toBe("load('uses')")
        ->and(HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-pu-notice="failed-uses"] button')?->getAttribute('wire:target'))->toBe('load');
});

it('reads out what the log shows after a filter or a page, and takes the focus to its heading after a page', function (): void {
    $now = pusLaterClock(); // 15:00 in Ho Chi Minh City
    foreach (range(1, 23) as $n) {
        $ulids[$n] = pusEvent($now->subMinutes($n), $n);
    }
    pusEvent($now->subMinutes(30), 41, 'seo_pair');
    $member = pusMember();

    app(Tenancy::class)->enter(1, function () use ($member, $ulids): void {
        $said = static fn ($screen): ?string => pusText($screen->html(), '[data-pu-live][role="status"][aria-live="polite"]');
        $screen = Livewire::actingAs($member)->test(PlanUsageLog::class);
        expect($said($screen))->toBe('Tất cả: đang hiện 20 lần trừ, từ Hôm nay 14:59 về đến Hôm nay 14:40.')
            ->and(HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR)->querySelector('#pu-log-h')?->getAttribute('tabindex'))->toBe('-1');
        $screen->call('older', $ulids[20])->assertDispatched('pu-focus', id: 'pu-log-h');
        expect($said($screen))->toBe('Tất cả: đang hiện 4 lần trừ, từ Hôm nay 14:39 về đến Hôm nay 14:30.');
        $screen->call('newer', $ulids[21])->assertDispatched('pu-focus', id: 'pu-log-h');
        // the pressed filter stays where it is, and so does the focus
        $screen->call('pick', 'seo_pair')->assertNotDispatched('pu-focus');
        expect($said($screen))->toBe('Viết tiêu đề và mô tả Google: đang hiện 1 lần trừ, từ Hôm nay 14:30 về đến Hôm nay 14:30.');
        $screen->call('reload')->assertDispatched('pu-focus', id: 'pu-log-h');
    });
});

it('reads the first page when nothing lies past the address’s charge, so a log with charges never looks empty', function (): void {
    $now = pusLaterClock();
    $oldest = pusEvent($now->subDays(5), 700);
    pusEvent($now->subDays(2), 31, 'seo_pair');
    pusEvent($now->subDay(), 32, 'seo_pair');
    $member = pusMember();
    $first = pusTexts(pusLog($member, ['viec' => 'seo_pair']), '[data-pu-charge]');

    $html = pusLog($member, ['viec' => 'seo_pair', 'truoc' => $oldest]);
    expect($first)->toHaveCount(2)
        ->and(pusTexts($html, '[data-pu-charge]'))->toBe($first)
        ->and($html)->not->toContain('data-pu-empty')->not->toContain('data-pu-newer')
        ->and(pusTexts(pusLog($member, ['truoc' => $oldest]), '[data-pu-charge]'))->toHaveCount(3);
});
