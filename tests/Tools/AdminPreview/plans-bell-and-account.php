<?php

use App\Modules\Admin\Livewire\NotificationBell;
use App\Modules\Admin\Livewire\Settings\Domains as DomainSettings;
use App\Modules\Admin\Livewire\WorkflowSettings;
use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\Plan;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $top = $preview->top;
    $platform = $preview->platform;
    $siteUlid = $preview->siteUlid;

    // "Gói & tính năng": three plans (one with a customer on it) as the platform super-admin, who
    // also sees the website types; the same list as a billing operator; and the plan editor.
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate tenant_history restart identity cascade');
    $admin->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
    $billing = User::factory()->withAuthenticatorApp()->create(['name' => 'Phạm Minh Châu']);
    app(PlatformAccess::class)->onPlatform(fn () => $billing->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
    $plans = app(PlatformPlans::class);
    $planKeys = [];
    foreach ([
        ['Cơ bản', true, ['sites.max' => 1, 'locales.max' => 1, 'custom_domains.max' => 0]],
        ['Chuyên nghiệp', true, ['workflow.editorial' => true, 'sites.max' => 3, 'locales.max' => 3, 'custom_domains.max' => 1, 'rbac.custom_roles' => true]],
        ['Doanh nghiệp', false, ['workflow.editorial' => true, 'sites.max' => 10, 'rbac.custom_roles' => true, 'rbac.category_scopes' => true]],
    ] as [$planName, $sold, $grants]) {
        $plans->setFeatures($billing, $made = $plans->create($billing, $planName, $sold), $grants);
        $planKeys[] = $made->key;
    }
    $admin->table('tenants')->update(['plan_id' => Plan::query()->where('key', $planKeys[0])->value('id')]);
    $this->flushSession();
    foreach (['plans' => [$top, '/plans'], 'plans-edit' => [$top, '/plans/'.$planKeys[1]]] as $name => [$who, $path]) {
        app(PlatformAccess::class)->forgetMemo();
        $html = $this->actingAs($who)->get($platform.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    $this->flushSession();
    app(PlatformAccess::class)->forgetMemo();
    $html = $this->actingAs($billing)->get($platform.'/plans')->assertOk()->getContent();
    file_put_contents($dir.'/plans-billing.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    $admin->table('tenants')->update(['plan_id' => null]); // the screens below show the site's own limits, not the plan's

    // The approval workflow settings of one website, one collection on and one off, as the platform
    // super-admin on the console: the stand-alone screen and the website page's «Quy trình duyệt» tab.
    // The console enters the website's context itself, so the page is driven outside any context.
    foreach ([['pv-news', 'Dự án', 'du-an-pv', true], ['pv-jobs', 'Tuyển dụng', 'tuyen-dung-pv', false]] as [$key, $label, $slug, $on]) {
        app(Tenancy::class)->enter(1, function () use ($key, $label, $slug): void {
            $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
            $category->translations()->create(['locale' => 'vi', 'name' => $label, 'slug' => $slug]);
            ContentSection::query()->create(['key' => $key, 'label' => $label, 'entry_type' => 'post', 'taxonomy_id' => $category->id,
                'permission_prefix' => 'entries', 'sort_order' => 1]);
        });
        Livewire::actingAs($top)->test(WorkflowSettings::class, ['ulid' => $siteUlid])
            ->call('save', [['key' => $key, 'template' => 'admin_approval', 'active' => $on, 'from' => ['template' => null, 'active' => false]]])->assertReturned(true);
    }
    foreach (['workflows' => '/sites/'.$siteUlid.'/workflows', 'site-workflow' => '/sites/'.$siteUlid.'?tab=quy-trinh'] as $name => $path) {
        $this->flushSession();
        app(PlatformAccess::class)->forgetMemo();
        $html = $this->actingAs($top)->get($platform.$path)->assertOk()->getContent();
        // every collection's row carries its switch (shown once it has a flow); only "Dự án" is on
        expect(substr_count($html, 'role="switch"'))->toBeGreaterThanOrEqual(2)
            ->and(substr_count($html, 'aria-checked="true"'))->toBe(1)
            ->and($html)->toContain('Dự án', 'Tuyển dụng');
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    expect(file_get_contents($dir.'/site-workflow.html'))->toContain(e(__('admin.psites.wf_save_region')), e(__('admin.psites.wf_lang_note', ['lang' => 'Tiếng Việt'])));

    // The domain screen with its "add a name" dialog open on the first step (the www switch).
    $this->flushSession();
    $page = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/domains')->assertOk()->getContent();
    $open = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(DomainSettings::class)
        ->call('openAdd')->set('addName', 'congtydemo.vn')->assertSet('addOpen', true)->html());
    expect($open)->toContain('role="switch"');
    file_put_contents($dir.'/domains-add.html', str_replace('</body>', $open.'</body>', $page));

    // The top bar's bell with its list already read (design 01 "Thông báo"): the page's bell is swapped
    // for the component after load(), so a click on the bell opens the drawn panel with no server. The
    // plain pages keep the bell unread-but-not-loaded: a click there shows the "Thử lại" card.
    $swapBell = function (string $page, string $bell): string {
        $start = strrpos(substr($page, 0, (int) strpos($page, 'wire:name="admin.notification-bell"')), '<div');
        expect($start)->not->toBeFalse();
        $depth = 0;
        $at = (int) $start;
        do {
            preg_match('~<div[\s>]|</div>~', $page, $tag, PREG_OFFSET_CAPTURE, $at);
            $depth += str_starts_with($tag[0][0], '</') ? -1 : 1;
            $at = $tag[0][1] + strlen($tag[0][0]);
        } while ($depth > 0);

        return substr($page, 0, (int) $start).$bell.substr($page, $at);
    };
    DB::connection('pgsql_admin')->statement('truncate site_notifications restart identity cascade');
    $this->flushSession();
    $bellPage = fn (): string => $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
    // A call's answer carries the component's state beside the HTML: put it back on the root, as the
    // first page does, so Livewire starts the part in the browser.
    $bellLoaded = function () use ($owner): string {
        $bell = app(Tenancy::class)->enter(1, fn (): Testable => Livewire::actingAs($owner)->test(NotificationBell::class)->call('load'));

        return (string) preg_replace('~^<div ~', '<div wire:snapshot="'.e((string) json_encode($bell->snapshot)).'" wire:effects="[]" ', trim($bell->html()), 1);
    };
    file_put_contents($dir.'/bell-empty.html', $swapBell($bellPage(), $bellLoaded()));
    $entryUlid = app(Tenancy::class)->enter(1, fn (): mixed => Entry::query()->value('ulid'));
    $notices = [
        ['lead.new', ['name' => 'Trần Văn Hùng (Công ty Cơ khí Hưng Phát)', 'submission' => (string) str()->ulid()], 12, false],
        ['workflow.pending_review', ['entry' => $entryUlid, 'title' => 'Gia công CNC cho linh kiện ô tô', 'actor' => 'Chị Lan', 'change' => true], 35, false],
        ['system.domain_problem', ['sentence' => 'failing', 'domains' => 'anvinh.vn và www.anvinh.vn', 'until' => '14/10/2026'], 70, false],
        ['workflow.assigned', ['entry' => $entryUlid, 'title' => 'An Vinh đầu tư máy phay 5 trục mới', 'actor' => 'Anh Nam'], 150, false],
        ['workflow.returned', ['entry' => $entryUlid, 'title' => 'Sai số gia công: hiểu đúng để đặt hàng đúng', 'actor' => 'Chị Hà', 'note' => 'Thêm bảng dung sai và một ảnh chi tiết sau gia công.'], 60 * 22, false],
        ['security.two_factor_disabled', ['at' => '08:12 12/11/2026'], 60 * 26, false],
        ['workflow.published', ['entry' => $entryUlid, 'title' => '5 lưu ý khi chọn xưởng gia công CNC', 'actor' => 'Chị Hà'], 60 * 30, true],
        ['security.support_sign_in', ['staff' => 'Lê Hoàng Phúc', 'platform' => 'Bảo Sơn', 'member' => 'Nguyễn Ngọc Anh', 'at' => '10:05 11/11/2026', 'reason' => 'Khách nhờ sửa trình đơn đầu trang'], 60 * 50, true],
    ];
    foreach (array_reverse($notices) as [$kind, $facts, $minutes, $read]) { // oldest first, as they arrive
        DB::connection('pgsql_admin')->table('site_notifications')->insert([
            'ulid' => (string) str()->ulid(), 'site_id' => 1, 'user_id' => $owner->id, 'kind' => $kind, 'data' => json_encode($facts),
            'read_at' => $read ? now() : null, 'created_at' => now()->subMinutes($minutes),
        ]);
    }
    $this->flushSession();
    file_put_contents($dir.'/bell.html', $swapBell($bellPage(), $bellLoaded()));

    // "Thông báo": the same notices on their page (design c-thong-bao), and the console's empty copy.
    $this->flushSession();
    file_put_contents($dir.'/notifications.html', $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/notifications')->assertOk()->getContent());
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/notifications')->assertOk()->getContent();
    file_put_contents($dir.'/notifications-platform.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));

    // «Kết quả tìm kiếm» (board c-ket-qua-tim-kiem): its start, the groups found (the site has two languages,
    // so the language chips show) and nothing found.
    foreach (['search-start' => '', 'search-results' => '?q=trang', 'search-empty' => '?q=zzqx'] as $name => $query) {
        $this->flushSession();
        file_put_contents($dir.'/'.$name.'.html', $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/search'.$query)->assertOk()->getContent());
    }

    // The same page on the console: a customer, a website (found by its domain, with its status) and the
    // staff whose address holds the word, and its start.
    foreach (['search-platform' => '?q=preview', 'search-platform-start' => ''] as $name => $query) {
        $this->flushSession();
        $html = (string) $this->actingAs($top)->get($platform.'/search'.$query)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
        if ($query !== '') {
            expect($html)->toContain('ksg-customers-', 'ksg-sites-', 'ksg-staff-', __('admin.search_page.site_active'));
        }
    }

    // «Tài khoản của tôi» on the console (board 23, plane «Nền tảng»): the profile, and Tùy chọn with
    // the console's note in place of the notification table. Drawn for staff who have not turned the
    // authenticator app on yet: the page they land on, under the board's warning.
    $newcomer = User::factory()->create(['name' => 'Trần Thu Hà']);
    app(PlatformAccess::class)->onPlatform(fn () => $newcomer->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    foreach (['account-platform' => '/account', 'account-platform-prefs' => '/account?tab=prefs'] as $name => $path) {
        $this->flushSession();
        $html = $this->actingAs($newcomer)->get($platform.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
};
