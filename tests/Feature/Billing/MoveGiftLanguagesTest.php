<?php

use App\Modules\Billing\Console\MoveGiftLanguages;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\TenantHistory;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\DB;

/*
 * The release one-off of `locales.extra` becoming what the customer pays for alone: every value of it that
 * the paid plan did not write (staff, an operator command) moves to `locales.gift` with its value, reason,
 * who and when, one history row per website; a value the paid plan wrote stays; a gift already there adds
 * up. The language limit is the same before and after. `--dry-run` writes nothing; a second run moves
 * nothing. Run with the tenant assertion strict.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    truncateRbac();
    seedTenancy();   // tenant 1 owns sites 1 (a.test) and 2 (b.test)
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate users, audit_logs, tenant_history restart identity cascade');
    deleteAllPlans();
    app(TeamContext::class)->forget();
});

/** @return array<string, array{0: mixed, 1: string|null, 2: int|null, 3: string}> website $site's own values: key => [value, reason, set_by, updated_at] */
function mglOwn(int $site): array
{
    return app(Tenancy::class)->enter($site, fn (): array => DB::table('site_features')->orderBy('feature_key')->get(['feature_key', 'value', 'reason', 'set_by', 'updated_at'])
        ->mapWithKeys(fn (object $r): array => [$r->feature_key => [json_decode((string) $r->value), $r->reason, $r->set_by === null ? null : (int) $r->set_by, (string) $r->updated_at]])->all());
}

function mglLimit(int $site): int
{
    app()->forgetScopedInstances();

    return app(Tenancy::class)->enter($site, fn (): int => app(Entitlement::class)->localeLimit());
}

/** Website $site's own value of $key, as a row from before (a past updated_at). */
function mglRow(int $site, string $key, int $value, ?string $reason, ?int $by): void
{
    app(Tenancy::class)->enter($site, function () use ($key, $value, $reason, $by): void {
        $row = SiteFeature::query()->create(['feature_key' => $key, 'value' => $value, 'reason' => $reason, 'set_by' => $by]);
        SiteFeature::query()->whereKey($row->getKey())->toBase()->update(['updated_at' => '2026-11-20 08:00:00+00']);
    });
}

it('is born with its gift key: every key that holds only what is paid names one, and moves only there', function (): void {
    foreach (FeatureRegistry::boughtKeys() as $key) {
        $gift = (string) FeatureRegistry::gift($key);
        expect($key)->toEndWith('.extra')
            ->and($gift)->toBe(preg_replace('/\.extra$/', '.gift', $key))
            ->and(FeatureRegistry::isGift($gift))->toBeTrue()
            ->and(FeatureRegistry::has((string) $gift))->toBeTrue()
            ->and(FeatureRegistry::bought((string) $gift))->toBeFalse()
            ->and(FeatureRegistry::siteOnly((string) $gift))->toBeTrue()
            ->and(FeatureRegistry::all()[$gift]['kind'])->toBe(FeatureRegistry::all()[$key]['kind']);
    }
    expect(FeatureRegistry::boughtKeys())->not->toBe([]);

    // a hand value of a bought key moves to its own gift key, never to another limit of the website
    expect(fn () => app(Tenancy::class)->enter(1, fn (): bool => app(OverrideSiteFeature::class)
        ->moveHandValue('locales.extra', 'locales.max', SiteComposition::REASON, MoveGiftLanguages::REASON, true)))
        ->toThrow(LogicException::class, 'its own gift key');
});

it('moves the languages staff gave by hand to the gift key, keeps the paid ones, and moves nothing twice', function (): void {
    $staff = User::factory()->create();
    mglRow(1, 'locales.extra', 2, 'Tặng hai ngôn ngữ', (int) $staff->getKey());
    mglRow(2, 'locales.extra', 1, SiteComposition::REASON, null);   // what the paid plan wrote
    $limits = [mglLimit(1), mglLimit(2)];
    $paid = mglOwn(2);

    // the preview counts and writes nothing
    $this->artisan('billing:move-gift-languages', ['--dry-run' => true])
        ->expectsOutput('Would move the given languages of 1 website(s) from locales.extra to locales.gift.')
        ->expectsOutput('1')
        ->assertSuccessful();
    expect(array_keys(mglOwn(1)))->toBe(['locales.extra'])->and(TenantHistory::query()->count())->toBe(0);

    $this->artisan('billing:move-gift-languages')
        ->expectsOutput('Moved the given languages of 1 website(s) from locales.extra to locales.gift.')
        ->expectsOutput('1')
        ->assertSuccessful();

    // the same row under the gift key: value, reason, who and when unchanged; the limit unchanged
    expect(mglOwn(1))->toBe(['locales.gift' => [2, 'Tặng hai ngôn ngữ', (int) $staff->getKey(), '2026-11-20 08:00:00+00']])
        ->and(mglOwn(2))->toBe($paid)
        ->and([mglLimit(1), mglLimit(2)])->toBe($limits);
    $history = TenantHistory::query()->get();
    expect($history)->toHaveCount(1)
        ->and($history[0]->kind)->toBe(TenantHistory::KIND_FEATURE_OVERRIDDEN)
        ->and($history[0]->actor_user_id)->toBeNull()
        ->and($history[0]->reason)->toBe(MoveGiftLanguages::REASON)
        ->and($history[0]->meta)->toEqual(['site' => 'SITEA000000000000000000001', 'site_name' => 'A', 'feature' => 'locales.gift', 'value' => 2]);

    // again: nothing left, nothing written
    $this->artisan('billing:move-gift-languages', ['--dry-run' => true])->expectsOutput('0')->assertSuccessful();
    $this->artisan('billing:move-gift-languages')->expectsOutput('0')->assertSuccessful();
    expect(TenantHistory::query()->count())->toBe(1)
        ->and(mglOwn(1))->toBe(['locales.gift' => [2, 'Tặng hai ngôn ngữ', (int) $staff->getKey(), '2026-11-20 08:00:00+00']]);
});

it('adds a value set by an operator command to a gift the website already holds, and moves a trashed website\'s too', function (): void {
    $staff = User::factory()->create();
    mglRow(1, 'locales.extra', 1, OverrideSiteFeature::CONSOLE_REASON, null);
    app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->handle('locales.gift', 2, (int) $staff->getKey(), 'Tặng hai ngôn ngữ'));
    mglRow(2, 'locales.extra', 4, null, null);   // written before reasons were kept
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    $limit = mglLimit(1);

    $this->artisan('billing:move-gift-languages')->expectsOutput('2')->assertSuccessful();

    $own = mglOwn(1);
    expect(array_keys($own))->toBe(['locales.gift'])
        ->and(array_slice($own['locales.gift'], 0, 3))->toBe([3, 'Tặng hai ngôn ngữ', (int) $staff->getKey()])
        ->and(mglLimit(1))->toBe($limit)
        ->and(array_slice(mglOwn(2)['locales.gift'], 0, 3))->toBe([4, null, null])
        ->and(TenantHistory::query()->where('reason', MoveGiftLanguages::REASON)->get()->map(fn (TenantHistory $h): array => [$h->meta['site'], $h->meta['value']])->all())
        ->toBe([['SITEA000000000000000000001', 3], ['SITEB000000000000000000001', 4]]);
});
