<?php

use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\CorrectInvoiceBuyer;
use App\Modules\Billing\Actions\CorrectIssuedInvoice;
use App\Modules\Billing\Actions\FillInvoiceLookup;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\RecordInvoiceIssued;
use App\Modules\Billing\Actions\RequestOriginalAfterAccountFix;
use App\Modules\Billing\Actions\RetryInvoice;
use App\Modules\Billing\Events\CheckoutPaid;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Issuers\ManualBkavIssuer;
use App\Modules\Billing\Jobs\IssueEInvoiceJob;
use App\Modules\Billing\Notifications\InvoiceIssued;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\InvoiceQueue;
use App\Modules\Billing\Support\InvoiceSeen;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\EInvoiceRequest;
use App\Modules\Shared\Billing\EInvoiceResult;
use App\Modules\Shared\Billing\EInvoiceStatus;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\FakeEInvoiceIssuer;

/*
 * The e-invoice queue for original invoices: the issuer asked after a payment is applied and again by the
 * sweep for every original still requested, its answer written only to an invoice still requested; staff
 * recording by hand what they issued on Bkav (a number typed once), filling in a lookup code or link once,
 * correcting once, asking again for failed invoices, putting the buyer right before issue, and requesting the
 * original of a paid order once its customer's invoice details can be read; and the staff queue read by a
 * keyset cursor. Every write names the person in the Audit log and the customer is e-mailed after the commit.
 * Run with the tenant assertion strict, on the starting catalog with the plan biz open, a bank account to
 * receive the money and the customer's invoice details.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    eiqReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
    $this->issuer = FakeEInvoiceIssuer::install();
});

afterEach(function (): void {
    eiqReset();
});

function eiqReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function eiqStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** Website $site's plan biz opened and paid in full with reference $ref: [the order, its original invoice's ulid or null]. */
function eiqPaid(User $staff, string $ref, string $site = 'SITEA000000000000000000001'): array
{
    $opened = app(OpenCheckout::class)->plan($staff, $site, 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
    expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, $ref, now())->result)->toBe(ConfirmedPayment::APPLIED);

    return [$opened, DB::table('einvoices as e')->join('billing_checkouts as c', 'c.id', '=', 'e.checkout_id')->where('c.ulid', $opened->ulid)->value('e.ulid')];
}

/** @return array<string, mixed> the invoice's row, the columns staff and the issuer write */
function eiqRow(string $ulid): array
{
    $row = DB::table('einvoices')->where('ulid', $ulid)->first([
        'status', 'series', 'number', 'lookup_code', 'lookup_url', 'issued_by', 'corrected_by', 'corrected_from', 'buyer_snapshot',
        DB::raw('issued_at is not null as has_issued_at'), DB::raw('corrected_at is not null as corrected'),
    ]);

    return [
        'status' => $row->status, 'series' => $row->series, 'number' => $row->number === null ? null : (int) $row->number,
        'lookup_code' => $row->lookup_code, 'lookup_url' => $row->lookup_url, 'issued_by' => $row->issued_by === null ? null : (int) $row->issued_by,
        'issued_at' => (bool) $row->has_issued_at, 'corrected' => (bool) $row->corrected,
        'corrected_by' => $row->corrected_by === null ? null : (int) $row->corrected_by,
        'corrected_from' => $row->corrected_from === null ? null : json_decode($row->corrected_from, true),
        'buyer' => json_decode($row->buyer_snapshot, true),
    ];
}

/** The reason $run is refused with; null when it goes through. */
function eiqRefusal(Closure $run): ?string
{
    try {
        $run();
    } catch (InvoiceRefused $e) {
        return $e->reason;
    }

    return null;
}

/** @return list<array<string, mixed>> the meta of each Audit line $action, oldest first */
function eiqAudits(string $action): array
{
    return DB::table('audit_logs')->where('action', $action)->orderBy('id')->pluck('meta')->map(fn (mixed $m): array => json_decode((string) $m, true))->all();
}

/** @return list<int|null> the actor of each Audit line $action, oldest first */
function eiqActors(string $action): array
{
    return DB::table('audit_logs')->where('action', $action)->orderBy('id')->pluck('actor_id')->map(fn (mixed $id): ?int => $id === null ? null : (int) $id)->all();
}

/** Staff record invoice $ulid as issued on Bkav with series $series and number $number, just now (after its payment). */
function eiqRecord(User $staff, string $ulid, string $series = 'C26TAA', int|string $number = 101, ?string $code = null, ?string $url = null): void
{
    app(RecordInvoiceIssued::class)->handle($staff, $ulid, $series, $number, CarbonImmutable::now(), $code, $url);
}

