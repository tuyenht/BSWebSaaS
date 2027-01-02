<?php

use App\Modules\Admin\Livewire\Platform\Sites\ConnectionsDialog;
use App\Modules\Admin\Livewire\Platform\Sites\Create as SiteCreate;
use App\Modules\Admin\Livewire\Platform\Sites\Features as SiteFeaturesTab;
use App\Modules\Admin\Livewire\Platform\Sites\Index as SiteList;
use App\Modules\Admin\Livewire\Platform\Sites\ReopenDialog;
use App\Modules\Admin\Livewire\Platform\Sites\StatusDialog;
use App\Modules\Admin\Livewire\Platform\Support\StartDialog;
use App\Modules\Admin\Support\PlatformBrandSettings;
use App\Modules\Admin\Support\PlatformLogo;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\PlatformBrand;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $top = $preview->top;
    $platform = $preview->platform;

    // «Website nền tảng»: the list, one website's overview, its «Tên miền» tab (the console's domain screen inside it)
    // and its «Tính năng» tab
    $siteUlid = trim((string) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('ulid'));
    foreach (['sites' => '/sites', 'site-detail' => '/sites/'.$siteUlid, 'site-domains' => '/sites/'.$siteUlid.'?tab=ten-mien', 'site-features' => '/sites/'.$siteUlid.'?tab=tinh-nang'] as $name => $path) {
        $this->flushSession();
        $html = $this->actingAs($top)->get($platform.$path)->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    }
    // «Ghi đè “…”» open on a limit after a save with a lower value and no reason: the warning that what is
    // there stays, and the reason's error, put in place of the tab on its page (it opens from the browser)
    $this->flushSession();
    $override = Livewire::actingAs($top)->test(SiteFeaturesTab::class, ['ulid' => $siteUlid])
        ->call('edit', 'locales.max')->set('value', '1')->call('save')->assertSet('tried', true);
    $featuresPage = (string) file_get_contents($dir.'/site-features.html');
    // a page with the root of its component $alias (as a pattern) replaced by $root
    $swapRoot = function (string $page, string $alias, string $root): string {
        expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*'.$alias.'/', $page, $found, PREG_OFFSET_CAPTURE))->toBe(1);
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
    // and «Hoàn tác» that could not put the value back: the error message, which stays until it is closed
    $this->flushSession();
    $refused = Livewire::actingAs($top)->test(SiteFeaturesTab::class, [
        'ulid' => $siteUlid,
        'undo' => ['key' => 'locales.max', 'value' => true, 'was' => ['reason' => null, 'by' => null, 'at' => '2026-12-01T03:00:00+00:00']],
    ])->call('undoClear')->assertSet('toastTone', 'error');
    // a tested component's markup with its state put back, so it boots in the browser as it stands
    $withState = function ($component): string {
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($component);
        $root = (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $component->html(), 1);
        expect($root)->toContain('wire:snapshot=');

        return $root;
    };
    foreach (['site-features-edit' => $override, 'site-features-undo-refused' => $refused] as $name => $component) {
        file_put_contents($dir.'/'.$name.'.html', $swapRoot($featuresPage, 'platform\.sites\.features', $withState($component)));
    }
    // «Kết nối Claude Code (MCP)» of the website: its card, and its dialog on the list, on the question before one is
    // stopped, and without a connection
    $admin = DB::connection('pgsql_admin');
    $this->flushSession();
    $connections = fn () => Livewire::actingAs($top)->test(ConnectionsDialog::class, ['ulid' => $siteUlid, 'name' => 'Website'])->call('open')->assertSet('list', 'ready');
    $dialogs = ['site-connections-none' => $withState($connections()->assertSet('rows', []))];
    $applications = [];
    try {
        foreach ([[], ['last_used_at' => now()->subHour()], ['last_used_at' => now()->subDays(2)], ['revoked_at' => now()->subDay(), 'revoked_by_id' => $top->id]] as $n => $grant) {
            $applications[] = $application = (string) str()->uuid7();
            $admin->table('oauth_clients')->insert(['id' => $application, 'name' => 'Claude Code', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => isset($grant['revoked_at'])]);
            $admin->table('oauth_access_tokens')->insert(['id' => str()->random(80), 'user_id' => $top->id, 'client_id' => $application, 'revoked' => isset($grant['revoked_at']), 'expires_at' => $n === 2 ? now()->subDay() : now()->addHour()]);
            $admin->table('mcp_grants')->insert(['ulid' => (string) str()->ulid(), 'site_id' => 1, 'user_id' => $top->id, 'oauth_client_id' => $application, 'scopes' => '{mcp:read,mcp:import,mcp:redirects}', 'created_at' => now()->subDays(3), ...$grant]);
        }
        $connected = str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, (string) $this->actingAs($top)->get($platform.'/sites/'.$siteUlid)->assertOk()->assertSee(trans_choice('admin.psites.mc_count', 2))->getContent());
        $dialogs['site-connections'] = $withState($listed = $connections()->assertSee(__('admin.psites.mc_expired')));
        $dialogs['site-connections-ask'] = $withState($listed->call('ask', $listed->get('rows')[0]['ulid'])->assertSee(__('admin.psites.mc_ask_title')));
        foreach ($dialogs as $name => $open) {
            file_put_contents($dir.'/'.$name.'.html', str_replace('</body>', $open.'</body>', $connected));
        }
    } finally {
        $admin->table('mcp_grants')->whereIn('oauth_client_id', $applications)->delete();
        $admin->table('oauth_clients')->whereIn('id', $applications)->delete();
    }

    // «Tạm ngưng» and «Mở lại»: websites ticked on the list, one suspended with its reason on its page, and the one
    // dialog of both for a website alone, for several, and after a try that left them
    $admin = DB::connection('pgsql_admin');
    $customer = (int) $admin->table('tenants')->insertGetId(['ulid' => (string) str()->ulid(), 'name' => 'Nha khoa An Bình', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $more = [];
    $audits = (int) $admin->table('audit_logs')->max('id');
    try {
        foreach (['Nha khoa An Bình' => 'active', 'Siêu thị điện máy Hoà Bình — chi nhánh Cầu Giấy' => 'active', 'Trường mầm non Hoa Sen' => 'suspended'] as $name => $status) {
            $more[$name] = (string) str()->ulid();
            $admin->table('sites')->insert(['ulid' => $more[$name], 'tenant_id' => $customer, 'name' => $name, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
        [$first, $second, $third] = array_values($more);
        $this->flushSession();
        $staff = fn () => Livewire::actingAs($top)->test(StatusDialog::class);
        $states = [
            'site-suspend' => $withState($staff()->call('open', 'suspend', [$first])->assertSet('isOpen', true)),
            'site-suspend-reason' => $withState($staff()->call('open', 'suspend', [$first])->call('submit')->assertSet('tried', true)),
            'site-suspend-many' => $withState($staff()->call('open', 'suspend', [$first, $second])->assertCount('sites', 2)),
            'site-resume' => $withState($staff()->call('open', 'resume', [$third])->assertSet('isOpen', true)),
        ];
        // the record cannot be written: nothing changes, and the dialog says so
        $real = Audit::getFacadeRoot();
        Audit::swap(new class($real)
        {
            public function __construct(private object $real) {}

            public function recordOrFail(): never
            {
                throw new RuntimeException('The preview lets no change through.');
            }

            /** @param array<int, mixed> $args */
            public function __call(string $method, array $args): mixed
            {
                return $this->real->{$method}(...$args);
            }
        });
        $states['site-suspend-failed'] = $withState($staff()->call('open', 'suspend', [$first, $second])->set('reason', 'Quá hạn thanh toán 45 ngày')->call('submit')->assertSet('failure', 'failed'));
        Audit::swap($real);
        $done = $withState($staff()->call('open', 'suspend', [$first])->set('reason', 'Quá hạn thanh toán 45 ngày')->call('submit')->assertCount('undoable', 1));
        $page = fn (string $path): string => str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, (string) $this->actingAs($top)->get($platform.$path)->assertOk()->getContent());
        $list = $page('/sites');
        foreach ($states as $name => $open) {
            file_put_contents($dir.'/'.$name.'.html', str_replace('</body>', $open.'</body>', $list));
        }
        file_put_contents($dir.'/site-suspended.html', str_replace('</body>', $done.'</body>', $page('/sites/'.$first)));
        // the ticks live in the component, not in the address: its part put in place of the list's on that page
        $ticked = $withState(Livewire::actingAs($top)->test(SiteList::class)->call('togglePick', [$first, $second, $third]));
        file_put_contents($dir.'/sites-ticked.html', $swapRoot($list, 'platform\.sites\.index', $ticked));
    } finally {
        $admin->table('sites')->whereIn('ulid', array_values($more))->delete();
        $admin->table('tenants')->where('id', $customer)->delete();
        $admin->table('audit_logs')->where('id', '>', $audits)->delete();
    }

    // A paused free trial: its group of the list, its page (since when and why), and «Mở lại» open on that page:
    // ready, after a try that failed, and refused because another trial of the customer takes the place
    $admin = DB::connection('pgsql_admin');
    $siteWas = $admin->table('sites')->where('id', 1)->first(['tenant_id', 'plan_id', 'last_admin_seen_at']);
    $ownerWas = $admin->table('tenants')->where('id', $siteWas->tenant_id)->value('owner_user_id');
    $freePlan = (int) $admin->table('plans')->insertGetId(['key' => 'preview-paused', 'name' => 'Dùng thử', 'is_active' => false, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->where('id', 1)->update(['status' => 'paused', 'plan_id' => $freePlan, 'last_admin_seen_at' => now()->subDays(63)]);
    $pausedOn = AuditLog::query()->create(['action' => PauseIdleTrialSites::AUDIT, 'actor_label' => 'console', 'site_id' => 1, 'meta' => ['days' => 60]]);
    $trialKeys = config('billing.trial_claim_keys');
    $trialSibling = 0;
    // a deleted website seen earlier, so the page names this one's last visit
    $seenEarlier = (int) $admin->table('sites')->insertGetId(['ulid' => (string) str()->ulid(), 'tenant_id' => $siteWas->tenant_id, 'name' => 'Website đã xoá', 'status' => 'archived', 'last_admin_seen_at' => now()->subDays(90), 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    try {
        foreach (['sites-paused' => '/sites?status=paused', 'site-detail-paused' => '/sites/'.$siteUlid] as $name => $path) {
            $this->flushSession();
            $html = (string) $this->actingAs($top)->get($platform.$path)->assertOk()->assertSee(__('admin.psites.reopen'))->getContent();
            file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
        }
        $pausedHtml = (string) file_get_contents($dir.'/site-detail-paused.html');
        $this->flushSession();
        $admin->table('tenants')->where('id', $siteWas->tenant_id)->update(['owner_user_id' => $top->id]);
        config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => 'short'], 'previous' => ['version' => 0, 'key' => '']]]);
        $opened = fn () => Livewire::actingAs($top)->test(ReopenDialog::class)->call('open', $siteUlid)->assertSet('isOpen', true);
        $reopens = ['site-reopen' => $withState($opened()->assertSet('failure', ''))];
        $reopens['site-reopen-failed'] = $withState($opened()->set('reason', 'Khách gọi nhờ mở lại để sửa tiếp')->call('submit')->assertSet('failure', 'failed'));
        $trialSibling = (int) $admin->table('sites')->insertGetId(['ulid' => (string) str()->ulid(), 'tenant_id' => $siteWas->tenant_id, 'plan_id' => $freePlan, 'name' => 'Website dùng thử khác', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $reopens['site-reopen-blocked'] = $withState($opened()->assertSet('blocked', 'over_limit'));
        foreach ($reopens as $name => $open) {
            file_put_contents($dir.'/'.$name.'.html', str_replace('</body>', $open.'</body>', $pausedHtml));
        }
    } finally {
        config(['billing.trial_claim_keys' => $trialKeys]);
        $admin->table('sites')->whereIn('id', [$trialSibling, $seenEarlier])->delete();
        $admin->table('tenants')->where('id', $siteWas->tenant_id)->update(['owner_user_id' => $ownerWas]);
        $admin->table('sites')->where('id', 1)->update(['status' => 'active', 'plan_id' => $siteWas->plan_id, 'last_admin_seen_at' => $siteWas->last_admin_seen_at]);
        $admin->table('plans')->where('id', $freePlan)->delete();
        $admin->table('audit_logs')->where('id', $pausedOn->id)->delete();
    }

    // «Đăng nhập hỗ trợ» open on the list (it opens from the browser, never from a URL): ready,
    // back from the website with what went wrong, and locked while the website is paused
    $sitesHtml = (string) file_get_contents($dir.'/sites.html');
    $this->flushSession();
    $ready = Livewire::actingAs($top)->test(StartDialog::class)->call('open', $siteUlid)->assertSet('lock', '');
    expect($ready->get('members'))->not->toBeEmpty();
    $firstMember = (string) $ready->get('member');
    session()->put(StartDialog::PENDING, ['site' => $siteUlid, 'member' => $firstMember, 'reason' => 'Khách nhờ sửa menu chính', 'minutes' => 30, 'until' => now()->addMinutes(5)->getTimestamp()]);
    session()->flash(StartDialog::BACK, 'link_invalid');
    $back = Livewire::actingAs($top)->test(StartDialog::class)->assertSet('failure', 'link_invalid');
    $this->flushSession();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    $locked = Livewire::actingAs($top)->test(StartDialog::class)->call('open', $siteUlid)->assertSet('lock', 'site_inactive');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
    foreach (['support-start' => $ready->html(), 'support-start-back' => $back->html(), 'support-start-locked' => $locked->html()] as $name => $open) {
        file_put_contents($dir.'/'.$name.'.html', str_replace('</body>', $open.'</body>', $sitesHtml));
    }

    // «Tạo website mới»: the first step as it opens; then, the wizard's part rendered in each later state and put in
    // place of the first step's part on that page (its steps are answers kept in the component, not URLs): a new
    // customer with its errors, the name and address, the review, the website made, and the screen of a member
    // who may only look
    // the starting catalog's plans are not on sale yet: on sale here, so a new customer has plans to start on
    $unsold = DB::connection('pgsql_admin')->table('plans')->where('is_active', false)->pluck('id')->all();
    DB::connection('pgsql_admin')->table('plans')->whereIn('id', $unsold)->update(['is_active' => true]);
    $this->flushSession();
    $wizardHtml = $this->actingAs($top)->get($platform.'/sites/new')->assertOk()->getContent();
    file_put_contents($dir.'/site-create.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $wizardHtml));
    $wizardPage = (string) file_get_contents($dir.'/site-create.html');
    expect(preg_match('/<div (?:wire:key="[^"]*" )?wire:snapshot="[^"]*platform\.sites\.create/', $wizardPage, $found, PREG_OFFSET_CAPTURE))->toBe(1);
    $from = $found[0][1];
    preg_match_all('~<div\b|</div>~', $wizardPage, $tags, PREG_OFFSET_CAPTURE, $from);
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
    $customerUlid = (string) DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('ulid');
    $wizardStates = [
        'site-create-new' => fn () => Livewire::actingAs($top)->test(SiteCreate::class)->call('pickMode', 'new')->call('next')->assertSet('step', 1),
        'site-create-name' => fn () => Livewire::actingAs($top)->test(SiteCreate::class)->call('pickCustomer', $customerUlid)
            ->set('step', 3)->set('name', 'Nha khoa Tâm Đức')->assertSet('sub', 'nha-khoa-tam-duc'),
        'site-create-review' => fn () => Livewire::actingAs($top)->test(SiteCreate::class)->call('pickMode', 'new')->set('newName', 'Nha khoa Tâm Đức')
            ->set('newPhone', '0901 234 567')->set('name', 'Nha khoa Tâm Đức')->set('email', 'chu.website@tamduc.vn')->set('ownerName', 'Nguyễn Văn Đức')->set('step', 6),
        'site-create-done' => fn () => Livewire::actingAs($top)->test(SiteCreate::class)->call('pickMode', 'new')->set('newName', 'Nha khoa Tâm Đức')
            ->set('name', 'Nha khoa Tâm Đức')->set('email', 'chu.website@tamduc.vn')->set('step', 6)->call('createSite')->assertSet('done.host', 'nha-khoa-tam-duc.'.config('tenancy.primary_base')),
    ];
    foreach ($wizardStates as $name => $make) {
        $this->flushSession();
        $state = $make();
        $snapshot = (fn () => $this->lastState->getSnapshot())->call($state);
        $root = (string) preg_replace('/^<div wire:id="([^"]+)"/', '<div wire:snapshot="'.e(is_string($snapshot) ? $snapshot : (string) json_encode($snapshot)).'" wire:effects="[]" wire:id="$1"', $state->html(), 1);
        expect($root)->toContain('wire:snapshot=');
        file_put_contents($dir.'/'.$name.'.html', substr($wizardPage, 0, $from).$root.substr($wizardPage, (int) $to));
    }
    DB::connection('pgsql_admin')->table('plans')->whereIn('id', $unsold)->update(['is_active' => false]);

    // «Đăng nhập nhanh»: the platform's face with Google connected and Facebook not yet (its policy
    // addresses configured), then a website's face on the same shared apps.
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef'),
        'oauth.legal.privacy_url' => 'https://baoson.net/chinh-sach-bao-mat', 'oauth.legal.terms_url' => 'https://baoson.net/dieu-khoan']);
    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => '812734-abcxyz.apps.googleusercontent.com',
        'client_secret' => SecretCipher::encrypt('GOCSPX-preview-only'), 'enabled' => true, 'status' => 'ok', 'checked_at' => now()->toIso8601String()]);
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/settings/social')->assertOk()->getContent();
    expect($html)->toContain(e(__('admin.sl.providers_platform')))->not->toContain('GOCSPX-preview-only');
    file_put_contents($dir.'/system-social.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // the platform's «Thông tin»
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/settings/general')->assertOk()->getContent();
    expect($html)->toContain('id="platform-sidebar"', 'data-guide-support');
    file_put_contents($dir.'/system-info.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // the platform's «Đăng nhập & bảo mật»: the switches and the two numbers of the sign-in
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/settings/security')->assertOk()->getContent();
    expect($html)->toContain('id="platform-sidebar"', 'id="ls-pw-min"', 'id="ls-tries"');
    file_put_contents($dir.'/system-login-security.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // the platform's «Thương hiệu trắng»
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/settings/branding')->assertOk()->getContent();
    expect($html)->toContain('id="platform-sidebar"', 'name="wl-color"');
    file_put_contents($dir.'/branding.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // the same page and the others that draw the platform's logo, with a wide and a square one uploaded (drawn
    // here: a mark and the word LOGO); the picture is written into the page, so the preview needs no media host
    foreach (['wide' => [900, 200], 'square' => [400, 400]] as $shape => [$logoWidth, $logoHeight]) {
        $canvas = imagecreatetruecolor($logoWidth, $logoHeight);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        $ink = (int) imagecolorallocate($canvas, 176, 58, 46);
        imagefilledellipse($canvas, intdiv($logoHeight, 2), intdiv($logoHeight, 2), $logoHeight - 20, $logoHeight - 20, $ink);
        $word = imagecreatetruecolor(38, 12);
        imagealphablending($word, false);
        imagefill($word, 0, 0, (int) imagecolorallocatealpha($word, 0, 0, 0, 127));
        imagestring($word, 5, 1, -2, 'LOGO', $shape === 'wide' ? $ink : (int) imagecolorallocate($word, 255, 255, 255));
        $shape === 'wide' ? imagecopyresized($canvas, $word, 230, 20, 0, 0, 640, 170, 38, 12) : imagecopyresized($canvas, $word, 60, 150, 0, 0, 280, 100, 38, 12);
        ob_start();
        imagepng($canvas);
        $png = (string) PlatformLogo::redraw((string) ob_get_clean());
        app(PlatformBrandSettings::class)->save(['logo' => PlatformLogo::key($png)]);
        app()->forgetInstance(PlatformBrand::class);
        $address = e((string) PlatformLogo::url());
        foreach (['branding-logo' => [$platform.'/settings/branding', $top], 'console-logo' => [$platform.'/tenants', $top], 'login-logo' => [$platform.'/login', null], 'error-logo' => [$platform.'/khong-co-trang-nay', null]] as $screen => [$url, $member]) {
            $this->flushSession();
            auth()->forgetGuards();
            $html = (string) ($member === null ? $this->get($url) : $this->actingAs($member)->get($url))->getContent();
            expect($html)->toContain($address);
            file_put_contents($dir.'/'.$screen.'-'.$shape.'.html', str_replace([$platform, $address], ['http://'.ADMIN_PREVIEW_HOST, 'data:image/png;base64,'.base64_encode($png)], $html));
        }
        app(PlatformBrandSettings::class)->save(['logo' => '']);
        app()->forgetInstance(PlatformBrand::class);
    }
    // the console's «Email hệ thống»: the console frame, its own wording
    $this->flushSession();
    $html = $this->actingAs($top)->get($platform.'/settings/email')->assertOk()->getContent();
    expect($html)->toContain('id="platform-sidebar"')->not->toContain('id="admin-sidebar"');
    file_put_contents($dir.'/system-email.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));
    // the console's «Tổng quan»: names waiting, failing and stopped beside the system email not set up; nothing
    // to do; a platform with no customer; every part refused by the database
    $admin = DB::connection('pgsql_admin');
    $mailKept = $admin->table('platform_settings')->where('group_name', 'email')->get()->map(fn (object $row): array => (array) $row)->all();
    $overviewShot = function (string $name) use ($dir, $platform, $top): string {
        Cache::forget('admin:overview:domains:v2');
        Cache::forget('admin:overview:near:v2');
        $this->flushSession();
        $html = (string) $this->actingAs($top)->get($platform.'/')->assertOk()->getContent();
        file_put_contents($dir.'/'.$name.'.html', str_replace($platform, 'http://'.ADMIN_PREVIEW_HOST, $html));

        return $html;
    };
    $admin->table('platform_settings')->where('group_name', 'email')->delete();
    $names = [];
    foreach (['cho-tro.example' => [null, null, 2], 'dang-hong.example' => [40, 3, 40], 'da-ngung.example' => [null, 31, 60]] as $host => [$verified, $failing, $made]) {
        $site = $admin->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $admin->table('tenants')->min('id'), 'code' => 'zv'.str_pad((string) $made, 4, '0'),
            'name' => 'Website '.$host, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $names[] = $site;
        $admin->table('domains')->insert(['site_id' => $site, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => true, 'created_at' => now()->subDays($made), 'updated_at' => now(),
            'verified_at' => $verified === null ? null : now()->subDays($verified), 'failing_since' => $failing === null ? null : now()->subDays($failing)]);
    }
    expect($overviewShot('overview-never-measured'))->toContain('data-ov-group="near-never"');
    foreach ([['media.storage_mb', 1650, 2000], ['locales.max', 4, 5], ['custom_domains.max', 2, 2]] as $i => [$key, $used, $limit]) {
        $admin->table('site_near_limits')->insert(['site_id' => $names[$i], 'feature_key' => $key, 'used' => $used, 'limit_value' => $limit]);
    }
    app(PlatformSettings::class)->put('site_limits', 'measured', ['at' => now()->toIso8601String()]);
    expect($overviewShot('overview'))->toContain('data-ov-group="wait"')->toContain('data-ov-group="broken"')->toContain('data-ov-group="stopped"')->toContain('data-ov-group="near"')->toContain('data-ov-group="mail"');
    // more websites near a limit than one group lists, a very long name among them
    for ($i = 1; $i <= 24; $i++) {
        $site = $admin->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $admin->table('tenants')->min('id'), 'code' => 'zn'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'name' => $i === 24 ? 'Hoàng Long Miền Trung — Thiết bị công nghiệp, vật tư kỹ thuật và dịch vụ bảo trì nhà xưởng' : 'Website '.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $names[] = $site;
        $admin->table('site_near_limits')->insert(['site_id' => $site, 'feature_key' => 'media.storage_mb', 'used' => 1600 + 20 * $i, 'limit_value' => 2000]);
    }
    expect($overviewShot('overview-near-many'))->toContain('data-ov-group="near"')->toContain('data-ov-meta')->toContain('Hoàng Long Miền Trung');
    $admin->table('sites')->whereIn('id', $names)->delete();
    $ownNames = $admin->table('domains')->where('kind', 'custom')->get()->map(fn (object $row): array => (array) $row)->all();
    $admin->table('domains')->where('kind', 'custom')->delete();
    app(PlatformSettings::class)->put('email', 'config', ['provider' => 'gmail', 'method' => 'oauth', 'oauth' => ['provider' => 'google', 'refresh_token' => 'preview']]);
    expect($overviewShot('overview-ok'))->toContain(__('admin.overview.all_ok'));
    $admin->table('domains')->insert($ownNames);
    $admin->table('platform_settings')->where('group_name', 'email')->delete();
    $admin->table('platform_settings')->insert($mailKept);
    $admin->table('platform_settings')->where('group_name', 'site_limits')->delete();
    Cache::put('admin:customers:base-counts:v1', ['all' => 0, 'active' => 0, 'suspended' => 0], 30);
    expect($overviewShot('overview-empty'))->toContain(__('admin.overview.empty_title'));
    Cache::forget('admin:customers:base-counts:v1');
    app()->instance(BoundedRead::class, new class extends BoundedRead
    {
        public function run(Closure $read, int $milliseconds = 3000): mixed
        {
            throw new QueryException('pgsql', 'select 1', [], new PDOException('stopped'));
        }
    });
    expect($overviewShot('overview-error'))->toContain(__('admin.overview.error_title'));
    app()->forgetInstance(BoundedRead::class);
    Cache::forget('admin:overview:domains:v2');
    Cache::forget('admin:overview:near:v2');
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/settings/social')->assertOk()->getContent();
    expect($html)->toContain(e(__('admin.sl.providers_site')));
    file_put_contents($dir.'/social.html', $html);

    $preview->siteUlid = $siteUlid;
};
