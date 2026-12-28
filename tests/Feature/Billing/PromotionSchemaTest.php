<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The platform's promotions in the database (migration 2140_01_01_000000): what holds for every writer,
 * whatever the application checked before. Everything runs as app_user unless a test says otherwise.
 */

beforeEach(function (): void {
    prsReset();
    $this->artisan('rbac:sync')->assertSuccessful();
});

afterEach(function (): void {
    prsReset();
});

function prsReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_promotions, billing_checkouts, subscriptions, billing_items restart identity cascade');
    $admin->table('plans')->where('key', 'like', 'prs-%')->delete();
    $admin->table('users')->where('email', 'like', 'prs-%@example.test')->delete();
    app(PlatformAccess::class)->forgetMemo();
}

/** A person with the platform role $role, or with none. */
function prsUser(?string $role = null): int
{
    $user = User::factory()->create(['email' => 'prs-'.Str::lower(Str::random(10)).'@example.test']);
    if ($role !== null) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    }

    return (int) $user->getKey();
}

/** What $run fails with: the constraint's name, else the SQLSTATE and the guard's message; null when it goes through. */
function prsFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (PDOException $e) {
        $line = strtok($e->getPrevious()?->getMessage() ?? $e->getMessage(), "\n") ?: '';

        return preg_match('/constraint "([^"]+)"/', $line, $m) === 1 ? $m[1] : ($e->errorInfo[0] ?? '?').' '.preg_replace('/^.*(?:ERROR:\s+)/', '', $line);
    }

    return null;
}

/** An item of $kind, on sale unless $with says otherwise. */
function prsItem(string $kind = 'service', array $with = []): int
{
    if ($kind === 'plan') {
        $with['plan_id'] = DB::connection('pgsql_admin')->table('plans')->insertGetId([
            'key' => 'prs-'.Str::lower(Str::random(8)), 'name' => 'Gói thử', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return (int) DB::table('billing_items')->insertGetId([
        'code' => 'prs.'.Str::lower(Str::random(10)), 'kind' => $kind, 'recurrence' => 'monthly', 'scope' => 'site', 'is_sold' => true, ...$with,
    ]);
}

/** A draft with a start, a budget, a code and 10 % off every plan, unless $with says otherwise. */
function prsDraft(int $by, array $with = [], ?string $code = null): int
{
    $id = (int) DB::table('billing_promotions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'Chào hè', 'starts_at' => now()->subDay(), 'budget_vnd' => 1_000_000, 'created_by' => $by, 'terms_by' => $by, ...$with,
    ]);
    DB::table('billing_promotion_codes')->insert(['promotion_id' => $id, 'code' => $code ?? Str::upper(Str::random(8))]);
    DB::table('billing_promotion_benefits')->insert(['promotion_id' => $id, 'kind' => 'percent', 'percent_bp' => 1000]);

    return $id;
}

function prsSet(int $id, array $values): Closure
{
    return fn () => DB::table('billing_promotions')->where('id', $id)->update($values);
}

/** What a submission by $by writes: approved at once, or waiting when $needs. */
function prsSubmission(int $by, bool $needs = false, array $with = []): array
{
    return ['status' => $needs ? 'pending' : 'approved', 'needs_approval' => $needs, 'submitted_by' => $by, 'submitted_at' => now(), 'decided_at' => $needs ? null : now(), ...$with];
}

/** What a return to a draft writes. */
function prsBack(array $with = []): array
{
    return [
        'status' => 'draft', 'needs_approval' => false, 'over_ceiling' => false, 'legal_basis' => null, 'decision_note' => null,
        'submitted_by' => null, 'submitted_at' => null, 'decided_by' => null, 'decided_at' => null, ...$with,
    ];
}

/**
 * An open order of customer 1 (website A), 110 000 ₫ for a service, unless $with says otherwise. With
 * $promotion it is what is left after that promotion took 10 000 ₫ off, its use recorded with it.
 */
function prsCheckout(array $with = [], ?int $promotion = null): int
{
    $item = prsItem();
    $off = $promotion === null ? 0 : 10_000;
    $price = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $item, 'effective_from' => now(), 'price_vnd' => 100_000 + $off]);

    return DB::transaction(function () use ($item, $price, $with, $promotion, $off): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => now()->addDays(3), ...$with,
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'price_id' => $price, 'label' => 'Dịch vụ tháng', 'quantity' => 1,
            'unit_price_vnd' => 100_000 + $off, 'discount_vnd' => $off, 'promotion_discount_vnd' => $off, 'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
        if ($promotion !== null) {
            prsUse($promotion, $id)();
        }

        return $id;
    });
}

function prsPay(int $checkout): void
{
    DB::table('billing_checkouts')->where('id', $checkout)
        ->update(['status' => 'paid', 'gateway_ref' => 'FT'.$checkout, 'received_vnd' => 110_000, 'paid_at' => now(), 'applied_at' => now()]);
}

