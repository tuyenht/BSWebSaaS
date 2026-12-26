<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Payments\Index;
use App\Modules\Admin\Livewire\Platform\Payments\Invoices;
use App\Modules\Billing\Actions\CorrectInvoiceBuyer;
use App\Modules\Billing\Actions\CorrectIssuedInvoice;
use App\Modules\Billing\Actions\FillInvoiceLookup;
use App\Modules\Billing\Actions\RecordInvoiceIssued;
use App\Modules\Billing\Actions\RequestAdjustment;
use App\Modules\Billing\Actions\RequestReplacement;
use App\Modules\Billing\Actions\WithdrawInvoiceRequest;
use App\Modules\Billing\Jobs\IssueEInvoiceJob;
use App\Modules\Billing\Notifications\InvoiceIssued;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The tab «Hóa đơn» of «Xác nhận tiền đã về»: which invoices wait and in what order, what each row says and offers,
 * and that recording, asking again and withdrawing do it once, each refusal standing where the screen shows it.
 * By the real clock, the database's: an issue time is held against it.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    app()->setLocale('vi');
    Notification::fake();
    Queue::fake([IssueEInvoiceJob::class]);
    pivReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
});

afterEach(function (): void {
    pivReset();
});

function pivReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history, billing_items, audit_logs restart identity cascade');
}

function pivStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** An order of services of customer 1 (100.000 ₫ and 10.000 ₫ of tax), opened and paid $minutes ago; its id. */
function pivOrder(string $code, int $minutes = 60): int
{
    $id = DB::transaction(function () use ($code): int {
        $item = (int) DB::table('billing_items')->insertGetId(['code' => 'piv.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000, 'net_vnd' => 100_000,
            'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
    DB::update("update billing_checkouts set status = 'paid', gateway_ref = ?, received_vnd = amount_vnd, paid_at = now(), applied_at = now() where id = ?", ['FT'.$code, $id]);
    // the opening and the money received are frozen: planted back with the checks switched off, privileged role only
    pivPlant(fn ($admin) => $admin->update('update billing_checkouts set created_at = created_at - make_interval(mins => ?), paid_at = paid_at - make_interval(mins => ?) where id = ?', [$minutes, $minutes, $id]));

    return $id;
}

function pivPlant(Closure $write): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($write): void {
        $admin->statement('set local session_replication_role = replica');
        $write($admin);
    });
}

/**
 * An invoice of order $order requested $minutes ago, then moved to $status (requested or failed); its ulid.
 *
 * @param  array<string, mixed>  $more  kind, replaces_id, adjust_net_vnd, adjust_vat_vnd
 */
function pivInvoice(int $order, int $minutes = 0, string $status = 'requested', array $more = [], string $buyer = 'Công ty TNHH An Vinh', string $email = 'ketoan@anvinh.test'): string
{
    $ulid = (string) Str::ulid();
    DB::table('einvoices')->insert($more + [
        'ulid' => $ulid, 'checkout_id' => $order, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested', 'created_at' => now()->subMinutes($minutes),
        'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => $buyer, 'invoice_email' => $email], JSON_UNESCAPED_UNICODE),
    ]);
    if ($status !== 'requested') {
        DB::table('einvoices')->where('ulid', $ulid)->update(['status' => $status]);
    }

    return $ulid;
}

/** The original of order $order, recorded as issued half an hour ago as number $number; its id. */
function pivIssued(User $staff, int $order, int $number = 1234): int
{
    $ulid = pivInvoice($order, 40);
    app(RecordInvoiceIssued::class)->handle($staff, $ulid, '1C26TBS', $number, CarbonImmutable::now()->subMinutes(30));

    return (int) DB::table('einvoices')->where('ulid', $ulid)->value('id');
}

/** An adjustment of $net and $vat asked $minutes ago for the invoice $of; its ulid. */
function pivAdjustment(int $order, int $of, int $net, int $vat, int $minutes): string
{
    return pivInvoice($order, $minutes, more: ['kind' => 'adjustment', 'replaces_id' => $of, 'adjust_net_vnd' => $net, 'adjust_vat_vnd' => $vat]);
}

function pivNow(int $minutes = 0): string
{
    return CarbonImmutable::now(Index::ZONE)->addMinutes($minutes)->format('Y-m-d\TH:i');
}

/** «Nhập số hóa đơn» open for $ulid with every field filled. */
function pivTyped(User $staff, string $ulid, string $series = '1C26TBS', string $number = '00001301', ?string $at = null, string $code = '', string $url = ''): Testable
{
    return Livewire::actingAs($staff)->test(Invoices::class)->call('openIssue', $ulid)->assertSet('issuing', true)
        ->set('series', $series)->set('number', $number)->set('issuedAt', $at ?? pivNow())->set('lookupCode', $code)->set('lookupUrl', $url);
}

/** @return list<string> the ulids of the rows drawn, in order */
function pivRows(Testable $page): array
{
    preg_match_all('/wire:key="inv-row-([0-9A-Z]{26})"/', (string) $page->html(), $m);

    return $m[1];
}

function pivStatus(string $ulid): string
{
    return (string) DB::table('einvoices')->where('ulid', $ulid)->value('status');
}

it('is the fifth tab, with how many invoices wait, and counts again once one left the list', function (): void {
    $staff = pivStaff();
    $first = pivInvoice(pivOrder('K7M2QX9P'));
    pivInvoice(pivOrder('H4TR8WNA'), status: 'failed');
    $host = (string) config('tenancy.platform_host');
    $html = (string) $this->actingAs($staff)->get("http://{$host}/payments?tab=invoices")->assertOk()
        ->assertSee(['Hóa đơn chờ xuất', 'K7M2QX9P', 'H4TR8WNA'])->assertDontSee(__('admin.payments.search_label'))->getContent();
    preg_match_all('/id="pay-tab-([a-z]+)"/', $html, $tabs);
    expect($tabs[1])->toBe(['waiting', 'review', 'paid', 'closed', 'invoices'])
        ->and($html)->toMatch('/id="pay-tab-invoices"[^>]*aria-selected="true"/')
        ->toContain("openIssue('{$first}')")->not->toContain("openIssue('".DB::table('einvoices')->where('ulid', $first)->value('id')."')");

    $desk = Livewire::actingAs($staff)->test(Index::class)->call('setTab', Index::INVOICES)->assertViewHas('counts', fn (array $c): bool => $c['invoices'] === 2);
    pivTyped($staff, $first)->call('record')->assertDispatched(Invoices::CHANGED);
    $desk->dispatch(Invoices::CHANGED)->assertViewHas('counts', fn (array $c): bool => $c['invoices'] === 1)->assertSet('tab', Index::INVOICES);
});

it('counts up to one more than it shows, and stops there', function (): void {
    $order = pivOrder('K7M2QX9P');
    $of = pivInvoice($order);
    pivPlant(fn ($admin) => $admin->statement(<<<'SQL'
        insert into einvoices (ulid, checkout_id, kind, provider, status, buyer_snapshot, replaces_id, adjust_net_vnd, adjust_vat_vnd)
        select '01JFX' || lpad(n::text, 21, '0'), checkout_id, 'adjustment', provider, 'requested', buyer_snapshot, id, 0, 0
        from einvoices, generate_series(1, ?) n where ulid = ?
        SQL, [PaymentDesk::COUNT_MAX + 5, $of]));
    Livewire::actingAs(pivStaff())->test(Index::class)->assertSee(PaymentDesk::COUNT_MAX.'+');
});

it('lists every requested invoice and the failed originals, the longest waiting first, and no withdrawn one', function (): void {
    $staff = pivStaff();
    $issued = pivOrder('C8VJ4MRT');
    $of = pivIssued($staff, $issued);
    $adjustment = pivAdjustment($issued, $of, 100_000, 10_000, 20);
    app(WithdrawInvoiceRequest::class)->handle($staff, pivAdjustment($issued, $of, -50_000, -5_000, 19), 'Nhập nhầm');
    $failed = pivInvoice(pivOrder('H4TR8WNA'), 25, 'failed');
    $new = pivInvoice(pivOrder('K7M2QX9P'), 5);
    $old = pivInvoice(pivOrder('P9ZD3KEV'), 30);

    expect(pivRows(Livewire::actingAs($staff)->test(Invoices::class)))->toBe([$old, $failed, $adjustment, $new]);
});

it('loads twenty more, invoices requested at the same moment included, on as many queries as a short list', function (): void {
    $staff = pivStaff();
    $all = [pivInvoice(pivOrder('PAGE0000'), 60)];
    Livewire::actingAs($staff)->test(Invoices::class);
    $short = countQueries(fn () => Livewire::actingAs($staff)->test(Invoices::class));
    $moment = now()->subMinutes(10)->startOfSecond();
    foreach (range(1, 21) as $i) {
        $all[] = $ulid = pivInvoice(pivOrder('PAGE'.str_pad((string) $i, 4, '0', STR_PAD_LEFT)), status: $i % 2 === 0 ? 'failed' : 'requested');
        pivPlant(fn ($admin) => $admin->table('einvoices')->where('ulid', $ulid)->update(['created_at' => $moment]));
    }
    expect(countQueries(fn () => Livewire::actingAs($staff)->test(Invoices::class)))->toBeLessThanOrEqual($short);

    $page = Livewire::actingAs($staff)->test(Invoices::class)->assertSee(__('admin.payments.inv_scroll_more'));
    expect(pivRows($page))->toBe(array_slice($all, 0, 20));
    $page->call('loadMore')->assertDontSee(__('admin.payments.inv_scroll_more'));
    expect(pivRows($page))->toBe($all);
});

it('says what each invoice is for, its amount with its sign, and how long it has waited', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT', 60 * 24 * 4);
    $of = pivIssued($staff, $order);
    pivAdjustment($order, $of, 100_000, 10_000, 60 * 24 * 2 + 70);
    pivAdjustment($order, $of, -100_000, -10_000, 60 * 3 + 5);
    pivAdjustment($order, $of, 0, 0, 12);
    $replaced = pivOrder('M3XF7Q2B');
    pivInvoice($replaced, 3, more: ['kind' => 'replacement', 'replaces_id' => pivIssued($staff, $replaced, 1235)]);

    $since = fn (int $minutes): string => CarbonImmutable::now(Index::ZONE)->subMinutes($minutes)->format('d/m H:i');
    $rows = Livewire::actingAs($staff)->test(Invoices::class)->viewData('rows');
    $said = array_map(fn (array $r): array => [$r['kind'], $r['change'], $r['amount'], Str::before($r['waited'], ' · '), $r['buyer']], $rows);
    expect($said)->toBe([
        ['Hóa đơn điều chỉnh cho 00001234', 'tăng 100.000 ₫ · thuế 10.000 ₫', '110.000 ₫', '2 ngày', 'Công ty TNHH An Vinh'],
        ['Hóa đơn điều chỉnh cho 00001234', 'giảm 100.000 ₫ · thuế 10.000 ₫', '−110.000 ₫', '3 giờ', 'Công ty TNHH An Vinh'],
        ['Hóa đơn điều chỉnh cho 00001234', 'chỉ sửa thông tin, không đổi số tiền', '0 ₫', '12 phút', 'Công ty TNHH An Vinh'],
        ['Hóa đơn thay thế cho 00001235', '', '110.000 ₫', '3 phút', 'Công ty TNHH An Vinh'],
    ])->and([$rows[0]['waited']])->each->toBeIn(['2 ngày · từ '.$since(60 * 24 * 2 + 70), '2 ngày · từ '.$since(60 * 24 * 2 + 71)]);
});

it('says why an adjustment waits, offers no number for it, and lets it be withdrawn', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $of = pivIssued($staff, $order);
    $up = pivAdjustment($order, $of, 100_000, 10_000, 20);
    $down = pivAdjustment($order, $of, -150_000, -15_000, 10);
    $row = fn (string $ulid): array => collect(Livewire::actingAs($staff)->test(Invoices::class)->viewData('rows'))->firstWhere('ulid', $ulid);

    expect($row($up)['can'])->toBe(['issue' => true, 'reissue' => false, 'withdraw' => true])
        ->and($row($down))->toMatchArray(['badge' => 'Đang chờ', 'why' => 'Đơn này còn một hóa đơn điều chỉnh yêu cầu trước chưa xuất.', 'can' => ['issue' => false, 'reissue' => false, 'withdraw' => true]]);
    Livewire::actingAs($staff)->test(Invoices::class)->assertDontSeeHtml("openIssue('{$down}')")->assertSeeHtml("openWithdraw('{$down}')");

    // the increase it counted on is gone: it would take the order below zero
    app(WithdrawInvoiceRequest::class)->handle($staff, $up, 'Nhập nhầm');
    expect($row($down)['why'])->toBe('Các hóa đơn điều chỉnh sẽ làm số tiền đã xuất hóa đơn của đơn này (trước thuế hoặc tiền thuế) nhỏ hơn 0.');

    // asked from a list read when it could still be issued, no dialog opens and the whole reason is said; withdrawing it, the
    // dialog sends staff to the accountant, for no number can be entered
    Livewire::actingAs($staff)->test(Invoices::class)->call('openIssue', $down)->assertSet('issuing', false)->assertSee(__('billing.invoice.refusal.below_zero'))
        ->call('openWithdraw', $down)->assertSet('withdrawing', true)->assertSee(__('admin.payments.inv_withdraw_check_waiting'))->assertDontSee(__('admin.payments.inv_withdraw_check'));
    foreach (['en', 'ja', 'zh'] as $locale) {
        app()->setLocale($locale);
        $why = $row($down)['why'];
        expect(__('billing.invoice.refusal.below_zero'))->toStartWith($why)->and(mb_strlen($why))->toBeLessThan(mb_strlen(__('billing.invoice.refusal.below_zero')));
    }
});

