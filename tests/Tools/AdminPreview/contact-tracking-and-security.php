<?php

use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Livewire\Settings\Billing as CustomerBillingPage;
use App\Modules\Admin\Livewire\Settings\Places;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Storefront\Models\ContactClickDaily;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

/** Orders, invoices and the switch of website 1 for «Thanh toán & hóa đơn», each state to its file; the tables are left empty. */
function renderCustomerBillingPreview(string $dir, User $owner, User $member): void
{
    $db = DB::connection('pgsql_admin');
    $clear = static function () use ($db): void {
        $db->statement('truncate billing_accounts, billing_checkouts, subscriptions, billing_items restart identity cascade');
        $db->table('platform_settings')->where('group_name', 'billing')->delete();
    };
    $clear();
    $db->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    $db->table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    TransferAccount::tidy('970436', '0123456789', 'CONG TY DEMO')->save();
    $url = 'http://'.ADMIN_PREVIEW_HOST.'/admin/settings/billing';
    $page = static function (string $name, string $path, ?User $as = null) use ($dir, $owner, $url): string {
        test()->flushSession();
        $html = (string) test()->actingAs($as ?? $owner)->get($url.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);

        return $html;
    };
    expect($page('billing-empty', ''))->toContain(e(__('admin.bl.none')))
        ->and($page('billing-invoices-empty', '?tab=invoices'))->toContain(e(__('admin.bl.inv_none')))
        ->and($page('billing-buyer', '?tab=buyer'))->toContain(e(__('admin.bl.buyer_first')));

    $item = (int) $db->table('billing_items')->insertGetId(['code' => 'service.preview', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $db->table('billing_item_translations')->insert(['item_id' => $item, 'locale' => 'vi', 'name' => 'Nhập nội dung', 'status' => 'source']);
    $paid = ['status' => 'paid', 'received_vnd' => 1_100_000, 'paid_at' => now(), 'applied_at' => now()];
    foreach ([
        'K7M2QX9P' => [],
        'K7M2QX8D' => ['expires_at' => now('Asia/Ho_Chi_Minh')->endOfDay()->utc()],
        'K7M2QX7E' => ['expires_at' => now()->addSeconds(30)],
        'H4N8TRW2' => [...$paid, 'gateway_ref' => 'FT26000001'],
        'H4N8TRW3' => [...$paid, 'gateway_ref' => 'FT26000002', 'received_vnd' => 1_200_000, 'attention' => 'overpaid'],
        'C3V6BMZ5' => ['status' => 'cancelled'],
    ] as $code => $with) {
        // an order is born open: what became of it is written after
        $became = array_diff_key($with, ['expires_at' => true]);
        $born = array_intersect_key($with, ['expires_at' => true]);
        $db->transaction(function () use ($db, $code, $born, $item): void {
            $id = $db->table('billing_checkouts')->insertGetId(['ulid' => (string) Str::ulid(), 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
                'net_vnd' => 1_000_000, 'vat_vnd' => 100_000, 'amount_vnd' => 1_100_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(7), ...$born]);
            $db->table('billing_checkout_lines')->insert(['checkout_id' => $id, 'item_id' => $item, 'label' => 'Nhập nội dung', 'quantity' => 1, 'unit_price_vnd' => 1_000_000, 'net_vnd' => 1_000_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);
        });
        if ($became !== []) {
            $db->table('billing_checkouts')->where('code', $code)->update($became);
        }
    }
    foreach (['H4N8TRW2' => ['status' => 'issued', 'series' => '1C26TBS', 'number' => 1234, 'issued_at' => now(), 'lookup_code' => 'BK7Q2M9XZ', 'lookup_url' => 'https://tracuu.example.test'], 'H4N8TRW3' => []] as $code => $with) {
        $ulid = (string) Str::ulid();
        $db->table('einvoices')->insert(['ulid' => $ulid, 'checkout_id' => $db->table('billing_checkouts')->where('code', $code)->value('id'), 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
            'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => 'An', 'tax_code' => null, 'address' => null, 'invoice_email' => 'an@example.test'])]);
        if ($with !== []) {
            $db->table('einvoices')->where('ulid', $ulid)->update($with);
        }
    }
    test()->travel(31)->seconds();
    expect($page('billing-orders', ''))->toContain('K7M2QX9P', 'C3V6BMZ5')
        ->and($page('billing-invoices', '?tab=invoices'))->toContain('00001234');
    foreach (['waiting' => 'K7M2QX9P', 'today' => 'K7M2QX8D', 'late' => 'K7M2QX7E', 'paid' => 'H4N8TRW2', 'overpaid' => 'H4N8TRW3', 'cancelled' => 'C3V6BMZ5'] as $standing => $code) {
        expect($page('billing-order-'.str_replace('_', '-', $standing), '/orders/'.$code))->toContain('data-bl-standing="'.$standing.'"');
    }
    test()->travelBack();
    expect($page('billing-locked', '', $member))->toContain('data-bl-locked');

    // the payment band above the list of orders, in each of its states
    $made = now()->subDays(3);
    $before = $db->table('tenants')->where('id', 1)->value('plan_id');
    $free = $db->table('plans')->insertGetId(['key' => 'preview-band-trial', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $db->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    $plan = (int) $db->table('billing_items')->insertGetId(['code' => 'plan.preview', 'kind' => 'plan', 'plan_id' => $free, 'recurrence' => 'monthly', 'scope' => 'site']);
    $db->table('billing_item_translations')->insert(['item_id' => $plan, 'locale' => 'vi', 'name' => 'Website doanh nghiệp + Sản phẩm', 'status' => 'source']);
    $running = ['status' => 'active', 'current_period_start' => $made, 'current_period_end' => now()->addMonth()];
    $received = ['status' => 'paid', 'received_vnd' => 548_900, 'paid_at' => now(), 'applied_at' => now(), 'gateway_ref' => 'FT26000003'];
    foreach ([
        'waiting' => [[], []],
        'tomorrow' => [['expires_at' => now('Asia/Ho_Chi_Minh')->addDay()->setTime(12, 0)->utc()], []],
        'today' => [['expires_at' => now('Asia/Ho_Chi_Minh')->endOfDay()->utc()], []],
        'late' => [['status' => 'expired', 'expires_at' => now()->subHour()], []],
        'paid' => [$received, $running],
        'overpaid' => [[...$received, 'received_vnd' => 600_000, 'attention' => 'overpaid'], $running],
        'over' => [['status' => 'cancelled'], ['status' => 'expired']],
        'state' => [[], []],
    ] as $state => [$order, $subscription]) {
        $db->transaction(function () use ($db, $made, $plan, $order, $subscription): void {
            $db->statement('set local session_replication_role = replica');
            $db->table('billing_checkouts')->where('purpose', 'new')->delete();
            $db->table('subscriptions')->delete();
            $id = $db->table('subscriptions')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $plan, 'kind' => 'plan', 'quantity' => 1,
                'cycle' => 'monthly', 'status' => 'pending', 'created_at' => $made, ...$subscription]);
            $checkout = $db->table('billing_checkouts')->insertGetId(['ulid' => (string) Str::ulid(), 'code' => 'K7M2QX9A', 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $id, 'purpose' => 'new', 'cycle' => 'monthly',
                'net_vnd' => 499_000, 'vat_vnd' => 49_900, 'amount_vnd' => 548_900, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
                'created_at' => $made, 'expires_at' => now()->addDays(4), 'opened_xact' => $db->raw("'1'::xid8"), ...$order]);
            // no foreign key acts here: the invoice of the state before goes by hand
            $db->table('einvoices')->whereNotIn('checkout_id', $db->table('billing_checkouts')->select('id'))->delete();
            if (($order['status'] ?? '') === 'paid') {
                $db->table('einvoices')->insert(['ulid' => (string) Str::ulid(), 'checkout_id' => $checkout, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
                    'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => 'An', 'tax_code' => null, 'address' => null, 'invoice_email' => 'an@example.test'])]);
            }
        });
        expect($page('payment-band-'.$state, '', $state === 'state' ? $member : null))->toContain('data-payment-state="'.$state.'"');
    }
    $db->table('tenants')->where('id', 1)->update(['plan_id' => $before]);
    $db->transaction(function () use ($db, $free, $plan): void {
        $db->statement('set local session_replication_role = replica');
        $db->table('billing_checkouts')->where('purpose', 'new')->delete();
        $db->table('einvoices')->whereNotIn('checkout_id', $db->table('billing_checkouts')->select('id'))->delete();
        $db->table('subscriptions')->delete();
        $db->table('billing_item_translations')->where('item_id', $plan)->delete();
        $db->table('billing_items')->where('id', $plan)->delete();
        $db->table('plans')->where('id', $free)->delete();
    });

    // the form as it answers: every field refused, and while the save is under way
    Queue::fake();
    $form = (string) file_get_contents($dir.'/billing-buyer.html');
    foreach ([
        'billing-buyer-errors' => [['buyer_kind' => 'company'], 'aria-invalid="true"'],
        'billing-buyer-saving' => [['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Hà Nội', 'invoice_email' => 'ketoan@anvinh.test'], 'wire:poll'],
    ] as $name => [$typed, $shows]) {
        $html = app(Tenancy::class)->enter(1, function () use ($owner, $typed): string {
            $state = Livewire::actingAs($owner->fresh() ?? $owner)->test(CustomerBillingPage::class)->set('tab', 'buyer');
            foreach ($typed as $field => $value) {
                $state->set('form.'.$field, $value);
            }

            return $state->call('save')->html();
        });
        expect(preg_match('~<form wire:submit="save".*?</form>~s', $html, $part))->toBe(1)->and($part[0])->toContain($shows);
        // the browser fills the fields from the page's own stored values, so those are the typed ones too
        $filled = $form;
        foreach ($typed as $field => $value) {
            $was = e((string) json_encode($field === 'buyer_kind' ? 'person' : ''));
            $filled = str_replace('&quot;'.$field.'&quot;:'.$was, '&quot;'.$field.'&quot;:'.e((string) json_encode($value)), $filled, $times);
            expect($times)->toBeGreaterThan(0);
        }
        file_put_contents($dir.'/'.$name.'.html', (string) preg_replace_callback('~<form wire:submit="save".*?</form>~s', static fn (): string => $part[0], $filled, 1));
    }
    $clear();
}

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // The floating contact buttons: round buttons with a channel of the site's own, then the phone
    // bottom bar with the "Mua hàng" button (the site has two languages, so the language bar shows).
    // SMS is switched on but not filled in: the preview draws its place as an unfinished slot.
    $channels = [
        ['key' => 'phone', 'on' => true, 'value' => '0912345678', 'tips' => ['vi' => 'Gọi ngay']],
        ['key' => 'zalo', 'on' => true, 'value' => '0912345678'],
        ['key' => 'messenger', 'on' => true, 'value' => 'congtydemo'],
        ['key' => 'email', 'on' => false, 'value' => ''],
        ['key' => 'sms', 'on' => true, 'value' => ''],
        ['key' => 'c1', 'on' => true, 'value' => '/lien-he', 'icon' => 'ri-chat-3-line', 'name' => 'Đặt lịch', 'tips' => []],
    ];
    // Then the combined layout (round buttons on a computer, the bar on a phone, "Mua hàng" on) with a few
    // taps counted, "Mua hàng" among them.
    $looks = [
        'floating-contact' => ['theme' => 'vertical', 'layout' => 'vertical'],
        'floating-contact-bar' => ['theme' => 'horizontal', 'layout' => 'horizontal', 'buy' => ['enabled' => true, 'color' => '#f7b84b']],
        'floating-contact-combo' => ['theme' => 'horizontal', 'layout' => 'combo', 'buy' => ['enabled' => true, 'color' => '#f7b84b']],
    ];
    foreach ($looks as $name => $look) {
        if ($name === 'floating-contact-combo') {
            app(Tenancy::class)->enter(1, function (): void {
                ContactClickDaily::query()->create(['day' => now('Asia/Ho_Chi_Minh')->toDateString(), 'channel' => 'zalo', 'placement' => 'bar', 'clicks' => 18]);
                ContactClickDaily::query()->create(['day' => now('Asia/Ho_Chi_Minh')->toDateString(), 'channel' => 'phone', 'placement' => 'floating', 'clicks' => 7]);
                ContactClickDaily::query()->create(['day' => now('Asia/Ho_Chi_Minh')->toDateString(), 'channel' => 'buy', 'placement' => 'bar', 'clicks' => 5]);
            });
        }
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'floating_contact'],
            ['value' => $look + ['enabled' => true, 'position' => 'right', 'offset_x' => 20, 'offset_y' => 24, 'channels' => $channels]]));
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/floating-contact')->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }

    // «Đầu trang & chân trang»: nothing set yet, then a filled top bar and footer. With it,
    // «Địa điểm & chi nhánh»: no place, then the list, then one place open with its fields.
    // Drawn for a super admin: the screen is the platform's alone.
    $platformAdmin = User::factory()->create(['name' => 'Trần Thu Hà']);
    app(PlatformAccess::class)->onPlatform(fn () => $platformAdmin->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    foreach (['site-chrome-empty' => false, 'site-chrome' => true] as $name => $filled) {
        if ($filled) {
            app(Tenancy::class)->enter(1, function (): void {
                SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['top_bar' => ['items' => [
                    ['kind' => 'address', 'text' => ['vi' => 'Xuân Sơn, Sơn Tây, Hà Nội'], 'from' => 'md', 'sync' => false],
                    ['kind' => 'phone', 'sync' => true],
                    ['kind' => 'link', 'text' => ['vi' => 'Bảng giá'], 'url' => '/bang-gia', 'from' => 'lg'],
                ]]]]);
                SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'footer'], ['value' => [
                    'about' => ['vi' => 'Gia công cơ khí chính xác.'], 'copyright' => ['start_year' => 2019], 'credit' => ['label' => 'Bảo Sơn'],
                    'factories' => [
                        ['key' => 'nha-may-1', 'title' => ['vi' => 'NHÀ MÁY 1'], 'address' => ['vi' => app(SiteIdentity::class)->for('vi')['address'] ?? 'Xuân Sơn, Sơn Tây'],   // the head office's: the row reminds of it
                            'area_m2' => 2000, 'approximate' => true],
                        ['key' => 'nha-may-2', 'title' => ['vi' => 'NHÀ MÁY 2']],
                    ],
                ]]);
            });
        }
        $this->flushSession();
        $html = $this->actingAs($platformAdmin)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/header-footer')->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
        $this->flushSession();
        $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/places')->assertOk()->getContent();
        file_put_contents($dir.'/'.($filled ? 'places' : 'places-empty').'.html', $html);
    }
    $open = app(Tenancy::class)->enter(1, static function () use ($owner): string {
        $lw = Livewire::actingAs($owner)->test(Places::class);

        return $lw->call('toggle', $lw->instance()->order[0])->html();
    });
    // the page as it was sent, with the component as it is once a place is open
    file_put_contents($dir.'/places-open.html', (string) preg_replace_callback('~(<main\b[^>]*>).*(</main>)~s', static fn (array $m): string => $m[1].$open.$m[2], $html));

    // "Tích hợp & Theo dõi": Google verified, Bing switched on but empty, Facebook off.
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'verification'], ['value' => [
        'google' => ['on' => true, 'token' => 'abcDEF1234567890abcdEF-_xyz'],
        'bing' => ['on' => true, 'token' => ''],
        'facebook' => ['on' => false, 'token' => ''],
    ]]));
    // and Google Analytics 4 connected, so its «Gửi sự kiện thử» is drawn
    app(Tenancy::class)->enter(1, function (): void {
        SiteIntegration::query()->updateOrCreate(['provider' => 'ga4'], ['enabled' => true, 'public_id' => 'G-8XY2AVML7Q', 'load_strategy' => 'idle']);
        // both live chats: the second one's row says that only one shows
        SiteIntegration::query()->updateOrCreate(['provider' => 'tawk'], ['enabled' => true, 'public_id' => '64f1a2b3c4d5e6f7a8b9c0d1/1habcde', 'load_strategy' => 'facade']);
        SiteIntegration::query()->updateOrCreate(['provider' => 'zalo_oa'], ['enabled' => true, 'public_id' => '1234567890', 'load_strategy' => 'facade']);
        // the webhook with a saved address, so its signing key block is drawn
        SiteIntegration::query()->updateOrCreate(['provider' => 'webhook'], ['enabled' => true, 'secret_last4' => '.com', 'secret_enc' => app(SecretBox::class)->encrypt(
            json_encode(['url' => 'https://hooks.example.com/catch/abc', 'key' => str_repeat('0123456789abcdef', 4)], JSON_THROW_ON_ERROR),
        )]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]]);
    });
    // first on a plan without the tools (the saved ones paused, «Xem gói nâng cấp» for the owner), then with them
    $upsellWas = app(UpgradeInvitation::class)->isOn();
    $mailboxWas = config('support.mailbox');
    try {
        config(['support.mailbox' => 'support@example.test']);
        app(UpgradeInvitation::class)->set(true);
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/integrations')->assertOk()->getContent();
        expect($html)->toContain('data-state="plan-paused"', 'data-paused-chip', 'data-server-lock')->not->toContain('wire:click="sendTest(\'ga4\')"')
            ->and(Str::before(Str::after($html, 'data-state="plan-paused"'), e(__('admin.int.hero_title'))))->toContain('data-plan-lock-cta');
        file_put_contents($dir.'/integrations-paused.html', $html);
    } finally {
        app(UpgradeInvitation::class)->set($upsellWas);
        config(['support.mailbox' => $mailboxWas]);
    }
    enableTrackingIntegrations(1);
    // the privacy page still says no tracking tool is used, so the screen asks to correct it
    $privacy = app(Tenancy::class)->enter(1, function (): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Chính sách bảo mật', 'slug' => 'chinh-sach-bao-mat', 'status' => 'published',
            'body' => ['blocks' => [['type' => 'richtext', 'props' => ['heading' => 'Cookie', 'paragraphs' => ['Website không dùng công cụ theo dõi.']]]]]]);

        return $entry;
    });
    try {
        $this->flushSession();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/integrations')->assertOk()->getContent();
        expect($html)->toContain('Xác minh &amp; Công cụ', 'wire:model.live.blur="tokens.google"', 'wire:click="sendTest(\'ga4\')"', 'data-int-policy-note', 'data-int-chat="both"', '•••• •••• •••• cdef')->not->toContain(str_repeat('0123456789abcdef', 4));
        file_put_contents($dir.'/integrations.html', $html);
    } finally {
        app(Tenancy::class)->enter(1, fn () => $privacy->forceDelete());
        DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', 'tracking.integrations')->delete();
    }

    // "Bảo mật & Nâng cao": maintenance on with words in both languages and a reopen time ahead, as
    // the owner sees it; then the same page «Chỉ xem» for the website's admin.
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => [
        'on' => true,
        'messages' => ['vi' => 'Chúng tôi đang cập nhật chuyên mục sản phẩm để phục vụ bạn tốt hơn.', 'en' => 'We are updating our product pages to serve you better.'],
        'reopens_at' => now()->addDays(2)->startOfHour()->utc()->toIso8601ZuluString(),
        'addresses' => ['203.0.113.0/24', '2001:db8:1234:5678::/64'],
    ]]));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced')->assertOk()->getContent();
    expect($html)->toContain('Chế độ bảo trì', 'wire:model.live.blur="messages.en"', 'Website đang bảo trì', 'Máy vẫn xem được website khi bảo trì');
    file_put_contents($dir.'/advanced.html', $html);
    // the storefront's maintenance page, as «Xem trang khách sẽ thấy» opens it
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced/preview')->assertOk()->getContent();
    expect($html)->toContain('Website đang bảo trì', 'Chúng tôi đang cập nhật chuyên mục sản phẩm', 'sf-404__when');
    file_put_contents($dir.'/advanced-visitor.html', $html);
    // «Mã nhúng thêm»: the question before the first save that turns code on, then the code saved and
    // running (the four boxes, the chip «Đang chạy trên website»), which the admin then sees «Chỉ xem».
    enableTrackingIntegrations(1); // the embed code needs the tools' key, as a paid plan gives
    $asking = app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleCode')->set('code.foot', '<script async src="https://chat.example.vn/widget.js"></script>')
        ->call('save')->assertSet('askCode', true));
    // the harness leaves the snapshot off the root once an action ran: put it back so the browser boots
    // the component, and swap it for the page's own root (from the div carrying its snapshot to the div closing it)
    $advancedWith = function (mixed $lw) use ($owner): string {
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($lw);
        $root = (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $lw->html(), 1);
        expect($root)->toContain('wire:snapshot=');
        $page = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced')->assertOk()->getContent();
        expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*advanced-settings/', $page, $found, PREG_OFFSET_CAPTURE))->toBe(1);
        $from = $found[0][1];
        preg_match_all('~<div\b|</div>~', $page, $tags, PREG_OFFSET_CAPTURE, $from);
        $depth = 0;
        $to = null;
        foreach ($tags[0] as [$tag, $at]) {
            $depth += $tag === '</div>' ? -1 : 1;
            if ($depth === 0) {
                $to = $at + 6;
                break;
            }
        }
        expect($to)->not->toBeNull();

        return substr($page, 0, $from).$root.substr($page, (int) $to);
    };
    // «Bắt buộc thành viên bật xác thực 2 lớp»: off with the owner's own app on, the question with three other
    // members, saved on, and locked while the owner's own app is off; then the account page of a member who must
    // turn the app on first, and the same page with the app on (the chip and the rule line).
    $ownApp = $owner->two_factor_confirmed_at;
    $withoutApp = collect(['admin', 'editor', 'editor'])->map(fn (string $role): User => tap(blockLibraryUser(1, $role), fn (User $member) => $member->forceFill(['two_factor_confirmed_at' => null])->save()));
    $elsewhere = app(Tenancy::class)->enter(1, fn () => User::query()->whereKeyNot([$owner->id, ...$withoutApp->pluck('id')->all()])->whereNull('two_factor_confirmed_at')
        ->whereIn('id', DB::table('model_has_roles')->where('site_id', 1)->pluck('model_id'))->pluck('id'));
    User::query()->whereKey($elsewhere)->update(['two_factor_confirmed_at' => now()]);
    try {
        $owner->forceFill(['two_factor_confirmed_at' => now()])->save();
        $advanced = function () use ($owner): string {
            $this->flushSession();
            app('livewire')->flushState();

            return (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced')->assertOk()->getContent();
        };
        $html = $advanced();
        expect($html)->toContain('data-adv-app-chip="off"', 'Thành viên chưa bật sẽ được hướng dẫn bật')->not->toContain('data-adv-app-own');
        file_put_contents($dir.'/advanced-app-off.html', $html);
        // «Tự khóa màn hình quản trị khi không dùng»: 15 minutes chosen (off and only to be read: advanced*.html).
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'admin_access', 'key' => 'idle_lock'], ['value' => ['minutes' => 15]]));
        $html = $advanced();
        expect($html)->toMatch('/<option value="15"\s+selected/');
        file_put_contents($dir.'/advanced-idle-lock.html', $html);
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'idle_lock')->first()?->delete());
        $asked = $advancedWith(app(Tenancy::class)->enter(1, fn (): mixed => Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleAuthenticator')));
        expect($asked)->toContain('3 thành viên chưa có ứng dụng xác thực.', 'data-adv-app-ask-ok');
        file_put_contents($dir.'/advanced-app-ask.html', $asked);
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'admin_access', 'key' => 'require_authenticator'], ['value' => ['enabled' => true]]));
        $html = $advanced();
        expect($html)->toContain('data-adv-app-chip="on"');
        file_put_contents($dir.'/advanced-app-on.html', $html);
        $member = $withoutApp->first();
        foreach (['account-app-needed' => [null, 'Cần bật xác thực 2 lớp trước khi làm việc trên website này.'], 'account-app-kept' => [now(), 'Bắt buộc trên website này']] as $name => [$app, $words]) {
            $member->forceFill(['two_factor_confirmed_at' => $app])->save();
            $this->flushSession();
            app('livewire')->flushState();
            $html = (string) $this->actingAs($member->fresh())->get('http://'.ADMIN_PREVIEW_HOST.'/admin/account?tab=security')->assertOk()->getContent();
            expect($html)->toContain($words);
            file_put_contents($dir.'/'.$name.'.html', $html);
        }
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('key', 'require_authenticator')->first()?->delete());
        $owner->forceFill(['two_factor_confirmed_at' => null])->save();
        $html = $advanced();
        expect($html)->toContain('data-adv-app-locked', 'data-adv-app-own');
        file_put_contents($dir.'/advanced-app-locked.html', $html);
    } finally {
        app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->whereIn('key', ['idle_lock', 'require_authenticator'])->get()->each->delete());
        $owner->forceFill(['two_factor_confirmed_at' => $ownApp])->save();
        User::query()->whereKey($elsewhere)->update(['two_factor_confirmed_at' => null]);
        app(Tenancy::class)->enter(1, fn () => $withoutApp->each(fn (User $member) => $member->syncRoles([]))); // the members screens list the site's own people only
        $this->flushSession();
        app('livewire')->flushState();
    }
    $ask = $advancedWith($asking);
    expect($ask)->toContain('role="alertdialog"', 'Bật mã nhúng thêm cho website?', 'data-adv-ask-ok');
    file_put_contents($dir.'/advanced-code-ask.html', $ask);
    // «Máy vẫn xem được website khi bảo trì»: two lines that are no address, each told with its number
    $html = $advancedWith(app(Tenancy::class)->enter(1, fn (): mixed => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->set('addresses', "203.0.113.0/24\n113.161.42\n0.0.0.0/0")));
    expect($html)->toContain('Dòng 2: «113.161.42» chưa đúng dạng địa chỉ mạng.', 'Dòng 3: «0.0.0.0/0» là mọi địa chỉ trên internet');
    file_put_contents($dir.'/advanced-seen-bad.html', $html);
    // «Giới hạn nơi được vào trang quản trị»: a row left with a wrong address, then a save refused
    // because the list would lock the owner out (the preview's requests come from 127.0.0.1)
    $html = $advancedWith(app(Tenancy::class)->enter(1, function () use ($owner): mixed {
        $lw = Livewire::actingAs($owner)->test(AdvancedSettings::class)->call('toggleIp')->call('addIpRow');
        $id = $lw->get('ips.1.id');

        return $lw->set('ips.1.address', '113.161.42')->set('ips.1.note', 'Văn phòng Đà Nẵng')->call('touchIp', $id);
    }));
    expect($html)->toContain('chưa đúng dạng địa chỉ mạng', 'Có địa chỉ bạn đang dùng');
    file_put_contents($dir.'/advanced-ip-bad.html', $html);
    $html = $advancedWith(app(Tenancy::class)->enter(1, fn (): mixed => Livewire::actingAs($owner)->test(AdvancedSettings::class)
        ->call('toggleIp')->set('ips.0.address', '198.51.100.0/24')->set('ips.0.note', 'Văn phòng Đà Nẵng')->call('save')));
    expect($html)->toContain('Chưa lưu: danh sách này sẽ chặn chính bạn.', 'Thêm địa chỉ đang dùng');
    file_put_contents($dir.'/advanced-ip-lock.html', $html);
    // saved and on (127.0.0.1 listed, so the preview itself still gets in): advanced-code and
    // advanced-ro below show it as the owner and, «Chỉ xem», as the website's admin
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'admin_access', 'key' => 'ip_limit'], ['value' => [
        'on' => true,
        'entries' => [
            ['address' => '203.0.113.0/24', 'note' => 'Văn phòng Đà Nẵng'],
            ['address' => '127.0.0.1', 'note' => 'Máy bạn đang dùng'],
            ['address' => '2001:db8:1234:5678::/64', 'note' => 'Mạng IPv6 của văn phòng'],
        ],
    ]]));
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'embed_code'], ['value' => [
        'on' => true,
        'code' => [
            'head' => '',
            'body_top' => '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-ABC123" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>',
            'body_end' => '',
            'foot' => "<script async src=\"https://chat.example.vn/widget.js\"></script>\n<script>window.chatId = 'av-01';</script>",
        ],
        'acknowledged_at' => now()->subDay()->utc()->toIso8601ZuluString(),
        'acknowledged_by' => $owner->id,
    ]]));
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced')->assertOk()->getContent();
    expect($html)->toContain('Đang chạy trên website', 'data-adv-code-box="head"', 'data-adv-code-box="foot"', 'Khuyên dùng', 'Đang giới hạn', 'data-adv-ip-row="3"')
        ->not->toContain('<script>window.chatId');
    file_put_contents($dir.'/advanced-code.html', $html);
    $siteAdmin = blockLibraryUser(1, 'admin');
    // «Thanh toán & hóa đơn»: its three tabs empty and with orders, one order in each state, the invoice
    // details refused and being saved, and what a member without the right reads.
    renderCustomerBillingPreview($dir, $owner, $siteAdmin);
    $this->flushSession();
    $html = $this->actingAs($siteAdmin)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/advanced')->assertOk()->getContent();
    expect($html)->toContain('Chỉ xem', 'nên chỉ xem được', 'data-adv-code-box="foot"', 'readonly', 'data-adv-ip-row="3"')->not->toContain('data-adv-ip-remove');
    file_put_contents($dir.'/advanced-ro.html', $html);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'admin_access')->first()?->delete());
    app(Tenancy::class)->enter(1, fn () => $siteAdmin->removeRole('admin')); // the members screens below list the site's own people only
    $this->flushSession();
};