/** Inserts a use of promotion $id on $checkout: 10 000 ₫ off for customer 1. */
function prsUse(int $id, int $checkout, array $with = []): Closure
{
    return fn (): int => (int) DB::table('billing_promotion_redemptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'promotion_id' => $id, 'code_id' => DB::table('billing_promotion_codes')->where('promotion_id', $id)->value('id'),
        'tenant_id' => 1, 'checkout_id' => $checkout, 'discount_vnd' => 10_000, 'offer' => '{"name":"Chào hè"}', ...$with,
    ]);
}

/** The use order $checkout recorded. */
function prsUseOf(int $checkout): int
{
    return (int) DB::table('billing_promotion_redemptions')->where('checkout_id', $checkout)->value('id');
}

function prsReverse(int $use, string $kind, int $vnd, array $with = []): Closure
{
    return fn () => DB::table('billing_promotion_reversals')->insert(['redemption_id' => $use, 'kind' => $kind, 'discount_vnd' => $vnd, 'reason' => 'Khách đổi ý', ...$with]);
}

it('is born a draft with its creator, and nothing of a submission, a decision or a use', function (): void {
    $by = prsUser();
    $insert = fn (array $with): Closure => fn () => DB::table('billing_promotions')->insert(['ulid' => (string) Str::ulid(), 'name' => 'Thử', 'created_by' => $by, 'terms_by' => $by, ...$with]);

    expect(prsFailure($insert([])))->toBeNull()
        ->and(prsFailure($insert(['created_by' => null])))->toContain('is born a draft')
        ->and(prsFailure($insert(['terms_by' => null])))->toContain('is born a draft')
        ->and(prsFailure($insert(['starts_at' => now(), 'budget_vnd' => 1, ...prsSubmission($by)])))->toContain('is born a draft')
        ->and(prsFailure($insert(['submitted_by' => $by])))->toBe('billing_promotions_draft_check')
        ->and(prsFailure($insert(['used_count' => 1])))->toBe('billing_promotions_unused_check')
        ->and(prsFailure($insert(['name' => "  \t "])))->toBe('billing_promotions_name_check')
        ->and(prsFailure($insert(['audience' => 'staff'])))->toBe('billing_promotions_audience_check')
        ->and(prsFailure($insert(['starts_at' => '2027-01-01 00:00:00+00', 'ends_at' => '2027-01-01 00:00:00+00'])))->toBe('billing_promotions_dates_check')
        ->and(prsFailure($insert(['max_uses' => 0])))->toBe('billing_promotions_limits_check')
        ->and(prsFailure($insert(['per_account_limit' => 0])))->toBe('billing_promotions_limits_check')
        ->and(prsFailure($insert(['budget_vnd' => 0])))->toBe('billing_promotions_budget_check');
});

it('moves between its states only as the rules say', function (): void {
    [$by, $super] = [prsUser(), prsUser('super_admin')];
    $decided = ['decided_by' => $super, 'decided_at' => now()];
    $to = [
        'draft' => prsBack(),
        'pending' => prsSubmission($by, true),
        'approved' => ['status' => 'approved', ...$decided],
        'rejected' => ['status' => 'rejected', 'decision_note' => 'Mức giảm quá lớn', ...$decided],
        'stopped' => ['status' => 'stopped', 'stopped_by' => $by, 'stopped_at' => now()],
    ];
    $steps = ['draft' => [], 'pending' => ['pending'], 'approved' => ['pending', 'approved'], 'rejected' => ['pending', 'rejected'], 'stopped' => ['pending', 'approved', 'stopped']];
    $allowed = [];
    foreach ($steps as $from => $way) {
        foreach (array_keys($to) as $next) {
            if ($next === $from) {
                continue;
            }
            $id = prsDraft($by);
            foreach ($way as $step) {
                prsSet($id, $to[$step])();
            }
            $values = $from === 'draft' && $next === 'approved' ? prsSubmission($by) : $to[$next];
            if (prsFailure(prsSet($id, $values)) === null) {
                $allowed[] = "{$from} to {$next}";
            }
            // a refused step leaves the promotion where it was
            expect(DB::table('billing_promotions')->where('id', $id)->value('status'))->toBe(in_array("{$from} to {$next}", $allowed, true) ? $next : $from);
        }
    }

    expect($allowed)->toBe([
        'draft to pending', 'draft to approved', 'pending to draft', 'pending to approved', 'pending to rejected', 'approved to stopped', 'rejected to draft',
    ]);
});