it('records what Bkav shows, as Vietnam time, says so with the e-mail, and a repeated press changes nothing', function (): void {
    $staff = pivStaff();
    $ulid = pivInvoice(pivOrder('K7M2QX9P'));
    $at = pivNow(-2);
    $page = pivTyped($staff, $ulid, ' 1c26 tbs ', '1301', $at, ' BK7Q2M9XZ ', 'https://tracuu.bkav.test/x')->assertSee(['Nhập số hóa đơn · K7M2QX9P', 'Hóa đơn gốc · 110.000 ₫', 'Công ty TNHH An Vinh'])
        ->call('record')->assertHasNoErrors()->assertSet('issuing', false)->assertSet('invoice', '')
        ->assertSet('result.text', 'Đã ghi hóa đơn 00001301 (ký hiệu 1C26TBS) của đơn K7M2QX9P là đã xuất. Email hóa đơn đang được gửi cho khách.')
        ->assertDispatched('payments-focus', id: 'inv-result')->assertSee(__('admin.payments.inv_none'));
    $row = DB::table('einvoices')->where('ulid', $ulid)->first();
    expect([$row->status, $row->series, (int) $row->number, $row->lookup_code, $row->lookup_url, (int) $row->issued_by])
        ->toBe(['issued', '1C26TBS', 1301, 'BK7Q2M9XZ', 'https://tracuu.bkav.test/x', $staff->id])
        ->and(CarbonImmutable::parse($row->issued_at)->setTimezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'))->toBe($at);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 1);

    $page->call('record')->assertHasNoErrors();
    expect(DB::table('audit_logs')->where('action', 'billing.invoice.issued')->count())->toBe(1);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 1);
});

it('says that no e-mail was sent when the invoice has no address it can go to, or sending it failed', function (string $email): void {
    if (str_contains($email, '@')) {
        Notification::swap(new class extends NotificationFake
        {
            #[Override]
            public function send($notifiables, $notification): void
            {
                throw new RuntimeException('the queue is down');
            }
        });
    }
    $ulid = pivInvoice(pivOrder('K7M2QX9P'), email: $email);
    pivTyped(pivStaff(), $ulid)->call('record')->assertSet('issuing', false)
        ->assertSee('Chưa gửi được email hóa đơn cho khách.')->assertDontSee('Email hóa đơn đang được gửi cho khách.');
    expect(pivStatus($ulid))->toBe('issued');
})->with(['no address' => ['ketoan'], 'the sending fails' => ['ketoan@anvinh.test']]);

it('names every field that cannot be read at once, and keeps what was typed', function (): void {
    $ulid = pivInvoice(pivOrder('K7M2QX9P'));
    pivTyped(pivStaff(), $ulid, '1C26 TBS-XYZ12345', '0', pivNow(24 * 60), 'BK 7', 'http://tracuu.bkav.test')->call('record')
        ->assertSet('issuing', true)->assertHasErrors(['series', 'number', 'issuedAt', 'lookupCode', 'lookupUrl'])
        ->assertSee(array_map(fn (string $r): string => __('billing.invoice.refusal.'.$r), ['series_invalid', 'number_invalid', 'issued_in_future', 'lookup_code_invalid', 'lookup_url_invalid']))
        ->assertSeeHtml('aria-describedby="inv-series-e"')->assertSeeHtml('aria-describedby="inv-url-e"')
        ->assertSet('series', '1C26 TBS-XYZ12345')->assertSet('number', '0')->assertSet('lookupUrl', 'http://tracuu.bkav.test')
        ->assertDispatched('payments-focus', id: 'inv-series')
        ->set('series', '1C26TBS')->set('number', '7')->set('lookupCode', '')->set('lookupUrl', '')->set('issuedAt', '')->call('record')
        ->assertHasNoErrors(['series', 'number', 'lookupCode', 'lookupUrl'])->assertHasErrors('issuedAt')->assertSee(__('catalog.ed.sale_when_invalid'))
        ->assertDispatched('payments-focus', id: 'inv-issued');
    expect(pivStatus($ulid))->toBe('requested');
});

it('puts an issue time before the money, or before the invoice it is for, under the date field', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT', 60);
    $replacement = pivInvoice($order, 5, more: ['kind' => 'replacement', 'replaces_id' => pivIssued($staff, $order)]);
    foreach (['issued_before_order' => -90, 'issued_before_invoice' => -45] as $reason => $minutes) {
        pivTyped($staff, $replacement, at: pivNow($minutes))->call('record')->assertSet('issuing', true)
            ->assertHasErrors('issuedAt')->assertSee(__('billing.invoice.refusal.'.$reason));
    }
    expect(pivStatus($replacement))->toBe('requested');
});

it('says at the head of the dialog what no field is to blame for, what was typed kept', function (): void {
    $staff = pivStaff();
    pivIssued($staff, pivOrder('H4TR8WNA'), 1301);
    $order = pivOrder('C8VJ4MRT');
    $of = pivIssued($staff, $order);
    $ulid = pivAdjustment($order, $of, 100_000, 10_000, 20);
    $later = pivAdjustment($order, $of, 50_000, 5_000, 10);
    $refused = fn (Testable $page, string $reason): Testable => $page->call('record')->assertSet('issuing', true)->assertHasNoErrors()->assertSet('failure.reason', $reason)
        ->assertSee(__('billing.invoice.refusal.'.$reason))->assertSet('number', '00001301')->assertDispatched('payments-focus', id: 'inv-failure')->assertDispatched(Invoices::CHANGED);

    $refused(pivTyped($staff, $ulid), 'number_taken');
    Livewire::actingAs($staff)->test(Invoices::class)->call('openIssue', $later)->assertSet('issuing', false)->assertSee(__('billing.invoice.refusal.earlier_adjustment'));

    // another person recorded it while the dialog was open
    $page = pivTyped($staff, $ulid);
    pivTyped(pivStaff(), $ulid, number: '1302')->call('record')->assertSet('issuing', false);
    $refused($page, 'already_issued');
    expect((int) DB::table('einvoices')->where('ulid', $ulid)->value('number'))->toBe(1302);

    $page = pivTyped($staff, $later);
    pivPlant(fn ($admin) => $admin->table('einvoices')->where('ulid', $later)->delete());
    $refused($page, 'invoice_not_found');
});

it('shows no database message when the invoice could not be written, and the next press records it', function (): void {
    $ulid = pivInvoice(pivOrder('K7M2QX9P'));
    $page = pivTyped(pivStaff(), $ulid);
    $broken = true;
    DB::beforeExecuting(function (string $sql) use (&$broken): void {
        if ($broken && str_starts_with($sql, 'update "einvoices"')) {
            DB::select('select 1/0 as piv_refused');
        }
    });
    $page->call('record')->assertSet('issuing', true)->assertSet('failure.reason', 'not_written')->assertSee(__('billing.invoice.refusal.not_written'))
        ->assertDontSee('piv_refused')->assertDontSee('SQLSTATE');
    $broken = false;
    $page->call('record')->assertSet('issuing', false);
    expect(pivStatus($ulid))->toBe('issued');
});

