<?php

use App\Modules\Admin\Livewire\Platform\Payments\Index as PaymentsIndex;
use App\Modules\Admin\Livewire\Platform\Payments\Invoices as PaymentsInvoices;
use App\Modules\Admin\Livewire\Platform\Pricing\Index as PricingIndex;
use App\Modules\Admin\Livewire\Websites\Create as NewWebsitePage;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\RecordInvoiceIssued;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Billing\TransferInstructions;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsiteOrder;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Sites\PaymentRequest;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $top = $preview->top;
    $platform = $preview->platform;
    $operator = $preview->operator;

    // «Giá & bán hàng» on the starting catalog: each tab, then the page with the plan price dialog and
    // the AI pack dialog open (the component, rendered with its dialog open, swapped into the page)
    $this->seed(BillingCatalogSeeder::class);
    foreach (PricingIndex::TABS as $tab) {
        $this->flushSession();
        $html = $this->actingAs($top)->get($platform.'/pricing'.($tab === 'feats' ? '' : '?tab='.$tab))->assertOk()->getContent();
        file_put_contents($dir.'/pricing-'.$tab.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    $planCode = (string) DB::connection('pgsql_admin')->table('billing_items')->where('kind', 'plan')
        ->whereExists(fn ($q) => $q->from('billing_item_prices')->whereColumn('billing_item_prices.item_id', 'billing_items.id')->where('price_vnd', '>', 0))
        ->orderBy('sort_order')->value('code');
    $packCode = (string) DB::connection('pgsql_admin')->table('billing_items')->where('kind', 'ai_pack')->orderBy('sort_order')->value('code');
    $open = [
        'pricing-dialog-plan' => ['prices', Livewire::actingAs($top)->withQueryParams(['tab' => 'prices'])->test(PricingIndex::class)->call('openPlanPrice', $planCode)],
        'pricing-dialog-addon' => ['addons', Livewire::actingAs($top)->withQueryParams(['tab' => 'addons'])->test(PricingIndex::class)->call('openAddon', $packCode)],
        'pricing-dialog-tiers' => ['feats', Livewire::actingAs($top)->test(PricingIndex::class)->call('openTiers', 'feature.lang')],
        // a price typed below the tier: the row's chip, and the dialog on the tier to put right
        'pricing-dialog-tiers-below' => ['feats', Livewire::actingAs($top)->test(PricingIndex::class)->set('featPrice.feature:lang', '120000')->call('openTiers', 'feature.lang')],
    ];
    // after a call the component is drawn without its snapshot, and without one its dialogs do not open in a browser
    $swapIn = function (string $name, string $base, string $key, Testable $component) use ($dir): void {
        $snapshot = $component->snapshot;
        $drawn = (string) preg_replace('/^\s*<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $component->html(), 1);
        expect($drawn)->toContain('wire:snapshot=');
        $page = HTMLDocument::createFromString((string) file_get_contents($dir.'/'.$base.'.html'), LIBXML_NOERROR);
        $part = HTMLDocument::createFromString('<!doctype html><body>'.$drawn, LIBXML_NOERROR);
        $was = null;
        foreach ($page->getElementsByTagName('div') as $div) {
            if (str_contains((string) $div->getAttribute('wire:snapshot'), '"name":"'.$key.'"')) {
                $was = $div;
                break;
            }
        }
        $now = $part->body?->firstElementChild;
        expect($was)->not->toBeNull()->and($now)->not->toBeNull();
        $was?->replaceWith($page->importNode($now, true));
        file_put_contents($dir.'/'.$name.'.html', $page->saveHtml());
    };
    foreach ($open as $name => [$tab, $component]) {
        $swapIn($name, 'pricing-'.$tab, 'admin.platform.pricing.index', $component);
    }

    // «Tạo website mới»: ordering not open, the details, the plans, the confirmation, a refusal, a run under way
    // and the order to pay
    $newDb = DB::connection('pgsql_admin');
    $newClosed = $newDb->table('plans')->where('is_active', false)->pluck('id')->all();
    $newOwnerWas = $newDb->table('tenants')->where('id', 1)->value('owner_user_id');
    $newDb->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    $newPage = function (string $name) use ($owner, $dir): void {
        $this->flushSession();
        file_put_contents($dir.'/'.$name.'.html', (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/websites/new')->assertOk()->getContent());
    };
    $newPage('new-website-closed');
    $newDb->table('plans')->whereIn('id', $newClosed)->update(['is_active' => true]);
    $newDb->table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => 'checkout_enabled'], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 'BSW')->save();
    // two websites whose look can be copied, whatever the preview made so far
    $newOther = $newDb->table('sites')->where('tenant_id', 1)->whereNull('deleted_at')->whereIn('status', ['active', 'paused'])->count() > 1 ? null
        : (int) $newDb->table('sites')->insertGetId(['ulid' => (string) str()->ulid(), 'tenant_id' => 1, 'name' => 'Bảo Sơn Xây dựng', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $newPage('new-website-1');
    expect(substr_count((string) file_get_contents($dir.'/new-website-1.html'), 'Giống website «'))->toBeGreaterThanOrEqual(2);
    if ($newOther !== null) {
        $newDb->table('sites')->where('id', $newOther)->delete();
    }
    $newOrder = new PaidWebsiteOrder(website: (string) Str::ulid(), name: 'Chi nhánh Đà Nẵng', address: 'chi-nhanh-da-nang.'.config('tenancy.primary_base'), order: (string) Str::ulid(),
        code: 'K7M2QX9P', cycle: 'monthly', labels: ['Website doanh nghiệp'], netVnd: 299_000, vatVnd: 29_900, amountVnd: 328_900, expiresAt: now()->addDays(7)->toImmutable(), late: false,
        websiteOpen: true, standing: 'waiting', lateUntil: now()->addDays(14)->toImmutable(), renewable: false, title: 'Mua gói Website doanh nghiệp',
        transfer: new TransferInstructions('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 328_900, 'BSW K7M2QX9P'), qrText: 'x', qrSvg: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"><path d="M0 0h3v3H0zM6 0h3v3H6zM0 6h3v3H0z"/></svg>');
    foreach (['new-website-2' => null, 'new-website-2-custom' => null, 'new-website-3' => null, 'new-website-3-custom' => null, 'new-website-refused' => PaidWebsiteRun::FAILED, 'new-website-running' => PaidWebsiteRun::MAKING, 'new-website-pay' => PaidWebsiteRun::DONE] as $name => $state) {
        $starter = Mockery::mock(PaidWebsiteStarter::class);
        $starter->allows('waiting')->andReturnUsing(static fn ($user, ?string $order = null): ?PaidWebsiteOrder => $order === null ? null : $newOrder);
        $newRun = new PaidWebsiteRun((string) Str::ulid(), $state ?? PaidWebsiteRun::WAITING, $newOrder->order, $state === PaidWebsiteRun::FAILED ? PaidWebsiteRefused::ERROR : null);
        $starter->allows('start')->andReturn($newRun);
        $starter->allows('run')->andReturn($newRun);
        $starter->allows('trialRefusal')->with(Mockery::any(), 'chi-nhanh-da-nang.'.config('tenancy.primary_base'))->andReturn(null);
        app()->instance(PaidWebsiteStarter::class, $starter);
        $drawn = app(Tenancy::class)->enter(1, function () use ($owner, $name, $state): Testable {
            $page = Livewire::actingAs($owner->fresh() ?? $owner)->test(NewWebsitePage::class)->set('name', 'Chi nhánh Đà Nẵng')->call('next');
            // plan.biz without its projects: a reduction, and the tip that leads back to it
            $page = str_ends_with($name, '-custom') ? $page->set('planCode', 'plan.biz')->set('choice.feature:proj', 0)->assertSet('own', true) : $page;
            $page = str_starts_with($name, 'new-website-2') ? $page : $page->call('next')->set('company', true)->set('companyName', 'Công ty TNHH Bảo Sơn')
                ->set('companyTax', '0101234567')->set('companyAddress', 'Số 1 Tràng Tiền, Hà Nội')->set('companyEmail', 'ketoan@baoson.test');

            return $state === null ? $page : $page->call('press');
        });
        $swapIn($name, 'new-website-1', 'admin.websites.create', $drawn);
    }
    // the payment request: twelve lines, a promotion, and long names that wrap, the buyer's too
    $paperLines = array_map(static fn (int $n): array => ['label' => $n === 1 ? 'Website doanh nghiệp nhiều trang, có tin tức, tuyển dụng và danh mục sản phẩm theo từng ngành hàng' : "Tính năng thêm số {$n}", 'amount' => 100_000 * $n], range(1, 12));
    $paperOrder = new PaidWebsiteOrder(website: (string) Str::ulid(), name: 'Công ty Cổ phần Đầu tư Xây dựng và Thương mại Dịch vụ Kỹ thuật Miền Trung, chi nhánh Đà Nẵng', address: null, order: $newOrder->order,
        code: 'K7M2QX9P', cycle: 'monthly', labels: array_column($paperLines, 'label'), netVnd: 7_500_000, vatVnd: 750_000, amountVnd: 8_250_000, expiresAt: now()->addDays(7)->toImmutable(), late: false,
        websiteOpen: false, standing: 'waiting', lateUntil: now()->addDays(14)->toImmutable(), renewable: false, title: 'Mua gói tùy chỉnh',
        transfer: new TransferInstructions('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 8_250_000, 'BSW K7M2QX9P'), qrText: 'x', qrSvg: $newOrder->qrSvg,
        request: new PaymentRequest('Công ty Trách nhiệm hữu hạn Một thành viên Thử Nghiệm Giải pháp Công nghệ và Truyền thông', '0109999999-001', 'Tầng 12, Tòa nhà Thử Nghiệm, số 123 Đường Mẫu Kéo Dài, Phường Ví Dụ, Quận Minh Họa, Thành phố Hồ Chí Minh', now()->toImmutable(), $paperLines, 300_000, 1000,
            ['name' => 'Công ty Trách nhiệm hữu hạn Sản xuất Thương mại và Dịch vụ Xuất nhập khẩu Khách Hàng Thử', 'tax_code' => '0108888888-002', 'address' => 'Lô 45, Đường số 6, Khu công nghiệp Minh Họa mở rộng, Xã Ví Dụ, Huyện Mẫu, Tỉnh Bà Rịa - Vũng Tàu']));
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->allows('waiting')->andReturn($paperOrder);
    app()->instance(PaidWebsiteStarter::class, $starter);
    $swapIn('new-website-print', 'new-website-1', 'admin.websites.create', app(Tenancy::class)->enter(1, fn (): Testable => Livewire::actingAs($owner->fresh() ?? $owner)->test(NewWebsitePage::class)->call('openSheet')->assertSeeHtml('data-print-sheet')));
    // the free plan: picked, used up, confirmed, and its website made
    foreach (['new-website-2-free' => null, 'new-website-2-free-used' => PaidWebsiteRefused::TRIAL_USED, 'new-website-3-free' => null, 'new-website-free-made' => null] as $name => $off) {
        $starter = Mockery::mock(PaidWebsiteStarter::class);
        $starter->allows('waiting')->andReturn(null);
        $starter->allows('trialRefusal')->with(Mockery::any(), 'chi-nhanh-da-nang.'.config('tenancy.primary_base'))->andReturn($off);
        $newRun = new PaidWebsiteRun((string) Str::ulid(), PaidWebsiteRun::DONE, name: 'Chi nhánh Đà Nẵng', address: 'chi-nhanh-da-nang.'.config('tenancy.primary_base'));
        $starter->allows('start')->andReturn($newRun);
        $starter->allows('run')->andReturn($newRun);
        app()->instance(PaidWebsiteStarter::class, $starter);
        $drawn = app(Tenancy::class)->enter(1, function () use ($owner, $name, $off): Testable {
            $page = Livewire::actingAs($owner->fresh() ?? $owner)->test(NewWebsitePage::class)->set('name', 'Chi nhánh Đà Nẵng')->call('next');
            $page = $off === null ? $page->set('planCode', 'plan.free') : $page->assertSeeHtml('data-nw-off="trial_used"');
            $page = str_starts_with($name, 'new-website-2') ? $page : $page->call('next')->assertSeeHtml('data-nw-free');

            return $name === 'new-website-free-made' ? $page->call('press')->assertSeeHtml('data-nw-opened') : $page;
        });
        $swapIn($name, 'new-website-1', 'admin.websites.create', $drawn);
    }
    app()->forgetInstance(PaidWebsiteStarter::class);
    // the services under the plans, two of them ticked
    $newServices = app(Tenancy::class)->enter(1, fn (): Testable => Livewire::actingAs($owner->fresh() ?? $owner)->test(NewWebsitePage::class)
        ->set('name', 'Chi nhánh Đà Nẵng')->call('next')->set('services', ['service.write', 'service.domain'])->assertSee('Dịch vụ thêm'));
    $swapIn('new-website-2-services', 'new-website-1', 'admin.websites.create', $newServices);
    // a member who may not order, with the request to the account owner
    $newMember = blockLibraryUser(1, 'editor');
    $newGate = app(Tenancy::class)->enter(1, fn (): Testable => Livewire::actingAs($newMember)->test(NewWebsitePage::class)->assertSeeHtml('data-nw-ask'));
    $swapIn('new-website-gate-ask', 'new-website-1', 'admin.websites.create', $newGate);
    // gone again: a website holds a limited number of people, and later states invite more
    $newDb->table('model_has_roles')->where('model_type', User::class)->where('model_id', $newMember->id)->delete();
    $newDb->table('plans')->whereIn('id', $newClosed)->update(['is_active' => false]);
    $newDb->table('platform_settings')->where('group_name', 'billing')->whereIn('key', ['checkout_enabled', TransferAccount::KEY])->delete();
    $newDb->table('tenants')->where('id', 1)->update(['owner_user_id' => $newOwnerWas]);

    // «Xác nhận tiền đã về»: nothing waiting, the queue (due in days, today, late), nothing found, a member who
    // only reads, then what waits for staff, each dialog with its refusals, and what a recorded payment did
    $payments = function (string $name, User $who, string $query = '') use ($platform, $dir): void {
        $this->flushSession();
        $html = $this->actingAs($who)->get($platform.'/payments'.$query)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    };
    $payments('payments-empty', $top);
    $payments('payments-review-empty', $top, '?tab=review');
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 'BSW')->save();
    $service = (int) DB::table('billing_items')->insertGetId(['code' => 'preview.setup', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $orders = [];
    foreach (['P9ZD3KEV' => 11, 'H4TR8WNA' => 7, 'Q2WN6HTA' => 1, 'M3XF7Q2B' => 1, 'K7M2QX9P' => 0] as $code => $days) {
        $orders[$code] = (string) Str::ulid();
        $made = now()->subDays($days)->subMinutes(5);
        DB::transaction(function () use ($service, $orders, $code): void {
            $checkout = (int) DB::table('billing_checkouts')->insertGetId([
                'ulid' => $orders[$code], 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service', 'net_vnd' => 2_400_000, 'vat_vnd' => 240_000,
                'amount_vnd' => 2_640_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(7),
            ]);
            DB::table('billing_checkout_lines')->insert(['checkout_id' => $checkout, 'item_id' => $service, 'label' => 'Dịch vụ', 'quantity' => 1,
                'unit_price_vnd' => 2_400_000, 'net_vnd' => 2_400_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);
        });
        backdateCheckout($orders[$code], $made, $made->copy()->addDays(7));
    }
    app(CancelCheckout::class)->handle($top, $orders['Q2WN6HTA']);
    app(ConfirmPayment::class)->handle($top, $orders['Q2WN6HTA'], 299_000, 'FT26357M1B', now());
    app(ConfirmPayment::class)->handle($top, $orders['M3XF7Q2B'], 2_700_000, 'FT26357M2C', now());
    $payments('payments', $top);
    $payments('payments-none-found', $top, '?q=2.650.000');
    $payments('payments-closed', $top, '?tab=closed');
    $payments('payments-review', $top, '?tab=review');
    $payments('payments-read-only', $operator);
    $desk = fn (): Testable => Livewire::actingAs($top)->test(PaymentsIndex::class);
    $typed = fn (string $amount, string $reference): Testable => $desk()->call('openRecord', $orders['K7M2QX9P'])
        ->set('receivedAt', now('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'))->set('amount', $amount)->set('reference', $reference)->call('record');
    foreach ([
        'payments-record' => $desk()->call('openRecord', $orders['K7M2QX9P']),
        'payments-record-errors' => $typed('0', 'ghi chú')->assertHasErrors(['amount', 'reference']),
        'payments-record-less' => $typed('2.520.000', 'FT1')->assertSee(__('admin.payments.result_under', ['amount' => '2.640.000 ₫'])),
        'payments-settle' => $desk()->call('openSettle', 'item:'.DB::table('billing_attention_items')->where('kind', 'transfer')->value('ulid'))->set('way', 'dismiss')->call('settle')->assertHasErrors('note'),
        'payments-recorded' => $typed('2.700.000', 'FT2')->assertSet('recording', false),
    ] as $name => $component) {
        $swapIn($name, 'payments', 'admin.platform.payments.index', $component);
    }
    // the other three: money moved to an order of the same customer due exactly that, an excess, invoice details refused
    $orders['R5KT8MWD'] = (string) Str::ulid();
    DB::transaction(function () use ($service, $orders): void {
        $checkout = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $orders['R5KT8MWD'], 'code' => 'R5KT8MWD', 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service', 'net_vnd' => 271_818, 'vat_vnd' => 27_182,
            'amount_vnd' => 299_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(5),
        ]);
        DB::table('billing_checkout_lines')->insert(['checkout_id' => $checkout, 'item_id' => $service, 'label' => 'Dịch vụ', 'quantity' => 1,
            'unit_price_vnd' => 271_818, 'net_vnd' => 271_818, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);
    });
    $waits = fn (string $kind): string => 'item:'.DB::table('billing_attention_items')->where('kind', $kind)->whereNull('resolved_at')->value('ulid');
    foreach ([
        'payments-move' => $desk()->call('openSettle', $waits('transfer'))->set('way', 'move')->call('settle')->assertHasErrors('receivedAt'),
        'payments-overpaid' => $desk()->call('openSettle', 'order:'.$orders['M3XF7Q2B'])->assertSee(__('admin.payments.over_only')),
        'payments-buyer' => $desk()->call('openBuyer', $waits('buyer_details'))->set('buyer.buyer_kind', 'company')->set('buyer.tax_code', '010123456')->call('saveBuyer')->assertHasErrors('buyer.tax_code'),
    ] as $name => $component) {
        $swapIn($name, 'payments', 'admin.platform.payments.index', $component);
    }

    // the tab «Hóa đơn»: nothing waiting, then an original, one that failed, an adjustment that may be issued and one
    // that waits its turn; the two dialogs with their refusals, and what recording one did
    DB::connection('pgsql_admin')->statement('truncate einvoices cascade');
    $payments('payments-invoices-empty', $top, '?tab=invoices');
    $invoice = function (string $code, int $hours, array $more = [], string $buyer = 'Công ty TNHH An Vinh'): string {
        DB::table('einvoices')->insert($more + [
            'ulid' => $ulid = (string) Str::ulid(), 'checkout_id' => DB::table('billing_checkouts')->where('code', $code)->value('id'), 'kind' => 'original', 'provider' => 'bkav',
            'status' => 'requested', 'created_at' => now()->subHours($hours),
            'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => $buyer, 'invoice_email' => 'ketoan@preview.test'], JSON_UNESCAPED_UNICODE),
        ]);

        return $ulid;
    };
    foreach (['C8VJ4MRT', 'T6PW2KXN', 'Y9HD5ZBA', 'Q5RB8MZH'] as $code) {
        $order = DB::transaction(function () use ($service, $code): int {
            $checkout = (int) DB::table('billing_checkouts')->insertGetId(['ulid' => (string) Str::ulid(), 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
                'net_vnd' => 2_400_000, 'vat_vnd' => 240_000, 'amount_vnd' => 2_640_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(7)]);
            DB::table('billing_checkout_lines')->insert(['checkout_id' => $checkout, 'item_id' => $service, 'label' => 'Dịch vụ', 'quantity' => 1,
                'unit_price_vnd' => 2_400_000, 'net_vnd' => 2_400_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);

            return $checkout;
        });
        DB::update("update billing_checkouts set status = 'paid', gateway_ref = ?, received_vnd = amount_vnd, paid_at = now(), applied_at = now() where id = ?", ['FT'.$code, $order]);
    }
    $issued = $invoice('C8VJ4MRT', 0);
    app(RecordInvoiceIssued::class)->handle($top, $issued, '1C26TBS', 1234, CarbonImmutable::now());
    $of = ['kind' => 'adjustment', 'replaces_id' => DB::table('einvoices')->where('ulid', $issued)->value('id')];
    $waiting = $invoice('T6PW2KXN', 49);
    DB::table('einvoices')->where('ulid', $invoice('Y9HD5ZBA', 26, buyer: 'Nguyễn Minh Thư'))->update(['status' => 'failed']);
    $adjusted = $invoice('C8VJ4MRT', 0, [...$of, 'adjust_net_vnd' => 100_000, 'adjust_vat_vnd' => 10_000]);
    $invoice('C8VJ4MRT', 0, [...$of, 'adjust_net_vnd' => -100_000, 'adjust_vat_vnd' => -10_000]);
    $payments('payments-invoices', $top, '?tab=invoices');
    $payments('payments-invoices-read-only', $operator, '?tab=invoices');
    $payments('payments-invoices-issued', $top, '?tab=invoices&group=issued');
    $payments('payments-invoices-withdrawn-empty', $top, '?tab=invoices&group=withdrawn');
    $queue = fn (): Testable => Livewire::actingAs($top)->test(PaymentsInvoices::class);
    $entered = fn (string $series, string $at): Testable => $queue()->call('openIssue', $waiting)->set('series', $series)->set('number', '00001301')
        ->set('issuedAt', $at)->set('lookupUrl', $series === '1C26TBS' ? '' : 'http://tracuu.bkav.test')->call('record');
    // the dialogs of an issued invoice: one with no lookup value, no adjustment and no replacement yet
    $plain = $invoice('Q5RB8MZH', 30, buyer: 'Nguyễn Minh Thư');
    app(RecordInvoiceIssued::class)->handle($top, $plain, '1C26TBS', 1233, CarbonImmutable::now());
    // the buyer of the invoice that waits is changed by someone else while its number is being entered
    $changed = function () use ($queue, $waiting): Testable {
        $open = $queue()->call('openIssue', $waiting)->set('series', '1C26TBS')->set('number', '00001301')->set('issuedAt', now('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'));
        $queue()->call('openBuyer', $waiting)->set('buyer.buyer_kind', 'company')->set('buyer.buyer_name', 'Công ty Cổ phần Cơ khí Chính xác Hải Long')->set('buyer.tax_code', '0101234567')
            ->set('buyer.address', 'Số 8 Lê Văn Lương, Thanh Xuân, Hà Nội')->set('buyer.invoice_email', 'ketoan@preview.test')->call('saveBuyer')->assertHasNoErrors();

        return $open->call('record')->assertSet('failure.reason', 'changed');
    };
    $row = fn (string $open): Testable => $queue()->set('group', PaymentsInvoices::ISSUED)->call($open, $plain);
    foreach ([
        'payments-invoices-issue' => $queue()->call('openIssue', $adjusted)->assertSet('issuing', true),
        'payments-invoices-issue-errors' => $entered('1C26 TBS-XYZ12345', now('Asia/Ho_Chi_Minh')->addHour()->format('Y-m-d\TH:i'))->assertHasErrors(['series', 'issuedAt', 'lookupUrl']),
        'payments-invoices-withdraw' => $queue()->call('openWithdraw', $adjusted)->call('withdraw')->assertHasErrors('reason'),
        'payments-invoices-not-found' => $queue()->set('group', PaymentsInvoices::ISSUED)->set('search', '00009999')->assertSee(__('admin.payments.inv_search_clear')),
        'payments-invoices-fill' => $row('openFill')->call('fillLookup')->assertSet('failure.reason', 'nothing_to_fill'),
        'payments-invoices-correct' => $row('openCorrect')->call('correct')->assertSet('failure.reason', 'nothing_to_correct'),
        'payments-invoices-adjust' => $row('openAdjust')->set('direction', 'up')->set('net', '100.000')->call('adjust')->assertHasErrors('vat'),
        'payments-invoices-replace' => $row('openReplace')->assertSet('replacing', true),
        'payments-invoices-buyer' => $queue()->call('openBuyer', $waiting)->set('buyer.buyer_kind', 'company')->set('buyer.tax_code', '010123456')->call('saveBuyer')->assertHasErrors('buyer.tax_code'),
        'payments-invoices-issue-buyer-changed' => $changed(),
        'payments-invoices-recorded' => $entered('1C26TBS', now('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'))->assertSet('issuing', false),
    ] as $name => $component) {
        $swapIn($name, 'payments-invoices', 'admin.platform.payments.invoices', $component);
    }
    // read as a page of its own: the menu of its row can be opened in the picture
    $queue()->call('openWithdraw', $adjusted)->set('reason', 'Nhập nhầm, trùng với yêu cầu tăng trước đó.')->call('withdraw')->assertSet('withdrawing', false);
    $payments('payments-invoices-withdrawn', $top, '?tab=invoices&group=withdrawn');
};
