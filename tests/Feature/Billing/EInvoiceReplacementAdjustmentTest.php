<?php

use App\Modules\Billing\Actions\RecordInvoiceIssued;
use App\Modules\Billing\Actions\RequestAdjustment;
use App\Modules\Billing\Actions\RequestReplacement;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Jobs\IssueEInvoiceJob;
use App\Modules\Billing\Support\InvoiceQueue;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\EInvoiceKind;
use App\Modules\Shared\Billing\EInvoiceRequest;
use App\Modules\Shared\Billing\EInvoiceResult;
use App\Modules\Shared\Billing\EInvoiceStatus;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\FakeEInvoiceIssuer;

/*
 * Replacement and adjustment e-invoices of a paid order, requested by staff: a replacement bills the order
 * again (one per invoice, never once the invoice is adjusted); an adjustment carries signed amounts, or zero
 * amounts for information only, and goes to the issuer one at a time in the order asked, only while the
 * order's invoiced amount stays at zero or above counting the adjustments issued (otherwise it waits in the
 * staff queue, «đang chờ», with the reason). The orders here are written as the app writes them, opened an
 * hour ago, with their original invoice issued half an hour ago; the issuer is the test issuer (answers
 * Requested and records what it was asked).
 */

beforeEach(function (): void {
    riaReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    $this->issuer = FakeEInvoiceIssuer::install();
});

afterEach(function (): void {
    riaReset();
});

function riaReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items, audit_logs restart identity cascade');
}

function riaStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** A number not typed on any invoice yet. */
function riaNumber(): int
{
    static $number = 500;

    return ++$number;
}

/**
 * A paid order of website A opened an hour ago, with one line per [net, tax code, rate in basis points], and
 * its original invoice issued half an hour ago by $staff: [the order's id, the original's ulid].
 *
 * @param  list<array{int, string, int}>  $lines
 * @return array{int, string}
 */
function riaIssued(User $staff, array $lines = [[100_000, 'vat', 1000]]): array
{
    $vat = array_sum(array_map(fn (array $l): int => intdiv($l[0] * $l[2], 10_000), $lines));
    $net = array_sum(array_column($lines, 0));
    $checkout = DB::transaction(function () use ($lines, $net, $vat): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => $net, 'vat_vnd' => $vat, 'amount_vnd' => $net + $vat, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => now()->addDays(3),
        ]);
        foreach ($lines as [$lineNet, $code, $rate]) {
            $item = (int) DB::table('billing_items')->insertGetId([
                'code' => 'ria.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site',
            ]);
            DB::table('billing_checkout_lines')->insert([
                'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => $lineNet,
                'net_vnd' => $lineNet, 'tax_code' => $code, 'vat_rate_bp' => $rate,
            ]);
        }

        return $id;
    });
    DB::update("update billing_checkouts set status = 'paid', gateway_ref = ?, received_vnd = amount_vnd, paid_at = now(), applied_at = now() where id = ?",
        ['FT'.Str::upper(Str::random(10)), $checkout]);
    // the opening time is frozen: planted an hour back with the checks switched off, privileged role only
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($checkout): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update billing_checkouts set created_at = created_at - interval '1 hour' where id = ?", [$checkout]);
    });
    $original = (string) Str::ulid();
    DB::table('einvoices')->insert([
        'ulid' => $original, 'checkout_id' => $checkout, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
        'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test']),
    ]);
    riaRecord($staff, $original, CarbonImmutable::now()->subMinutes(30));

    return [$checkout, $original];
}

/** Staff record invoice $ulid as issued on Bkav (series C26TAA, a new number) at $at (now when null). */
function riaRecord(User $staff, string $ulid, ?CarbonImmutable $at = null): void
{
    app(RecordInvoiceIssued::class)->handle($staff, $ulid, 'C26TAA', riaNumber(), $at ?? CarbonImmutable::now());
}

/** The reason $run is refused with; null when it goes through. */
function riaRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (InvoiceRefused $e) {
        return $e->reason;
    }

    return null;
}

/** @return array<string, string|null> each requested invoice in the staff queue => why it waits (null: it may be issued) */
function riaWaiting(User $staff): array
{
    $rows = array_filter(app(InvoiceQueue::class)->page($staff)['rows'], fn (array $r): bool => $r['status'] === 'requested');

    return array_column($rows, 'waiting', 'invoice');
}

/** @return list<string> the ulids the issuer was asked for, in order, repeats included */
function riaAsked(FakeEInvoiceIssuer $issuer): array
{
    return array_map(fn (EInvoiceRequest $r): string => $r->einvoiceUlid, $issuer->requests());
}