/** Signs $member in on a session in which support staff act as them. */
function eiqSupportSession(User $member): void
{
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($member);
    app(SupportSession::class)->start(User::factory()->create(), $member, 1, 'Hỗ trợ kiểm tra hóa đơn', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
}

it('asks the issuer for the original once a payment is applied, and the sweep asks again for every original still requested', function (): void {
    $staff = eiqStaff();
    [$opened, $invoice] = eiqPaid($staff, 'FTEIQ1');

    expect($invoice)->toBeString()
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(array_map(fn (EInvoiceRequest $r): array => [$r->einvoiceUlid, $r->checkoutCode, $r->amountVnd], $this->issuer->requests()))
        ->toBe([[$invoice, $opened->code, $opened->amountVnd]])
        ->and(eiqRow($invoice)['status'])->toBe('requested');

    $this->artisan('billing:issue-invoices')->assertSuccessful();

    expect(array_map(fn (EInvoiceRequest $r): string => $r->einvoiceUlid, $this->issuer->requests()))->toBe([$invoice, $invoice])
        ->and(eiqRow($invoice)['status'])->toBe('requested')
        ->and(DB::table('audit_logs')->where('action', 'like', 'billing.invoice.%')->count())->toBe(0);
});

it('issues an invoice whose after-commit event was lost through the sweep, made out to the buyer it sent, and e-mails the customer', function (): void {
    Event::fake([CheckoutPaid::class]);
    Notification::fake();
    $staff = eiqStaff();
    [$opened, $invoice] = eiqPaid($staff, 'FTEIQ2');
    expect($this->issuer->requests())->toBe([]);

    $this->issuer->issueNext(new EInvoiceResult(EInvoiceStatus::Issued, 'BKAV-77', 'C26TAA', 42, 'ABC123', 'https://van.bkav.test/tra-cuu?ma=ABC123', CarbonImmutable::now()->subMinute()));
    // while the issuer answers, staff change the customer's details and put the waiting invoice's buyer right
    app()->instance(EInvoiceIssuer::class, new class($this->issuer) implements EInvoiceIssuer
    {
        public function __construct(private FakeEInvoiceIssuer $fake) {}

        public function provider(): string
        {
            return 'bkav';
        }

        public function issue(EInvoiceRequest $request): EInvoiceResult
        {
            $binh = ['buyer_kind' => 'person', 'buyer_name' => 'Trần Thị Bình', 'invoice_email' => 'binh@anvinh.test'];
            DB::table('billing_accounts')->where('tenant_id', 1)->update(['buyer_name' => $binh['buyer_name'], 'invoice_email' => $binh['invoice_email']]);
            DB::table('einvoices')->where('ulid', $request->einvoiceUlid)->update(['buyer_snapshot' => json_encode($binh, JSON_UNESCAPED_UNICODE)]);

            return $this->fake->issue($request);
        }
    });
    $this->artisan('billing:issue-invoices')->assertSuccessful();

    $an = ['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test'];
    expect($this->issuer->requests())->toHaveCount(1)
        ->and($this->issuer->requests()[0]->buyer->toSnapshot())->toEqual($an)
        ->and(eiqRow($invoice)['buyer'])->toEqual($an)
        ->and(DB::table('billing_accounts')->where('tenant_id', 1)->value('buyer_name'))->toBe('Trần Thị Bình');
    expect(eiqRow($invoice))->toMatchArray(['status' => 'issued', 'series' => 'C26TAA', 'number' => 42, 'lookup_code' => 'ABC123', 'issued_by' => null, 'issued_at' => true, 'corrected' => false])
        ->and(DB::table('einvoices')->where('ulid', $invoice)->value('provider_ref'))->toBe('BKAV-77')
        ->and(eiqAudits('billing.invoice.issued'))->toEqual([[
            'invoice' => $invoice, 'code' => $opened->code, 'series' => 'C26TAA', 'number' => 42, 'lookup_code' => 'ABC123',
            'lookup_url' => 'https://van.bkav.test/tra-cuu?ma=ABC123', 'by' => 'issuer', 'kind' => 'original',
        ]])
        ->and(eiqActors('billing.invoice.issued'))->toBe([null]);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 1);
    Notification::assertSentOnDemand(InvoiceIssued::class, function (InvoiceIssued $mail, array $channels, AnonymousNotifiable $to) use ($opened): bool {
        $text = implode(' ', $mail->toMail($to)->introLines);

        return $to->routes['mail'] === 'an@anvinh.test' && str_contains($text, $opened->code) && str_contains($text, 'C26TAA') && str_contains($text, '42');
    });

    // the sweep never asks for an invoice no longer requested
    $this->artisan('billing:issue-invoices')->assertSuccessful();
    expect($this->issuer->requests())->toHaveCount(1);
});

it('marks a failed answer failed with its error code in the Audit log, and staff ask again on the same row', function (): void {
    $staff = eiqStaff();
    $this->issuer->issueNext(new EInvoiceResult(EInvoiceStatus::Failed, errorCode: 'ERR_TAX_CODE'));
    [$opened, $invoice] = eiqPaid($staff, 'FTEIQ3');

    expect(eiqRow($invoice)['status'])->toBe('failed')
        ->and(eiqAudits('billing.invoice.failed'))->toEqual([['invoice' => $invoice, 'code' => $opened->code, 'error' => 'ERR_TAX_CODE']]);

    expect(app(RetryInvoice::class)->handle($staff, [$invoice, $invoice]))->toBe(1)
        ->and(eiqRow($invoice)['status'])->toBe('requested')
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(array_map(fn (EInvoiceRequest $r): string => $r->einvoiceUlid, $this->issuer->requests()))->toBe([$invoice, $invoice])
        ->and(eiqAudits('billing.invoice.retried'))->toEqual([['invoice' => $invoice, 'code' => $opened->code]])
        ->and(eiqActors('billing.invoice.retried'))->toBe([$staff->id]);
});

it('asks again for a batch whole or not at all: an invoice in it that is not failed refuses the batch', function (): void {
    $staff = eiqStaff();
    $this->issuer->issueNext(new EInvoiceResult(EInvoiceStatus::Failed, errorCode: 'ERR_1'));
    [, $failed] = eiqPaid($staff, 'FTEIQ4');
    [, $requested] = eiqPaid($staff, 'FTEIQ5', 'SITEB000000000000000000001');

    expect(eiqRefusal(fn () => app(RetryInvoice::class)->handle($staff, [$failed, $requested])))->toBe(InvoiceRefused::NOT_FAILED)
        ->and(eiqRefusal(fn () => app(RetryInvoice::class)->handle($staff, [$failed, '01JNOTANINVOICE00000000000'])))->toBe(InvoiceRefused::INVOICE_NOT_FOUND)
        ->and(eiqRow($failed)['status'])->toBe('failed')
        ->and(eiqRow($requested)['status'])->toBe('requested')
        ->and(eiqAudits('billing.invoice.retried'))->toBe([]);
});

