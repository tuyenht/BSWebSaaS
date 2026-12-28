<?php

use App\Modules\Admin\Support\SiteFeatures;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Console\SiteFeatureCommand;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Actions\KeepSiteFeatures;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * A website's own value for a feature keeps why it was given (`reason`, at most 500 characters) and who
 * gave it (`set_by`, an account; null for the platform itself), for as long as the value stays. A value
 * is never written without a reason; the history and the audit keep theirs either way.
 */

const SFR_MIGRATION = 'migrations/2117_01_01_000000_add_reason_and_set_by_to_site_features.php';

afterEach(function (): void {
    // a plan change's history row holds its plans (ON DELETE RESTRICT)
    DB::connection('pgsql_admin')->statement('delete from tenant_history where from_plan_id is not null or to_plan_id is not null');
    deleteAllPlans();
});

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();   // tenant 1 owns sites 1 (a.test) + 2 (b.test)
    DB::connection('pgsql_admin')->statement('truncate users, audit_logs, tenant_history restart identity cascade');
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
});

function sfrSuperAdmin(): User
{
    $user = User::factory()->create(['name' => 'Trần Thu Hà']);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

/**
 * Website $siteId's own row for $key as the database holds it, read past RLS (null = none).
 *
 * @return array{value: mixed, reason: string|null, set_by: int|null, updated_at: string}|null
 */
function sfrRow(int $siteId, string $key): ?array
{
    $row = DB::connection('pgsql_admin')->table('site_features')->where('site_id', $siteId)->where('feature_key', $key)
        ->first(['value', 'reason', 'set_by', 'updated_at']);

    return $row === null ? null : ['value' => json_decode((string) $row->value, true), 'reason' => $row->reason, 'set_by' => $row->set_by === null ? null : (int) $row->set_by, 'updated_at' => (string) $row->updated_at];
}

function sfrOverride(int $siteId, string $key, bool|int|null $value, ?int $actor = null, ?string $reason = null): bool|int|null
{
    return app(Tenancy::class)->enter($siteId, fn () => app(OverrideSiteFeature::class)->handle($key, $value, $actor, $reason));
}

it('keeps the reason and who gave a value on its row, trimmed, in the customer\'s history too', function (): void {
    $staff = sfrSuperAdmin();

    app(SiteFeatures::class)->override($staff, Site::query()->findOrFail(1), 'locales.max', 4, "  Khách cần thêm tiếng Hàn cho hội chợ\n");

    expect(sfrRow(1, 'locales.max'))->toMatchArray(['value' => 4, 'reason' => 'Khách cần thêm tiếng Hàn cho hội chợ', 'set_by' => $staff->id])
        ->and(DB::connection('pgsql_admin')->table('tenant_history')->where('kind', 'feature_overridden')->pluck('reason')->all())
        ->toBe(['Khách cần thêm tiếng Hàn cho hội chợ']);
});

it('refuses a value with no reason, or with a reason over 500 characters, and writes nothing', function (?string $reason, string $refusal): void {
    expect(fn () => sfrOverride(1, 'locales.max', 4, null, $reason))
        ->toThrow(fn (FeatureChangeRejectedException $e) => expect($e->reason)->toBe($refusal));

    expect(sfrRow(1, 'locales.max'))->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('tenant_history')->count())->toBe(0);
})->with([
    'none' => [null, 'reason_required'],
    'only spaces' => ['   ', 'reason_required'],
    '501 characters' => [str_repeat('ă', 501), 'reason_too_long'],
]);

it('takes a reason of exactly 500 characters, counted as characters', function (): void {
    sfrOverride(1, 'locales.max', 4, null, str_repeat('ữ', 500));

    expect(mb_strlen((string) sfrRow(1, 'locales.max')['reason']))->toBe(500);
});

it('takes a value away with no reason: the row goes, its reason with it', function (): void {
    sfrOverride(1, 'locales.max', 4, null, 'Khách cần thêm ngôn ngữ');
    sfrOverride(1, 'locales.max', null);

    expect(sfrRow(1, 'locales.max'))->toBeNull();
});

