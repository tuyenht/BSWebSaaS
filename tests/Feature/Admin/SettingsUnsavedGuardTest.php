<?php

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Livewire\Livewire;

/*
 * The settings shell's unsaved-changes dialog: a section that keeps a draft on the server joins by
 * passing its change count (`:unsaved`), and only then does the shell render the dialog and its
 * leave guard. A section that passes nothing (one with nothing to save) leaves freely.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    Livewire::flushState();   // a full-page GET leaves Livewire's asset-injection flag set for the next file's pages
});

function udAdmin(): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

function udSuperAdmin(): User
{
    $admin = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $admin->assignRole('super_admin'));

    return $admin->fresh();
}

it('renders the dialog on a section that passes its change count, named after that section', function (string $path, string $label, ?Closure $given = null, ?Closure $who = null): void {
    if ($given instanceof Closure) {
        $given();
    }
    $html = $this->actingAs($who instanceof Closure ? $who() : udAdmin())->get('http://a.test'.$path)->assertOk()
        ->assertSee('data-bs-lazy="bsUnsaved"', false)
        ->assertSee('data-unsaved-count="0"', false)
        ->assertSee('role="dialog"', false)
        ->assertSee('Bạn có thay đổi chưa lưu')
        ->assertSee('Lưu và sang mục khác')
        ->assertSee('Lưu và rời đi')
        ->assertSee('Ở lại')
        ->assertSee('Bỏ thay đổi và sang mục khác')
        ->assertSee('Bỏ thay đổi và rời đi')
        ->assertSee('Mục “'.$label.'” có thay đổi chưa lưu.')
        ->getContent();

    // One dialog per page, its methods those of the page.
    expect(substr_count((string) $html, 'data-bs-lazy="bsUnsaved"'))->toBe(1);
})->with([
    'general' => ['/admin/settings/general', 'Thông tin chung'],
    'seo' => ['/admin/settings/seo', 'Google & mạng xã hội'],
    'website appearance' => ['/admin/settings/appearance', 'Giao diện website'],
    'floating contact' => ['/admin/settings/floating-contact', 'Nút liên hệ nổi'],
    'header and footer' => ['/admin/settings/header-footer', 'Đầu trang & chân trang', null, fn () => udSuperAdmin()],
    'places' => ['/admin/settings/places', 'Địa điểm & chi nhánh'],
    'integrations' => ['/admin/settings/integrations', 'Tích hợp & Theo dõi'],
    'admin panel appearance' => ['/admin/settings/admin-ui', 'Giao diện mặc định cho thành viên'],
    'catalog' => ['/admin/settings/catalog', 'Sản phẩm'],
    // with something stored the page is there whether AI may write or not
    'brand writing style' => ['/admin/settings/ai-voice', 'Văn phong thương hiệu', fn () => app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(
        ['group_name' => 'ai', 'key' => 'voice', 'value' => ['on' => true, 'notes' => ['Câu ngắn.'], 'from' => []]],
    ))],
    'email' => ['/admin/settings/email', 'Email'],
    'quick sign-in' => ['/admin/settings/social', 'Đăng nhập nhanh'],
]);

it('leaves a section that passes no change count without the dialog', function (string $path): void {
    $this->actingAs(udAdmin())->get('http://a.test'.$path)->assertOk()
        ->assertDontSee('bsUnsaved', false)
        ->assertDontSee('data-unsaved-count', false)
        ->assertDontSee('Bạn có thay đổi chưa lưu');
})->with([
    'account' => ['/admin/account'],
]);