it('never writes an issuer\'s answer over an invoice staff recorded while the issuer was answering', function (): void {
    Event::fake([CheckoutPaid::class]);
    Notification::fake();
    $staff = eiqStaff();
    [, $invoice] = eiqPaid($staff, 'FTEIQ6');
    app()->instance(EInvoiceIssuer::class, new class($staff) implements EInvoiceIssuer
    {
        public function __construct(private User $staff) {}

        public function provider(): string
        {
            return 'bkav';
        }

        public function issue(EInvoiceRequest $request): EInvoiceResult
        {
            eiqRecord($this->staff, $request->einvoiceUlid, 'C26TAA', 101);

            return new EInvoiceResult(EInvoiceStatus::Issued, null, 'C26TBB', 555, null, null, CarbonImmutable::now()->subMinute());
        }
    });

    IssueEInvoiceJob::dispatchSync($invoice);

    expect(eiqRow($invoice))->toMatchArray(['status' => 'issued', 'series' => 'C26TAA', 'number' => 101, 'issued_by' => $staff->id])
        ->and(eiqActors('billing.invoice.issued'))->toBe([$staff->id]);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 1);
});

it('records an invoice issued by hand in one spelling, with who did it, and e-mails the customer only after the commit', function (): void {
    $staff = eiqStaff();
    [$opened, $invoice] = eiqPaid($staff, 'FTEIQ7');
    $levels = [];
    Event::listen(MessageSending::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    eiqRecord($staff, $invoice, " c26\u{00A0}taa\u{200B} ", '00101', '  AB12CD ', ' https://van.bkav.test/tra-cuu?ma=AB12CD ');

    expect(eiqRow($invoice))->toMatchArray([
        'status' => 'issued', 'series' => 'C26TAA', 'number' => 101, 'lookup_code' => 'AB12CD', 'lookup_url' => 'https://van.bkav.test/tra-cuu?ma=AB12CD',
        'issued_by' => $staff->id, 'issued_at' => true, 'corrected' => false,
    ])
        ->and(eiqAudits('billing.invoice.issued'))->toHaveCount(1)
        ->and(eiqAudits('billing.invoice.issued')[0])->toMatchArray([
            'invoice' => $invoice, 'code' => $opened->code, 'series' => 'C26TAA', 'number' => 101, 'lookup_code' => 'AB12CD',
            'lookup_url' => 'https://van.bkav.test/tra-cuu?ma=AB12CD', 'by' => 'staff',
        ])
        ->and(eiqActors('billing.invoice.issued'))->toBe([$staff->id])
        ->and($levels)->toBe([0]);

    // a job asked late for an invoice no longer requested asks the issuer nothing
    IssueEInvoiceJob::dispatchSync($invoice);
    expect($this->issuer->requests())->toHaveCount(1);
});

it('refuses to type a number again on an issued invoice, a number already on another invoice, a time ahead and what is not a series, number, code or link', function (): void {
    Notification::fake();
    $staff = eiqStaff();
    [, $first] = eiqPaid($staff, 'FTEIQ8');
    [, $second] = eiqPaid($staff, 'FTEIQ9', 'SITEB000000000000000000001');
    eiqRecord($staff, $first, 'C26TAA', 101);
    $record = app(RecordInvoiceIssued::class);
    $ago = CarbonImmutable::now()->subMinute();

    expect(eiqRefusal(fn () => eiqRecord($staff, $first, 'C26TAA', 102)))->toBe(InvoiceRefused::ALREADY_ISSUED)
        ->and(eiqRefusal(fn () => eiqRecord($staff, $second, 'c26taa', '101')))->toBe(InvoiceRefused::NUMBER_TAKEN)
        ->and(eiqRefusal(fn () => $record->handle($staff, $second, 'C26TAA', 102, CarbonImmutable::now()->addMinutes(10))))->toBe(InvoiceRefused::ISSUED_IN_FUTURE)
        ->and(eiqRefusal(fn () => $record->handle($staff, $second, 'C26TAA', 102, CarbonImmutable::now()->subHours(7))))->toBe(InvoiceRefused::ISSUED_BEFORE_ORDER)
        ->and(eiqRefusal(fn () => $record->handle($staff, $second, 'C26TAA', 102, CarbonImmutable::now()->subDay())))->toBe(InvoiceRefused::ISSUED_BEFORE_ORDER)
        ->and(eiqRefusal(fn () => $record->handle($staff, $second, 'C26TẠA', 102, $ago)))->toBe(InvoiceRefused::SERIES_INVALID)
        ->and(eiqRefusal(fn () => $record->handle($staff, $second, 'C26TAA', '0', $ago)))->toBe(InvoiceRefused::NUMBER_INVALID)
        ->and(eiqRefusal(fn () => $record->handle($staff, $second, 'C26TAA', '100000000', $ago)))->toBe(InvoiceRefused::NUMBER_INVALID)
        ->and(eiqRefusal(fn () => $record->handle($staff, $second, 'C26TAA', '10-2', $ago)))->toBe(InvoiceRefused::NUMBER_INVALID)
        ->and(eiqRefusal(fn () => $record->handle($staff, $second, 'C26TAA', 102, $ago, 'AB 12')))->toBe(InvoiceRefused::LOOKUP_CODE_INVALID)
        ->and(eiqRefusal(fn () => $record->handle($staff, $second, 'C26TAA', 102, $ago, null, 'http://van.bkav.test/x')))->toBe(InvoiceRefused::LOOKUP_URL_INVALID)
        ->and(eiqRefusal(fn () => $record->handle($staff, '01JNOTANINVOICE00000000000', 'C26TAA', 102, $ago)))->toBe(InvoiceRefused::INVOICE_NOT_FOUND)
        ->and(eiqRow($first))->toMatchArray(['series' => 'C26TAA', 'number' => 101])
        ->and(eiqRow($second))->toMatchArray(['status' => 'requested', 'series' => null, 'number' => null])
        ->and(eiqAudits('billing.invoice.issued'))->toHaveCount(1);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 1);
    expect((new InvoiceRefused(InvoiceRefused::NUMBER_TAKEN))->text())->not->toBe('billing.invoice.refusal.number_taken')
        ->and((new InvoiceRefused(InvoiceRefused::ISSUED_BEFORE_ORDER))->text())->not->toBe('billing.invoice.refusal.issued_before_order');
});

