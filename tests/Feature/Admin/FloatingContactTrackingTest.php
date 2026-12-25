<?php

use App\Modules\Admin\Livewire\FloatingContactSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\FloatingContact;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The "Nút liên hệ nổi" screen's «Chi tiết kỹ thuật · cho người chạy quảng cáo» block and its switch
 * «Gửi sự kiện tới công cụ đo lường»: the switch saves `track` through the screen's one save, and the
 * storefront widget carries that flag. Above it, the row that says where a tap goes besides the website's
 * own count: only tools the website's pages really tell, with the way to «Tích hợp & Theo dõi».
 */

const FCT_IDS = ['ga4' => 'G-AAAA1111', 'meta' => '123456789012345', 'tiktok' => 'CABCDEFGHIJ1234567890', 'gads' => 'AW-123456789', 'gtm' => 'GTM-AAAA111'];
const FCT_NONE = 'Chưa kết nối GA4 hay Meta — lượt bấm vẫn được đếm tại đây.';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function fctAdmin(): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @return array<string, mixed>|null */
function fctStored(): ?array
{
    return app(Tenancy::class)->enter(1, fn () => SiteSetting::query()
        ->where('group_name', 'storefront')->where('key', 'floating_contact')->first()?->value);
}

function fctSeed(bool $track): void
{
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'floating_contact', 'value' => [
        'enabled' => true, 'theme' => 'horizontal', 'layout' => 'combo', 'track' => $track,
        'channels' => [['key' => 'phone', 'on' => true, 'value' => '0912345678']],
    ]]));
}

/** Switches the tools $on for website 1, as the «Tích hợp» screen saves them, on its own domain and a plan that has them. */
function fctTools(array $on, string $mode = 'mode'): void
{
    enableTrackingIntegrations(1);
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['kind' => 'custom']);
    app(Tenancy::class)->enter(1, function () use ($on, $mode): void {
        foreach ($on as $tool) {
            SiteIntegration::query()->create(['provider' => $tool, 'enabled' => true, 'public_id' => FCT_IDS[$tool]]);
        }
        SiteSetting::query()->create(['group_name' => 'tracking', 'key' => 'config', 'value' => ['consent_mode' => $mode, 'server_side' => false]]);
    });
}

/** The row's words, its button's and the place of «Tích hợp» it leads to ('' = the top), as the screen opens. */
function fctRow(object $test, User $admin): array
{
    app()->forgetScopedInstances();
    $html = (string) $test->actingAs($admin)->get('http://a.test/admin/settings/floating-contact')->assertOk()->getContent();
    expect(preg_match('~<span id="fc-integ"[^>]*>([^<]*)</span>\s*<a href="([^"]*)"[^>]*>([^<]*)</a>~', $html, $m))->toBe(1)
        ->and($m[2])->toStartWith('http://a.test/admin/settings/integrations');

    return [html_entity_decode($m[1]), $m[3], substr($m[2], strlen('http://a.test/admin/settings/integrations'))];
}