it('refreshes the reason and who when the same value is written again, recording no history for it', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    sfrOverride(1, 'locales.max', 4, $first->id, 'Khách cần 4 ngôn ngữ');
    DB::connection('pgsql_admin')->table('site_features')->update(['updated_at' => '2026-11-01 03:00:00+00']);

    sfrOverride(1, 'locales.max', 4, $second->id, 'Khách gia hạn hợp đồng');

    expect(sfrRow(1, 'locales.max'))->toMatchArray(['value' => 4, 'reason' => 'Khách gia hạn hợp đồng', 'set_by' => $second->id])
        ->and(sfrRow(1, 'locales.max')['updated_at'])->not->toStartWith('2026-11-01')
        ->and(DB::connection('pgsql_admin')->table('tenant_history')->count())->toBe(1);
});

it('marks a value the platform keeps with the release step\'s reason and no person, and an adopted one with its own', function (): void {
    app(Tenancy::class)->enter(1, fn (): int => app(KeepSiteFeatures::class)->fill(['rbac.custom_roles' => true], false));
    expect(sfrRow(1, 'rbac.custom_roles'))->toMatchArray(['value' => true, 'reason' => KeepSiteFeatures::REASON, 'set_by' => null]);

    app(Tenancy::class)->enter(1, fn (): int => app(KeepSiteFeatures::class)->keepInUse(['rbac.custom_roles' => true], false));
    expect(sfrRow(1, 'rbac.custom_roles'))->toMatchArray(['value' => true, 'reason' => KeepSiteFeatures::IN_USE_REASON, 'set_by' => null]);
});

it('marks a value an operator command sets with the command\'s reason and no person', function (): void {
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'custom_domains.max', 'value' => '3'])->assertSuccessful();
    $this->artisan('site:locale', ['host' => 'b.test', '--limit' => '4'])->assertSuccessful();

    expect(sfrRow(1, 'custom_domains.max'))->toMatchArray(['value' => 3, 'reason' => SiteFeatureCommand::CONSOLE_REASON, 'set_by' => null])
        ->and(sfrRow(2, 'locales.max'))->toMatchArray(['value' => 4, 'reason' => SiteFeatureCommand::CONSOLE_REASON, 'set_by' => null]);
});

it('puts a value taken away back with the reason, who and when it had', function (): void {
    $setter = sfrSuperAdmin();
    $undoer = sfrSuperAdmin();
    $site = Site::query()->findOrFail(1);

    expect(app(SiteFeatures::class)->restore($undoer, $site, 'locales.max', 4, ['reason' => 'Khách cần thêm ngôn ngữ', 'by' => $setter->ulid, 'at' => '2026-10-02T03:00:00+00:00']))->toBeTrue();
    $row = sfrRow(1, 'locales.max');
    expect($row)->toMatchArray(['value' => 4, 'reason' => 'Khách cần thêm ngôn ngữ', 'set_by' => $setter->id])
        ->and(CarbonImmutable::parse($row['updated_at'])->equalTo(CarbonImmutable::parse('2026-10-02T03:00:00+00:00')))->toBeTrue();

    // a value written before reasons were kept comes back without one
    app(SiteFeatures::class)->clear($undoer, $site, 'locales.max');
    expect(app(SiteFeatures::class)->restore($undoer, $site, 'locales.max', 4, ['reason' => null, 'by' => null, 'at' => '2026-10-02T03:00:00+00:00']))->toBeTrue()
        ->and(sfrRow(1, 'locales.max'))->toMatchArray(['value' => 4, 'reason' => null, 'set_by' => null]);
});

it('forgets who set a value when that account is removed, and keeps the value and its reason', function (): void {
    $user = User::factory()->create();
    sfrOverride(1, 'locales.max', 4, $user->id, 'Khách cần thêm ngôn ngữ');

    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->delete();

    expect(sfrRow(1, 'locales.max'))->toMatchArray(['value' => 4, 'reason' => 'Khách cần thêm ngôn ngữ', 'set_by' => null]);
});