it('asks again for a failed original, once', function (): void {
    $staff = pivStaff();
    $ulid = pivInvoice(pivOrder('H4TR8WNA'), status: 'failed');
    $page = Livewire::actingAs($staff)->test(Invoices::class)->assertSee('Xuất không thành công')->assertDontSeeHtml("openIssue('{$ulid}')");
    $late = Livewire::actingAs(pivStaff())->test(Invoices::class);
    $page->call('reissue', $ulid)->assertSee('Đã yêu cầu xuất lại hóa đơn của đơn H4TR8WNA.')->assertSee('Chờ xuất')
        ->assertDispatched('payments-focus', id: 'inv-result')->assertSeeHtml("openIssue('{$ulid}')");
    expect(pivStatus($ulid))->toBe('requested');
    Queue::assertPushedTimes(IssueEInvoiceJob::class, 1);

    $late->call('reissue', $ulid)->assertSee(__('billing.invoice.refusal.not_failed'));
    $late->call('reissue', '01JNOTANINVOICE00000000000')->assertSee(__('billing.invoice.refusal.invoice_not_found'));
    Queue::assertPushedTimes(IssueEInvoiceJob::class, 1);
});

it('withdraws a request with a reason, once, and never an original', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $ulid = pivAdjustment($order, pivIssued($staff, $order), 100_000, 10_000, 20);
    $open = fn (string $of): Testable => Livewire::actingAs($staff)->test(Invoices::class)->call('openWithdraw', $of)->assertSet('withdrawing', true);
    $late = $open($ulid)->set('reason', 'Nhập nhầm');

    $page = $open($ulid)->assertSee(['Rút yêu cầu · C8VJ4MRT', __('admin.payments.inv_withdraw_check')])
        ->set('reason', '   ')->call('withdraw')->assertSet('withdrawing', true)->assertHasErrors('reason')->assertSee(__('billing.invoice.refusal.reason_required'))
        ->assertDispatched('payments-focus', id: 'inv-reason')
        ->set('reason', str_repeat('a', 501))->call('withdraw')->assertHasErrors('reason')->assertSee(__('billing.invoice.refusal.note_too_long'));
    expect(pivStatus($ulid))->toBe('requested');
    $page->set('reason', 'Nhập nhầm số tiền')->call('withdraw')->assertHasNoErrors()->assertSet('withdrawing', false)
        ->assertSee('Đã rút yêu cầu: Hóa đơn điều chỉnh cho 00001234, đơn C8VJ4MRT.')->assertDontSeeHtml('inv-row-'.$ulid);
    $row = DB::table('einvoices')->where('ulid', $ulid)->first();
    expect([$row->status, $row->withdrawn_by, $row->withdrawn_reason, $row->withdrawn_at !== null])->toBe(['failed', $staff->id, 'Nhập nhầm số tiền', true])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'billing.invoice.withdrawn')->sole()->meta, true)['reason'])->toBe('Nhập nhầm số tiền');

    // the note to check Bkav first no longer applies to it
    $late->call('withdraw')->assertSet('withdrawing', true)->assertSet('failure.reason', 'not_withdrawable')->assertSet('reason', 'Nhập nhầm')
        ->assertDontSee(__('admin.payments.inv_withdraw_check'));
    $original = pivInvoice(pivOrder('K7M2QX9P'));
    Livewire::actingAs($staff)->test(Invoices::class)->call('openWithdraw', $original)->assertSet('withdrawing', false)->assertSee(__('billing.invoice.refusal.not_withdrawable'));
    expect(pivStatus($original))->toBe('requested');
});

it('tells who enters the number that the request was withdrawn: before opening, or once in the open dialog', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $ulid = pivAdjustment($order, pivIssued($staff, $order), 100_000, 10_000, 20);
    $list = Livewire::actingAs($staff)->test(Invoices::class)->assertSeeHtml("openIssue('{$ulid}')");
    $page = pivTyped($staff, $ulid);
    app(WithdrawInvoiceRequest::class)->handle(pivStaff(), $ulid, 'Nhập nhầm');
    Notification::fake();

    foreach (['openIssue' => 'issuing', 'openWithdraw' => 'withdrawing'] as $method => $dialog) {
        $list->call($method, $ulid)->assertSet($dialog, false)->assertSet('invoice', '')->assertSee(__('admin.payments.inv_withdrawn_already'))
            ->assertDontSeeHtml('inv-row-'.$ulid)->assertDispatched(Invoices::CHANGED);
    }

    $page->call('record')->assertSet('issuing', true)->assertSet('failure.reason', 'withdrawn')->assertSee(__('billing.invoice.refusal.withdrawn'))
        ->assertSet('number', '00001301')->assertDispatched('payments-focus', id: 'inv-failure')->assertDispatched(Invoices::CHANGED);
    expect(pivStatus($ulid))->toBe('failed');
    Notification::assertNothingSent();

    // told of this one, not of the next opened in the same place
    $next = pivInvoice(pivOrder('K7M2QX9P'));
    $again = clone $page;
    $again->call('openIssue', $next)->assertSet('issuing', true)->assertSet('toldWithdrawn', false);

    // it was issued on Bkav all the same: the next press records it
    $page->call('record')->assertSet('issuing', false)->assertHasNoErrors();
    expect(pivStatus($ulid))->toBe('issued');
});

it('opens each invoice with empty fields, nothing carried over from the one before', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $adjustment = pivAdjustment($order, pivIssued($staff, $order), 100_000, 10_000, 20);
    $other = pivInvoice(pivOrder('K7M2QX9P'));
    $page = pivTyped($staff, $adjustment, '1C26 TBS-XYZ12345', '0', code: 'BK7Q2M9XZ', url: 'http://tracuu.bkav.test')->call('record')->assertHasErrors('series');
    $empty = function (Testable $page): void {
        foreach (['series', 'number', 'issuedAt', 'lookupCode', 'lookupUrl', 'reason', 'failure.text', 'result.text'] as $field) {
            $page->assertSet($field, '');
        }
        $page->assertHasNoErrors()->assertSet('toldWithdrawn', false);
    };
    $empty($page->call('openIssue', $other)->assertSet('issuing', true)->assertSet('invoice', $other));
    $page->call('openWithdraw', $adjustment)->set('reason', str_repeat('a', 501))->call('withdraw')->assertHasErrors('reason');
    $empty($page->call('openIssue', $other)->assertSet('withdrawing', false));
});

it('opens no dialog for an invoice that is gone or issued already, or for a name that is none', function (): void {
    $staff = pivStaff();
    $order = pivOrder('K7M2QX9P');
    pivIssued($staff, $order);
    $issued = (string) DB::table('einvoices')->value('ulid');
    foreach (['openIssue' => 'issuing', 'openWithdraw' => 'withdrawing'] as $method => $dialog) {
        foreach ([$issued => 'already_issued', '01JNOTANINVOICE00000000000' => 'invoice_not_found', "x' or 1=1" => 'invoice_not_found'] as $ulid => $reason) {
            Livewire::actingAs($staff)->test(Invoices::class)->call($method, $ulid)->assertSet($dialog, false)->assertSet('invoice', '')->assertSee(__('billing.invoice.refusal.'.$reason));
        }
    }
});

it('shows support staff the list and no button, and refuses every write to them, to a support session and to anyone else', function (): void {
    $ulid = pivInvoice(pivOrder('K7M2QX9P'));
    $writes = [['openIssue', $ulid], ['record'], ['openWithdraw', $ulid], ['withdraw'], ['reissue', $ulid],
        ['openFill', $ulid], ['fillLookup'], ['openCorrect', $ulid], ['correct'], ['openBuyer', $ulid], ['saveBuyer'], ['openAdjust', $ulid], ['adjust'], ['openReplace', $ulid], ['replace']];
    $reader = pivStaff('support');
    Livewire::actingAs($reader)->test(Index::class)->call('setTab', Index::INVOICES)->assertSee(['K7M2QX9P', __('admin.payments.inv_read_only')])->assertDontSeeHtml('openIssue(')->assertDontSeeHtml('openBuyer(');
    foreach ($writes as $call) {
        Livewire::actingAs($reader)->test(Invoices::class)->call(...$call)->assertForbidden();
    }

    // a customer's member is no operator, and an operator without the right to view payments reads nothing
    Livewire::actingAs(User::factory()->create())->test(Invoices::class)->assertForbidden();
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName('support', PermissionRegistry::GUARD)->revokePermissionTo('platform.billing.view'));
    app(PlatformAccess::class)->forgetMemo();
    Livewire::actingAs($reader)->test(Invoices::class)->assertForbidden();
    Livewire::actingAs($reader)->test(Index::class)->call('invoicesChanged')->assertForbidden();

    $staff = pivStaff();
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($staff);
    app(SupportSession::class)->start(User::factory()->create(), $staff, 1, 'Hỗ trợ kiểm tra hóa đơn', now()->addMinutes(30));
    // Livewire's test requests skip the middleware, so nothing starts the session on them
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    Livewire::actingAs($staff)->test(Invoices::class)->assertSee('K7M2QX9P')->assertDontSeeHtml('openIssue(')->assertDontSeeHtml('openBuyer(');
    foreach ($writes as $call) {
        Livewire::actingAs($staff)->test(Invoices::class)->call(...$call)->assertForbidden();
    }
    expect(pivStatus($ulid))->toBe('requested');
});

it('writes only what the open dialog is for', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $ulid = pivAdjustment($order, pivIssued($staff, $order), 100_000, 10_000, 20);
    pivTyped($staff, $ulid)->set('reason', 'Nhập nhầm')->call('withdraw')->assertSet('issuing', true)->assertSet('failure.reason', '');
    Livewire::actingAs($staff)->test(Invoices::class)->call('openWithdraw', $ulid)->assertSet('withdrawing', true)
        ->set('series', '1C26TBS')->set('number', '1301')->set('issuedAt', now('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'))
        ->call('record')->assertSet('withdrawing', true)->assertHasNoErrors();
    expect(pivStatus($ulid))->toBe('requested');
});

