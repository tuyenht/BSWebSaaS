<?php

use App\Modules\Admin\Support\Dashboard\TrialRoom;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductCap;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The free trial's card on "Tổng quan": shown only on the trial and only once a meter the member may
 * see is at 80 % or more, its figures counted by the rules that refuse the next page, product or file.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
    // the platform's upgrade switch is a global row no truncate clears
    DB::connection('pgsql_admin')->statement("delete from platform_settings where group_name = 'plans'");
    enableCatalog(1);
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'media', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    config(['support.mailbox' => 'hotro@example.test']);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement("delete from platform_settings where group_name = 'plans'");
    deleteAllPlans();
});

/** Puts website $site on a plan of its own: 10 pages and posts, 10 products, 10 MB. */
function dtrPlan(int $site = 1, bool $free = true): void
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'dtr-'.strtolower((string) Str::ulid()), 'name' => $free ? 'Dùng thử' : 'Doanh nghiệp',
        'is_active' => true, 'is_free' => $free, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach (['trial.entries_max' => 10, 'trial.products_max' => 10, 'media.storage_mb' => 10] as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $admin->table('sites')->where('id', $site)->update(['plan_id' => $plan]);
    app()->forgetInstance(Entitlement::class);
}

/** The platform's own value of a limit for website 1, over its plan's. */
function dtrOverride(string $key, int $value): void
{
    DB::connection('pgsql_admin')->table('site_features')->updateOrInsert(
        ['site_id' => 1, 'feature_key' => $key],
        ['value' => json_encode($value), 'created_at' => now(), 'updated_at' => now()],
    );
}

/** $n more rows of $model on website $site, the last $trashed of them in the Trash. */
function dtrRows(string $model, int $n, int $trashed = 0, int $site = 1): void
{
    app(Tenancy::class)->enter($site, function () use ($model, $n, $trashed): void {
        for ($i = 0; $i < $n; $i++) {
            $row = $model::query()->create($model === Entry::class ? ['type' => 'page', 'status' => 'draft', 'meta' => []] : ['status' => 'draft']);
            if ($i >= $n - $trashed) {
                $row->delete();
            }
        }
    });
}

function dtrStored(float $mb, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => app(SiteCounters::class)->add(MediaStorage::BYTES, (int) round($mb * 1048576)));
}

/** A member of website 1 holding exactly $permissions. */
function dtrMember(array $permissions = ['entries.view', 'catalog.view', 'media.view']): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'dtr-'.md5(implode(',', $permissions)), $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

function dtrPage(User $user): string
{
    return (string) test()->actingAs($user)->get('http://a.test/admin')->assertOk()->getContent();
}

/** The card's markup, '' when it is not drawn. */
function dtrCard(User $user): string
{
    return preg_match('~<section[^>]*data-state="trial-room".*?</section>~s', dtrPage($user), $m) === 1 ? $m[0] : '';
}

/** @return array<string, string> meter => state */
function dtrStates(string $card): array
{
    preg_match_all('~data-meter="(\w+)" data-k="(\w+)"~', $card, $m);

    return array_combine($m[1], $m[2]);
}

it('draws nothing while every meter is under 80 %', function (): void {
    dtrPlan();
    dtrRows(Entry::class, 7);
    dtrRows(Product::class, 7);
    dtrStored(7.9);

    expect(dtrCard(dtrMember()))->toBe('');
});

it('says «sắp đầy» from exactly 80 %, with every meter the member may see', function (string $meter): void {
    dtrPlan();
    match ($meter) {
        'entries' => dtrRows(Entry::class, 8),
        'products' => dtrRows(Product::class, 8),
        'storage' => dtrStored(8),
    };

    $card = dtrCard(dtrMember());

    expect($card)->toContain('data-k="near"')
        ->toContain(__('dash.tr_title_near'))
        ->toContain(__('dash.tr_chip_near'))
        ->toContain(__('dash.tr_text_near'))
        ->toContain('aria-valuenow="80"')
        ->toContain($meter === 'storage' ? '8 MB / 10 MB' : '8 / 10')
        ->toContain($meter === 'storage' ? __('dash.tr_left_size', ['left' => '2 MB']) : __('dash.tr_left', ['left' => '2']))
        ->toContain('aria-labelledby="tq-h-tr"')
        ->and(dtrStates($card))->toBe(array_replace(['entries' => 'ok', 'products' => 'ok', 'storage' => 'ok'], [$meter => 'warn']));
})->with(['entries', 'products', 'storage']);