function riaAdjust(User $staff, string $of, int $net, int $vat, ?array $buyer = null): string
{
    return app(RequestAdjustment::class)->handle($staff, $of, $net, $vat, $buyer);
}

it('issues the adjustments of an order one at a time in the order asked: a −120 000 ₫ asked after a +50 000 ₫ on 100 000 ₫ waits for it', function (): void {
    $staff = riaStaff();
    [$checkout, $original] = riaIssued($staff);
    $originalNumber = (int) DB::table('einvoices')->where('ulid', $original)->value('number');

    $up = riaAdjust($staff, $original, 50_000, 5_000);
    $down = riaAdjust($staff, $original, -120_000, -12_000);

    // both may be asked (100 000 + 50 000 − 120 000 ≥ 0), but the −120 000 cannot go first
    expect(riaWaiting($staff))->toBe([$up => null, $down => InvoiceRefused::EARLIER_ADJUSTMENT])
        ->and(riaAsked($this->issuer))->toBe([$up])
        ->and($this->issuer->requests()[0])->toMatchObject([
            'kind' => EInvoiceKind::Adjustment, 'replacesSeries' => 'C26TAA', 'replacesNumber' => $originalNumber,
            'adjustNetVnd' => 50_000, 'adjustVatVnd' => 5_000, 'amountVnd' => 110_000,
        ])
        ->and(riaRefusal(fn () => riaRecord($staff, $down)))->toBe(InvoiceRefused::EARLIER_ADJUSTMENT)
        ->and(DB::table('einvoices')->where('ulid', $down)->value('status'))->toBe('requested');

    // the sweep asks for every requested invoice, and the job still holds the −120 000 back
    $this->artisan('billing:issue-invoices')->assertSuccessful();
    expect(riaAsked($this->issuer))->toBe([$up, $up]);

    riaRecord($staff, $up);
    expect(riaWaiting($staff))->toBe([$down => null])
        ->and(riaAsked($this->issuer))->toBe([$up, $up, $down])
        ->and($this->issuer->requests()[2])->toMatchObject(['adjustNetVnd' => -120_000, 'adjustVatVnd' => -12_000]);

    riaRecord($staff, $down);
    // 100 000 + 50 000 − 120 000 = 30 000 left: −30 001 would go below zero, and the database refuses it
    expect(riaRefusal(fn () => riaAdjust($staff, $original, -30_001, 0)))->toBe(InvoiceRefused::BELOW_ZERO)
        ->and(riaRefusal(fn () => riaAdjust($staff, $original, 0, -3_001)))->toBe(InvoiceRefused::BELOW_ZERO)
        ->and(DB::table('einvoices')->where('checkout_id', $checkout)->orderBy('id')->pluck('status', 'ulid')->all())
        ->toBe([$original => 'issued', $up => 'issued', $down => 'issued'])
        ->and(DB::table('audit_logs')->where('action', 'billing.invoice.adjustment_requested')->orderBy('id')->pluck('meta')
            ->map(fn (string $m): array => array_intersect_key(json_decode($m, true), array_flip(['invoice', 'adjusts', 'net_vnd', 'vat_vnd'])))->all())
        ->toEqual([
            ['invoice' => $up, 'adjusts' => $original, 'net_vnd' => 50_000, 'vat_vnd' => 5_000],
            ['invoice' => $down, 'adjusts' => $original, 'net_vnd' => -120_000, 'vat_vnd' => -12_000],
        ])
        ->and(DB::table('audit_logs')->where('action', 'billing.invoice.adjustment_requested')->pluck('actor_id')->unique()->all())->toBe([$staff->id]);
});

it('holds back, under the order\'s lock, an adjustment that would take the invoiced amount below zero once the one before it failed, showing it as waiting', function (array $first, array $second): void {
    $staff = riaStaff();
    [, $original] = riaIssued($staff);
    $up = riaAdjust($staff, $original, ...$first);
    $down = riaAdjust($staff, $original, ...$second);
    // the issuer fails the first: it counts for nothing and blocks nothing, and the second alone would take
    // the order's 100 000 ₫ + 10 000 ₫ tax below zero (the amount before tax, or the tax alone)
    DB::table('einvoices')->where('ulid', $up)->update(['status' => 'failed']);

    IssueEInvoiceJob::dispatchSync($down);

    expect(riaWaiting($staff))->toBe([$down => InvoiceRefused::BELOW_ZERO])
        ->and(riaAsked($this->issuer))->toBe([$up])
        ->and(riaRefusal(fn () => riaRecord($staff, $down)))->toBe(InvoiceRefused::BELOW_ZERO)
        ->and(DB::table('einvoices')->where('ulid', $down)->value('status'))->toBe('requested');
})->with([
    'before tax' => [[50_000, 0], [-120_000, -5_000]],
    'tax' => [[0, 5_000], [-5_000, -12_000]],
]);