it('takes no invoice or page count from the browser, and prints what a buyer is called as text', function (): void {
    pivInvoice(pivOrder('K7M2QX9P'), buyer: '<script>alert(1)</script>');
    $page = Livewire::actingAs(pivStaff())->test(Invoices::class)->assertDontSee('<script>alert(1)</script>', false)->assertSee('<script>alert(1)</script>');
    foreach (['invoice' => '01JFX0000000000000000000AA', 'pages' => 9, 'failure' => ['reason' => 'x', 'text' => 'x'], 'result' => ['color' => 'info', 'icon' => '', 'text' => 'x'], 'toldWithdrawn' => true, 'seen' => 'x'] as $property => $value) {
        expect(fn () => $page->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    }
});

it('says when nothing waits, and offers to try again when the list could not be read', function (): void {
    $staff = pivStaff();
    Livewire::actingAs($staff)->test(Invoices::class)->assertSee(['Không có hóa đơn nào chờ xuất', __('admin.payments.inv_none_hint')]);

    $ulid = pivInvoice(pivOrder('K7M2QX9P'));
    $page = Livewire::actingAs($staff)->test(Invoices::class);
    $slow = true;
    DB::beforeExecuting(function (string $sql) use (&$slow): void {
        if ($slow && str_starts_with($sql, 'with due as')) {
            DB::statement('SET LOCAL statement_timeout = 1');
            DB::select('select pg_sleep(1)');
        }
    });
    $page->call('reload')->assertSee('Chưa tải được danh sách hóa đơn.')->assertSeeHtml('wire:click="reload"')->assertDontSee('K7M2QX9P');
    $slow = false;
    $page->call('reload')->assertSee('K7M2QX9P')->assertDontSeeHtml('wire:click="reload"');
    expect(pivStatus($ulid))->toBe('requested');
});

/** @return Testable the tab with group $group chosen */
function pivGroup(User $staff, string $group): Testable
{
    return Livewire::actingAs($staff)->test(Invoices::class)->set('group', $group);
}

it('keeps the chosen group in the address, reads that group alone, and takes any other value for the first', function (): void {
    $staff = pivStaff();
    pivIssued($staff, pivOrder('C8VJ4MRT'));
    pivInvoice(pivOrder('K7M2QX9P'));
    $host = 'http://'.config('tenancy.platform_host').'/payments?tab=invoices';
    $html = (string) $this->actingAs($staff)->get($host.'&group=issued')->assertOk()->assertSee(['C8VJ4MRT', '1C26TBS'])->assertDontSee('K7M2QX9P')->getContent();
    preg_match_all('/id="inv-panel-tab-([a-z]+)"[^>]*aria-selected="(true|false)"/', $html, $tabs);
    expect($tabs[1])->toBe(['waiting', 'issued', 'withdrawn'])->and($tabs[2])->toBe(['false', 'true', 'false'])
        ->and($html)->toContain('aria-labelledby="inv-panel-tab-issued"');
    foreach (['&group=nothing', '&group[]=issued', '&group=5', '&group='] as $odd) {
        $this->actingAs($staff)->get($host.$odd)->assertOk()->assertSee('K7M2QX9P')->assertDontSee('C8VJ4MRT');
    }

    $sent = [];
    DB::listen(function ($query) use (&$sent): void {
        $sent[] = Str::before($query->sql, ' as (');
    });
    foreach ([Invoices::WAITING => 'with due', Invoices::ISSUED => 'with page', Invoices::WITHDRAWN => 'with page'] as $group => $read) {
        $page = Livewire::actingAs($staff)->withQueryParams(['group' => $group]);
        $sent = [];
        $page->test(Invoices::class)->assertViewHas('count', 1);
        expect(array_values(array_filter($sent, fn (string $sql): bool => str_starts_with($sql, 'with '))))->toBe([$read]);
    }
});

it('shows the issued invoices newest first, each with its number, day, lookup and whether it was corrected', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT', 120);
    $of = pivIssued($staff, $order);
    $record = fn (string $ulid, int $number, int $ago, ?string $code, ?string $url) => app(RecordInvoiceIssued::class)->handle($staff, $ulid, '1C26TBS', $number, CarbonImmutable::now()->subMinutes($ago), $code, $url);
    $record(pivAdjustment($order, $of, -50_000, -5_000, 20), 1236, 10, 'BK9D4ZQ7R', 'https://tracuu.bkav.test/x');
    $record($bare = pivInvoice(pivOrder('H2PX7DKM'), 40, buyer: 'Nguyễn Minh Thư'), 1235, 20, 'BK1', null);
    app(CorrectIssuedInvoice::class)->handle($staff, $bare, '1C26TBS', 1235, 'BK3W8HP2L', null);
    $at = fn (int $number): string => CarbonImmutable::parse((string) DB::table('einvoices')->where('number', $number)->value('issued_at'))->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i');

    $page = pivGroup($staff, Invoices::ISSUED);
    expect(array_map(fn (array $r): array => [$r['kind'], $r['change'], $r['number'], $r['code'], $r['amount'], $r['at'], $r['lookup'], $r['link'], $r['corrected']], $page->viewData('rows')))->toBe([
        ['Hóa đơn điều chỉnh cho 00001234', 'giảm 50.000 ₫ · thuế 5.000 ₫', '00001236', 'C8VJ4MRT', '−55.000 ₫', $at(1236), 'BK9D4ZQ7R', 'https://tracuu.bkav.test/x', false],
        ['Hóa đơn gốc', '', '00001235', 'H2PX7DKM', '110.000 ₫', $at(1235), 'BK3W8HP2L', '', true],
        ['Hóa đơn gốc', '', '00001234', 'C8VJ4MRT', '110.000 ₫', $at(1234), '', '', false],
    ]);
    $page->assertSee(['Loại', 'Ký hiệu · số', 'Đơn · khách', 'Ngày xuất', 'Tra cứu', 'chưa có mã tra cứu', 'đã sửa một lần', 'Tìm theo mã đơn hoặc số hóa đơn'])
        ->assertSeeHtml('href="https://tracuu.bkav.test/x" target="_blank" rel="noopener noreferrer"')->assertDontSeeHtml('openIssue(')->assertDontSee('Xem thêm hóa đơn');
});

it('shows twenty issued invoices more at a press, goes on to the first of them, and asks no more queries for more rows', function (): void {
    $staff = pivStaff();
    $of = pivInvoice(pivOrder('C8VJ4MRT'));
    $plant = fn (int $from, int $to) => pivPlant(fn ($admin) => $admin->statement(<<<'SQL'
        insert into einvoices (ulid, checkout_id, kind, provider, status, buyer_snapshot, replaces_id, adjust_net_vnd, adjust_vat_vnd, series, number, issued_at)
        select '01JFX' || lpad(n::text, 21, '0'), checkout_id, 'adjustment', provider, 'issued', buyer_snapshot, id, 0, 0, '1C26TBS', n, date_trunc('hour', now())
        from einvoices, generate_series(?::int, ?::int) n where ulid = ?
        SQL, [$from, $to, $of]));
    $plant(1, 1);
    pivGroup($staff, Invoices::ISSUED);
    $few = countQueries(fn () => pivGroup($staff, Invoices::ISSUED));
    $plant(2, 45);
    expect(countQueries(fn () => pivGroup($staff, Invoices::ISSUED)))->toBeLessThanOrEqual($few);

    $numbers = fn (Testable $page): array => array_map(fn (array $r): int => (int) $r['number'], $page->viewData('rows'));
    $page = pivGroup($staff, Invoices::ISSUED)->assertSee('Xem thêm hóa đơn');
    expect($numbers($page))->toBe(range(45, 26));
    $page->call('loadMore')->assertDispatched('payments-focus', id: 'inv-line-20')->assertDispatched('payments-focus', id: 'inv-card-20')
        ->assertSeeHtml('id="inv-line-20" tabindex="-1"')->assertSeeHtml('id="inv-card-20" tabindex="-1"')->assertSee('Xem thêm hóa đơn');
    $page->call('loadMore')->assertDontSee('Xem thêm hóa đơn');
    expect($numbers($page))->toBe(range(45, 1));
    // the waiting ones load as they are scrolled to: nothing takes the focus
    $page->set('group', Invoices::WAITING)->assertSet('pages', 1)->call('loadMore')->assertNotDispatched('payments-focus');
});

it('finds an issued invoice by order code or number, says how many to a screen reader, and clears the search', function (): void {
    $staff = pivStaff();
    pivIssued($staff, pivOrder('C8VJ4MRT'));
    pivIssued($staff, pivOrder('H2PX7DKM'), 1233);
    $page = pivGroup($staff, Invoices::ISSUED)->assertDontSee('Xóa tìm kiếm');
    foreach ([' c8vj 4mrt ', '1234', '00001234'] as $typed) {
        $page->set('search', $typed)->assertSee(['C8VJ4MRT', 'Xóa tìm kiếm', 'Có 1 hóa đơn khớp với «'.trim($typed).'»'])->assertDontSee('H2PX7DKM');
    }
    $page->set('search', '00009999')->assertSee(['Không tìm thấy hóa đơn nào khớp với «00009999»', 'Thử mã đơn (8 ký tự) hoặc số hóa đơn trên Bkav.'])->assertDontSee('C8VJ4MRT');
    expect(substr_count((string) $page->html(), 'Không tìm thấy hóa đơn nào khớp với «00009999»'))->toBe(2);                 // in the list, and read out
    $page->call('clearSearch')->assertSet('search', '')->assertDispatched('payments-focus', id: 'inv-search')->assertSee(['C8VJ4MRT', 'H2PX7DKM']);

    $page->set('search', str_repeat('9', 500))->assertSet('search', str_repeat('9', 60))->assertSee('Không tìm thấy hóa đơn nào');
    $page->set('group', Invoices::WITHDRAWN)->assertSet('search', '')->assertDontSee('Tìm theo mã đơn hoặc số hóa đơn');
});

it('lists what was withdrawn with who and why, and records one Bkav issued after all without a word that it was withdrawn', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $of = pivIssued($staff, $order);
    $first = pivAdjustment($order, $of, 100_000, 10_000, 20);
    $second = pivAdjustment($order, $of, -50_000, -5_000, 15);
    pivInvoice(pivOrder('H4TR8WNA'), 5, 'failed');
    app(WithdrawInvoiceRequest::class)->handle($staff, $first, 'Nhập nhầm, trùng với yêu cầu trước.');
    app(WithdrawInvoiceRequest::class)->handle($staff, $second, 'Khách đổi ý');

    $page = pivGroup($staff, Invoices::WITHDRAWN)->assertSee(['Rút lúc', 'Lý do rút', $staff->name, 'Nhập nhầm, trùng với yêu cầu trước.', '−55.000 ₫'])->assertDontSee('H4TR8WNA');
    expect(pivRows($page))->toBe([$second, $first]);
    $page->call('openIssue', $first)->assertSet('issuing', true)->assertDontSee(__('admin.payments.inv_withdrawn_already'))
        ->set('series', '1C26TBS')->set('number', '1301')->set('issuedAt', pivNow())->call('record')->assertHasNoErrors()->assertSet('issuing', false)
        ->assertDispatched('payments-focus', id: 'inv-result')->assertSee('Đã ghi hóa đơn 00001301');
    expect(pivRows($page))->toBe([$second])->and(pivStatus($first))->toBe('issued')
        ->and(pivRows(pivGroup($staff, Invoices::ISSUED))[0])->toBe($first);

    // recorded by someone else meanwhile, or no longer possible: the usual refusals
    $page->call('openIssue', $first)->assertSet('issuing', false)->assertSee(__('billing.invoice.refusal.already_issued'));
    $waits = pivAdjustment($order, $of, 10_000, 1_000, 1);
    pivPlant(fn ($admin) => $admin->table('einvoices')->where('ulid', $second)->update(['adjust_net_vnd' => -900_000]));
    $page->call('openIssue', $second)->assertSet('issuing', true)->set('series', '1C26TBS')->set('number', '1302')->set('issuedAt', pivNow())->call('record')
        ->assertSet('issuing', true)->assertSet('failure.reason', 'below_zero');
    expect(pivStatus($second))->toBe('failed')->and(pivStatus($waits))->toBe('requested');
});