it('shows a website\'s reasons to that website only', function (): void {
    sfrOverride(1, 'locales.max', 4, null, 'Lý do của website A');

    expect(app(Tenancy::class)->enter(2, fn (): array => SiteFeature::query()->pluck('reason')->all()))->toBe([])
        ->and(app(Tenancy::class)->enter(1, fn (): array => SiteFeature::query()->pluck('reason')->all()))->toBe(['Lý do của website A']);
});

it('adds the two columns and the key, and takes them away again, leaving row security as it was', function (): void {
    /** @var Migration $migration */
    $migration = require database_path(SFR_MIGRATION);
    $admin = DB::connection('pgsql_admin');
    $shape = fn (): array => [
        'columns' => array_map(fn (object $c): string => "{$c->column_name}:{$c->data_type}:{$c->character_maximum_length}:{$c->is_nullable}", $admin->select(
            "select column_name, data_type, character_maximum_length, is_nullable from information_schema.columns where table_name = 'site_features' and column_name in ('reason', 'set_by') order by column_name"
        )),
        'key' => $admin->scalar("select confdeltype::text || ':' || convalidated::text || ':' || confrelid::regclass::text from pg_constraint where conname = 'site_features_set_by_foreign'"),
        'rls' => $admin->scalar("select relrowsecurity::text || ':' || relforcerowsecurity::text from pg_class where oid = 'site_features'::regclass"),
        'policy' => $admin->scalar("select count(*) from pg_policies where tablename = 'site_features' and policyname = 'site_features_site_isolation'"),
    ];
    $asAdmin = function (Closure $work): void {
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        try {
            DB::transaction($work);
        } finally {
            DB::setDefaultConnection($original);
        }
    };

    $after = ['columns' => ['reason:character varying:500:YES', 'set_by:bigint::YES'], 'key' => 'n:true:users', 'rls' => 'true:true', 'policy' => 1];
    expect($shape())->toBe($after);

    try {
        $asAdmin(fn () => $migration->down());
        expect($shape())->toBe(['columns' => [], 'key' => null, 'rls' => 'true:true', 'policy' => 1]);

        // a row written before the change stays, with no reason and no person
        $admin->table('site_features')->insert(['site_id' => 1, 'feature_key' => 'locales.max', 'value' => json_encode(4), 'created_at' => now(), 'updated_at' => now()]);
    } finally {
        $asAdmin(fn () => $migration->up());
    }

    expect($shape())->toBe($after)
        ->and(sfrRow(1, 'locales.max'))->toMatchArray(['value' => 4, 'reason' => null, 'set_by' => null]);
})->skip(getenv('CI') !== 'true', 'drops and re-adds columns of site_features: runs on CI\'s own database only');

/** Customer 1 (websites 1 and 2) buys a plan granting nothing of its own, as staff member $actor. */
function sfrBuyPlan(?int $actor): void
{
    $plan = (int) DB::connection('pgsql_admin')->table('plans')->insertGetId(['key' => 'bought', 'name' => 'Gói mua', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), Plan::query()->findOrFail($plan), 'Khách mua gói', $actor);
}

/**
 * Customer 1's history rows for website $siteId's $key, oldest first: who, why and the value.
 *
 * @return list<array{actor: int|null, reason: string|null, value: mixed}>
 */
function sfrHistory(int $siteId, string $key): array
{
    $ulid = (string) DB::connection('pgsql_admin')->table('sites')->where('id', $siteId)->value('ulid');

    return DB::connection('pgsql_admin')->table('tenant_history')->where('kind', 'feature_overridden')->orderBy('id')->get(['actor_user_id', 'reason', 'meta'])
        ->map(fn (object $h): array => ['actor' => $h->actor_user_id === null ? null : (int) $h->actor_user_id, 'reason' => $h->reason, 'meta' => json_decode((string) $h->meta, true)])
        ->filter(fn (array $h): bool => ($h['meta']['site'] ?? null) === $ulid && ($h['meta']['feature'] ?? null) === $key)
        ->map(fn (array $h): array => ['actor' => $h['actor'], 'reason' => $h['reason'], 'value' => $h['meta']['value'] ?? null])->values()->all();
}