it('names the tools the website’s pages tell of a tap, and those saved that they do not', function (array $tools, string $mode, ?Closure $change, string $says, string $button, string $place): void {
    $admin = fctAdmin();
    fctSeed(true);
    fctTools($tools, $mode);
    if ($change !== null) {
        $change();
    }

    expect(fctRow($this, $admin))->toBe([$says, $button, $place]);
    if ($place !== '') {
        $this->actingAs($admin)->get('http://a.test/admin/settings/integrations')->assertOk()->assertSeeHtml('data-jump="'.substr($place, 1).'"');
    }
})->with([
    'all three' => [['ga4', 'meta', 'tiktok'], 'mode', null, 'Gửi kèm tới GA4, Meta Pixel, TikTok Pixel.', 'Quản lý', '#ga4'],
    'a pixel alone' => [['meta'], 'mode', null, 'Gửi kèm tới Meta Pixel.', 'Quản lý', '#meta'],
    'tools no page tells of a tap' => [['gads', 'gtm'], 'mode', null, FCT_NONE, 'Kết nối', '#tools-analytics'],
    'consent never asked: the pixels never run' => [['ga4', 'meta', 'tiktok'], 'off', null, 'Gửi kèm tới GA4. Đã lưu Meta Pixel, TikTok Pixel nhưng chưa chạy trên website.', 'Quản lý', '#ga4'],
    'no domain of its own: the pixels never run' => [['ga4', 'meta', 'tiktok'], 'mode', fn () => DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['kind' => 'subdomain']), 'Gửi kèm tới GA4. Đã lưu Meta Pixel, TikTok Pixel nhưng chưa chạy trên website.', 'Quản lý', '#ga4'],
    'only a pixel, no domain of its own' => [['meta'], 'mode', fn () => DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['kind' => 'subdomain']), 'Đã lưu Meta Pixel nhưng chưa chạy trên website; lượt bấm vẫn được đếm tại đây.', 'Xem lý do', '#meta'],
    'a plan without the tools' => [['ga4', 'meta'], 'mode', fn () => DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', SiteIntegrations::FEATURE_INTEGRATIONS)->update(['value' => 'false']), 'Đã lưu GA4, Meta Pixel nhưng chưa chạy trên website; lượt bấm vẫn được đếm tại đây.', 'Xem lý do', ''],
    'a plan without the tools, another one saved' => [['gads'], 'mode', fn () => DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', SiteIntegrations::FEATURE_INTEGRATIONS)->update(['value' => 'false']), FCT_NONE, 'Kết nối', ''],
    'a plan without the tools, none saved' => [[], 'mode', fn () => DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', SiteIntegrations::FEATURE_INTEGRATIONS)->update(['value' => 'false']), FCT_NONE, 'Kết nối', ''],
    'a plan without the tools, the tracking setting never saved' => [[], 'mode', function (): void {
        DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', SiteIntegrations::FEATURE_INTEGRATIONS)->update(['value' => 'false']);
        DB::connection('pgsql_admin')->table('site_settings')->where('site_id', 1)->where('group_name', 'tracking')->delete();
    }, FCT_NONE, 'Kết nối', ''],
    'an id no page would print' => [['ga4'], 'mode', fn () => DB::connection('pgsql_admin')->table('site_integrations')->where('site_id', 1)->update(['public_id' => 'UA-1']), FCT_NONE, 'Kết nối', '#tools-analytics'],
    'a tool switched off' => [['ga4'], 'mode', fn () => DB::connection('pgsql_admin')->table('site_integrations')->where('site_id', 1)->update(['enabled' => false]), FCT_NONE, 'Kết nối', '#tools-analytics'],
    'a tracking setting never saved: no page carries a tag' => [['ga4'], 'mode', fn () => DB::connection('pgsql_admin')->table('site_settings')->where('site_id', 1)->where('group_name', 'tracking')->delete(), FCT_NONE, 'Kết nối', '#tools-analytics'],
]);

it('says at once when the switch turns the sending off, and names the tools again when it is back on', function (): void {
    $admin = fctAdmin();
    fctSeed(true);
    fctTools(['ga4']);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(FloatingContactSettings::class)
            ->assertSee('Gửi kèm tới GA4.')
            ->call('toggleTrack')
            ->assertSee('Đang tắt gửi sự kiện — chỉ đếm tại đây.')->assertDontSee('Gửi kèm tới GA4.')->assertSee('Quản lý')
            ->call('toggleTrack')
            ->assertSee('Gửi kèm tới GA4.');
    });
});

it('reads the tools in one query more, and in none for a website that never saved them', function (): void {
    $admin = fctAdmin();
    fctSeed(true);
    $url = 'http://a.test/admin/settings/floating-contact';
    $open = function () use ($admin, $url): int {
        $this->actingAs($admin)->get($url)->assertOk(); // the permission and settings caches fill on the first request
        app()->forgetScopedInstances();

        return countQueries(fn () => $this->actingAs($admin)->get($url)->assertOk());
    };

    $without = $open();
    fctTools(['ga4', 'meta', 'tiktok']);

    expect($open())->toBe($without + 1);
});

it('shows the technical details block with the event, the fields sent and the switch', function (): void {
    $admin = fctAdmin();
    fctSeed(true);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(FloatingContactSettings::class)
            ->assertSee('Chi tiết kỹ thuật')->assertSee('cho người chạy quảng cáo')
            ->assertSee('contact_click')->assertSee('page_path')
            ->assertSee('Gửi sự kiện tới công cụ đo lường')
            ->assertSeeHtml('wire:click="toggleTrack"')
            ->assertSeeHtml('aria-checked="true"');
    });
});

it('saves the switch: off then on again', function (): void {
    $admin = fctAdmin();
    fctSeed(true);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(FloatingContactSettings::class)
        ->call('toggleTrack')->assertSet('track', false)->call('save')->assertHasNoErrors());
    expect(fctStored()['track'])->toBeFalse();

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(FloatingContactSettings::class)
        ->assertSet('track', false)->call('toggleTrack')->assertSet('track', true)->call('save')->assertHasNoErrors());
    expect(fctStored()['track'])->toBeTrue();
});

it('refuses the screen to a member without the settings permission', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'plain-member', ['entries.view']));
    fctSeed(true);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member->fresh())->test(FloatingContactSettings::class)->assertForbidden();
    });
    expect(fctStored()['track'])->toBeTrue();
});

it('hands the saved flag to the storefront widget', function (): void {
    $channels = [['key' => 'phone', 'on' => true, 'value' => '0912345678']];
    $on = FloatingContact::widget(['enabled' => true, 'layout' => 'combo', 'track' => true, 'channels' => $channels], 'vi');
    $off = FloatingContact::widget(['enabled' => true, 'layout' => 'combo', 'track' => false, 'channels' => $channels], 'vi');

    expect($on['track'] ?? null)->toBeTrue()->and($off['track'] ?? null)->toBeFalse();
});