it('says when a group is empty, and offers to try again, its groups kept, when it could not be read', function (): void {
    $staff = pivStaff();
    pivGroup($staff, Invoices::ISSUED)->assertSee(['Chưa có hóa đơn nào đã xuất', 'Hóa đơn được ghi là đã xuất ở «Chờ xuất» sẽ hiện ở đây.']);
    pivGroup($staff, Invoices::WITHDRAWN)->assertSee('Chưa có yêu cầu nào đã rút');

    pivIssued($staff, pivOrder('C8VJ4MRT'));
    $page = pivGroup($staff, Invoices::ISSUED);
    $slow = true;
    DB::beforeExecuting(function (string $sql) use (&$slow): void {
        if ($slow && str_starts_with($sql, 'with page as')) {
            DB::statement('SET LOCAL statement_timeout = 1');
            DB::select('select pg_sleep(1)');
        }
    });
    $page->call('reload')->assertSee('Chưa tải được danh sách hóa đơn.')->assertSeeHtml('wire:click="reload"')->assertSeeHtml('id="inv-panel-tab-withdrawn"')->assertDontSee('C8VJ4MRT');
    $slow = false;
    $page->call('reload')->assertSee('C8VJ4MRT');
});

it('shows support staff the issued and the withdrawn with no button, and refuses the list calls to whoever may not read', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $ulid = pivAdjustment($order, pivIssued($staff, $order), 100_000, 10_000, 20);
    app(WithdrawInvoiceRequest::class)->handle($staff, $ulid, 'Nhập nhầm');
    $reader = pivStaff('support');
    pivGroup($reader, Invoices::ISSUED)->assertSee('1C26TBS')->assertDontSeeHtml(['openFill(', 'openCorrect(', 'openAdjust(', 'openReplace(', 'inv-more-']);
    pivGroup($reader, Invoices::WITHDRAWN)->assertSee('Nhập nhầm')->assertDontSeeHtml('openIssue(')->call('openIssue', $ulid)->assertForbidden();

    $open = pivGroup($reader, Invoices::ISSUED);
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName('support', PermissionRegistry::GUARD)->revokePermissionTo('platform.billing.view'));
    app(PlatformAccess::class)->forgetMemo();
    foreach ([['set', 'group', Invoices::WITHDRAWN], ['set', 'search', '1234'], ['call', 'clearSearch'], ['call', 'loadMore'], ['call', 'reload']] as $step) {
        (clone $open)->{$step[0]}(...array_slice($step, 1))->assertForbidden();
    }
});

/** An invoice of a new order $code, issued as number $number with these lookup values; its ulid. */
function pivGiven(User $staff, string $code, int $number, ?string $lookup = null, ?string $url = null): string
{
    $ulid = pivInvoice(pivOrder($code), 40);
    app(RecordInvoiceIssued::class)->handle($staff, $ulid, '1C26TBS', $number, CarbonImmutable::now()->subMinutes(30), $lookup, $url);

    return $ulid;
}

/** @return array<string, mixed>|null the last Audit line of $action */
function pivAudit(string $action): ?array
{
    return json_decode((string) DB::table('audit_logs')->where('action', 'billing.invoice.'.$action)->orderByDesc('id')->value('meta'), true);
}

it('offers on an issued invoice what can still be asked, and keeps what cannot in the menu with the reason', function (): void {
    $staff = pivStaff();
    $said = fn (string $reason): string => (string) __('billing.invoice.refusal.'.$reason);
    $link = 'https://tracuu.bkav.test/x';
    $free = pivGiven($staff, 'AAAAAAA1', 1);
    $corrected = pivGiven($staff, 'AAAAAAA2', 2, 'BK2');
    app(CorrectIssuedInvoice::class)->handle($staff, $corrected, '1C26TBS', 2, 'BK2X');
    $adjusted = pivGiven($staff, 'AAAAAAA3', 3, 'BK3', $link);
    $adjustment = app(RequestAdjustment::class)->handle($staff, $adjusted, 100_000, 10_000);
    $replaced = pivGiven($staff, 'AAAAAAA4', 4, 'BK4', $link);
    app(RequestReplacement::class)->handle($staff, $replaced);
    // a request withdrawn stands in the way of nothing
    $again = pivGiven($staff, 'AAAAAAA5', 5, 'BK5', $link);
    app(WithdrawInvoiceRequest::class)->handle($staff, app(RequestReplacement::class)->handle($staff, $again), 'Nhập nhầm');
    app(RecordInvoiceIssued::class)->handle($staff, $adjustment, '1C26TBS', 6, CarbonImmutable::now()->subMinutes(5), 'BK6', $link);

    $page = pivGroup($staff, Invoices::ISSUED);
    $offers = [];
    foreach ($page->viewData('rows') as $r) {
        $offers[$r['ulid']] = [$r['locks']['adjust'], $r['locks']['replace'], $r['locks']['correct'], $r['fill']];
    }
    expect($offers)->toEqual([
        $free => ['', '', '', 'button'],
        $corrected => ['', '', $said('already_corrected'), 'menu'],
        $adjusted => ['', $said('adjusted'), '', ''],
        $replaced => [$said('replaced'), $said('already_replaced'), '', ''],
        $again => ['', '', '', ''],
        $adjustment => [$said('adjusts_adjustment'), $said('adjusts_adjustment'), '', ''],
    ]);

    // each stands in the table and in the cards; one that is locked opens nothing and says why
    $html = (string) $page->html();
    $times = fn (string $call, string $ulid): int => substr_count($html, "{$call}('{$ulid}')");
    expect([$times('openAdjust', $free), $times('openReplace', $free), $times('openCorrect', $free), $times('openFill', $free)])->toBe([2, 2, 2, 2])
        ->and([$times('openCorrect', $corrected), $times('openFill', $corrected), $times('openReplace', $adjusted), $times('openAdjust', $replaced), $times('openAdjust', $adjustment)])->toBe([0, 2, 0, 0, 0])
        ->and($html)->toMatch('~role="menuitem"[^>]*aria-disabled="true"[^>]*>(?:(?!</button>).)*Sửa thông tin đã nhập<span class="list-mwhy">'.preg_quote($said('already_corrected'), '~').'~su')
        ->toContain('aria-label="Thao tác khác cho hóa đơn 00000001"')->toContain('id="inv-more-row-'.$free.'"')->toContain('id="inv-more-card-'.$free.'"')
        ->not->toContain('openBuyer(');

    // the list may be older than what others did: the same reasons, above it
    foreach ([['openCorrect', $corrected, 'already_corrected'], ['openFill', $adjusted, 'lookup_given'], ['openReplace', $adjusted, 'adjusted'], ['openAdjust', $replaced, 'replaced'],
        ['openReplace', $replaced, 'already_replaced'], ['openAdjust', $adjustment, 'adjusts_adjustment'], ['openReplace', $adjustment, 'adjusts_adjustment'],
        ['openFill', (string) Str::ulid(), 'invoice_not_found'], ['openAdjust', "1' or true", 'invoice_not_found'], ['openBuyer', $free, 'buyer_frozen'], ['openBuyer', (string) Str::ulid(), 'invoice_not_found']] as [$call, $ulid, $reason]) {
        pivGroup($staff, Invoices::ISSUED)->call($call, $ulid)->assertSet('invoice', '')->assertSet('result.text', $said($reason))
            ->assertSet('filling', false)->assertSet('correcting', false)->assertSet('adjusting', false)->assertSet('replacing', false)->assertSet('rebuying', false);
    }
});

it('fills in the lookup values left out, each once, and shows the one given to read', function (): void {
    $staff = pivStaff();
    $ulid = pivGiven($staff, 'H2PX7DKM', 1233);
    $values = fn (): array => array_values((array) DB::table('einvoices')->where('ulid', $ulid)->first(['lookup_code', 'lookup_url']));
    $open = fn (): Testable => pivGroup($staff, Invoices::ISSUED)->call('openFill', $ulid)->assertSet('filling', true)->assertSee('Bổ sung mã tra cứu · 1C26TBS 00001233');

    $page = $open()->call('fillLookup')->assertSet('failure.reason', 'nothing_to_fill')->assertDispatched('payments-focus', id: 'inv-failure')->assertSee(__('billing.invoice.refusal.nothing_to_fill'))
        ->set('lookupCode', 'mã có dấu')->set('lookupUrl', 'http://tracuu.bkav.test')->call('fillLookup')->assertHasErrors(['lookupCode', 'lookupUrl'])->assertSet('failure.reason', '')
        ->assertDispatched('payments-focus', id: 'inv-code')->assertSet('lookupCode', 'mã có dấu');
    $late = $open()->set('lookupCode', 'BK-KHAC');
    expect($values())->toBe([null, null]);
    $page->set('lookupCode', 'BK5R1NV8T')->set('lookupUrl', '')->call('fillLookup')->assertHasNoErrors()->assertSet('filling', false)->assertSet('invoice', '')
        ->assertDispatched('bs-toast', text: 'Đã lưu thông tin tra cứu của hóa đơn 00001233.')->assertDispatched('payments-focus', id: 'inv-more-row-'.$ulid)
        ->assertDispatched(Invoices::CHANGED)->assertSee('BK5R1NV8T')->call('fillLookup')->assertNotDispatched('bs-toast');
    expect($values())->toBe(['BK5R1NV8T', null])->and(DB::table('audit_logs')->where('action', 'billing.invoice.lookup_filled')->count())->toBe(1);

    // a colleague was first: said at the head, what was typed kept
    $late->call('fillLookup')->assertSet('filling', true)->assertSet('failure.reason', 'lookup_given')->assertSet('lookupCode', 'BK-KHAC')->assertSeeHtml('role="alert"');

    $page = $open()->assertSet('lookupCode', 'BK5R1NV8T')->assertSet('given', ['code' => true, 'url' => false]);
    expect((string) $page->html())->toMatch('/<input id="inv-code"\s+readonly/')->not->toMatch('/<input id="inv-url"\s+readonly/');
    $page->set('lookupCode', 'BK-SUA')->set('lookupUrl', 'https://tracuu.bkav.test/1')->call('fillLookup')->assertSet('filling', false);
    expect($values())->toBe(['BK5R1NV8T', 'https://tracuu.bkav.test/1']);
});

