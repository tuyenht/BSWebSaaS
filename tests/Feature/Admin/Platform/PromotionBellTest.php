<?php

use App\Modules\Admin\Livewire\Platform\Promotions\Show;
use App\Modules\Admin\Support\Promotions\PromotionText;
use App\Modules\Billing\Actions\DecidePromotion;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Events\PromotionDecided;
use App\Modules\Billing\Events\PromotionSubmitted;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The console's bell for a promotion: the super admins who may decide on one that waits, then whoever created
 * and whoever submitted it once it is decided. The page says the creator was told only when their bell has the notice.
 */

beforeEach(function (): void {
    pbeReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
});

afterEach(function (): void {
    pbeReset();
});

function pbeReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_promotions, platform_notifications, audit_logs restart identity cascade');
}

function pbeStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** A promotion by $by; with no budget it waits for a decision once submitted. */
function pbeDraft(User $by, ?int $budget = null, ?string $ulid = null): string
{
    return app(SavePromotion::class)->handle($by, $ulid, PromotionTerms::from(
        'Chào hè', startsAt: now()->addDay(), budgetVnd: $budget, code: 'CHAOHE', benefits: [['item' => null, 'percent_bp' => 1_000]],
    ), $ulid === null ? null : pbeRow($ulid)->updated_at);
}

function pbeRow(string $ulid): Promotion
{
    return Promotion::query()->where('ulid', $ulid)->firstOrFail();
}

function pbeSubmit(User $by, string $ulid): string
{
    return app(SubmitPromotion::class)->handle($by, $ulid, pbeRow($ulid)->updated_at);
}

/** @return list<array{int, string, array<string, mixed>}> every notice: whose, its kind, its facts */
function pbeBell(): array
{
    return DB::connection('pgsql_admin')->table('platform_notifications')->orderBy('user_id')->orderBy('id')->get()
        ->map(static fn (object $n): array => [(int) $n->user_id, (string) $n->kind, (array) json_decode((string) $n->data, true)])->all();
}

it('tells the super admins who may decide, and nobody who had a hand in the promotion', function (): void {
    $creator = pbeStaff('super_admin');
    $terms = pbeStaff('super_admin');
    $sender = pbeStaff('super_admin');
    $decider = pbeStaff('super_admin');
    pbeStaff('billing');
    pbeStaff('support');
    $ulid = pbeDraft($terms, ulid: pbeDraft($creator));
    expect(pbeBell())->toBe([])->and(pbeSubmit($sender, $ulid))->toBe('pending');

    $bell = pbeBell();
    expect($bell)->toHaveCount(1)
        ->and([$bell[0][0], $bell[0][1]])->toBe([$decider->id, 'promotion.submitted'])
        ->and($bell[0][2])->toEqual([
            'promotion' => $ulid, 'name' => 'Chào hè', 'actor' => $sender->name, 'starts_at' => pbeRow($ulid)->starts_at?->toIso8601String(),
        ]);
});

it('rings for nobody when a promotion runs at once', function (): void {
    pbeStaff('super_admin');
    $staff = pbeStaff();

    expect(pbeSubmit($staff, pbeDraft($staff, 1_000_000)))->toBe('approved')->and(pbeBell())->toBe([]);
});

it('announces a submission and a decision once everything around them is saved, never before', function (): void {
    $staff = pbeStaff();
    $decider = pbeStaff('super_admin');
    $ulid = pbeDraft($staff);
    $heard = [];
    Event::listen(PromotionSubmitted::class, function () use (&$heard): void {
        $heard[] = ['submitted', DB::transactionLevel()];
    });
    Event::listen(PromotionDecided::class, function () use (&$heard): void {
        $heard[] = ['decided', DB::transactionLevel()];
    });
    $around = DB::transactionLevel();
    $steps = [
        'submitted' => fn () => pbeSubmit($staff, $ulid),
        'decided' => fn () => app(DecidePromotion::class)->reject($decider, $ulid, pbeRow($ulid)->submitted_at ?? now(), 'Chưa rõ'),
    ];
    foreach ($steps as $name => $step) {
        $heard = [];
        $undo = function () use ($step, &$heard): void {
            $step();
            expect($heard)->toBe([]);
            throw new RuntimeException('undone');
        };
        expect(fn () => DB::transaction($undo))->toThrow(RuntimeException::class, 'undone')->and($heard)->toBe([]);

        DB::transaction(function () use ($step, &$heard): void {
            $step();
            expect($heard)->toBe([]);
        });
        expect($heard)->toBe([[$name, $around]]);
    }
});

