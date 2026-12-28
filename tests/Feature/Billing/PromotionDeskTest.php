<?php

use App\Modules\Billing\Actions\AddPromotionAccounts;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\PromotionBoard;
use App\Modules\Billing\Support\PromotionDesk;
use App\Modules\Billing\Support\PromotionNeed;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * What the promotion screens read besides the board: the catalog's items, whether a code is taken, the list of
 * customers, what a member is to a promotion, and whether typed terms will need a decision.
 */

beforeEach(function (): void {
    promoDeskReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    DB::table('billing_items')->insert(['code' => 'service.board', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site', 'is_sold' => true]);
});

afterEach(function (): void {
    promoDeskReset();
});

function promoDeskReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_promotions, billing_checkouts, billing_items, audit_logs restart identity cascade');
}

function promoDeskStaff(?string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    if ($role !== null) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    }
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function pdkSave(User $staff, string $code, mixed ...$with): string
{
    return app(SavePromotion::class)->handle($staff, null, PromotionTerms::from(...[
        'name' => 'Chương trình '.$code, 'startsAt' => now()->subDay(), 'budgetVnd' => 1_000_000, 'code' => $code,
        'benefits' => [['item' => 'service.board', 'percent_bp' => 1_000]], ...$with,
    ]), null);
}

/** @return list<string> the ulids of $n new customers */
function pdkCustomers(int $n): array
{
    $ulids = [];
    foreach (range(1, $n) as $i) {
        $owner = User::factory()->create(['email' => "khach{$i}@promo.test"]);
        DB::connection('pgsql_admin')->table('tenants')->insert([
            'ulid' => $ulids[] = (string) Str::ulid(), 'name' => "Khách {$i}", 'settings' => '{}', 'owner_user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $ulids;
}

it('says a decision is needed exactly when the submission asks for one', function (int $ceiling, array $benefit, ?int $budget): void {
    config(['billing.promotions.approval_over_bp' => 5_000, 'billing.promotions.approval_over_budget_vnd' => 50_000_000, 'billing.promotions.ceiling_bp' => $ceiling]);
    $staff = promoDeskStaff();
    $benefit += ['percent_bp' => null, 'amount_vnd' => null];
    $ulid = pdkSave($staff, 'CANDUYET', budgetVnd: $budget, benefits: [['item' => 'service.board', ...$benefit]]);
    $status = app(SubmitPromotion::class)->handle($staff, $ulid, Promotion::query()->where('ulid', $ulid)->firstOrFail()->updated_at);
    $need = PromotionNeed::of([$benefit], $budget);
    $row = app(PromotionBoard::class)->one($staff, $ulid);

    expect($need->approval)->toBe($status === Promotion::PENDING)
        ->and($need->legalBasis)->toBe($row['over_ceiling'] ?? null);
})->with([5_000, 7_000, 3_000, 0])->with([
    'half' => [['percent_bp' => 5_000]], 'over half' => [['percent_bp' => 5_001]], 'forty' => [['percent_bp' => 4_000]], 'amount' => [['amount_vnd' => 1_000]],
])->with([null, 50_000_000, 50_000_001]);

it('needs a decision with nothing typed, for the missing budget alone', function (): void {
    $need = PromotionNeed::of([], null);

    expect([$need->approval, $need->overPercentBp, $need->overBudget, $need->noBudget, $need->legalBasis])->toBe([true, null, false, true, false]);
});

it('counts each tab as its page lists it', function (): void {
    $staff = promoDeskStaff();
    pdkSave($staff, 'NHAP');
    foreach (['CHAY' => 1_000_000, 'CHO1' => null, 'CHO2' => null] as $code => $budget) {
        $ulid = pdkSave($staff, $code, budgetVnd: $budget);
        app(SubmitPromotion::class)->handle($staff, $ulid, Promotion::query()->where('ulid', $ulid)->firstOrFail()->updated_at);
    }
    $counts = app(PromotionBoard::class)->counts($staff);

    expect($counts)->toBe(['all' => 4, 'running' => 1, 'pending' => 2, 'ended' => 0]);
    foreach ($counts as $tab => $n) {
        expect(app(PromotionBoard::class)->page($staff, $tab)['rows'])->toHaveCount($n);
    }
});

it('reads the list of customers by pages, with their email and nothing of who is not on it', function (): void {
    $staff = promoDeskStaff();
    $customers = pdkCustomers(6);
    $ulid = pdkSave($staff, 'DANHSACH', audience: Promotion::ACCOUNTS);
    app(AddPromotionAccounts::class)->handle($staff, $ulid, array_slice($customers, 0, 5));
    $desk = app(PromotionDesk::class);

    $first = $desk->customers($staff, $ulid, limit: 3);
    $second = $desk->customers($staff, $ulid, $first['next'], 3);
    expect(array_column($first['rows'], 'ulid'))->toBe(array_slice($customers, 0, 3))
        ->and($first['rows'][0])->toBe(['ulid' => $customers[0], 'name' => 'Khách 1', 'email' => 'khach1@promo.test', 'used' => 0])
        ->and($first['total'])->toBe(5)
        ->and(array_column($second['rows'], 'ulid'))->toBe(array_slice($customers, 3, 2))
        ->and($second['next'])->toBeNull()
        ->and($desk->listed($staff, $ulid, [$customers[1], $customers[5]]))->toBe([$customers[1]])
        ->and($desk->customers($staff, (string) Str::ulid()))->toBe(['rows' => [], 'next' => null, 'total' => 0]);
});

it('knows a taken code whatever its case, but not a promotion\'s own', function (): void {
    $staff = promoDeskStaff();
    $ulid = pdkSave($staff, 'CHAOHE');
    $desk = app(PromotionDesk::class);

    expect($desk->codeTaken($staff, 'chaohe'))->toBeTrue()
        ->and($desk->codeTaken($staff, 'CHAOHE', $ulid))->toBeFalse()
        ->and($desk->codeTaken($staff, 'KHAC'))->toBeFalse();
});

it('says what a member is to a promotion, and that only another super admin decides', function (): void {
    $creator = promoDeskStaff('super_admin');
    $ulid = pdkSave($creator, 'CUAAI', budgetVnd: null);
    app(SubmitPromotion::class)->handle($creator, $ulid, Promotion::query()->where('ulid', $ulid)->firstOrFail()->updated_at);
    $desk = app(PromotionDesk::class);
    $of = function (User $user) use ($desk, $ulid): array {
        $s = $desk->standing($user, $ulid) ?? [];

        return [$s['may'], $s['created'], $s['submitted'], $s['terms'], $s['creator']?->id];
    };

    expect($of($creator))->toBe([false, true, true, true, $creator->id])
        ->and($of(promoDeskStaff('super_admin')))->toBe([true, false, false, false, $creator->id])
        ->and($of(promoDeskStaff('billing')))->toBe([false, false, false, false, $creator->id])
        ->and($desk->standing($creator, (string) Str::ulid()))->toBeNull();
});

it('reads nothing for a member who does not manage billing', function (?string $role): void {
    $ulid = pdkSave(promoDeskStaff(), 'KINH');
    $user = promoDeskStaff($role);
    $desk = app(PromotionDesk::class);

    foreach ([
        fn () => $desk->items($user), fn () => $desk->codeTaken($user, 'KINH'), fn () => $desk->customers($user, $ulid),
        fn () => $desk->listed($user, $ulid, []), fn () => $desk->standing($user, $ulid), fn () => app(PromotionBoard::class)->counts($user),
    ] as $read) {
        expect($read)->toThrow(AuthorizationException::class);
    }
})->with(['support', null]);