it('puts right once what was typed for an issued invoice, the four boxes filled with what it has', function (): void {
    $staff = pivStaff();
    $ulid = pivGiven($staff, 'C8VJ4MRT', 1234, 'BK7Q2M9XZ', 'https://tracuu.bkav.test/1');
    pivGiven($staff, 'K7M2QX9P', 1301);
    $open = fn (): Testable => pivGroup($staff, Invoices::ISSUED)->call('openCorrect', $ulid)->assertSet('correcting', true);

    $page = $open()->assertSee(['Sửa thông tin đã nhập · 1C26TBS 00001234', __('admin.payments.inv_correct_once')])
        ->assertSet('series', '1C26TBS')->assertSet('number', '00001234')->assertSet('lookupCode', 'BK7Q2M9XZ')->assertSet('lookupUrl', 'https://tracuu.bkav.test/1');
    $late = $open()->set('number', '1299');
    $page->call('correct')->assertSet('failure.reason', 'nothing_to_correct')->assertSee(__('billing.invoice.refusal.nothing_to_correct'))
        ->set('number', '1301')->call('correct')->assertSet('failure.reason', 'number_taken')->assertSet('correcting', true)
        ->set('series', '1C26TBS-XYZ12345')->set('number', '0')->set('lookupCode', 'a b')->set('lookupUrl', 'http://x')->call('correct')
        ->assertHasErrors(['series', 'number', 'lookupCode', 'lookupUrl'])->assertDispatched('payments-focus', id: 'inv-series');
    expect((int) DB::table('einvoices')->where('ulid', $ulid)->value('number'))->toBe(1234);
    $page->set('series', '1c26 tbs')->set('number', '00001243')->set('lookupCode', 'BK7Q2M9XZ')->set('lookupUrl', '')->call('correct')
        ->assertHasErrors('lookupUrl')->assertSee(__('admin.payments.inv_lookup_kept'))->assertSet('correcting', true)
        ->set('lookupUrl', 'https://tracuu.bkav.test/1')->call('correct')->assertHasNoErrors()->assertSet('correcting', false)
        ->assertDispatched('bs-toast', text: 'Đã lưu thông tin đã sửa của hóa đơn 00001243 (ký hiệu 1C26TBS).')->assertSee(['00001243', 'đã sửa một lần'])->call('correct')->assertNotDispatched('bs-toast');
    $row = DB::table('einvoices')->where('ulid', $ulid)->first();
    expect([$row->series, (int) $row->number, $row->lookup_url, $row->corrected_by])->toBe(['1C26TBS', 1243, 'https://tracuu.bkav.test/1', $staff->id]);

    $late->call('correct')->assertSet('correcting', true)->assertSet('failure.reason', 'already_corrected')->assertSet('number', '1299')->assertSee(__('billing.invoice.refusal.already_corrected'));
});

it('takes a lookup value typed where the invoice had none as filled in, the one correction still unused', function (): void {
    $staff = pivStaff();
    $ulid = pivGiven($staff, 'K7M2QX9P', 1234, null, 'https://tracuu.bkav.test/1');
    $page = pivGroup($staff, Invoices::ISSUED)->call('openCorrect', $ulid)->assertSet('lookupCode', '');
    $page->set('lookupCode', 'BK7Q2M9XZ')->call('correct')->assertHasNoErrors()->assertSet('correcting', false)
        ->assertDispatched('bs-toast', text: 'Đã lưu thông tin tra cứu của hóa đơn 00001234.');
    $row = DB::table('einvoices')->where('ulid', $ulid)->first();
    expect([$row->lookup_code, $row->lookup_url, $row->corrected_at])->toBe(['BK7Q2M9XZ', 'https://tracuu.bkav.test/1', null]);

    // typed together with a change of what the invoice had, it is part of the correction
    $both = pivGiven($staff, 'H4TR8WNA', 1235);
    pivGroup($staff, Invoices::ISSUED)->call('openCorrect', $both)->set('number', '1236')->set('lookupCode', 'BK1')->call('correct')->assertHasNoErrors();
    $row = DB::table('einvoices')->where('ulid', $both)->first();
    expect([(int) $row->number, $row->lookup_code, $row->corrected_by])->toBe([1236, 'BK1', $staff->id]);
});

/** The dialog $page says at its head, as an alert, that someone else saved the invoice, and takes the focus there. */
function pivTold(Testable $page, string $words): Testable
{
    return $page->assertSet('failure.reason', 'changed')->assertSet('failure.text', $words)->assertSee($words)->assertHasNoErrors()->assertSeeHtml('role="alert"')
        ->assertDispatched('payments-focus', id: 'inv-failure')->assertDispatched(Invoices::CHANGED)->assertNotDispatched('bs-toast');
}

/** @return array<string, string> the buyer of pivInvoice(), a person, with $more in place of theirs */
function pivBuyer(array $more = []): array
{
    return $more + ['buyer_kind' => 'person', 'buyer_name' => 'Công ty TNHH An Vinh', 'invoice_email' => 'ketoan@anvinh.test'];
}

it('saves a correction only over the values its dialog opened on', function (array $filled, array $typed): void {
    $staff = pivStaff();
    $ulid = pivGiven($staff, 'K7M2QX9P', 1234);
    $page = pivGroup($staff, Invoices::ISSUED)->call('openCorrect', $ulid)->assertSet('correcting', true);
    foreach ($typed as $field => $value) {
        $page->set($field, $value);
    }
    app(FillInvoiceLookup::class)->handle(pivStaff(), $ulid, ...$filled);
    Notification::fake();
    $row = fn (): array => array_values((array) DB::table('einvoices')->where('ulid', $ulid)->first(['number', 'lookup_code', 'lookup_url', 'corrected_at', 'corrected_by']));
    $kept = $row();

    // a second press is told the same
    foreach ([1, 2] as $press) {
        pivTold($page->call('correct')->assertSet('correcting', true), __('billing.invoice.refusal.changed'));
    }
    foreach ($typed as $field => $value) {
        $page->assertSet($field, $value);
    }
    expect($row())->toBe($kept)->and($kept[3])->toBeNull()->and(DB::table('audit_logs')->where('action', 'billing.invoice.corrected')->exists())->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'billing.invoice.lookup_filled')->count())->toBe(1);
    Notification::assertNothingSent();

    // opened again it shows what the colleague saved, and the one correction is still there to use
    $page->call('openCorrect', $ulid)->assertSet('correcting', true)->assertSet('lookupCode', $filled[0] ?? '')->assertSet('lookupUrl', $filled[1] ?? '')->assertSet('failure.reason', '')
        ->set('number', '1299')->call('correct')->assertHasNoErrors()->assertSet('correcting', false);
    expect((int) $row()[0])->toBe(1299)->and($row()[4])->toBe($staff->id);
})->with([
    'a code typed where a colleague gave one' => [['BK-MOI', null], ['lookupCode' => 'BK-CU']],
    'a code typed, the link given meanwhile' => [[null, 'https://tracuu.bkav.test/2'], ['lookupCode' => 'BK-CU']],
    'the number changed, the empty box left as it was' => [['BK-MOI', null], ['number' => '1298']],
    'the number changed and a code typed' => [['BK-MOI', null], ['number' => '1298', 'lookupCode' => 'BK-CU']],
]);

it('saves a buyer only over the one its dialog opened on', function (): void {
    $staff = pivStaff();
    $ulid = pivInvoice(pivOrder('H4TR8WNA'), 5);
    $buyer = fn (): array => json_decode((string) DB::table('einvoices')->where('ulid', $ulid)->value('buyer_snapshot'), true);
    $company = ['buyer_kind' => 'company', 'buyer_name' => 'Công ty Cổ phần Hải Long', 'tax_code' => '0101234567', 'address' => 'Số 8 Lê Văn Lương, Hà Nội', 'invoice_email' => 'ketoan@hailong.test'];
    app(CorrectInvoiceBuyer::class)->handle($staff, $ulid, ['tax_code' => '0101234568'] + $company);
    $page = Livewire::actingAs($staff)->test(Invoices::class)->call('openBuyer', $ulid)->assertSet('buyer.tax_code', '0101234568')->set('buyer.invoice_email', 'hoadon@hailong.test');
    // the property that travels with the dialog holds no word of the buyer
    expect($page->get('seen'))->toMatch('/\A[0-9a-f]{64}\z/');
    app(CorrectInvoiceBuyer::class)->handle(pivStaff(), $ulid, $company);
    Notification::fake();

    foreach ([1, 2] as $press) {
        pivTold($page->call('saveBuyer')->assertSet('rebuying', true), __('billing.invoice.refusal.changed'))->assertSet('buyer.invoice_email', 'hoadon@hailong.test');
    }
    expect($buyer())->toEqual($company)->and(DB::table('audit_logs')->where('action', 'billing.invoice.buyer_corrected')->count())->toBe(2);
    Notification::assertNothingSent();

    $page->call('closeBuyer')->assertSet('seen', '')->call('openBuyer', $ulid)->assertSet('buyer.tax_code', '0101234567')->set('buyer.invoice_email', 'hoadon@hailong.test')
        ->call('saveBuyer')->assertHasNoErrors()->assertSet('rebuying', false);
    expect($buyer())->toEqual(['invoice_email' => 'hoadon@hailong.test'] + $company);
});