it('says «đã đầy» when one meter is full, with what is held past the cap as it is and the bar at 100 %', function (): void {
    dtrPlan();
    dtrRows(Entry::class, 12); // kept from a time without a cap
    dtrRows(Product::class, 8);
    dtrStored(12);

    $card = dtrCard(dtrMember());

    expect($card)->toContain('data-k="full"')
        ->toContain(__('dash.tr_title_full'))
        ->toContain(__('dash.tr_text_full'))
        ->toContain(__('dash.tr_row_full'))
        ->toContain('12 / 10<')
        ->toContain('12 MB / 10 MB')
        ->not->toContain('aria-valuenow="120"')
        ->and(dtrStates($card))->toBe(['entries' => 'full', 'products' => 'warn', 'storage' => 'full']);
});

it('counts up to a bound, and says so past it', function (): void {
    dtrPlan();
    $more = fn (int $from, int $to) => DB::connection('pgsql_admin')->statement(
        "insert into products (ulid, site_id, status, created_at, updated_at) select lpad(n::text, 26, '0'), 1, 'draft', now(), now() from generate_series({$from}, {$to}) n",
    );
    $member = dtrMember(['catalog.view']);

    $more(1, TrialRoom::COUNTED);
    expect(dtrCard($member))->toMatch('~>10[.,]000 / 10<~');

    $more(TrialRoom::COUNTED + 1, TrialRoom::COUNTED + 5);
    expect(dtrCard($member))->toMatch('~>10[.,]000\+ / 10<~');
});

it('counts the Trash, and reads full exactly when the next page or product is refused', function (string $model, string $cap, string $meter): void {
    dtrPlan();
    dtrRows($model, 9, trashed: 6);
    $member = dtrMember();
    $refusal = fn (): ?string => app(Tenancy::class)->enter(1, fn (): ?string => $cap === EntryCap::class ? app(EntryCap::class)->refusal('page') : app($cap)->refusal());

    $card = dtrCard($member);
    expect(dtrStates($card)[$meter])->toBe('warn')
        ->and($card)->toContain('9 / 10')->toContain(__('dash.tr_left', ['left' => '1']))
        ->and($refusal())->toBeNull();

    dtrRows($model, 1, trashed: 1);
    expect(dtrStates(dtrCard($member))[$meter])->toBe('full')
        ->and($refusal())->not->toBeNull();
})->with([
    'pages and posts' => [Entry::class, EntryCap::class, 'entries'],
    'products' => [Product::class, ProductCap::class, 'products'],
]);

it('reads the storage full once the library takes no file of a tenth of a megabyte more', function (): void {
    dtrPlan();
    dtrStored(9.9);
    $member = dtrMember();
    $fits = fn (): bool => app(Tenancy::class)->enter(1, fn (): bool => app(MediaStorage::class)->fits(104857));

    expect(dtrStates(dtrCard($member))['storage'])->toBe('warn')->and($fits())->toBeTrue();

    dtrStored(0.1);
    expect(dtrStates(dtrCard($member))['storage'])->toBe('full')->and($fits())->toBeFalse();
});

it('takes a cap of nothing as full, and leaves out a meter the platform uncapped', function (): void {
    dtrPlan();
    dtrOverride('trial.entries_max', 0);
    dtrOverride('trial.products_max', FeatureRegistry::LIMIT_MAX);
    dtrOverride('media.storage_mb', 0);

    $card = dtrCard(dtrMember());

    expect($card)->toContain('0 / 0')->toContain('aria-valuenow="100"')
        ->and(dtrStates($card))->toBe(['entries' => 'full', 'storage' => 'full']);
});