it('takes an issue time from the minute the bank received the money, before staff confirmed it too, and refuses one before that minute, after the order opened too', function (): void {
    Notification::fake();
    $staff = eiqStaff();
    // two orders opened an hour before staff confirmed their payment (the opening time is frozen, so it is
    // planted with the checks switched off, privileged role only), the money received half an hour after the
    // opening: staff issued on Bkav once it was in, before confirming
    $paidHalfHourIn = function (string $ref, string $site) use ($staff): array {
        $opened = app(OpenCheckout::class)->plan($staff, $site, 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
        DB::connection('pgsql_admin')->transaction(function ($admin) use ($opened): void {
            $admin->statement('set local session_replication_role = replica');
            $admin->update("update billing_checkouts set created_at = created_at - interval '1 hour' where ulid = ?", [$opened->ulid]);
        });
        $minute = CarbonImmutable::parse((string) DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('created_at'))->startOfMinute();
        expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, $ref, $minute->addMinutes(30))->result)->toBe(ConfirmedPayment::APPLIED);
        $times = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first(['paid_at', 'applied_at']);

        return [DB::table('einvoices as e')->join('billing_checkouts as c', 'c.id', '=', 'e.checkout_id')->where('c.ulid', $opened->ulid)->value('e.ulid'),
            $minute, CarbonImmutable::parse((string) $times?->paid_at), CarbonImmutable::parse((string) $times?->applied_at)];
    };
    [$atMoney, $minute, $received] = $paidHalfHourIn('FTEIQ10', 'SITEA000000000000000000001');
    [$beforeConfirm, , , $confirmed] = $paidHalfHourIn('FTEIQ14', 'SITEB000000000000000000001');
    $between = $minute->addMinutes(45);
    $record = app(RecordInvoiceIssued::class);

    expect($received->equalTo($minute->addMinutes(30)))->toBeTrue()
        ->and($between->lessThan($confirmed))->toBeTrue()
        ->and(eiqRefusal(fn () => $record->handle($staff, $atMoney, 'C26TAA', 103, $received->subSecond())))->toBe(InvoiceRefused::ISSUED_BEFORE_ORDER)
        ->and(eiqRefusal(fn () => $record->handle($staff, $atMoney, 'C26TAA', 103, $minute->addMinutes(10))))->toBe(InvoiceRefused::ISSUED_BEFORE_ORDER)
        ->and(eiqRefusal(fn () => $record->handle($staff, $atMoney, 'C26TAA', 103, $minute->subDay())))->toBe(InvoiceRefused::ISSUED_BEFORE_ORDER)
        ->and(eiqRow($atMoney))->toMatchArray(['status' => 'requested', 'number' => null, 'issued_at' => false])
        ->and(eiqAudits('billing.invoice.issued'))->toBe([])
        ->and(eiqRefusal(fn () => $record->handle($staff, $atMoney, 'C26TAA', 103, $received)))->toBeNull()
        ->and(eiqRow($atMoney))->toMatchArray(['status' => 'issued', 'number' => 103])
        ->and(CarbonImmutable::parse((string) DB::table('einvoices')->where('ulid', $atMoney)->value('issued_at'))->equalTo($received))->toBeTrue()
        ->and(eiqRefusal(fn () => $record->handle($staff, $beforeConfirm, 'C26TAA', 104, $between)))->toBeNull()
        ->and(eiqRow($beforeConfirm))->toMatchArray(['status' => 'issued', 'number' => 104])
        ->and(CarbonImmutable::parse((string) DB::table('einvoices')->where('ulid', $beforeConfirm)->value('issued_at'))->equalTo($between))->toBeTrue();
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 2);
});