it('tells who enters the number once that the buyer was changed, shows the new one, and records at the next press', function (): void {
    $staff = pivStaff();
    $ulid = pivInvoice(pivOrder('K7M2QX9P'));
    $page = pivTyped($staff, $ulid)->assertSee('Công ty TNHH An Vinh')->assertDontSee('0101234567');
    $said = __('admin.payments.inv_buyer_changed');
    $company = ['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Số 8 Lê Văn Lương, Hà Nội', 'invoice_email' => 'ketoan@anvinh.test'];
    app(CorrectInvoiceBuyer::class)->handle(pivStaff(), $ulid, $company);

    // the same name, another tax code: the details are shown too
    pivTold($page->call('record')->assertSet('issuing', true), $said)->assertSee(['Công ty TNHH An Vinh', '0101234567', 'Số 8 Lê Văn Lương, Hà Nội'])->assertSet('number', '00001301');
    // a further change is told again
    app(CorrectInvoiceBuyer::class)->handle(pivStaff(), $ulid, ['tax_code' => '0101234568'] + $company);
    pivTold($page->call('record')->assertSet('issuing', true), $said)->assertSee('0101234568')->assertDontSee('0101234567');
    expect(pivStatus($ulid))->toBe('requested')->and(DB::table('audit_logs')->where('action', 'billing.invoice.issued')->exists())->toBeFalse();
    Notification::assertNothingSent();

    $page->call('record')->assertHasNoErrors()->assertSet('issuing', false)->assertSet('seen', '');
    expect(pivStatus($ulid))->toBe('issued')->and(DB::table('audit_logs')->where('action', 'billing.invoice.issued')->count())->toBe(1);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 1);
});

it('tells who enters the number of a request withdrawn of both: the withdrawal, then the buyer changed before it', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $ulid = pivAdjustment($order, pivIssued($staff, $order), 100_000, 10_000, 20);
    $page = pivTyped($staff, $ulid);
    app(CorrectInvoiceBuyer::class)->handle($staff, $ulid, pivBuyer(['buyer_name' => 'Trần Thị Bình']));
    app(WithdrawInvoiceRequest::class)->handle($staff, $ulid, 'Nhập nhầm');

    $page->call('record')->assertSet('failure.text', __('billing.invoice.refusal.withdrawn'));
    pivTold($page->call('record')->assertSet('issuing', true), __('admin.payments.inv_buyer_changed_withdrawn'))->assertSee(['Trần Thị Bình', 'mở nhóm «Đã rút» và sửa người mua trước']);
    expect(pivStatus($ulid))->toBe('failed');

    // Bkav has the buyer of before: put right from those withdrawn, and the dialog still open tells of it again
    $buyer = fn (): string => (string) DB::table('einvoices')->where('ulid', $ulid)->value('buyer_snapshot');
    pivGroup($staff, Invoices::WITHDRAWN)->assertSeeHtml("openBuyer('{$ulid}')")->call('openBuyer', $ulid)->assertSet('rebuying', true)->assertSet('buyer.buyer_name', 'Trần Thị Bình')
        ->set('buyer.buyer_name', 'Nguyễn Văn An')->call('saveBuyer')->assertHasNoErrors()->assertSet('rebuying', false)->assertSet('toldWithdrawn', false);
    expect($buyer())->toContain('Nguyễn Văn An')->and(pivStatus($ulid))->toBe('failed');
    pivTold($page->call('record')->assertSet('issuing', true), __('admin.payments.inv_buyer_changed_withdrawn'))->assertSee('Nguyễn Văn An');
    $page->call('record')->assertHasNoErrors()->assertSet('issuing', false);
    expect(pivStatus($ulid))->toBe('issued');

    // opened from those withdrawn, whose buyer stands: nothing to be told
    $again = pivAdjustment($order, (int) DB::table('einvoices')->where('kind', 'original')->value('id'), 50_000, 5_000, 10);
    app(WithdrawInvoiceRequest::class)->handle($staff, $again, 'Nhập nhầm');
    pivGroup($staff, Invoices::WITHDRAWN)->call('openIssue', $again)->set('series', '1C26TBS')->set('number', '1302')->set('issuedAt', pivNow())->call('record')->assertHasNoErrors()->assertSet('issuing', false);
    expect(pivStatus($again))->toBe('issued');
});

it('shows the whole buyer beside the number to enter, and records nothing for a buyer it could not show', function (): void {
    $staff = pivStaff();
    $ulid = pivInvoice(pivOrder('K7M2QX9P'));
    $company = ['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Số 8 Lê Văn Lương, Hà Nội', 'invoice_email' => 'ketoan@anvinh.test'];
    app(CorrectInvoiceBuyer::class)->handle($staff, $ulid, $company);
    $page = pivTyped($staff, $ulid)->assertSee(['Công ty TNHH An Vinh', '0101234567', 'Số 8 Lê Văn Lương, Hà Nội', 'ketoan@anvinh.test']);
    app(CorrectInvoiceBuyer::class)->handle($staff, $ulid, ['tax_code' => '0101234568'] + $company);

    // told of the change while the list cannot be read: the new buyer is not on the screen, so it is told again
    $slow = true;
    DB::beforeExecuting(function (string $sql) use (&$slow): void {
        if ($slow && str_contains($sql, 'count(*)') && str_contains($sql, 'einvoices')) {
            DB::statement('SET LOCAL statement_timeout = 1');
            DB::select('select pg_sleep(1)');
        }
    });
    pivTold($page->call('record')->assertSet('issuing', true), __('admin.payments.inv_buyer_changed'))->assertSet('seen', '')->assertDontSee('0101234568');
    $slow = false;
    pivTold($page->call('record')->assertSet('issuing', true), __('admin.payments.inv_buyer_unshown'))->assertSee('0101234568');
    expect(pivStatus($ulid))->toBe('requested');
    $page->call('record')->assertHasNoErrors()->assertSet('issuing', false);
    expect(pivStatus($ulid))->toBe('issued');
});

it('asks who enters the number of an adjustment of information only whether the buyer shown is the new one', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $of = pivIssued($staff, $order);
    $info = pivAdjustment($order, $of, 0, 0, 20);
    pivTyped($staff, $info)->assertSee(__('admin.payments.inv_info_check'));
    app(WithdrawInvoiceRequest::class)->handle($staff, $info, 'Nhập nhầm');
    pivGroup($staff, Invoices::WITHDRAWN)->call('openIssue', $info)->assertSet('issuing', true)->assertSee(__('admin.payments.inv_info_check'));

    // one that changes the amounts, the tax alone included, and an original are not asked
    pivTyped($staff, pivAdjustment($order, $of, 0, 1_000, 10))->assertDontSee(__('admin.payments.inv_info_check'));
    pivTyped($staff, pivInvoice(pivOrder('H4TR8WNA')))->assertDontSee(__('admin.payments.inv_info_check'));
});

it('puts right the buyer of an invoice that waits, by the fields and reasons of the customer\'s form', function (string $status): void {
    $staff = pivStaff();
    $ulid = pivInvoice(pivOrder('H4TR8WNA'), 5, $status, buyer: 'Nguyễn Minh Thư', email: 'minhthu.ng@gmail.test');
    $buyer = fn (): array => json_decode((string) DB::table('einvoices')->where('ulid', $ulid)->value('buyer_snapshot'), true);
    $list = Livewire::actingAs($staff)->test(Invoices::class)->assertSeeHtml("openBuyer('{$ulid}')")->assertSee('Thao tác khác: Hóa đơn gốc, đơn H4TR8WNA');
    $page = $list->call('openBuyer', $ulid)->assertSet('rebuying', true)->assertSet('buyer.buyer_kind', 'person')->assertSet('buyer.buyer_name', 'Nguyễn Minh Thư')
        ->assertSee(['Sửa thông tin xuất hóa đơn · H4TR8WNA', 'Hóa đơn gốc · 110.000 ₫ · '.__('admin.payments.inv_badge_'.($status === 'failed' ? 'failed' : 'waiting'))])->assertSeeHtml('id="inv-buyer-email"');
    $late = Livewire::actingAs($staff)->test(Invoices::class)->call('openBuyer', $ulid)->set('buyer.buyer_name', 'Nguyễn Minh Thu');
    (clone $page)->call('saveBuyer')->assertDispatched('bs-toast', text: 'Thông tin người mua của đơn H4TR8WNA không có gì thay đổi.');

    $page->set('buyer.buyer_kind', 'company')->set('buyer.tax_code', '010123456')->set('buyer.invoice_email', '')->call('saveBuyer')->assertSet('rebuying', true)
        ->assertHasErrors(['buyer.tax_code', 'buyer.invoice_email', 'buyer.address'])->assertDispatched('payments-focus', id: 'inv-buyer-tax');
    expect($buyer()['buyer_kind'])->toBe('person');
    $page->set('buyer.buyer_name', 'Công ty Cổ phần Hải Long')->set('buyer.tax_code', '0101234567')->set('buyer.address', 'Số 8 Lê Văn Lương, Hà Nội')->set('buyer.invoice_email', 'ketoan@hailong.test')
        ->call('saveBuyer')->assertHasNoErrors()->assertSet('rebuying', false)->assertSet('buyer', [])->assertSee('Công ty Cổ phần Hải Long')
        ->assertDispatched('bs-toast', text: 'Đã lưu người mua trên hóa đơn của đơn H4TR8WNA.')->assertDispatched('payments-focus', id: 'inv-more-row-'.$ulid)
        ->call('saveBuyer')->assertNotDispatched('bs-toast');
    expect($buyer())->toMatchArray(['buyer_kind' => 'company', 'tax_code' => '0101234567', 'invoice_email' => 'ketoan@hailong.test'])->and(pivStatus($ulid))->toBe($status);

    // back to a person: nothing of the company is kept on the invoice
    Livewire::actingAs($staff)->test(Invoices::class)->call('openBuyer', $ulid)->set('buyer.buyer_kind', 'person')->set('buyer.buyer_name', 'Nguyễn Minh Thư')->call('saveBuyer')->assertSet('rebuying', false);
    expect($buyer()['tax_code'] ?? null)->toBeNull()->and($buyer()['address'] ?? null)->toBeNull();

    // recorded as issued by a colleague meanwhile: frozen, what was typed kept until the form is closed
    app(RecordInvoiceIssued::class)->handle($staff, $ulid, '1C26TBS', 1300, CarbonImmutable::now());
    $late->call('saveBuyer')->assertSet('rebuying', true)->assertSet('failure.reason', 'buyer_frozen')->assertSet('buyer.buyer_name', 'Nguyễn Minh Thu')->assertSee(__('billing.invoice.refusal.buyer_frozen'))
        ->call('closeBuyer')->assertSet('buyer', [])->assertSet('invoice', '');
})->with(['requested', 'failed']);