it('leaves the draft only complete, submitted by someone, and waiting exactly when it needs a decision', function (): void {
    $by = prsUser();
    $submit = fn (int $id, array $with = [], bool $needs = false): ?string => prsFailure(prsSet($id, prsSubmission($by, $needs, $with)));
    $without = function (string $table) use ($by): int {
        $id = prsDraft($by);
        DB::connection('pgsql_admin')->statement("alter table {$table} disable trigger user");
        DB::connection('pgsql_admin')->table($table)->where('promotion_id', $id)->delete();
        DB::connection('pgsql_admin')->statement("alter table {$table} enable trigger user");

        return $id;
    };
    $second = prsDraft($by);
    DB::table('billing_promotion_codes')->insert(['promotion_id' => $second, 'code' => 'THEMMA']);
    $off = prsDraft($by);
    DB::table('billing_promotion_benefits')->insert(['promotion_id' => $off, 'item_id' => prsItem('plan', ['is_sold' => false]), 'kind' => 'percent', 'percent_bp' => 100]);
    $custom = prsDraft($by);
    DB::table('billing_promotion_benefits')->insert(['promotion_id' => $custom, 'item_id' => prsItem('plan', ['is_sold' => false, 'is_composition' => true]), 'kind' => 'percent', 'percent_bp' => 100]);

    expect($submit(prsDraft($by, ['starts_at' => null])))->toBe('billing_promotions_start_check')
        ->and($submit($without('billing_promotion_benefits')))->toContain('no benefit')
        ->and($submit($without('billing_promotion_codes')))->toContain('not one code')
        ->and($submit($second))->toContain('not one code')
        ->and($submit(prsDraft($by, ['audience' => 'accounts'])))->toContain('nobody it is for')
        ->and($submit($off))->toContain('names an item it cannot be for')
        ->and($submit($custom))->toBeNull()                                                          // the custom plan is never «on sale» itself
        ->and($submit(prsDraft($by), ['submitted_by' => null]))->toContain('submitted by someone')
        ->and($submit(prsDraft($by), ['decided_by' => $by]))->toContain('not decided by the same step')
        ->and($submit(prsDraft($by), ['needs_approval' => true]))->toContain('exactly when it needs one')
        ->and($submit(prsDraft($by), ['needs_approval' => false], true))->toContain('exactly when it needs one')
        // with no budget, or above the ceiling, every promotion waits
        ->and($submit(prsDraft($by, ['budget_vnd' => null])))->toBe('billing_promotions_approval_check')
        ->and($submit(prsDraft($by, ['budget_vnd' => null]), [], true))->toBeNull()
        ->and($submit(prsDraft($by), ['over_ceiling' => true]))->toBe('billing_promotions_approval_check');
});

it('is decided only by a super admin of the platform who neither created nor submitted it, nor set its terms', function (): void {
    [$creator, $editor, $submitter, $super, $billing] = [prsUser('super_admin'), prsUser('super_admin'), prsUser('super_admin'), prsUser('super_admin'), prsUser('billing')];
    $former = prsUser('super_admin');
    DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $former)->delete();
    $decide = fn (string $status, ?int $by): ?string => prsFailure(function () use ($creator, $editor, $submitter, $status, $by): void {
        $id = prsDraft($creator, ['terms_by' => $editor]);
        prsSet($id, prsSubmission($submitter, true))();
        prsSet($id, ['status' => $status, 'decided_by' => $by, 'decided_at' => now(), 'decision_note' => 'Đã xem'])();
    });

    foreach (['approved', 'rejected'] as $status) {
        expect($decide($status, $creator))->toContain('neither created nor submitted')
            ->and($decide($status, $submitter))->toContain('neither created nor submitted')
            ->and($decide($status, $editor))->toContain('nor set its terms')
            ->and($decide($status, null))->toContain('neither created nor submitted')
            ->and($decide($status, $billing))->toContain('by a super admin')
            ->and($decide($status, $former))->toContain('by a super admin')
            ->and($decide($status, $super))->toBeNull();
    }
    // the guard reads the role by the name the accounts are stored under
    expect((new User)->getMorphClass())->toBe('App\Modules\Identity\Models\User');
});

it('asks a legal basis above the ceiling and a reason for a rejection', function (): void {
    [$by, $super] = [prsUser(), prsUser('super_admin')];
    $decide = fn (bool $over, array $with): ?string => prsFailure(function () use ($by, $super, $over, $with): void {
        $id = prsDraft($by);
        prsSet($id, prsSubmission($by, true, ['over_ceiling' => $over]))();
        prsSet($id, ['decided_by' => $super, 'decided_at' => now(), ...$with])();
    });

    expect($decide(true, ['status' => 'approved']))->toBe('billing_promotions_legal_basis_check')
        ->and($decide(true, ['status' => 'approved', 'legal_basis' => '  ']))->toBe('billing_promotions_legal_basis_check')
        ->and($decide(true, ['status' => 'approved', 'legal_basis' => 'Chương trình đã đăng ký']))->toBeNull()
        ->and($decide(false, ['status' => 'approved']))->toBeNull()
        ->and($decide(false, ['status' => 'rejected']))->toBe('billing_promotions_note_check')
        ->and($decide(false, ['status' => 'rejected', 'decision_note' => ' ']))->toBe('billing_promotions_note_check')
        // the mark of the submission is not taken off by the decision
        ->and($decide(true, ['status' => 'approved', 'over_ceiling' => false]))->toContain('keeps the record of its submission');
});