it('sweeps page after page, asking for each requested invoice exactly once, oldest first', function (): void {
    DB::connection('pgsql_admin')->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 1, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $staff = eiqStaff();
    $invoices = [eiqPaid($staff, 'FTEIQ11')[1], eiqPaid($staff, 'FTEIQ12', 'SITEB000000000000000000001')[1], eiqPaid($staff, 'FTEIQ13', 'SITEC000000000000000000001')[1]];
    expect(array_unique($invoices))->toHaveCount(3);
    Queue::fake();
    $asked = fn (): array => Queue::pushed(IssueEInvoiceJob::class)->map(fn (IssueEInvoiceJob $job): string => $job->einvoiceUlid)->values()->all();
    // the pages read: each one is one select on einvoices
    $pages = 0;
    DB::listen(function (QueryExecuted $query) use (&$pages): void {
        if (preg_match('/^\s*select\b.*\bfrom einvoices\b/is', $query->sql) === 1) {
            $pages++;
        }
    });

    // three invoices in pages of two: a full page, then a short one
    $this->artisan('billing:issue-invoices', ['--page' => 2])->expectsOutput('Asked the issuer for 3 requested invoice(s).')->assertSuccessful();
    expect($asked())->toBe($invoices)
        ->and($pages)->toBe(2);

    // three in pages of three: a full page, then an empty one
    $pages = 0;
    $this->artisan('billing:issue-invoices', ['--page' => 3])->assertSuccessful();
    expect($asked())->toBe([...$invoices, ...$invoices])
        ->and($pages)->toBe(2);

    $this->artisan('billing:issue-invoices', ['--page' => 0])->assertFailed();
    expect($asked())->toHaveCount(6);
});

it('asks a by-hand issuer once after the payment, and the sweep asks it nothing again', function (): void {
    app()->instance(EInvoiceIssuer::class, new ManualBkavIssuer);
    Queue::fake();
    $staff = eiqStaff();
    [, $invoice] = eiqPaid($staff, 'FTEIQ17');

    Queue::assertPushedTimes(IssueEInvoiceJob::class, 1);
    Queue::assertPushed(IssueEInvoiceJob::class, fn (IssueEInvoiceJob $job): bool => $job->einvoiceUlid === $invoice);

    $this->artisan('billing:issue-invoices')->expectsOutput('The e-invoice issuer is staff issuing by hand: nothing to ask again.')->assertSuccessful();
    Queue::assertPushedTimes(IssueEInvoiceJob::class, 1);
    expect(eiqRow($invoice)['status'])->toBe('requested');
});

it('fills in a lookup code and link left out once each, which is no correction', function (): void {
    Notification::fake();
    $staff = eiqStaff();
    [$opened, $invoice] = eiqPaid($staff, 'FTEIQ10');
    $fill = app(FillInvoiceLookup::class);

    expect(eiqRefusal(fn () => $fill->handle($staff, $invoice, 'AB12', null)))->toBe(InvoiceRefused::NOT_ISSUED);
    eiqRecord($staff, $invoice);

    expect(eiqRefusal(fn () => $fill->handle($staff, $invoice, '  ', null)))->toBe(InvoiceRefused::NOTHING_TO_FILL);
    $fill->handle($staff, $invoice, ' AB12 ', null);
    $fill->handle($staff, $invoice, null, 'https://van.bkav.test/tra-cuu?ma=AB12');

    expect(eiqRefusal(fn () => $fill->handle($staff, $invoice, 'CD34', null)))->toBe(InvoiceRefused::LOOKUP_GIVEN)
        ->and(eiqRefusal(fn () => $fill->handle($staff, $invoice, null, 'https://van.bkav.test/khac')))->toBe(InvoiceRefused::LOOKUP_GIVEN)
        ->and(eiqRow($invoice))->toMatchArray(['lookup_code' => 'AB12', 'lookup_url' => 'https://van.bkav.test/tra-cuu?ma=AB12', 'corrected' => false, 'corrected_by' => null])
        ->and(eiqAudits('billing.invoice.lookup_filled'))->toEqual([
            ['invoice' => $invoice, 'code' => $opened->code, 'lookup_code' => 'AB12', 'lookup_url' => null],
            ['invoice' => $invoice, 'code' => $opened->code, 'lookup_code' => null, 'lookup_url' => 'https://van.bkav.test/tra-cuu?ma=AB12'],
        ])
        ->and(eiqActors('billing.invoice.lookup_filled'))->toBe([$staff->id, $staff->id]);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 3);

    // the one correction is still there to use
    app(CorrectIssuedInvoice::class)->handle($staff, $invoice, 'C26TAA', 102);
    expect(eiqRow($invoice))->toMatchArray(['number' => 102, 'corrected' => true]);
});

it('corrects what staff typed for an issued invoice once, keeping the values it replaced and who corrected them', function (): void {
    Notification::fake();
    $staff = eiqStaff();
    [$opened, $invoice] = eiqPaid($staff, 'FTEIQ11');
    $correct = app(CorrectIssuedInvoice::class);

    expect(eiqRefusal(fn () => $correct->handle($staff, $invoice, 'C26TAA', 102)))->toBe(InvoiceRefused::NOT_ISSUED);
    eiqRecord($staff, $invoice, 'C26TAA', 101, 'AB12');
    expect(eiqRefusal(fn () => $correct->handle($staff, $invoice, ' c26taa ', '0101', 'AB12')))->toBe(InvoiceRefused::NOTHING_TO_CORRECT);

    $correct->handle($staff, $invoice, 'C26TAA', 110, 'AB21');

    $row = eiqRow($invoice);
    expect($row)->toMatchArray(['status' => 'issued', 'series' => 'C26TAA', 'number' => 110, 'lookup_code' => 'AB21', 'lookup_url' => null, 'corrected' => true, 'corrected_by' => $staff->id])
        ->and($row['corrected_from'])->toMatchArray(['series' => 'C26TAA', 'number' => 101, 'lookup_code' => 'AB12'])
        ->and(eiqAudits('billing.invoice.corrected'))->toEqual([[
            'invoice' => $invoice, 'code' => $opened->code,
            'from' => ['series' => 'C26TAA', 'number' => 101, 'lookup_code' => 'AB12', 'lookup_url' => null],
            'to' => ['series' => 'C26TAA', 'number' => 110, 'lookup_code' => 'AB21', 'lookup_url' => null],
        ]])
        ->and(eiqActors('billing.invoice.corrected'))->toBe([$staff->id])
        ->and(eiqRefusal(fn () => $correct->handle($staff, $invoice, 'C26TAA', 111)))->toBe(InvoiceRefused::ALREADY_CORRECTED)
        ->and(eiqRow($invoice)['number'])->toBe(110);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 2);
    Notification::assertSentOnDemand(InvoiceIssued::class, fn (InvoiceIssued $mail, array $channels, AnonymousNotifiable $to): bool => $mail->corrected
        && [$mail->code, $mail->series, $mail->number, $mail->lookupCode] === [$opened->code, 'C26TAA', 110, 'AB21'] && $to->routes['mail'] === 'an@anvinh.test');
});

