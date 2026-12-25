<?php

use App\Modules\Billing\Actions\DecidePromotion;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Policies\PromotionPolicy;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/*
 * Which promotions run at once and which wait for a decision, and who decides: a super admin who neither
 * created nor submitted it, nor last set its terms. The numbers are billing.promotions in config/billing.php.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    prvReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
});

afterEach(function (): void {
    prvReset();
});

function prvReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_promotions, audit_logs restart identity cascade');
}

function prvStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** @param list<array{item: string|null, percent_bp?: int, amount_vnd?: int}>|null $benefits */
function prvSave(User $by, ?string $ulid = null, ?int $budget = 1_000_000, int $percent = 1_000, ?array $benefits = null): string
{
    static $n = 0;
    $code = $ulid === null ? 'MA'.str_pad((string) ++$n, 6, '0', STR_PAD_LEFT)
        : (string) DB::table('billing_promotion_codes')->where('promotion_id', prvRow($ulid)->id)->value('code');

    return app(SavePromotion::class)->handle($by, $ulid, PromotionTerms::from(
        'Chào hè', startsAt: now()->subDay(), budgetVnd: $budget, code: $code, benefits: $benefits ?? [['item' => null, 'percent_bp' => $percent]],
    ), $ulid === null ? null : prvRow($ulid)->updated_at);
}

function prvSubmit(User $by, string $ulid): string
{
    return app(SubmitPromotion::class)->handle($by, $ulid, prvRow($ulid)->updated_at);
}

function prvRow(string $ulid): Promotion
{
    return Promotion::query()->where('ulid', $ulid)->firstOrFail();
}

function prvApprove(User $by, string $ulid, ?string $basis = null): void
{
    app(DecidePromotion::class)->approve($by, $ulid, prvRow($ulid)->submitted_at ?? now(), $basis);
}

function prvRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (PromotionRefused $e) {
        return $e->reason;
    }

    return null;
}

it('runs at once up to 50 % and a budget of 50 000 000 ₫, and waits above either or with no budget', function (int $percent, ?int $budget, string $status, bool $over): void {
    $staff = prvStaff();
    $ulid = prvSave($staff, null, $budget, $percent);

    expect(prvSubmit($staff, $ulid))->toBe($status);
    $row = prvRow($ulid);
    expect([$row->status, $row->needs_approval, $row->over_ceiling, $row->submitted_by, $row->decided_by])->toBe([$status, $status === 'pending', $over, $staff->id, null])
        ->and($row->decided_at !== null)->toBe($status === 'approved');
})->with([
    'exactly 50 %' => [5_000, 1_000_000, 'approved', false],
    '50.01 %' => [5_001, 1_000_000, 'pending', true],
    'a budget at the limit' => [1_000, 50_000_000, 'approved', false],
    'one đồng above it' => [1_000, 50_000_001, 'pending', false],
    'no budget' => [1_000, null, 'pending', false],
]);