it('keeps its terms, its code and its benefits once it is no longer a draft', function (): void {
    [$by, $other] = [prsUser(), prsUser()];
    $item = prsItem();
    $draft = prsDraft($by);
    $live = prsDraft($by);
    prsSet($live, prsSubmission($by))();
    $code = fn (int $id): Closure => fn () => DB::table('billing_promotion_codes')->where('promotion_id', $id)->update(['code' => Str::upper(Str::random(9))]);
    $drop = fn (int $id): Closure => fn () => DB::table('billing_promotion_benefits')->where('promotion_id', $id)->delete();
    $give = fn (int $id): Closure => fn () => DB::table('billing_promotion_benefits')->insert(['promotion_id' => $id, 'item_id' => $item, 'kind' => 'amount', 'amount_vnd' => 5_000]);

    $terms = [
        'name' => 'Tên khác', 'audience' => 'accounts', 'starts_at' => now()->subWeek(), 'ends_at' => now()->addYear(), 'max_uses' => 9, 'per_account_limit' => 2, 'budget_vnd' => 2_000_000,
    ];
    foreach ($terms as $column => $value) {
        expect(prsFailure(prsSet($live, [$column => $value])))->toContain('changes its terms only as a draft')
            ->and(prsFailure(prsSet($draft, [$column => $value])))->toBeNull();
    }
    foreach ([$code, $drop, $give] as $write) {
        expect(prsFailure($write($live)))->toContain('is not a draft')
            ->and(prsFailure($write($draft)))->toBeNull();
    }
    $record = ['submitted_by' => $other, 'submitted_at' => now()->addMinute(), 'decided_at' => now()->addMinute(), 'needs_approval' => true, 'decision_note' => 'Sửa sau', 'legal_basis' => 'Thêm sau'];
    foreach ($record as $column => $value) {
        expect(prsFailure(prsSet($live, [$column => $value])))->toContain('keeps the record');
    }
    // who set the terms changes with a save, which leaves a draft
    expect(prsFailure(prsSet($live, ['terms_by' => $other])))->toContain('keeps who set its terms')
        ->and(prsFailure(prsSet($live, ['terms_by' => null])))->toContain('keeps who set its terms')
        ->and(prsFailure(prsSet($draft, ['terms_by' => null])))->toContain('keeps who set its terms')
        ->and(prsFailure(prsSet($draft, prsSubmission($by, false, ['terms_by' => $other]))))->toContain('keeps who set its terms')
        ->and(prsFailure(prsSet($draft, ['terms_by' => $other])))->toBeNull();
    // the record of who stopped it, and of its decision, stays through the stop
    expect(prsFailure(prsSet($live, ['status' => 'stopped', 'stopped_at' => now()])))->toContain('stopped by someone')
        ->and(prsFailure(prsSet($live, ['status' => 'stopped', 'stopped_by' => $by, 'stopped_at' => now(), 'decided_by' => $by])))->toContain('keeps the record of its decision')
        ->and(prsFailure(fn () => DB::connection('pgsql_admin')->table('billing_promotions')->where('id', $live)->update(['created_by' => $other])))->toContain('keeps who created it')
        ->and(prsFailure(fn () => DB::connection('pgsql_admin')->table('billing_promotions')->where('id', $live)->update(['ulid' => (string) Str::ulid()])))->toContain('keeps what identifies it');
});

it('forgets who did what only once that account is gone', function (): void {
    [$by, $staying] = [prsUser(), prsUser()];
    $id = prsDraft($by);
    prsSet($id, prsSubmission($staying))();

    expect(prsFailure(prsSet($id, ['submitted_by' => null])))->toContain('keeps the record');
    DB::connection('pgsql_admin')->table('users')->where('id', $by)->delete();
    $row = DB::table('billing_promotions')->where('id', $id)->first(['created_by', 'terms_by', 'submitted_by', 'status']);
    expect($row->created_by)->toBeNull()->and($row->terms_by)->toBeNull()->and($row->submitted_by)->toBe($staying)->and($row->status)->toBe('approved');
});

it('takes a code of 4 to 20 letters and digits, once for good whatever its case', function (): void {
    $by = prsUser();
    $stopped = prsDraft($by, code: 'HE2027');
    prsSet($stopped, prsSubmission($by))();
    prsSet($stopped, ['status' => 'stopped', 'stopped_by' => $by, 'stopped_at' => now()])();
    $code = fn (string $code): ?string => prsFailure(fn () => prsDraft($by, code: $code));

    foreach (['ABC', str_repeat('A', 21), 'abcd', 'He2027X', 'ABC D', 'ABC-D', 'KHUYẾN', "ABCD\n", ''] as $bad) {
        expect($code($bad))->toBe('billing_promotion_codes_code_check');
    }
    expect($code('ABCD'))->toBeNull()
        ->and($code(str_repeat('9', 20)))->toBeNull()
        ->and($code('ABCD'))->toBe('billing_promotion_codes_code_unique')
        ->and($code('HE2027'))->toBe('billing_promotion_codes_code_unique')
        // another case never reaches the table, and would meet the same key
        ->and(DB::table('billing_promotion_codes')->where('code', 'he2027')->count())->toBe(1);
});