it('puts the buyer right on an invoice not issued yet, the Audit naming the fields and not their values, and freezes it once issued', function (): void {
    Event::fake([CheckoutPaid::class]);
    Notification::fake();
    $staff = eiqStaff();
    [$opened, $invoice] = eiqPaid($staff, 'FTEIQ12');
    $fix = app(CorrectInvoiceBuyer::class);
    $company = ['buyer_kind' => 'company', 'buyer_name' => '  Công ty TNHH An Vinh ', 'tax_code' => '0312345678', 'address' => 'Số 1 Lê Lợi, TP HCM', 'invoice_email' => 'ketoan@anvinh.test'];

    expect(fn () => $fix->handle($staff, $invoice, [...$company, 'tax_code' => null]))->toThrow(ValidationException::class)
        ->and($fix->handle($staff, $invoice, $company))->toBe(['buyer_kind', 'buyer_name', 'tax_code', 'address', 'invoice_email'])
        ->and(eiqRow($invoice)['buyer'])->toEqual([
            'buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0312345678', 'address' => 'Số 1 Lê Lợi, TP HCM', 'invoice_email' => 'ketoan@anvinh.test',
        ])
        ->and($fix->handle($staff, $invoice, $company))->toBe([])
        ->and(eiqAudits('billing.invoice.buyer_corrected'))->toEqual([[
            'invoice' => $invoice, 'code' => $opened->code, 'fields' => ['buyer_kind', 'buyer_name', 'tax_code', 'address', 'invoice_email'],
        ]])
        ->and(DB::table('billing_accounts')->value('buyer_name'))->toBe('Nguyễn Văn An');

    // the issuer, not asked yet, is asked for the buyer as corrected, and the e-mail goes to the corrected address
    $this->issuer->issueNext(new EInvoiceResult(EInvoiceStatus::Issued, null, 'C26TAA', 7, null, null, CarbonImmutable::now()->subMinute()));
    $this->artisan('billing:issue-invoices')->assertSuccessful();
    expect(array_slice($this->issuer->requests(), -1)[0]->buyer->buyerName)->toBe('Công ty TNHH An Vinh')
        ->and(eiqRow($invoice)['status'])->toBe('issued')
        ->and(eiqRefusal(fn () => $fix->handle($staff, $invoice, [...$company, 'buyer_name' => 'Công ty khác'])))->toBe(InvoiceRefused::BUYER_FROZEN)
        ->and(eiqRow($invoice)['buyer']['buyer_name'])->toBe('Công ty TNHH An Vinh');
    Notification::assertSentOnDemand(InvoiceIssued::class, fn (InvoiceIssued $mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'ketoan@anvinh.test');
});

it('changes and records nothing for a caller shown another buyer than the invoice has now, and asks nothing of a caller that names none', function (): void {
    Event::fake([CheckoutPaid::class]);
    Notification::fake();
    $staff = eiqStaff();
    [, $invoice] = eiqPaid($staff, 'FTEIQ14');
    // from here on: the payment sent its own e-mail
    Notification::fake();
    $fix = app(CorrectInvoiceBuyer::class);
    $record = fn (?string $seen) => app(RecordInvoiceIssued::class)->handle($staff, $invoice, 'C26TAA', 101, CarbonImmutable::now(), seen: $seen);
    $binh = ['buyer_kind' => 'person', 'buyer_name' => 'Trần Thị Bình', 'invoice_email' => 'binh@anvinh.test'];
    $chi = ['buyer_name' => 'Lê Thị Chi'] + $binh;
    $first = InvoiceSeen::buyer(eiqRow($invoice)['buyer']);

    expect($fix->handle($staff, $invoice, $binh, $first))->toBe(['buyer_name', 'invoice_email'])
        ->and(eiqRefusal(fn () => $fix->handle($staff, $invoice, $chi, $first)))->toBe(InvoiceRefused::CHANGED)
        ->and(eiqRefusal(fn () => $fix->handle($staff, $invoice, $chi, '')))->toBe(InvoiceRefused::CHANGED)
        ->and(eiqRefusal(fn () => $record($first)))->toBe(InvoiceRefused::CHANGED)
        ->and(eiqRow($invoice))->toMatchArray(['status' => 'requested', 'number' => null, 'buyer' => $binh])
        ->and(eiqAudits('billing.invoice.buyer_corrected'))->toHaveCount(1)
        ->and(eiqAudits('billing.invoice.issued'))->toBe([])
        ->and($fix->handle($staff, $invoice, $chi))->toBe(['buyer_name']);
    Notification::assertNothingSent();

    $record(InvoiceSeen::buyer($chi));
    // once issued, that is the reason, whatever the caller was shown
    expect(eiqRow($invoice))->toMatchArray(['status' => 'issued', 'number' => 101])
        ->and(eiqRefusal(fn () => $record($first)))->toBe(InvoiceRefused::ALREADY_ISSUED)
        ->and(eiqRefusal(fn () => $fix->handle($staff, $invoice, $binh, $first)))->toBe(InvoiceRefused::BUYER_FROZEN)
        // the values count, not the order they are kept in, nor a tax code left out or empty
        ->and(InvoiceSeen::buyer(array_reverse($chi)))->toBe(InvoiceSeen::buyer($chi))
        ->and(InvoiceSeen::buyer($chi + ['tax_code' => null]))->toBe(InvoiceSeen::buyer($chi))
        ->and(InvoiceSeen::buyer($chi + ['tax_code' => '0312345678']))->not->toBe(InvoiceSeen::buyer($chi))
        ->and((new InvoiceRefused(InvoiceRefused::CHANGED))->text())->not->toBe('billing.invoice.refusal.changed');
});

it('corrects and fills in nothing for a caller shown other details than the invoice has now, the one correction unused', function (): void {
    Notification::fake();
    $staff = eiqStaff();
    [, $invoice] = eiqPaid($staff, 'FTEIQ15');
    eiqRecord($staff, $invoice, 'C26TAA', 101);
    $correct = app(CorrectIssuedInvoice::class);
    $fill = app(FillInvoiceLookup::class);
    $link = 'https://van.bkav.test/tra-cuu?ma=AB12';
    $first = InvoiceSeen::details('C26TAA', 101, null, null, false);

    $fill->handle($staff, $invoice, 'AB12', null, $first);
    expect(eiqRefusal(fn () => $correct->handle($staff, $invoice, 'C26TAA', 101, 'CD34', null, $first)))->toBe(InvoiceRefused::CHANGED)
        ->and(eiqRefusal(fn () => $correct->handle($staff, $invoice, 'C26TAA', 102, null, null, $first)))->toBe(InvoiceRefused::CHANGED)
        ->and(eiqRefusal(fn () => $fill->handle($staff, $invoice, null, $link, $first)))->toBe(InvoiceRefused::CHANGED)
        ->and(eiqRefusal(fn () => $fill->handle($staff, $invoice, 'CD34', null, $first)))->toBe(InvoiceRefused::CHANGED)
        ->and(eiqRow($invoice))->toMatchArray(['number' => 101, 'lookup_code' => 'AB12', 'lookup_url' => null, 'corrected' => false])
        ->and(eiqAudits('billing.invoice.corrected'))->toBe([])
        ->and(eiqAudits('billing.invoice.lookup_filled'))->toHaveCount(1);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 2);

    $second = InvoiceSeen::details('C26TAA', 101, 'AB12', null, false);
    $correct->handle($staff, $invoice, 'C26TAA', 102, null, null, $second);
    // once corrected, that is the reason, whatever the caller was shown; a link left out is still filled in
    expect(eiqRow($invoice))->toMatchArray(['number' => 102, 'lookup_code' => 'AB12', 'corrected' => true])
        ->and(eiqRefusal(fn () => $correct->handle($staff, $invoice, 'C26TAA', 103, null, null, $second)))->toBe(InvoiceRefused::ALREADY_CORRECTED)
        ->and(eiqRefusal(fn () => $fill->handle($staff, $invoice, null, $link, $second)))->toBe(InvoiceRefused::CHANGED);
    $fill->handle($staff, $invoice, null, $link);
    expect(eiqRow($invoice)['lookup_url'])->toBe($link);
});