it('asks an issuer that issues by itself for the next adjustment as soon as the one before it is answered', function (): void {
    $staff = riaStaff();
    [, $original] = riaIssued($staff);
    // an API issuer: it issues the invoices it is told to, and answers Requested for the others
    $issuer = new class implements EInvoiceIssuer
    {
        /** @var list<string> */
        public array $asked = [];

        /** @var list<string> */
        public array $issues = [];

        public function provider(): string
        {
            return 'bkav';
        }

        public function issue(EInvoiceRequest $request): EInvoiceResult
        {
            $this->asked[] = $request->einvoiceUlid;

            return in_array($request->einvoiceUlid, $this->issues, true)
                ? new EInvoiceResult(EInvoiceStatus::Issued, null, 'C26TAB', riaNumber(), null, null, CarbonImmutable::now())
                : new EInvoiceResult(EInvoiceStatus::Requested);
        }
    };
    app()->instance(EInvoiceIssuer::class, $issuer);
    $up = riaAdjust($staff, $original, 50_000, 5_000);
    $down = riaAdjust($staff, $original, -120_000, -12_000);
    expect($issuer->asked)->toBe([$up]);

    $issuer->issues = [$up];
    IssueEInvoiceJob::dispatchSync($up);

    expect($issuer->asked)->toBe([$up, $up, $down])
        ->and(DB::table('einvoices')->where('ulid', $up)->first(['status', 'issued_by']))->toEqual((object) ['status' => 'issued', 'issued_by' => null])
        ->and(riaWaiting($staff))->toBe([$down => null]);
});

it('adjusts information alone, with zero amounts and the buyer put right, on any order, an order of two tax rates too', function (): void {
    $staff = riaStaff();
    [$checkout, $original] = riaIssued($staff, [[60_000, 'vat', 1000], [40_000, 'vat', 800]]);
    $company = ['buyer_kind' => 'company', 'buyer_name' => '  Công ty TNHH An Vinh ', 'tax_code' => '0101234567', 'address' => 'Hà Nội', 'invoice_email' => 'an@anvinh.test'];

    expect(riaRefusal(fn () => riaAdjust($staff, $original, -10_000, -1_000)))->toBe(InvoiceRefused::SEVERAL_RATES)
        ->and(riaRefusal(fn () => riaAdjust($staff, $original, 0, -1_000)))->toBe(InvoiceRefused::SEVERAL_RATES)
        ->and(DB::table('einvoices')->count())->toBe(1);

    $info = riaAdjust($staff, $original, 0, 0, $company);
    $row = DB::table('einvoices')->where('ulid', $info)->first();

    expect($row)->toMatchObject(['kind' => 'adjustment', 'status' => 'requested', 'adjust_net_vnd' => 0, 'adjust_vat_vnd' => 0, 'checkout_id' => $checkout])
        ->and(json_decode($row->buyer_snapshot, true))->toMatchArray(['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Hà Nội'])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.invoice.adjustment_requested')->value('meta'), true)['buyer_fields'])
        ->toBe(['buyer_kind', 'buyer_name', 'tax_code', 'address'])
        ->and(fn () => riaAdjust($staff, $original, 0, 0, ['buyer_kind' => 'company', 'buyer_name' => 'An Vinh', 'invoice_email' => 'an@anvinh.test']))
        ->toThrow(ValidationException::class)
        // an amount no sale has is a slip
        ->and(riaRefusal(fn () => riaAdjust($staff, $original, 0, RequestAdjustment::MAX_VND + 1)))->toBe(InvoiceRefused::AMOUNT_INVALID)
        ->and(riaRefusal(fn () => riaAdjust($staff, $original, -RequestAdjustment::MAX_VND - 1, 0)))->toBe(InvoiceRefused::AMOUNT_INVALID);

    // without a buyer put right, it keeps the buyer of the invoice it adjusts
    [, $single] = riaIssued($staff);
    $kept = riaAdjust($staff, $single, 0, 0);
    expect(json_decode((string) DB::table('einvoices')->where('ulid', $kept)->value('buyer_snapshot'), true))->toBe(['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test']);
});

