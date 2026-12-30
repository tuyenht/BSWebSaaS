<?php

use App\Modules\Admin\Livewire\WebsiteAppearanceSettings;
use App\Modules\Admin\Support\Settings\SetDensityMotion;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Rendering\PageRenderer;
use App\Modules\Theme\Theming\StorefrontSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/*
 * "Giao diện website", "Bố cục & chuyển động": the density and the motion switch are the seeds
 * `density` and `motion` of `theme.tokens`, kept in the page's draft and saved through
 * SetDensityMotion; the storefront prints the density's spacing and, with the motion off, marks <html>.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    Livewire::flushState();
});

function densityMotionAdmin(): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @param  array<string, string>  $value */
function densityMotionStore(array $value, int $siteId = 1): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => $value]));
}

/** @return array<string, mixed>|null */
function densityMotionStored(int $siteId = 1): ?array
{
    $value = app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->value('value'));

    return is_array($value) ? $value : null;
}

function densityMotionOnPage(User $admin, Closure $steps): void
{
    app(Tenancy::class)->enter(1, fn () => $steps(Livewire::actingAs($admin)->test(WebsiteAppearanceSettings::class)));
}

function densityMotionHome(): string
{
    app(StorefrontSettings::class)->forget();

    return app(PageRenderer::class)->render('page', null, 'X', ['blocks' => []]);
}

it('shows "Vừa" and motion on for a site with nothing stored, not counted as changed and not written', function (): void {
    densityMotionOnPage(densityMotionAdmin(), function ($page): void {
        $page->assertSet('density', 'normal')->assertSet('motion', true)->assertSeeHtml('data-unsaved-count="0"')
            ->assertSeeHtml('data-density="normal"')
            ->assertSeeInOrder(['Màu &amp; phông chữ', 'Bố cục &amp; chuyển động', 'Mật độ', 'Thoáng', 'Vừa', 'Gọn', 'Hiệu ứng chuyển động', 'Logo &amp; ảnh nhận diện'], false)
            ->assertSee('Chuyển động: bật — hiệu ứng nhẹ khi cuộn và rê chuột.')
            ->call('save')->assertHasNoErrors();
    });

    expect(densityMotionStored())->toBeNull();
});

it('saves both, reads them back and keeps every other token', function (): void {
    densityMotionStore(['primary' => '#d1242a', 'ink' => '#0f172a']);
    $admin = densityMotionAdmin();

    densityMotionOnPage($admin, function ($page): void {
        $page->set('density', 'compact')->call('toggleMotion')
            ->assertSeeHtml('data-density="compact"')->assertSee('Chuyển động: tắt — trang đứng yên.')->assertSeeHtml('data-unsaved-count="2"')
            ->call('save')->assertHasNoErrors()->assertSet('savedDensity', 'compact')->assertSet('savedMotion', false)->assertSeeHtml('data-unsaved-count="0"');
    });

    expect(densityMotionStored())->toEqualCanonicalizing(['primary' => '#d1242a', 'ink' => '#0f172a', 'density' => 'compact', 'motion' => 'off']);

    // Read back, then switched on again: the key goes, the rest stays.
    densityMotionOnPage($admin, function ($page): void {
        $page->assertSet('density', 'compact')->assertSet('motion', false)
            ->call('toggleMotion')->call('save')->assertHasNoErrors();
    });

    expect(densityMotionStored())->toEqualCanonicalizing(['primary' => '#d1242a', 'ink' => '#0f172a', 'density' => 'compact']);
});

it('discards the draft with "Bỏ thay đổi"', function (): void {
    densityMotionStore(['density' => 'airy', 'motion' => 'off']);

    densityMotionOnPage(densityMotionAdmin(), function ($page): void {
        $page->set('density', 'compact')->call('toggleMotion')->call('resetChanges')
            ->assertSet('density', 'airy')->assertSet('motion', false)->assertSeeHtml('data-unsaved-count="0"');
    });
});