it('gives one percent or one amount per item, for plans and services only', function (): void {
    $id = prsDraft(prsUser());                                                                         // holds one for every plan
    $give = fn (array $with): ?string => prsFailure(fn () => DB::table('billing_promotion_benefits')->insert(['promotion_id' => $id, 'kind' => 'percent', 'percent_bp' => 500, ...$with]));
    $service = prsItem();

    expect($give([]))->toBe('billing_promotion_benefits_item_unique')                                  // a second one for every plan
        ->and($give(['item_id' => $service]))->toBeNull()
        ->and($give(['item_id' => $service, 'percent_bp' => 700]))->toBe('billing_promotion_benefits_item_unique')
        ->and($give(['item_id' => prsItem('plan')]))->toBeNull()
        ->and($give(['item_id' => prsItem('feature')]))->toContain('for plans and services')
        ->and($give(['item_id' => prsItem('ai_pack', ['book' => 'words', 'units' => 1_000, 'scope' => 'account'])]))->toContain('for plans and services')
        ->and($give(['item_id' => prsItem(), 'amount_vnd' => 5_000]))->toBe('billing_promotion_benefits_value_check')
        ->and($give(['item_id' => prsItem(), 'percent_bp' => null]))->toBe('billing_promotion_benefits_value_check')
        ->and($give(['item_id' => prsItem(), 'percent_bp' => 0]))->toBe('billing_promotion_benefits_percent_check')
        ->and($give(['item_id' => prsItem(), 'percent_bp' => 10_001]))->toBe('billing_promotion_benefits_percent_check')
        ->and($give(['item_id' => prsItem(), 'percent_bp' => 10_000]))->toBeNull()
        ->and($give(['item_id' => prsItem(), 'kind' => 'amount', 'percent_bp' => null, 'amount_vnd' => 0]))->toBe('billing_promotion_benefits_amount_check')
        ->and(prsFailure(fn () => DB::table('billing_items')->where('id', $service)->delete()))->not->toBeNull();
});

it('never passes the number of uses or the budget, whoever writes the counters', function (): void {
    $by = prsUser();
    $id = prsDraft($by, ['max_uses' => 2, 'budget_vnd' => 30_000]);
    prsSet($id, prsSubmission($by))();

    expect(prsFailure(prsSet($id, ['used_count' => 2, 'used_vnd' => 30_000])))->toBeNull()
        ->and(prsFailure(prsSet($id, ['used_count' => 3])))->toBe('billing_promotions_uses_check')
        ->and(prsFailure(prsSet($id, ['used_vnd' => 30_001])))->toBe('billing_promotions_spent_check')
        ->and(prsFailure(prsSet($id, ['used_count' => -1])))->toBe('billing_promotions_uses_check')
        ->and(prsFailure(prsSet($id, ['used_vnd' => -1])))->toBe('billing_promotions_spent_check');
    // with no limit, never below zero either
    $free = prsDraft($by);
    prsSet($free, prsSubmission($by))();
    expect(prsFailure(prsSet($free, ['used_count' => -1])))->toBe('billing_promotions_uses_check')
        ->and(prsFailure(prsSet($free, ['used_count' => 1_000_000])))->toBeNull();
});

