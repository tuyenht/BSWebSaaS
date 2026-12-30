<?php

use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Cms\Actions\Menus\SaveMenu;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Storefront\Models\PageViewDaily;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;
use Tests\Tools\AdminPreview\Preview;

/**
 * The website switcher: the dashboard of a person of two websites (`site-switch-2`) and of seven, with the search
 * (`site-switch-7`). The panel's rows are the ones the server answers, put in the page, so it opens without a server.
 * The websites are taken away again: the other screens show a person of one.
 */
function renderSiteSwitcherPreview(string $dir, User $owner): void
{
    $db = DB::connection('pgsql_admin');
    $role = $db->table('model_has_roles')->where(['site_id' => 1, 'model_id' => $owner->id])->first(['role_id', 'model_type', 'model_id']);
    $own = Arr::except((array) $db->table('roles')->find($role->role_id), 'id');
    $names = ['Green Farm Co.', 'MediLab Clinic', 'Nhà hàng Sen Vàng', 'Thời trang Mộc An', 'Nha khoa Hồng Phúc', 'Trung tâm Anh ngữ Bình Minh — Chi nhánh Thủ Đức'];
    $tenant = $db->table('sites')->where('id', 1)->value('tenant_id');
    $made = [];
    foreach ($names as $n => $name) {
        $made[] = $site = (int) $db->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => $name, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('domains')->insert(['site_id' => $site, 'hostname' => Str::slug($name).'.example', 'kind' => 'subdomain', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $db->table('model_has_roles')->insert(['site_id' => $site, 'role_id' => $db->table('roles')->insertGetId(['site_id' => $site] + $own)] + (array) $role);
        if ($n !== 0 && $n !== count($names) - 1) {
            continue;
        }
        app('livewire')->flushState();
        $page = (string) test()->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
        $rows = (string) test()->getJson('http://'.ADMIN_PREVIEW_HOST.'/admin/websites/mine')->assertOk()->assertJsonCount(count($made) + 1, 'sites')->getContent();
        $page = (string) preg_replace('/x-data="bsSiteSwitcher\([^"]*\)"/', 'x-data="bsSiteSwitcher({ url: \'data:application/json;base64,'.base64_encode($rows).'\', lang: \'vi\' })"', $page, 1, $put);
        expect($put)->toBe(1);
        file_put_contents($dir.'/site-switch-'.(count($made) + 1).'.html', $page);
    }
    $db->table('model_has_roles')->whereIn('site_id', $made)->delete();
    $db->table('roles')->whereIn('site_id', $made)->delete();
    $db->table('domains')->whereIn('site_id', $made)->delete();
    $db->table('sites')->whereIn('id', $made)->delete();
}

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;

    // «Thư gần đây» with a sent and a failed mail of today and yesterday, and today's count of the
    // shared outbox («Còn N thư hôm nay»). mail_logs has no foreign key to sites: cleared here.
    $mailDb = DB::connection('pgsql_admin');
    $mailDb->statement('truncate mail_logs, mail_daily restart identity cascade');
    foreach ([[0, 'lead', 'nguyenvanb@congty.vn', 'sent', null], [1, 'password_reset', 'thuha@vidu.vn', 'sent', null], [2, 'invitation', 'sai@dia-chi', 'failed', 'rejected']] as [$days, $kind, $to, $state, $why]) {
        $at = now('UTC')->subDays(min(1, $days))->subMinutes(5 + $days * 20);
        $mailDb->statement('select public.mail_log_month_create(?::date)', [$at->copy()->startOfMonth()->toDateString()]);
        $mailDb->table('mail_logs')->insert(['site_id' => 1, 'kind' => $kind, 'via' => 'platform', 'recipient_count' => 1, 'to_first' => $to, 'status' => $state, 'reason_code' => $why, 'created_at' => $at]);
    }
    $mailDb->table('mail_daily')->insert(['site_id' => 1, 'day' => now('Asia/Ho_Chi_Minh')->toDateString(), 'via' => 'platform', 'sent' => 7, 'failed' => 1, 'held' => 0]);

    // A few entries in mixed states so the list screen shows real rows, not an empty state; the site
    // has two languages and one page is translated, so the rows show both language-chip states.
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $pages = [];
        foreach ([['Trang chủ', 'trang-chu', 'published'], ['Giới thiệu', 'gioi-thieu', 'published'], ['Liên hệ', 'lien-he', 'draft'], ['Tuyển dụng', 'tuyen-dung', 'scheduled']] as [$title, $slug, $status]) {
            $entry = Entry::query()->create(['type' => 'page', 'status' => $status, 'author_id' => $owner->id]);
            $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => $slug, 'status' => 'draft', 'body' => ['blocks' => []]]);
            $pages[$slug] = $entry;
            if ($slug === 'gioi-thieu') {
                $entry->translations()->create(['locale' => 'en', 'title' => 'About us', 'slug' => 'about-us', 'status' => 'draft', 'body' => ['blocks' => []]]);
            }
        }

        // The Trình đơn screen: a main menu in the header (nested, a link with a badge, a page not
        // published yet) and a footer menu, so the tree, the areas and the preview show real rows.
        $menu = app(SaveMenu::class)->handle(null, 'Menu chính');
        $footer = app(SaveMenu::class)->handle(null, 'Menu chân trang');
        MenuAssignment::query()->updateOrCreate(['region_key' => 'primary', 'locale' => 'vi'], ['menu_id' => $menu->id, 'same_as_region' => null]);
        MenuAssignment::query()->updateOrCreate(['region_key' => 'footer', 'locale' => 'vi'], ['menu_id' => $footer->id, 'same_as_region' => null]);
        $add = function (Menu $in, ?MenuItem $parent, array $link, string $label = '', array $meta = []) use (&$position): MenuItem {
            $item = MenuItem::query()->create(['menu_id' => $in->id, 'parent_id' => $parent?->id, 'position' => $position++, 'meta' => $meta, ...$link]);
            if ($label !== '') {
                $item->translations()->create(['locale' => 'vi', 'label' => $label]);
            }

            return $item;
        };
        $position = 0;
        $entry = fn (string $slug): array => ['link_type' => 'entry', 'routable_type' => 'entry', 'routable_id' => $pages[$slug]->id];
        $add($menu, null, ['link_type' => 'dynamic', 'dynamic_key' => 'home']);
        $about = $add($menu, null, $entry('gioi-thieu'), 'Về chúng tôi');
        $add($menu, $about, $entry('tuyen-dung'));
        $add($menu, $about, $entry('lien-he'), 'Liên hệ');
        $add($menu, null, ['link_type' => 'url', 'url' => '/bang-gia'], 'Bảng giá', ['badge' => ['kind' => 'new']]);
        $add($footer, null, $entry('lien-he'), 'Liên hệ');
        // A page that moved after it was linked ("Đã tự sửa đường dẫn"), a page with its own short
        // text ("Lấy từ mô tả trang") and two links whose pages are gone ("Gỡ 2 mục không còn").
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/ve-chung-toi', 'to_path' => '/gioi-thieu', 'entry_id' => $pages['gioi-thieu']->id,
            'created_at' => now()->addMinute(), 'updated_at' => now()->addMinute()]);
        $pages['tuyen-dung']->translations()->where('locale', 'vi')->update(['excerpt' => 'Việc làm kỹ thuật cơ khí chính xác, đào tạo nghề tại xưởng']);
        $add($menu, null, ['link_type' => 'entry', 'routable_type' => 'entry', 'routable_id' => 999998], 'Khuyến mãi cũ');
        $add($menu, null, ['link_type' => 'entry', 'routable_type' => 'entry', 'routable_id' => 999999], 'Tin cũ');
    });

    foreach (ADMIN_PREVIEW_SCREENS as $name => $path) {
        // Each screen is its own request, as Octane serves it: Livewire forgets the @assets it
        // already put in an earlier page's head (the account tabs each link the account styles).
        app('livewire')->flushState();
        $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', $html);
    }

    // «Lượt xem website» with numbers (the plain dashboard above shows it before the first view): 7 days, then
    // the year, a website that began to count four days ago and a range without a view. A press's card is put in place of the page's own.
    $viewsDay = fn (int $ago): string => now('Asia/Ho_Chi_Minh')->subDays($ago)->toDateString();
    app(Tenancy::class)->enter(1, function () use ($viewsDay): void {
        foreach (range(0, 380) as $ago) {
            PageViewDaily::query()->create(['day' => $viewsDay($ago), 'views' => 2600 + ($ago * 7919) % 1900]);
        }
    });
    app('livewire')->flushState();
    $viewsPage = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin')->assertOk()->getContent();
    expect($viewsPage)->toContain('data-bs-lazy="bsViewsChart"');
    file_put_contents($dir.'/dashboard-views.html', $viewsPage);
    renderSiteSwitcherPreview($dir, $owner);
    $viewsCard = '~<section[^>]*data-views-chart>.*?</section>~s';
    foreach (['dashboard-views-30d' => '30d', 'dashboard-views-year' => 'year', 'dashboard-views-since' => '7d', 'dashboard-views-none' => '7d'] as $name => $range) {
        if ($name === 'dashboard-views-none') {
            app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->update(['views' => 0]));
            app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->create(['day' => $viewsDay(20), 'views' => 3]));
        }
        if ($name === 'dashboard-views-since') {
            app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->where('day', '<', $viewsDay(4))->delete());
            app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->update(['views' => DB::raw('views % 4')]));
        }
        $html = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Dashboard::class)->call('setViewsRange', $range)->html());
        expect(preg_match($viewsCard, $html, $card))->toBe(1);
        file_put_contents($dir.'/'.$name.'.html', (string) preg_replace_callback($viewsCard, fn (): string => $card[0], $viewsPage));
    }
    // The year of a website counted since the middle of a month, and the card when its numbers cannot be read.
    app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->delete());
    $viewsSince = now('Asia/Ho_Chi_Minh')->startOfMonth()->subMonths(3)->addDays(14);
    app(Tenancy::class)->enter(1, function () use ($viewsSince): void {
        for ($day = $viewsSince->copy(); $day <= now('Asia/Ho_Chi_Minh'); $day = $day->copy()->addDay()) {
            PageViewDaily::query()->create(['day' => $day->toDateString(), 'views' => 100]);
        }
    });
    $viewsLost = false;
    DB::listen(function ($query) use (&$viewsLost): void {
        if ($viewsLost && str_contains($query->sql, 'page_view_daily')) {
            throw new QueryException('pgsql', $query->sql, [], new RuntimeException('connection lost'));
        }
    });
    foreach (['dashboard-views-first-month' => 'Đếm từ ngày', 'dashboard-views-error' => __('dash.ch_error')] as $name => $says) {
        $viewsLost = $name === 'dashboard-views-error';
        $html = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($owner)->test(Dashboard::class)->call('setViewsRange', 'year')->html());
        expect(preg_match($viewsCard, $html, $card))->toBe(1)->and($card[0])->toContain($says);
        file_put_contents($dir.'/'.$name.'.html', (string) preg_replace_callback($viewsCard, fn (): string => $card[0], $viewsPage));
    }
    $viewsLost = false;
    app(Tenancy::class)->enter(1, fn () => PageViewDaily::query()->delete());

    // The Tùy chọn tab with the owner's own high contrast on: <html data-contrast="high"> from the
    // server, the switch on. Taken off again so every other screen renders with the defaults.
    UserPreferences::set($owner, ['theme', 'contrast'], 'high');
    UserPreferences::reload($owner);
    app('livewire')->flushState();
    $html = (string) $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/account?tab=prefs')->assertOk()->getContent();
    expect($html)->toContain('data-contrast="high"');
    file_put_contents($dir.'/account-prefs-hc.html', $html);
    UserPreferences::forget($owner, ['theme', 'contrast']);
    UserPreferences::reload($owner);

    // Sign-in step two for a member who holds a passkey on this host, signed out and waiting there
    // as Login leaves them: the passkey button first, the code below; with an emailed code, the
    // code waits for «Gửi mã 6 số tới …».
    foreach (['two-factor-passkey' => ['/admin/two-factor/challenge', now()], 'otp-passkey' => ['/admin/otp/challenge', null]] as $name => [$path, $app]) {
        $member = User::factory()->create(['email' => $name.'@'.ADMIN_PREVIEW_HOST, 'two_factor_confirmed_at' => $app]);
        $service = app(PasskeyService::class);
        $service->register($member, ADMIN_PREVIEW_HOST, (new SoftPasskey(ADMIN_PREVIEW_HOST))->create($service->registrationOptions($member, ADMIN_PREVIEW_HOST)), 'Điện thoại');
        app('auth')->forgetGuards();
        app('livewire')->flushState();
        stageSecondStep($member, ADMIN_PREVIEW_HOST);
        $html = (string) $this->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
        expect($html)->toContain(__('auth.step2_pk_use'));
        file_put_contents($dir.'/'.$name.'.html', $html);
    }
};