it('replaces an issued invoice once, never once it is adjusted, and adjusts only the latest invoice', function (): void {
    $staff = riaStaff();
    [, $original] = riaIssued($staff);
    $originalNumber = (int) DB::table('einvoices')->where('ulid', $original)->value('number');
    $replace = app(RequestReplacement::class);

    $replacement = $replace->handle($staff, $original, ['buyer_kind' => 'person', 'buyer_name' => 'Trần Thị Bình', 'invoice_email' => 'binh@anvinh.test']);

    expect(DB::table('einvoices')->where('ulid', $replacement)->first(['kind', 'status', 'adjust_net_vnd']))->toEqual((object) ['kind' => 'replacement', 'status' => 'requested', 'adjust_net_vnd' => null])
        ->and($this->issuer->requests()[0])->toMatchObject(['einvoiceUlid' => $replacement, 'kind' => EInvoiceKind::Replacement, 'replacesNumber' => $originalNumber, 'adjustNetVnd' => null])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.invoice.replacement_requested')->value('meta'), true))
        ->toMatchArray(['invoice' => $replacement, 'replaces' => $original, 'buyer_fields' => ['buyer_name', 'invoice_email']])
        // one live replacement per invoice; nothing is asked of a replacement not issued yet
        ->and(riaRefusal(fn () => $replace->handle($staff, $original)))->toBe(InvoiceRefused::ALREADY_REPLACED)
        ->and(riaRefusal(fn () => $replace->handle($staff, $replacement)))->toBe(InvoiceRefused::NOT_ISSUED)
        ->and(riaRefusal(fn () => riaAdjust($staff, $replacement, 0, 0)))->toBe(InvoiceRefused::NOT_ISSUED)
        // a replaced invoice is adjusted through its replacement
        ->and(riaRefusal(fn () => riaAdjust($staff, $original, -10_000, -1_000)))->toBe(InvoiceRefused::REPLACED)
        // never issued before the invoice it replaces
        ->and(riaRefusal(fn () => riaRecord($staff, $replacement, CarbonImmutable::now()->subMinutes(40))))->toBe(InvoiceRefused::ISSUED_BEFORE_INVOICE);

    riaRecord($staff, $replacement);
    $info = riaAdjust($staff, $replacement, 0, 0);

    // an adjustment still requested already stands in the way of a replacement
    expect(riaRefusal(fn () => $replace->handle($staff, $replacement)))->toBe(InvoiceRefused::ADJUSTED);

    riaRecord($staff, $info);
    expect(riaRefusal(fn () => $replace->handle($staff, $replacement)))->toBe(InvoiceRefused::ADJUSTED)
        ->and(riaRefusal(fn () => $replace->handle($staff, $info)))->toBe(InvoiceRefused::ADJUSTS_ADJUSTMENT)
        ->and(riaRefusal(fn () => riaAdjust($staff, $info, 0, 0)))->toBe(InvoiceRefused::ADJUSTS_ADJUSTMENT)
        ->and(riaRefusal(fn () => $replace->handle($staff, (string) Str::ulid())))->toBe(InvoiceRefused::INVOICE_NOT_FOUND)
        ->and(DB::table('einvoices')->count())->toBe(3);
});

it('keeps the sweep\'s overlap lock to 30 minutes, so a sweep killed by a restart never silences the next ones for a day', function (): void {
    $sweep = collect(app(Schedule::class)->events())->first(fn (ScheduledEvent $e): bool => str_contains((string) $e->command, 'billing:issue-invoices'));

    expect($sweep)->not->toBeNull()
        ->and($sweep->withoutOverlapping)->toBeTrue()
        ->and($sweep->expiresAt)->toBe(30);
});

it('refuses a stranger, a website editor and anyone in a support session, writing nothing', function (): void {
    $staff = riaStaff();
    [, $original] = riaIssued($staff);
    $writes = [
        fn (User $u) => app(RequestReplacement::class)->handle($u, $original),
        fn (User $u) => app(RequestAdjustment::class)->handle($u, $original, 0, 0),
    ];

    foreach ([User::factory()->create(), blockLibraryUser(1, 'editor')] as $outsider) {
        foreach ($writes as $write) {
            expect(fn () => $write($outsider))->toThrow(AuthorizationException::class);
        }
    }

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($staff);
    app(SupportSession::class)->start(User::factory()->create(), $staff, 1, 'Hỗ trợ kiểm tra hóa đơn', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    foreach ($writes as $write) {
        expect(fn () => $write($staff))->toThrow(AuthorizationException::class, __('admin.support.locked'));
    }

    expect(DB::table('einvoices')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'like', 'billing.invoice.%_requested')->count())->toBe(0);
});