it('requests the one original of a paid order once its customer\'s invoice details can be read, resolving the item waiting for staff in the same click', function (): void {
    $staff = eiqStaff();
    DB::connection('pgsql_admin')->table('billing_accounts')->update(['buyer_name' => "\u{0001}"]);
    [$opened, $none] = eiqPaid($staff, 'FTEIQ13');
    $request = app(RequestOriginalAfterAccountFix::class);
    $item = DB::table('billing_attention_items')->where('kind', 'buyer_details')->sole();

    expect($none)->toBeNull()
        ->and(eiqRefusal(fn () => $request->handle($staff, $opened->ulid)))->toBe(InvoiceRefused::ACCOUNT_UNREADABLE)
        ->and(DB::table('einvoices')->count())->toBe(0)
        ->and(DB::table('billing_attention_items')->where('id', $item->id)->value('resolution'))->toBeNull();

    DB::connection('pgsql_admin')->table('billing_accounts')->update(['buyer_name' => 'Nguyễn Văn Bình']);
    $invoice = $request->handle($staff, $opened->ulid);

    $resolved = DB::table('billing_attention_items')->where('id', $item->id)->first(['resolution', 'resolved_by', 'resolved_at']);
    expect(DB::table('einvoices')->where('kind', 'original')->pluck('ulid')->all())->toBe([$invoice])
        ->and(eiqRow($invoice))->toMatchArray(['status' => 'requested', 'buyer' => ['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn Bình', 'invoice_email' => 'an@anvinh.test']])
        ->and([$resolved->resolution, (int) $resolved->resolved_by, $resolved->resolved_at !== null])->toBe(['fixed', $staff->id, true])
        ->and(eiqAudits('billing.invoice.requested'))->toEqual([['invoice' => $invoice, 'code' => $opened->code, 'after' => 'account_fixed']])
        ->and(eiqAudits('billing.attention_item.resolved'))->toEqual([['item' => $item->ulid, 'code' => $opened->code, 'resolution' => 'fixed', 'note' => null]])
        ->and(eiqActors('billing.invoice.requested'))->toBe([$staff->id])
        ->and(array_map(fn (EInvoiceRequest $r): string => $r->einvoiceUlid, $this->issuer->requests()))->toBe([$invoice])
        ->and(eiqRefusal(fn () => $request->handle($staff, $opened->ulid)))->toBe(InvoiceRefused::NOTHING_WAITING)
        ->and(DB::table('einvoices')->count())->toBe(1);
});