it('never shows on a paid plan or a website with no plan', function (): void {
    dtrRows(Entry::class, 10);
    dtrStored(600);
    $member = dtrMember();
    expect(dtrCard($member))->toBe('');

    dtrPlan(free: false);
    Cache::flush();
    expect(dtrCard($member))->toBe('');
});

it('draws only the meters of the member\'s permissions', function (array $permissions, array $meters): void {
    dtrPlan();
    dtrRows(Entry::class, 10);
    dtrRows(Product::class, 10);
    dtrStored(10);

    expect(array_keys(dtrStates(dtrCard(dtrMember($permissions)))))->toBe($meters);
})->with([
    'pages and posts' => [['entries.view'], ['entries']],
    'products' => [['catalog.view'], ['products']],
    'library' => [['media.view'], ['storage']],
    'settings' => [['settings.manage'], ['storage']],
    'none of them' => [['forms.view'], []],
]);

it('leaves products out while the website has no catalog', function (): void {
    dtrPlan();
    dtrRows(Product::class, 10);
    dtrRows(Entry::class, 8);
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->where('module_key', 'catalog')->delete();
    app()->forgetInstance(Entitlement::class);

    expect(array_keys(dtrStates(dtrCard(dtrMember()))))->toBe(['entries', 'storage']);
});

it('leaves the storage out while it has no limit, or the website has no library', function (): void {
    dtrPlan();
    dtrStored(10);
    dtrRows(Entry::class, 8);
    $member = dtrMember();
    expect(array_keys(dtrStates(dtrCard($member))))->toBe(['entries', 'products', 'storage']);

    dtrOverride('media.storage_mb', FeatureRegistry::LIMIT_MAX);
    app()->forgetInstance(Entitlement::class);
    expect(array_keys(dtrStates(dtrCard($member))))->toBe(['entries', 'products']);

    dtrOverride('media.storage_mb', 10);
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->where('module_key', 'media')->delete();
    app()->forgetInstance(Entitlement::class);
    expect(array_keys(dtrStates(dtrCard($member))))->toBe(['entries', 'products']);
});

it('shows nothing to a member whose only near-full meter is hidden', function (): void {
    dtrPlan();
    dtrRows(Product::class, 10);
    dtrStored(10);
    dtrRows(Entry::class, 2);

    expect(dtrCard(dtrMember(['entries.view'])))->toBe('');
});

it('offers the plans to who handles the payments only while the platform invites upgrades, and tells others whom to ask', function (): void {
    dtrPlan();
    dtrRows(Entry::class, 8);
    $owner = dtrMember(['settings.manage', 'billing.manage', 'entries.view']);
    $admin = dtrMember(['settings.manage', 'entries.view']);
    $editor = dtrMember(['entries.view']);

    expect(dtrCard($owner))->not->toContain('data-plan-lock-cta')->not->toContain(__('admin.plan_lock.ask'))
        ->and(dtrCard($admin))->toContain(__('dash.tr_text_near_own'))->not->toContain('data-plan-lock-cta')->not->toContain(__('admin.plan_lock.ask'))
        ->and(dtrCard($editor))->toContain(__('admin.plan_lock.ask'))->not->toContain('data-plan-lock-cta');

    app(UpgradeInvitation::class)->set(true);

    expect(dtrCard($owner))->toContain('data-plan-lock-cta')->toContain(__('admin.plan_lock.cta'))
        ->toContain('href="http://a.test/admin/settings/plan-usage#pu-plans"')->not->toContain('mailto:')->not->toContain(__('admin.plan_lock.ask'))
        // who may take a plan but not open its screen writes to the support mailbox, and the button says so
        ->and(dtrCard(dtrMember(['billing.manage', 'entries.view'])))->toContain('href="mailto:hotro@example.test"', __('admin.pu.contact'), __('dash.tr_text_near'))
        ->not->toContain(__('admin.plan_lock.cta'))->not->toContain('#pu-plans')
        // running the settings is not enough: a plan is offered only to who may pay for it
        ->and(dtrCard($admin))->toContain(__('dash.tr_text_near'), 'Nhờ người quản lý thanh toán của website nâng gói.')->not->toContain('data-plan-lock-cta')->not->toContain('mailto:')
        ->and(dtrCard($editor))->toContain(__('admin.plan_lock.ask'))->not->toContain('data-plan-lock-cta');
});

