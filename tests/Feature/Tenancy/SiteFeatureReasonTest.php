<?php

use App\Modules\Admin\Support\SiteFeatures;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Console\SiteFeatureCommand;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\KeepSiteFeatures;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * A website's own value for a feature keeps why it was given (`reason`, at most 500 characters) and who
 * gave it (`set_by`, an account; null for the platform itself), for as long as the value stays. A value
 * is never written without a reason; the history and the audit keep theirs either way.
 */

const SFR_MIGRATION = 'migrations/2117_01_01_000000_add_reason_and_set_by_to_site_features.php';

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

    expect(app(SiteFeatures::class)->restore($undoer, $site, 'locales.max', 4, ['reason' => 'Khách cần thêm ngôn ngữ', 'set_by' => $setter->id, 'at' => '2026-10-02T03:00:00+00:00']))->toBeTrue();
    $row = sfrRow(1, 'locales.max');
    expect($row)->toMatchArray(['value' => 4, 'reason' => 'Khách cần thêm ngôn ngữ', 'set_by' => $setter->id])
        ->and(CarbonImmutable::parse($row['updated_at'])->equalTo(CarbonImmutable::parse('2026-10-02T03:00:00+00:00')))->toBeTrue();

    // a value written before reasons were kept comes back without one
    app(SiteFeatures::class)->clear($undoer, $site, 'locales.max');
    expect(app(SiteFeatures::class)->restore($undoer, $site, 'locales.max', 4, ['reason' => null, 'set_by' => null, 'at' => '2026-10-02T03:00:00+00:00']))->toBeTrue()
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