it('records a use only of an approved promotion, by its code, for an open order of a customer it is for', function (): void {
    $by = prsUser();
    $other = (int) DB::connection('pgsql_admin')->table('tenants')->insertGetId(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $live = prsDraft($by);
    prsSet($live, prsSubmission($by))();
    $draft = prsDraft($by);
    $listed = prsDraft($by, ['audience' => 'accounts']);
    DB::table('billing_promotion_accounts')->insert(['promotion_id' => $listed, 'tenant_id' => $other, 'added_by' => $by]);
    prsSet($listed, prsSubmission($by))();
    $paid = prsCheckout();
    prsPay($paid);
    $order = prsCheckout();

    expect(prsFailure(prsUse($draft, $order)))->toContain('is not running for customer')
        ->and(prsFailure(prsUse($listed, $order)))->toContain('is not running for customer')
        ->and(prsFailure(prsUse($live, $order, ['tenant_id' => $other])))->toContain('is not an open one of customer')
        ->and(prsFailure(prsUse($live, $paid)))->toContain('is not an open one of customer')
        ->and(prsFailure(prsUse($live, prsCheckout(['purpose' => 'topup', 'site_id' => null]))))->toContain('that takes a promotion')
        ->and(prsFailure(prsUse($live, $order, ['code_id' => DB::table('billing_promotion_codes')->where('promotion_id', $draft)->value('id')])))->toContain('is not one of promotion')
        ->and(prsFailure(prsUse($live, $order, ['discount_vnd' => 0])))->toBe('billing_promotion_redemptions_discount_check')
        ->and(prsFailure(prsUse($live, $order, ['offer' => '[]'])))->toBe('billing_promotion_redemptions_offer_check')
        ->and(prsFailure(prsUse($live, $order, ['offer' => json_encode(['name' => str_repeat('a', 8_200)])])))->toBe('billing_promotion_redemptions_offer_check')
        ->and(prsFailure(prsUse($live, $order)))->toContain('take 0 off for a promotion')                   // the order was written without it
        ->and(prsFailure(prsUse($live, prsCheckout([], $live))))->toBe('billing_promotion_redemptions_checkout_unique');

    DB::table('billing_promotion_accounts')->insert(['promotion_id' => $listed, 'tenant_id' => 1, 'added_by' => $by]);
    expect(prsFailure(fn () => prsCheckout([], $listed)))->toBeNull();
    prsSet($live, ['status' => 'stopped', 'stopped_by' => $by, 'stopped_at' => now()])();
    expect(prsFailure(prsUse($live, prsCheckout())))->toContain('is not running for customer');
});

it('gives a use back whole once its order is cancelled, or in parts once it is paid, never more than it gave', function (): void {
    $by = prsUser();
    $id = prsDraft($by);
    prsSet($id, prsSubmission($by))();
    [$first, $second] = [prsCheckout([], $id), prsCheckout([], $id)];
    [$released, $refunded] = [prsUseOf($first), prsUseOf($second)];

    expect(prsFailure(prsReverse($released, 'released', 10_000)))->toContain('once its checkout is cancelled')
        ->and(prsFailure(prsReverse($released, 'taken_back', 1)))->toContain('only from a paid checkout');
    DB::table('billing_checkouts')->where('id', $first)->update(['status' => 'cancelled']);
    prsPay($second);

    expect(prsFailure(prsReverse($released, 'released', 9_999)))->toContain('is released whole')
        ->and(prsFailure(prsReverse($released, 'taken_back', 1)))->toContain('only from a paid checkout')
        ->and(prsFailure(prsReverse($released, 'released', 10_000, ['reason' => ' '])))->toBe('billing_promotion_reversals_reason_check')
        ->and(prsFailure(prsReverse($released, 'released', 10_000, ['created_by' => $by])))->toBeNull()
        ->and(prsFailure(prsReverse($released, 'released', 10_000)))->toBe('billing_promotion_reversals_released_once')
        ->and(prsFailure(prsReverse($refunded, 'released', 10_000)))->toContain('once its checkout is cancelled')
        ->and(prsFailure(prsReverse($refunded, 'taken_back', 10_001)))->toContain('at most what it gave')
        ->and(prsFailure(prsReverse($refunded, 'taken_back', 6_000)))->toBeNull()
        ->and(prsFailure(prsReverse($refunded, 'taken_back', 4_001)))->toContain('at most what it gave')
        ->and(prsFailure(prsReverse($refunded, 'taken_back', 4_000)))->toBeNull()
        ->and(prsFailure(prsReverse(999_999, 'taken_back', 1)))->toContain('does not exist');
});

it('never changes or removes a use or what was given back, the owner of the tables included', function (): void {
    $by = prsUser();
    $id = prsDraft($by);
    prsSet($id, prsSubmission($by))();
    $order = prsCheckout([], $id);
    $use = prsUseOf($order);
    DB::table('billing_checkouts')->where('id', $order)->update(['status' => 'cancelled']);
    prsReverse($use, 'released', 10_000, ['created_by' => $by])();

    foreach (['billing_promotion_redemptions', 'billing_promotion_reversals'] as $table) {
        expect(prsFailure(fn () => DB::table($table)->update(['discount_vnd' => 1])))->toStartWith('42501')
            ->and(prsFailure(fn () => DB::table($table)->delete()))->toStartWith('42501')
            ->and(prsFailure(fn () => DB::connection('pgsql_admin')->table($table)->update(['discount_vnd' => 1])))->toContain('never changed')
            ->and(prsFailure(fn () => DB::connection('pgsql_admin')->table($table)->delete()))->toContain('removed');
    }
    foreach (['billing_promotions', 'billing_promotion_codes'] as $table) {
        expect(prsFailure(fn () => DB::table($table)->delete()))->toStartWith('42501');
    }
    // who gave it back is cleared with their account, the rest stays
    DB::connection('pgsql_admin')->table('users')->where('id', $by)->delete();
    expect(DB::table('billing_promotion_reversals')->first(['created_by', 'discount_vnd', 'reason']))->toEqual((object) ['created_by' => null, 'discount_vnd' => 10_000, 'reason' => 'Khách đổi ý']);
});

it('lists customers only while a draft or approved, and keeps one whose use stands', function (): void {
    $by = prsUser();
    $add = fn (int $id): Closure => fn () => DB::table('billing_promotion_accounts')->insert(['promotion_id' => $id, 'tenant_id' => 1, 'added_by' => $by]);
    $remove = fn (int $id): Closure => fn () => DB::table('billing_promotion_accounts')->where('promotion_id', $id)->delete();
    $waiting = prsDraft($by, ['budget_vnd' => null]);
    prsSet($waiting, prsSubmission($by, true))();
    $listed = prsDraft($by, ['budget_vnd' => null, 'audience' => 'accounts']);
    expect(prsFailure($add($listed)))->toBeNull()
        ->and(prsFailure($add($listed)))->toBe('billing_promotion_accounts_tenant_unique')
        ->and(prsFailure($remove($listed)))->toBeNull()
        ->and(prsFailure($add($listed)))->toBeNull()
        ->and(prsFailure($add($waiting)))->toContain('takes customers only');
    prsSet($listed, prsSubmission($by, true))();
    expect(prsFailure($remove($listed)))->toContain('loses customers only');
    // once approved with neither uses nor a budget its list is its only limit: nobody more, taking off still goes
    $super = prsUser('super_admin');
    prsSet($listed, ['status' => 'approved', 'decided_by' => $super, 'decided_at' => now()])();
    expect(prsFailure($remove($listed)))->toBeNull()
        ->and(prsFailure($add($listed)))->toContain('takes no more customers');
    $counted = prsDraft($by, ['budget_vnd' => null, 'max_uses' => 5, 'audience' => 'accounts']);
    $add($counted)();
    prsSet($counted, prsSubmission($by, true))();
    prsSet($counted, ['status' => 'approved', 'decided_by' => $super, 'decided_at' => now()])();
    expect(prsFailure($remove($counted)))->toBeNull()
        ->and(prsFailure($add($counted)))->toBeNull();

    $live = prsDraft($by, ['audience' => 'accounts']);
    $add($live)();
    prsSet($live, prsSubmission($by))();
    expect(prsFailure($remove($live)))->toBeNull()
        ->and(prsFailure($add($live)))->toBeNull();
    $order = prsCheckout([], $live);
    $use = prsUseOf($order);
    expect(prsFailure($remove($live)))->toContain('they stay on its list');
    DB::table('billing_checkouts')->where('id', $order)->update(['status' => 'cancelled']);
    prsReverse($use, 'released', 10_000)();
    expect(prsFailure($remove($live)))->toBeNull()
        ->and(prsFailure(fn () => DB::connection('pgsql_admin')->table('billing_promotion_accounts')->update(['tenant_id' => 1, 'promotion_id' => $live])))->toContain('never changed');
});

it('gives the app what the promotion Actions need and nothing more', function (): void {
    $admin = DB::connection('pgsql_admin');
    $tables = $admin->select(<<<'SQL'
        select table_name || ' ' || privilege_type as p from information_schema.table_privileges
        where grantee = 'app_user' and table_name like 'billing\_promotion%' order by 1
        SQL);
    $columns = $admin->select(<<<'SQL'
        select table_name || '.' || column_name as c from information_schema.column_privileges
        where grantee = 'app_user' and table_name like 'billing\_promotion%' and privilege_type = 'UPDATE' order by 1
        SQL);

    expect(array_column($tables, 'p'))->toBe([
        'billing_promotion_accounts DELETE', 'billing_promotion_accounts INSERT', 'billing_promotion_accounts SELECT',
        'billing_promotion_benefits DELETE', 'billing_promotion_benefits INSERT', 'billing_promotion_benefits SELECT',
        'billing_promotion_codes INSERT', 'billing_promotion_codes SELECT',
        'billing_promotion_redemptions INSERT', 'billing_promotion_redemptions SELECT',
        'billing_promotion_reversals INSERT', 'billing_promotion_reversals SELECT',
        'billing_promotions INSERT', 'billing_promotions SELECT',
    ])->and(collect($columns)->pluck('c')->sort(SORT_STRING)->values()->all())->toBe([
        'billing_promotion_codes.code', 'billing_promotion_codes.updated_at',
        'billing_promotions.audience', 'billing_promotions.budget_vnd', 'billing_promotions.decided_at', 'billing_promotions.decided_by',
        'billing_promotions.decision_note', 'billing_promotions.ends_at', 'billing_promotions.legal_basis', 'billing_promotions.max_uses',
        'billing_promotions.name', 'billing_promotions.needs_approval', 'billing_promotions.over_ceiling', 'billing_promotions.per_account_limit',
        'billing_promotions.starts_at', 'billing_promotions.status', 'billing_promotions.stopped_at', 'billing_promotions.stopped_by',
        'billing_promotions.submitted_at', 'billing_promotions.submitted_by', 'billing_promotions.terms_by', 'billing_promotions.updated_at',
        'billing_promotions.used_count', 'billing_promotions.used_vnd',
    ]);
});

it('pins the guards to the system catalog, keeps money in whole đồng and carries no website', function (): void {
    $admin = DB::connection('pgsql_admin');
    $guards = $admin->table('pg_proc')->where('proname', 'like', 'billing\_promotion%')->orderBy('proname')->get(['proname', 'proconfig', 'prosecdef']);
    $columns = $admin->table('information_schema.columns')->where('table_schema', 'public')->where('table_name', 'like', 'billing\_promotion%');

    expect($guards->pluck('proname')->all())->toHaveCount(7)
        ->and($guards->pluck('proconfig')->unique()->all())->toBe(['{"search_path=pg_catalog, pg_temp"}'])
        ->and($guards->pluck('prosecdef')->unique()->all())->toBe([false])
        ->and((clone $columns)->where('column_name', 'like', '%\_vnd')->pluck('data_type')->unique()->all())->toBe(['bigint'])
        ->and((clone $columns)->where('column_name', 'like', '%\_at')->pluck('data_type')->unique()->all())->toBe(['timestamp with time zone'])
        ->and((clone $columns)->where('column_name', 'site_id')->count())->toBe(0);
});

it('is taken back with its check and its guard of the checkout lines, and built again, without touching anything else', function (): void {
    $admin = DB::connection('pgsql_admin');
    $count = fn (): array => [
        $admin->table('pg_tables')->where('schemaname', 'public')->where('tablename', 'like', 'billing\_promotion%')->count(),
        $admin->table('pg_proc')->where('proname', 'like', 'billing\_promotion%')->count(),
    ];
    $others = fn (): array => array_column($admin->select(<<<'SQL'
        select c.relname || ' ' || con.conname as c from pg_constraint con join pg_class c on c.oid = con.conrelid
        where c.relnamespace = 'public'::regnamespace and c.relname like 'billing\_%' and c.relname not like 'billing\_promotion%' order by 1
        SQL), 'c');
    $before = $others();
    $own = ['billing_checkout_lines billing_checkout_lines_promotion_discount_check', 'billing_checkout_lines billing_checkout_lines_promotion_guard'];
    $order = prsCheckout(); // an order written before the files run: its lines are the older ones they meet
    $lines = fn (): int => DB::table('billing_checkout_lines')->where('checkout_id', $order)->count();
    $written = $lines();
    try {
        billingPromotionsDown();
        $down = [$count(), $others()];
    } finally {
        billingPromotionsUp();
    }
    expect($written)->toBeGreaterThan(0)
        ->and(array_values(array_intersect($before, $own)))->toBe($own)
        ->and($down)->toBe([[0, 0], array_values(array_diff($before, $own))])
        ->and($count())->toBe([6, 7])->and($others())->toBe($before)->and($lines())->toBe($written)
        ->and(DB::table('billing_checkout_lines')->where('checkout_id', $order)->sum('promotion_discount_vnd'))->toEqual(0)
        // checked against the older lines too, by the file of its own
        ->and($admin->table('pg_constraint')->where('conname', 'billing_checkout_lines_promotion_discount_check')->value('convalidated'))->toBeTrue();

    prsReset();
    // the rollback of the earlier billing files, which these tables hold on to, takes them back first
    try {
        customPlanSetsDown();
        $down = $count();
    } finally {
        customPlanSetsUp();
    }
    expect($down)->toBe([0, 0])->and($count())->toBe([6, 7])->and($others())->toBe($before);

    // it waits at most 5 s for its locks: read inside its transaction, which is then rolled back
    $admin->beginTransaction();
    try {
        billingPromotionsDown();
        $timeout = $admin->scalar("select current_setting('lock_timeout')");
    } finally {
        $admin->rollBack();
    }
    expect($timeout)->toBe('5s');
});

it('is not taken back once a promotion was approved, stopped or used, and loses nothing then', function (string $state): void {
    $by = prsUser();
    $id = prsDraft($by);
    prsSet($id, prsSubmission($by))();
    if ($state === 'stopped') {
        prsSet($id, ['status' => 'stopped', 'stopped_by' => $by, 'stopped_at' => now()])();
    }
    if ($state === 'used') {
        prsCheckout([], $id);
    }
    $rows = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(), [
        'billing_promotions', 'billing_promotion_codes', 'billing_promotion_benefits', 'billing_promotion_redemptions',
    ]);
    $before = $rows();
    try {
        $refused = [prsFailure(fn () => billingPromotionsDown()), prsFailure(fn () => customPlanSetsDown())];
    } finally {
        // had it gone through, the tests after this one still find the tables
        if (! Schema::connection('pgsql_admin')->hasTable('billing_promotions')) {
            billingPromotionsUp();
        }
    }

    expect($refused[0])->toContain($state === 'used' ? 'its lines are not rolled back' : 'the promotions are not rolled back')
        ->and($refused[1])->toBe($refused[0])                                                          // refused first: the later files keep theirs too
        ->and(Schema::connection('pgsql_admin')->hasTable('ai_credit_lots'))->toBeTrue()
        ->and($before)->toBe([1, 1, 1, $state === 'used' ? 1 : 0])
        ->and($rows())->toBe($before);
})->with(['approved', 'stopped', 'used']);

it('is taken back while its promotions are drafts, waiting or rejected', function (): void {
    [$by, $super] = [prsUser(), prsUser('super_admin')];
    [, $waiting, $rejected] = [prsDraft($by), prsDraft($by, ['budget_vnd' => null]), prsDraft($by, ['budget_vnd' => null])];
    prsSet($waiting, prsSubmission($by, true))();
    prsSet($rejected, prsSubmission($by, true))();
    prsSet($rejected, ['status' => 'rejected', 'decision_note' => 'Chưa phù hợp', 'decided_by' => $super, 'decided_at' => now()])();
    $there = fn (): bool => Schema::connection('pgsql_admin')->hasTable('billing_promotions');
    try {
        $failure = prsFailure(fn () => billingPromotionsDown());
        $gone = ! $there();
    } finally {
        if (! $there()) {
            billingPromotionsUp();
        }
    }

    expect($failure)->toBeNull()->and($gone)->toBeTrue()
        ->and(DB::table('billing_promotions')->count())->toBe(0);
});