/** Invoice $ulid was requested at $at (frozen by its guard, so it is planted with the checks switched off, privileged role only). */
function eiqRequestedAt(string $ulid, CarbonImmutable $at): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($ulid, $at): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('einvoices')->where('ulid', $ulid)->update(['created_at' => $at]);
    });
}

it('reads the staff queue oldest first over both statuses, a page at a time by a cursor that names no bigint id', function (): void {
    DB::connection('pgsql_admin')->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 1, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $staff = eiqStaff();
    [$firstOrder, $first] = eiqPaid($staff, 'FTEIQ14');
    $this->issuer->issueNext(new EInvoiceResult(EInvoiceStatus::Failed, errorCode: 'ERR_1'));
    [$failedOrder, $failed] = eiqPaid($staff, 'FTEIQ15', 'SITEB000000000000000000001');
    [, $last] = eiqPaid($staff, 'FTEIQ16', 'SITEC000000000000000000001');
    $queue = app(InvoiceQueue::class);
    $walk = function () use ($queue, $staff): array {
        $seen = [];
        $after = null;
        do {
            $page = $queue->page($staff, $after, 1);
            $seen = [...$seen, ...array_column($page['rows'], 'invoice')];
            $after = $page['next'];
        } while ($after !== null && count($seen) < 10);

        return $seen;
    };

    $one = $queue->page($staff, null, 1);
    $two = $queue->page($staff, $one['next'], 1);
    expect($one['rows'][0])->toMatchArray(['invoice' => $first, 'kind' => 'original', 'status' => 'requested', 'code' => $firstOrder->code, 'amount_vnd' => $firstOrder->amountVnd, 'buyer_name' => 'Nguyễn Văn An', 'of' => null, 'waiting' => null])
        ->and($one['next'])->toBe($first)
        ->and($two['rows'][0])->toMatchArray(['invoice' => $failed, 'status' => 'failed', 'code' => $failedOrder->code])
        ->and($walk())->toBe([$first, $failed, $last])
        ->and(array_column($queue->page($staff)['rows'], 'invoice'))->toBe([$first, $failed, $last])
        ->and($queue->page($staff)['next'])->toBeNull()
        ->and($queue->count($staff))->toBe(3);

    // requested at the same moment: in the order they were made, none twice and none left out
    $moment = CarbonImmutable::now()->subDay();
    foreach ([$first, $failed, $last] as $ulid) {
        eiqRequestedAt($ulid, $moment);
    }
    expect($walk())->toBe([$first, $failed, $last]);
    eiqRequestedAt($failed, $moment->subSecond());
    expect($walk())->toBe([$failed, $first, $last]);

    eiqRecord($staff, $first);
    expect($walk())->toBe([$failed, $last])
        ->and($queue->count($staff))->toBe(2)
        // still read by its ulid once it left the queue, and where the cursor stood on it the page goes on
        ->and($queue->invoice($staff, $first))->toMatchArray(['invoice' => $first, 'status' => 'issued'])
        ->and(array_column($queue->page($staff, $first)['rows'], 'invoice'))->toBe([$last])
        ->and($queue->invoice($staff, '01JNOTANINVOICE00000000000'))->toBeNull()
        ->and($queue->invoice($staff, "x' or 1=1"))->toBeNull()
        ->and(fn () => $queue->page($staff, 'requested:'.$last))->toThrow(InvalidArgumentException::class);
});

it('refuses anyone without the right to manage billing, and anyone in a support session, changing nothing', function (): void {
    $staff = eiqStaff();
    [$opened, $invoice] = eiqPaid($staff, 'FTEIQ16');
    $member = User::factory()->create();
    $ago = CarbonImmutable::now()->subMinute();
    $writes = [
        fn (User $u) => app(RecordInvoiceIssued::class)->handle($u, $invoice, 'C26TAA', 101, $ago),
        fn (User $u) => app(FillInvoiceLookup::class)->handle($u, $invoice, 'AB12', null),
        fn (User $u) => app(CorrectIssuedInvoice::class)->handle($u, $invoice, 'C26TAA', 102),
        fn (User $u) => app(RetryInvoice::class)->handle($u, [$invoice]),
        fn (User $u) => app(CorrectInvoiceBuyer::class)->handle($u, $invoice, ['buyer_kind' => 'person', 'buyer_name' => 'Khác', 'invoice_email' => 'khac@anvinh.test']),
        fn (User $u) => app(RequestOriginalAfterAccountFix::class)->handle($u, $opened->ulid),
    ];

    foreach ($writes as $write) {
        expect(fn () => $write($member))->toThrow(AuthorizationException::class);
    }
    expect(fn () => app(InvoiceQueue::class)->page($member))->toThrow(AuthorizationException::class)
        ->and(fn () => app(InvoiceQueue::class)->invoice($member, $invoice))->toThrow(AuthorizationException::class)
        ->and(fn () => app(InvoiceQueue::class)->count($member))->toThrow(AuthorizationException::class);

    eiqSupportSession($staff);
    foreach ($writes as $write) {
        expect(fn () => $write($staff))->toThrow(AuthorizationException::class, __('admin.support.locked'));
    }

    expect(eiqRow($invoice))->toMatchArray(['status' => 'requested', 'series' => null, 'buyer' => ['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test']])
        ->and(DB::table('audit_logs')->where('action', 'like', 'billing.invoice.%')->count())->toBe(0);
});