it('takes a kept value away when a plan is bought, never one staff gave with the kept value\'s words as their reason', function (): void {
    $staff = sfrSuperAdmin();
    app(Tenancy::class)->enter(1, fn (): int => app(KeepSiteFeatures::class)->fill(['module.catalog' => true, 'contact.floating' => true], false));
    // staff give website 2 its own value, and grant website 1's kept switch again by hand, both typing the kept value's words
    app(SiteFeatures::class)->override($staff, Site::query()->findOrFail(2), 'module.catalog', true, KeepSiteFeatures::REASON);
    app(SiteFeatures::class)->override($staff, Site::query()->findOrFail(1), 'contact.floating', true, KeepSiteFeatures::REASON);

    sfrBuyPlan($staff->id);

    expect(sfrRow(1, 'module.catalog'))->toBeNull()
        ->and(sfrRow(1, 'contact.floating'))->toMatchArray(['value' => true, 'reason' => KeepSiteFeatures::REASON, 'set_by' => $staff->id])
        ->and(sfrRow(2, 'module.catalog'))->toMatchArray(['value' => true, 'reason' => KeepSiteFeatures::REASON, 'set_by' => $staff->id]);
});

it('makes only a value the platform kept one the website keeps for good, never one staff gave with the kept value\'s words', function (): void {
    $staff = sfrSuperAdmin();
    app(Tenancy::class)->enter(1, fn (): int => app(KeepSiteFeatures::class)->fill(['module.catalog' => true], false));
    app(SiteFeatures::class)->override($staff, Site::query()->findOrFail(2), 'module.catalog', true, KeepSiteFeatures::REASON);

    expect(app(Tenancy::class)->enter(1, fn (): int => app(KeepSiteFeatures::class)->keepInUse(['module.catalog' => true], false)))->toBe(1)
        ->and(app(Tenancy::class)->enter(2, fn (): int => app(KeepSiteFeatures::class)->keepInUse(['module.catalog' => true], false)))->toBe(0);

    expect(sfrRow(1, 'module.catalog'))->toMatchArray(['reason' => KeepSiteFeatures::IN_USE_REASON, 'set_by' => null])
        ->and(sfrRow(2, 'module.catalog'))->toMatchArray(['reason' => KeepSiteFeatures::REASON, 'set_by' => $staff->id])
        ->and(array_column(sfrHistory(2, 'module.catalog'), 'actor'))->toBe([$staff->id]);
});

it('leaves who gave a value and why when an operator command sets the same value again', function (): void {
    $staff = sfrSuperAdmin();
    app(SiteFeatures::class)->override($staff, Site::query()->findOrFail(1), 'locales.max', 4, 'Khách cần thêm tiếng Hàn');
    $history = DB::connection('pgsql_admin')->table('tenant_history')->count();

    $this->artisan('site:locale', ['host' => 'a.test', '--limit' => '4'])->assertSuccessful();
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'locales.max', 'value' => '4'])->assertSuccessful();

    expect(sfrRow(1, 'locales.max'))->toMatchArray(['value' => 4, 'reason' => 'Khách cần thêm tiếng Hàn', 'set_by' => $staff->id])
        ->and(DB::connection('pgsql_admin')->table('tenant_history')->count())->toBe($history);
});

it('hands back the row it takes away as it stands then, naming who by their ulid, and puts nothing back for an account not there', function (): void {
    $first = sfrSuperAdmin();
    $second = sfrSuperAdmin();
    $site = Site::query()->findOrFail(1);
    app(SiteFeatures::class)->override($first, $site, 'locales.max', 4, 'Khách cần 4 ngôn ngữ');
    app(SiteFeatures::class)->override($second, $site, 'locales.max', 4, 'Khách gia hạn hợp đồng');
    $at = (string) DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->value('updated_at');

    $cleared = app(SiteFeatures::class)->clear($first, $site, 'locales.max');

    expect($cleared['was'])->toBe(4)
        ->and($cleared['putBack'])->toMatchArray(['reason' => 'Khách gia hạn hợp đồng', 'by' => $second->ulid])
        ->and(CarbonImmutable::parse($cleared['putBack']['at'])->equalTo(CarbonImmutable::parse($at)))->toBeTrue()
        ->and(app(SiteFeatures::class)->clear($first, $site, 'locales.max'))->toBe(['was' => null, 'putBack' => null]);

    expect(fn () => app(SiteFeatures::class)->restore($first, $site, 'locales.max', 4, ['by' => (string) Str::ulid()] + $cleared['putBack']))
        ->toThrow(FeatureChangeRejectedException::class, 'setter_gone')
        ->and(sfrRow(1, 'locales.max'))->toBeNull();
});