it('says nothing of an upgrade to who handles the payments when none can be asked for', function (bool $invites, string $mailbox): void {
    dtrPlan();
    dtrRows(Entry::class, 8);
    $owner = dtrMember(['settings.manage', 'billing.manage', 'entries.view']);
    app(UpgradeInvitation::class)->set($invites);
    // a blank mailbox falls back to the platform's sender address
    config(['support.mailbox' => $mailbox, 'mail.from.address' => '']);

    expect(dtrCard($owner))->toContain(__('dash.tr_text_near_own'))->not->toContain('data-plan-lock-cta');

    dtrRows(Entry::class, 2);
    expect(dtrCard($owner))->toContain(__('dash.tr_text_full_own'))->not->toContain('data-plan-lock-cta');
})->with(['no invitations' => [false, 'hotro@example.test'], 'no support mailbox' => [true, '']]);

it('hides the card and keeps the page when its read fails', function (string $fragment): void {
    dtrPlan();
    dtrRows(Entry::class, 10);
    $member = dtrMember();
    expect(dtrCard($member))->not->toBe('');

    $failed = 0;
    DB::listen(function ($query) use ($fragment, &$failed): void {
        if (str_contains($query->sql, $fragment)) {
            $failed++;
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });

    expect(dtrPage($member))->not->toContain('data-state="trial-room"')
        ->toContain(__('dash.rec_title_view'))
        ->and($failed)->toBe(1);
})->with([
    'the website\'s trial columns' => ['room_on_trial'],
    'the count' => ['as "held"'],
]);

it('costs no statement off the trial and three on it, taking no lock', function (): void {
    dtrPlan(free: false);
    dtrRows(Entry::class, 8);
    $member = dtrMember();
    dtrPage($member); // the permission and settings caches fill

    $run = function () use ($member): array {
        $sql = [];
        $on = true;
        DB::listen(function ($query) use (&$sql, &$on): void {
            if ($on) {
                $sql[] = $query->sql;
            }
        });
        dtrPage($member);
        $on = false;

        return $sql;
    };
    $having = fn (array $sql, string $fragment): array => array_values(array_filter($sql, fn (string $s): bool => str_contains($s, $fragment)));

    $paid = $run();
    expect($having($paid, 'room_on_trial'))->toHaveCount(1)
        ->and($having($paid, 'room_on_trial')[0])->toContain('from "sites"')
        ->and($having($paid, 'as "held"'))->toBe([]);

    dtrPlan();
    dtrPage($member);
    $trial = $run();
    expect($having($trial, 'as "held"'))->toHaveCount(2)
        ->and(count($trial) - count($paid))->toBe(3)
        ->and($having($trial, 'pg_advisory'))->toBe([]);
});

it('never counts another website\'s rows', function (): void {
    enableCatalog(2);
    dtrPlan();
    dtrPlan(2);
    dtrRows(Entry::class, 10, site: 2);
    dtrRows(Product::class, 10, site: 2);
    dtrStored(10, site: 2);
    dtrRows(Entry::class, 1);
    $member = dtrMember();

    expect(dtrCard($member))->toBe('');

    dtrRows(Entry::class, 7);
    $card = dtrCard($member);
    expect($card)->toContain('8 / 10')->toContain('0 / 10')
        ->and(dtrStates($card))->toBe(['entries' => 'warn', 'products' => 'ok', 'storage' => 'ok']);
});