it('does not say the creator was told when the notice could not be written', function (): void {
    $creator = pbeStaff();
    $ulid = pbeDraft($creator);
    pbeSubmit($creator, $ulid);
    $page = Livewire::actingAs(pbeStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])->set('reason', 'Ngân sách chưa rõ');
    Event::forget(PromotionDecided::class);
    // notices of the same person that are not this decision's: an earlier round, another promotion, another kind
    $told = fn (string $kind, string $promotion, DateTimeInterface $at) => DB::connection('pgsql_admin')->table('platform_notifications')->insert([
        'ulid' => (string) Str::ulid(), 'user_id' => $creator->id, 'kind' => $kind, 'data' => json_encode(['promotion' => $promotion]), 'created_at' => $at,
    ]);
    $told('promotion.rejected', $ulid, now()->subHour());
    $told('promotion.rejected', (string) Str::ulid(), now()->addMinute());
    $told('promotion.approved', $ulid, now()->addMinute());

    expect($page->call('reject')->get('toast'))->toBe(PromotionText::say('toast_rejected'))
        ->and(pbeRow($ulid)->status)->toBe(Promotion::REJECTED);
});

it('tells whoever created and whoever submitted it what was decided, once each', function (bool $approve, bool $same): void {
    $creator = pbeStaff();
    $sender = $same ? $creator : pbeStaff();
    $decider = pbeStaff('super_admin');
    $ulid = pbeDraft($creator);
    pbeSubmit($sender, $ulid);
    DB::connection('pgsql_admin')->table('platform_notifications')->delete();

    $at = pbeRow($ulid)->submitted_at ?? now();
    $approve ? app(DecidePromotion::class)->approve($decider, $ulid, $at, note: 'Ghi chú riêng')
        : app(DecidePromotion::class)->reject($decider, $ulid, $at, 'Ngân sách chưa rõ');

    $facts = ['promotion' => $ulid, 'name' => 'Chào hè', 'actor' => $decider->name, 'starts_at' => pbeRow($ulid)->starts_at?->toIso8601String()];
    $facts += $approve ? [] : ['note' => 'Ngân sách chưa rõ'];
    $kind = $approve ? 'promotion.approved' : 'promotion.rejected';
    expect(pbeBell())->toEqual($same ? [[$creator->id, $kind, $facts]] : [[$creator->id, $kind, $facts], [$sender->id, $kind, $facts]]);
})->with([
    'approved, two people' => [true, false], 'approved, one person' => [true, true],
    'rejected, two people' => [false, false], 'rejected, one person' => [false, true],
]);

it('says the creator was told only when they still handle promotions', function (string $action, bool $stays): void {
    $creator = pbeStaff();
    $ulid = pbeDraft($creator);
    pbeSubmit($creator, $ulid);
    if (! $stays) {
        app(PlatformAccess::class)->onPlatform(fn () => $creator->syncRoles(['support']));
        app(PlatformAccess::class)->forgetMemo();
    }
    $done = $action === 'reject' ? PromotionText::say('toast_rejected')
        : PromotionText::say('toast_approved', ['name' => 'Chào hè', 'date' => PromotionText::day(pbeRow($ulid)->starts_at ?? now())]);
    $said = Livewire::actingAs(pbeStaff('super_admin'))->test(Show::class, ['promotion' => $ulid])
        ->set('reason', 'Ngân sách chưa rõ')->call($action)->assertSet('refused', [])->get('toast');

    expect($said)->toBe($stays ? $done.' Đã báo người tạo.' : $done)
        ->and(in_array($creator->id, array_column(pbeBell(), 0), true))->toBe($stays);
})->with([
    'approved' => ['approve', true], 'rejected' => ['reject', true],
    'approved, the right gone' => ['approve', false], 'rejected, the right gone' => ['reject', false],
]);