it('shows a stored value outside the choices as the default and leaves it on a save that did not touch it', function (): void {
    densityMotionStore(['density' => 'huge', 'motion' => 'maybe']);

    densityMotionOnPage(densityMotionAdmin(), function ($page): void {
        $page->assertSet('density', 'normal')->assertSet('motion', true)->assertSeeHtml('data-unsaved-count="0"')
            ->set('brand', '#0a7d33')->call('save')->assertHasNoErrors();
    });

    expect(densityMotionStored())->toEqualCanonicalizing(['density' => 'huge', 'motion' => 'maybe', 'primary' => '#0a7d33']);
});

it('refuses a tampered value with a message and writes nothing', function (string $field, mixed $value): void {
    densityMotionStore(['density' => 'airy']);

    densityMotionOnPage(densityMotionAdmin(), function ($page) use ($field, $value): void {
        $page->set($field, $value)->call('save')->assertOk()->assertHasErrors($field)->assertDispatched('look-first-error')
            ->assertSee('Lựa chọn này không có trong danh sách.');
    });

    expect(densityMotionStored())->toBe(['density' => 'airy']);
})->with([
    'an unknown density' => ['density', 'huge'],
    'a list as density' => ['density', ['compact']],
    'a number as density' => ['density', 3],
    'a word as motion' => ['motion', 'off'],
    'a list as motion' => ['motion', [false]],
]);

it('does not write an untouched value over a newer one saved from another tab', function (): void {
    densityMotionStore(['density' => 'airy']);

    densityMotionOnPage(densityMotionAdmin(), function ($page): void {
        // Already inside the site's transaction: another tab's save, past the page.
        SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->update(['value' => ['density' => 'compact']]);
        $page->call('toggleMotion')->call('save')->assertHasNoErrors();
    });

    expect(densityMotionStored())->toEqualCanonicalizing(['density' => 'compact', 'motion' => 'off']);
});

it('is refused without settings.manage, on the page and on the action', function (): void {
    $admin = densityMotionAdmin();

    densityMotionOnPage($admin, function ($page) use ($admin): void {
        $admin->syncPermissions([]);
        $admin->syncRoles([]);
        app(TeamContext::class)->forget();
        $page->call('toggleMotion')->assertForbidden();
        expect(fn () => app(SetDensityMotion::class)->handle('compact', false))->toThrow(AuthorizationException::class);
    });

    expect(densityMotionStored())->toBeNull();
});

it('refuses an unknown density in the action', function (): void {
    densityMotionOnPage(densityMotionAdmin(), function (): void {
        expect(fn () => app(SetDensityMotion::class)->handle('huge', false))->toThrow(SettingsChangeRejected::class);
    });

    expect(densityMotionStored())->toBeNull();
});

it('changes this website only', function (): void {
    densityMotionStore(['density' => 'airy'], 2);

    densityMotionOnPage(densityMotionAdmin(), fn ($page) => $page->set('density', 'compact')->call('toggleMotion')->call('save')->assertHasNoErrors());

    expect(densityMotionStored(2))->toBe(['density' => 'airy'])
        ->and(densityMotionStored())->toEqualCanonicalizing(['density' => 'compact', 'motion' => 'off']);
});

it('marks the storefront page only while motion is off and prints the spacing of the density', function (): void {
    $admin = densityMotionAdmin();

    densityMotionOnPage($admin, function ($page): void {
        $before = densityMotionHome();
        expect($before)->not->toContain('data-motion')->toContain('--space-m:16px;')->toContain('--motion-duration:250ms;');

        $page->set('density', 'airy')->call('toggleMotion')->call('save')->assertHasNoErrors();
        $off = densityMotionHome();
        expect($off)->toContain('<html lang="vi" data-motion="off">')->toContain('--space-m:20px;')
            ->toContain('--motion-duration:250ms;')->toContain('--motion-distance:24px;')->not->toContain('--motion:');

        $page->set('density', 'normal')->call('toggleMotion')->call('save')->assertHasNoErrors();
        expect(densityMotionHome())->not->toContain('data-motion')->toContain('<html lang="vi">')->toContain('--space-m:16px;');
    });
});