it('puts a kept value back through «Hoàn tác» as the platform kept it, its row and history agreeing, so a plan bought later still takes it', function (): void {
    $staff = sfrSuperAdmin();
    $site = Site::query()->findOrFail(1);
    app(Tenancy::class)->enter(1, fn (): int => app(KeepSiteFeatures::class)->fill(['module.catalog' => true], false));

    $cleared = app(SiteFeatures::class)->clear($staff, $site, 'module.catalog');
    expect($cleared['putBack'])->toMatchArray(['reason' => KeepSiteFeatures::REASON, 'by' => null])
        ->and(app(SiteFeatures::class)->restore($staff, $site, 'module.catalog', true, $cleared['putBack']))->toBeTrue();

    expect(sfrRow(1, 'module.catalog'))->toMatchArray(['value' => true, 'reason' => KeepSiteFeatures::REASON, 'set_by' => null])
        ->and(sfrHistory(1, 'module.catalog'))->toBe([
            ['actor' => null, 'reason' => KeepSiteFeatures::REASON, 'value' => true],
            ['actor' => $staff->id, 'reason' => null, 'value' => null],
            ['actor' => null, 'reason' => KeepSiteFeatures::REASON, 'value' => true],
        ]);

    sfrBuyPlan($staff->id);
    expect(sfrRow(1, 'module.catalog'))->toBeNull();
});

it('keeps a value staff gave as theirs when an old «Hoàn tác» puts it back after a release step gave and lost the same value', function (): void {
    $setter = sfrSuperAdmin();
    $undoer = sfrSuperAdmin();
    $other = sfrSuperAdmin();
    $site = Site::query()->findOrFail(1);
    app(SiteFeatures::class)->override($setter, $site, 'module.catalog', true, 'Khách mua thêm danh mục');
    $cleared = app(SiteFeatures::class)->clear($undoer, $site, 'module.catalog');

    // while the undo is still on offer, a release step keeps the same value and someone else takes it away
    app(Tenancy::class)->enter(1, fn (): int => app(KeepSiteFeatures::class)->fill(['module.catalog' => true], false));
    app(SiteFeatures::class)->clear($other, $site, 'module.catalog');

    expect(app(SiteFeatures::class)->restore($undoer, $site, 'module.catalog', true, $cleared['putBack']))->toBeTrue()
        ->and(sfrRow(1, 'module.catalog'))->toMatchArray(['value' => true, 'reason' => 'Khách mua thêm danh mục', 'set_by' => $setter->id])
        ->and(last(sfrHistory(1, 'module.catalog')))->toBe(['actor' => $undoer->id, 'reason' => 'Khách mua thêm danh mục', 'value' => true]);

    sfrBuyPlan($undoer->id);
    expect(sfrRow(1, 'module.catalog'))->toMatchArray(['value' => true, 'set_by' => $setter->id]);
});

it('puts a value staff gave back through «Hoàn tác» with its reason in the history too, under who put it back', function (): void {
    $setter = sfrSuperAdmin();
    $undoer = sfrSuperAdmin();
    $site = Site::query()->findOrFail(1);
    app(SiteFeatures::class)->override($setter, $site, 'locales.max', 4, KeepSiteFeatures::REASON);

    $cleared = app(SiteFeatures::class)->clear($undoer, $site, 'locales.max');
    app(SiteFeatures::class)->restore($undoer, $site, 'locales.max', 4, $cleared['putBack']);

    expect(sfrRow(1, 'locales.max'))->toMatchArray(['value' => 4, 'reason' => KeepSiteFeatures::REASON, 'set_by' => $setter->id])
        ->and(sfrHistory(1, 'locales.max')[2])->toBe(['actor' => $undoer->id, 'reason' => KeepSiteFeatures::REASON, 'value' => 4]);
});