it('looks at the largest percent of all its benefits, and lets an amount run within its budget', function (): void {
    $staff = prvStaff();
    DB::table('billing_items')->insert(['code' => 'prv.service', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site', 'is_sold' => true]);
    $mixed = prvSave($staff, null, benefits: [['item' => null, 'percent_bp' => 100], ['item' => 'prv.service', 'percent_bp' => 9_000]]);
    $amount = prvSave($staff, null, benefits: [['item' => 'prv.service', 'amount_vnd' => 500_000]]);
    $states = [prvSubmit($staff, $mixed), prvSubmit($staff, $amount)];
    DB::connection('pgsql_admin')->statement('truncate billing_promotions cascade');
    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'prv.service')->delete();

    expect($states)->toBe(['pending', 'approved']);
});

it('counts an amount as the ceiling, the most it can take off, when it judges whether a second person decides', function (?int $ceiling, int $over, string $status): void {
    config(['billing.promotions' => ['approval_over_bp' => $over, 'approval_over_budget_vnd' => 50_000_000, 'ceiling_bp' => $ceiling]]);
    $staff = prvStaff();
    $ulid = prvSave($staff, null, benefits: [['item' => null, 'amount_vnd' => 1_000_000_000_000]]);

    expect(prvSubmit($staff, $ulid))->toBe($status)
        ->and(prvRow($ulid)->only(['needs_approval', 'over_ceiling']))->toBe(['needs_approval' => $status === 'pending', 'over_ceiling' => false]);
})->with([
    'a ceiling at the percent that needs nobody' => [5_000, 5_000, 'approved'],
    'a ceiling under it' => [4_000, 5_000, 'approved'],
    'a ceiling just above it' => [5_001, 5_000, 'pending'],
    'no ceiling left but the whole price' => [10_000, 5_000, 'pending'],
    'no ceiling in the config' => [null, 5_000, 'pending'],
]);

it('makes everything wait when the numbers are missing from the config, and separates the two percents', function (): void {
    $staff = prvStaff();
    config(['billing.promotions' => null]);
    $ulid = prvSave($staff, null, 1, 1);
    expect(prvSubmit($staff, $ulid))->toBe('pending')->and(prvRow($ulid)->over_ceiling)->toBeTrue();

    // a ceiling under the approval percent still waits: nothing above the ceiling runs undecided
    config(['billing.promotions' => ['approval_over_bp' => 8_000, 'ceiling_bp' => 5_000, 'approval_over_budget_vnd' => 50_000_000]]);
    $ulid = prvSave($staff, null, 1_000_000, 6_000);
    expect(prvSubmit($staff, $ulid))->toBe('pending')->and(prvRow($ulid)->over_ceiling)->toBeTrue();
});

it('is approved by another super admin, and by nobody else', function (): void {
    [$creator, $submitter, $super] = [prvStaff('super_admin'), prvStaff('super_admin'), prvStaff('super_admin')];
    $ulid = prvSave($creator, null, null);
    prvSubmit($submitter, $ulid);
    $row = prvRow($ulid);

    expect(prvRefusal(fn () => prvApprove($creator, $ulid)))->toBe('own_promotion')
        ->and(prvRefusal(fn () => prvApprove($submitter, $ulid)))->toBe('own_promotion')
        ->and(prvRefusal(fn () => app(DecidePromotion::class)->reject($creator, $ulid, $row->submitted_at, 'Tự bỏ')))->toBe('own_promotion')
        ->and(fn () => prvApprove(prvStaff('billing'), $ulid))->toThrow(AuthorizationException::class)
        ->and(fn () => prvApprove(prvStaff('support'), $ulid))->toThrow(AuthorizationException::class)
        ->and(fn () => prvApprove(User::factory()->create(), $ulid))->toThrow(AuthorizationException::class)
        ->and(prvRow($ulid)->status)->toBe('pending');

    // past the Action, the database refuses its creator too, super admin or not
    expect(fn () => DB::table('billing_promotions')->where('id', $row->id)->update(['status' => 'approved', 'decided_by' => $creator->id, 'decided_at' => now()]))
        ->toThrow(PDOException::class, 'neither created nor submitted');

    prvApprove($super, $ulid);
    $row = prvRow($ulid);
    expect([$row->status, $row->decided_by, $row->needs_approval])->toBe(['approved', $super->id, true])
        ->and($row->decided_at)->not->toBeNull()
        ->and(prvRefusal(fn () => prvApprove($super, $ulid)))->toBe('not_waiting')
        ->and(DB::table('audit_logs')->where('action', 'billing.promotion.approved')->pluck('actor_id')->all())->toBe([$super->id]);
});

it('answers who may decide on the policy itself, as the gate lets any super admin through', function (): void {
    [$creator, $other, $staff] = [prvStaff('super_admin'), prvStaff('super_admin'), prvStaff()];
    $ulid = prvSave($creator, null, null);
    prvSubmit($staff, $ulid);
    $promotion = prvRow($ulid);
    $policy = app(PromotionPolicy::class);

    expect(Gate::getPolicyFor(Promotion::class))->toBeInstanceOf(PromotionPolicy::class)
        ->and($policy->approve($creator, $promotion))->toBeFalse()
        ->and($policy->approve($staff, $promotion))->toBeFalse()
        ->and($policy->approve($other, $promotion))->toBeTrue()
        ->and([$policy->manage($staff), $policy->manage(prvStaff('support')), $policy->manage(User::factory()->create())])->toBe([true, false, false]);
});

it('lets nobody approve what they changed and submitted again', function (): void {
    [$staff, $second, $third] = [prvStaff(), prvStaff('super_admin'), prvStaff('super_admin')];
    $ulid = prvSave($staff, null, null);
    prvSubmit($staff, $ulid);
    $seen = prvRow($ulid)->submitted_at;

    prvSave($second, $ulid, null, 2_000);
    prvSubmit($second, $ulid);

    expect(prvRefusal(fn () => prvApprove($second, $ulid)))->toBe('own_promotion')
        // the third read the first submission: they read the new one before deciding
        ->and(prvRefusal(fn () => app(DecidePromotion::class)->approve($third, $ulid, $seen)))->toBe('submitted_again')
        ->and(prvRefusal(fn () => app(DecidePromotion::class)->reject($third, $ulid, $seen, 'Không hợp lệ')))->toBe('submitted_again')
        ->and(prvRefusal(fn () => prvApprove($third, $ulid)))->toBeNull()
        ->and(prvRow($ulid)->decided_by)->toBe($third->id);
});

it('lets nobody approve terms they set, though someone else submitted them', function (): void {
    [$staff, $editor, $third] = [prvStaff(), prvStaff('super_admin'), prvStaff('super_admin')];
    $ulid = prvSave($staff);
    prvSave($editor, $ulid, null, 10_000);
    prvSubmit($staff, $ulid);
    $row = prvRow($ulid);

    expect([$row->created_by, $row->terms_by, $row->submitted_by])->toBe([$staff->id, $editor->id, $staff->id])
        ->and(app(PromotionPolicy::class)->approve($editor, $row))->toBeFalse()
        ->and(prvRefusal(fn () => prvApprove($editor, $ulid, 'Chương trình khuyến mại tập trung')))->toBe('own_promotion')
        ->and(fn () => DB::table('billing_promotions')->where('id', $row->id)
            ->update(['status' => 'approved', 'legal_basis' => 'Căn cứ', 'decided_by' => $editor->id, 'decided_at' => now()]))->toThrow(PDOException::class, 'nor set its terms')
        ->and(prvRefusal(fn () => prvApprove($third, $ulid, 'Chương trình khuyến mại tập trung')))->toBeNull()
        ->and(prvRow($ulid)->status)->toBe('approved');
});

it('approves one above the ceiling only with its legal basis, and rejects only with a reason', function (): void {
    [$staff, $super] = [prvStaff(), prvStaff('super_admin')];
    $over = prvSave($staff, null, 1_000_000, 6_000);
    $plain = prvSave($staff, null, null);
    prvSubmit($staff, $over);
    prvSubmit($staff, $plain);
    $reject = fn (string $why): Closure => fn () => app(DecidePromotion::class)->reject($super, $plain, prvRow($plain)->submitted_at, $why);

    expect(prvRefusal(fn () => prvApprove($super, $over)))->toBe('legal_basis_required')
        ->and(prvRefusal(fn () => prvApprove($super, $over, " \u{200B}\n ")))->toBe('legal_basis_required')
        ->and(prvRefusal(fn () => prvApprove($super, $over, str_repeat('a', 1_001))))->toBe('text_too_long')
        ->and(prvRow($over)->status)->toBe('pending');
    prvApprove($super, $over, '  Chương trình khuyến mại tập trung ');
    expect(prvRow($over)->only(['status', 'legal_basis']))->toBe(['status' => 'approved', 'legal_basis' => 'Chương trình khuyến mại tập trung']);

    expect(prvRefusal($reject('  ')))->toBe('reason_required')
        ->and(prvRefusal($reject(str_repeat('a', 501))))->toBe('text_too_long')
        ->and(prvRefusal($reject('Trùng chương trình khác')))->toBeNull()
        ->and(prvRow($plain)->only(['status', 'decision_note', 'decided_by']))->toBe(['status' => 'rejected', 'decision_note' => 'Trùng chương trình khác', 'decided_by' => $super->id])
        ->and(prvRefusal(fn () => prvApprove($super, $plain)))->toBe('not_waiting')
        ->and(prvRefusal(fn () => prvSubmit($staff, $plain)))->toBe('not_a_draft')                      // back to a draft first
        ->and(DB::table('audit_logs')->where('action', 'like', 'billing.promotion.%')->orderBy('id')->pluck('action')->all())->toBe([
            'billing.promotion.created', 'billing.promotion.created', 'billing.promotion.submitted', 'billing.promotion.submitted', 'billing.promotion.approved', 'billing.promotion.rejected',
        ]);
});