it('changes no buyer of a request withdrawn meanwhile, and says where it is now', function (): void {
    $staff = pivStaff();
    $order = pivOrder('C8VJ4MRT');
    $ulid = pivAdjustment($order, pivIssued($staff, $order), 100_000, 10_000, 20);
    $open = Livewire::actingAs($staff)->test(Invoices::class)->call('openBuyer', $ulid)->assertSet('rebuying', true)->set('buyer.buyer_name', 'Tên khác');
    app(WithdrawInvoiceRequest::class)->handle($staff, $ulid, 'Nhập nhầm');
    $open->call('saveBuyer')->assertSet('rebuying', true)->assertSet('failure.text', __('admin.payments.inv_withdrawn_buyer'))->assertSet('buyer.buyer_name', 'Tên khác');
    Livewire::actingAs($staff)->test(Invoices::class)->call('openBuyer', $ulid)->assertSet('rebuying', false)->assertSet('result.text', __('admin.payments.inv_withdrawn_buyer'));
    expect(DB::table('einvoices')->where('ulid', $ulid)->value('buyer_snapshot'))->not->toContain('Tên khác');
});

it('requests an adjustment whose sign is that of the direction chosen, and none for information only', function (string $direction, array $typed, array $kept): void {
    $staff = pivStaff();
    $ulid = pivGiven($staff, 'C8VJ4MRT', 1234);
    $page = pivGroup($staff, Invoices::ISSUED)->call('loadMore')->assertViewHas('count', 0)->call('openAdjust', $ulid)->assertSet('adjusting', true)->assertSet('direction', 'up')
        ->assertSee(['Yêu cầu hóa đơn điều chỉnh · 1C26TBS 00001234', 'Tăng số tiền', 'Giảm số tiền', 'Chỉ sửa thông tin người mua (số tiền bằng 0)'])
        ->set('direction', $direction)->set('net', $typed[0])->set('vat', $typed[1])->set('note', '  Sửa   đơn giá ')->call('adjust')->assertHasNoErrors()->assertSet('adjusting', false)
        ->assertDispatched('bs-toast', text: 'Đã yêu cầu hóa đơn điều chỉnh cho 00001234, vẫn theo người mua cũ. Muốn đổi người mua: mở «Chờ xuất», bấm «⋯» ở yêu cầu này, chọn «Sửa người mua».')->assertDispatched('payments-focus', id: 'inv-more-card-'.$ulid)
        ->assertViewHas('count', 1)->assertSet('pages', 2)->assertSet('group', Invoices::ISSUED)
        // a second press finds no dialog open
        ->call('adjust')->assertNotDispatched('bs-toast');
    $row = DB::table('einvoices')->where('kind', 'adjustment')->sole();
    expect([(int) $row->adjust_net_vnd, (int) $row->adjust_vat_vnd, $row->status])->toBe([...$kept, 'requested'])
        ->and(pivAudit('adjustment_requested'))->toMatchArray(['net_vnd' => $kept[0], 'vat_vnd' => $kept[1], 'note' => 'Sửa đơn giá', 'buyer_fields' => []]);
    expect(pivRows($page->set('group', Invoices::WAITING)))->toBe([$row->ulid]);
})->with([
    'more' => ['up', ['100.000', '10000'], [100_000, 10_000]],
    'less' => ['down', ['50 000', '5.000 ₫'], [-50_000, -5_000]],
    'tax alone' => ['up', ['', '1000'], [0, 1_000]],
    'information, whatever the hidden amounts hold' => ['info', ['100.000', 'abc'], [0, 0]],
]);

it('refuses an adjustment under its field or at the head of the dialog, what was typed kept', function (): void {
    $staff = pivStaff();
    $ulid = pivGiven($staff, 'C8VJ4MRT', 1234);
    $open = fn (): Testable => pivGroup($staff, Invoices::ISSUED)->call('openAdjust', $ulid)->assertSet('adjusting', true);
    foreach ([['-100', ''], ['1,5', ''], ['', ''], ['0', '0']] as [$net, $vat]) {
        $open()->set('net', $net)->set('vat', $vat)->set('note', 'Ghi chú')->call('adjust')->assertHasErrors('net')->assertHasNoErrors('vat')->assertSee(__('admin.payments.inv_amount_invalid'))->assertDispatched('payments-focus', id: 'inv-net');
    }
    $open()->set('net', '1000000000001')->set('vat', 'x')->set('note', str_repeat('a', 501))->call('adjust')->assertHasErrors(['net', 'vat', 'note'])
        ->assertSee([__('billing.invoice.refusal.amount_invalid'), __('billing.invoice.refusal.note_too_long')]);
    $open()->set('net', '100000')->set('vat', '0')->call('adjust')->assertHasErrors('vat')->assertSee(__('billing.invoice.refusal.vat_missing'))->assertDispatched('payments-focus', id: 'inv-vat')->assertSet('net', '100000');
    // the two amounts typed into each other's box, whichever way they move
    foreach (['up', 'down'] as $direction) {
        $open()->set('direction', $direction)->set('net', '10.000')->set('vat', '100.000')->call('adjust')->assertHasErrors('vat')->assertHasNoErrors('net')
            ->assertSee(__('admin.payments.inv_vat_over_net'))->assertDispatched('payments-focus', id: 'inv-vat')->assertSet('net', '10.000')->assertSet('vat', '100.000');
    }
    $open()->set('direction', 'info')->call('adjust')->assertSet('failure.reason', 'note_required')->assertDispatched('payments-focus', id: 'inv-failure');
    $open()->set('direction', 'down')->set('net', '200000')->set('vat', '20000')->call('adjust')->assertSet('failure.reason', 'below_zero')->assertSet('adjusting', true)->assertSet('net', '200000');
    $open()->set('direction', 'sideways')->set('net', '100000')->set('vat', '10000')->call('adjust')->assertStatus(422);
    expect(DB::table('einvoices')->count())->toBe(1);

    // the same request sent from two windows is one
    [$first, $second, $other] = [$open(), $open(), pivGroup($staff, Invoices::ISSUED)->call('openReplace', $ulid)];
    $first->set('net', '100000')->set('vat', '10000')->call('adjust')->assertSet('adjusting', false);
    $second->set('net', '100000')->set('vat', '10000')->call('adjust')->assertSet('adjusting', true)->assertSet('failure.reason', 'duplicate_adjustment');
    // and the invoice adjusted meanwhile is not replaced
    $other->set('note', 'Sai người mua')->call('replace')->assertSet('replacing', true)->assertSet('failure.reason', 'adjusted')->assertSet('note', 'Sai người mua');
    expect(DB::table('einvoices')->count())->toBe(2);

    // an order that is not taxed, then one of two tax rates
    $order = (int) DB::table('einvoices')->where('ulid', $ulid)->value('checkout_id');
    pivPlant(fn ($admin) => $admin->update("update billing_checkout_lines set tax_code = 'exempt', vat_rate_bp = 0 where checkout_id = ?", [$order]));
    $open()->set('net', '100000')->set('vat', '5000')->call('adjust')->assertSet('failure.reason', 'untaxed_vat')->assertSee(__('billing.invoice.refusal.untaxed_vat'));
    pivPlant(fn ($admin) => $admin->insert(<<<'SQL'
        insert into billing_checkout_lines (checkout_id, item_id, label, quantity, unit_price_vnd, net_vnd, tax_code, vat_rate_bp)
        select checkout_id, item_id, label, quantity, unit_price_vnd, net_vnd, 'vat', 800 from billing_checkout_lines where checkout_id = ?
        SQL, [$order]));
    $open()->set('net', '100000')->set('vat', '5000')->call('adjust')->assertSet('failure.reason', 'several_rates')->assertSee(__('billing.invoice.refusal.several_rates'));
});

it('requests a replacement with a note of why, kept in the Audit line, or with none', function (): void {
    $staff = pivStaff();
    $ulid = pivGiven($staff, 'C8VJ4MRT', 1234);
    $open = fn (string $of): Testable => pivGroup($staff, Invoices::ISSUED)->call('openReplace', $of)->assertSet('replacing', true);
    $late = $open($ulid);
    $page = $open($ulid)->assertSee('Yêu cầu hóa đơn thay thế · 1C26TBS 00001234')
        ->set('note', str_repeat('a', 501))->call('replace')->assertHasErrors('note')->assertSee(__('billing.invoice.refusal.note_too_long'))->assertDispatched('payments-focus', id: 'inv-note');
    expect(DB::table('einvoices')->count())->toBe(1);
    $page->set('note', ' Sai  tên người mua ')->call('replace')->assertHasNoErrors()->assertSet('replacing', false)
        ->assertDispatched('bs-toast', text: 'Đã yêu cầu hóa đơn thay thế cho 00001234, vẫn theo người mua cũ. Muốn đổi người mua: mở «Chờ xuất», bấm «⋯» ở yêu cầu này, chọn «Sửa người mua».')->assertViewHas('count', 1)->call('replace')->assertNotDispatched('bs-toast');
    expect(pivAudit('replacement_requested')['note'])->toBe('Sai tên người mua')
        ->and(DB::table('einvoices')->where('kind', 'replacement')->where('status', 'requested')->count())->toBe(1);
    $late->call('replace')->assertSet('replacing', true)->assertSet('failure.reason', 'already_replaced')->assertSee(__('billing.invoice.refusal.already_replaced'));

    $open(pivGiven($staff, 'K7M2QX9P', 1235))->call('replace')->assertSet('replacing', false);
    expect(pivAudit('replacement_requested'))->toHaveKey('note', null)->and(DB::table('einvoices')->where('kind', 'replacement')->count())->toBe(2);
});

it('does with an issued invoice only what the open dialog is for', function (): void {
    $staff = pivStaff();
    $ulid = pivGiven($staff, 'C8VJ4MRT', 1234);
    $page = pivGroup($staff, Invoices::ISSUED)->call('openReplace', $ulid)->set('net', '100000')->set('vat', '10000')->set('number', '99')->set('series', 'X')->set('lookupCode', 'BK1');
    foreach (['adjust', 'correct', 'fillLookup', 'saveBuyer', 'record', 'withdraw'] as $other) {
        $page->call($other)->assertSet('replacing', true)->assertSet('failure.reason', '')->assertHasNoErrors();
    }
    expect(fn () => $page->set('given', ['code' => true, 'url' => true]))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(DB::table('einvoices')->count())->toBe(1)->and(DB::table('einvoices')->value('corrected_at'))->toBeNull()->and(DB::table('einvoices')->value('lookup_code'))->toBeNull();
});
