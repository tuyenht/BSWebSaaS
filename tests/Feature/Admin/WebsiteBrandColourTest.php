<?php

use App\Modules\Admin\Livewire\WebsiteAppearanceSettings;
use App\Modules\Admin\Support\Settings\SetBrandColor;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Rendering\PageRenderer;
use App\Modules\Theme\Theming\ReadableColor;
use App\Modules\Theme\Theming\StorefrontSettings;
use App\Modules\Theme\Theming\ThemeResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/*
 * "Giao diện website", "Màu thương hiệu": the brand colour is the seed `primary` of `theme.tokens`,
 * kept in the page's draft and saved through SetBrandColor, and the preview is painted with the
 * storefront's own colours for the draft.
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

function brandColourAdmin(int $siteId = 1): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @param  array<string, string>  $value */
function brandColourStore(array $value, int $siteId = 1): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'theme', 'key' => 'tokens'], ['value' => $value]));
}

/** @return array<string, mixed>|null */
function brandColourStored(int $siteId = 1): ?array
{
    $value = app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->value('value'));

    return is_array($value) ? $value : null;
}

function brandColourOnPage(User $admin, Closure $steps): void
{
    app(Tenancy::class)->enter(1, fn () => $steps(Livewire::actingAs($admin)->test(WebsiteAppearanceSettings::class)));
}

it('shows the default colour for a site with none stored, not counted as changed and not written', function (): void {
    brandColourOnPage(brandColourAdmin(), function ($page): void {
        $page->assertSet('brand', '#3b82f6')->assertSet('shownBrand', '#3b82f6')->assertSeeHtml('data-unsaved-count="0"')
            ->assertSeeInOrder(['Xem trước — khách sẽ thấy thế này', 'Màu &amp; phông chữ', 'Màu thương hiệu', 'Mã màu',
                'Hệ thống tự chỉnh để chữ màu thương hiệu luôn dễ đọc', 'Dải 10 bậc tự sinh từ một màu', 'Logo &amp; ảnh nhận diện'], false)
            ->call('save')->assertHasNoErrors();
    });

    expect(brandColourStored())->toBeNull();
});

it('saves a typed code in lower case, with or without # and spaces, and reads it back', function (string $typed): void {
    $admin = brandColourAdmin();

    brandColourOnPage($admin, function ($page) use ($typed): void {
        $page->set('brand', $typed)->assertHasNoErrors()->assertSet('brand', '#1a2b3c')->assertSeeHtml('data-unsaved-count="1"')
            ->call('save')->assertHasNoErrors()->assertSet('savedBrand', '#1a2b3c')->assertSeeHtml('data-unsaved-count="0"');
    });

    // No row before: the row holds the colour and nothing else.
    expect(brandColourStored())->toBe(['primary' => '#1a2b3c']);
    brandColourOnPage($admin, fn ($page) => $page->assertSet('brand', '#1a2b3c'));
})->with(['#1a2b3c', '1A2B3C', '  #1A2b3C  ']);

it('keeps every other token and removes primary-hover only when the colour changes', function (): void {
    $stored = ['primary' => '#d1242a', 'primary-hover' => '#a11d22', 'ink' => '#0f172a', 'font' => 'Inter, sans-serif'];
    brandColourStore($stored);
    $admin = brandColourAdmin();

    brandColourOnPage($admin, function (): void {
        app(SetBrandColor::class)->handle('#D1242A');
    });
    expect(brandColourStored())->toEqualCanonicalizing($stored);

    brandColourOnPage($admin, fn ($page) => $page->set('brand', '#0a7d33')->call('save')->assertHasNoErrors());
    expect(brandColourStored())->toEqualCanonicalizing(['primary' => '#0a7d33', 'ink' => '#0f172a', 'font' => 'Inter, sans-serif']);
});

it('says what is wrong with a code, keeps the last good colour and writes nothing', function (mixed $typed): void {
    brandColourStore(['primary' => '#d1242a']);

    brandColourOnPage(brandColourAdmin(), function ($page) use ($typed): void {
        $page->set('brand', '#0a7d33')->set('brand', $typed)
            ->assertHasErrors('brand')->assertSet('shownBrand', '#0a7d33')->assertSeeHtml('data-unsaved-count="1"')
            ->assertSee('Nhập mã màu gồm dấu # và 6 ký tự, ví dụ #2050a0.')
            ->call('save')->assertHasErrors('brand')->assertDispatched('look-first-error')->assertOk();
    });

    expect(brandColourStored())->toBe(['primary' => '#d1242a']);
})->with([
    'short' => ['#abc'], 'a name' => ['red'], 'empty' => [''], 'a breakout' => ['#1a2b3c;}'],
    'a list' => [['#1a2b3c']], 'a number' => [123456], 'null' => [null],
]);

it('discards the draft colour with "Bỏ thay đổi"', function (): void {
    brandColourStore(['primary' => '#d1242a']);

    brandColourOnPage(brandColourAdmin(), function ($page): void {
        $page->set('brand', '#0a7d33')->call('resetChanges')
            ->assertSet('brand', '#d1242a')->assertSet('shownBrand', '#d1242a')->assertSeeHtml('data-unsaved-count="0"');
    });
});

it('leaves a stored colour that is not #rrggbb as it is, showing the default in the picker', function (): void {
    brandColourStore(['primary' => 'rgb(10, 20, 30)']);
    brandColourHeader();

    brandColourOnPage(brandColourAdmin(), function ($page): void {
        $page->assertSet('brand', 'rgb(10, 20, 30)')->assertSet('shownBrand', '#3b82f6')->assertSeeHtml('data-unsaved-count="0"')
            ->assertDontSee('--pv-brand: rgb', false)
            ->set('tone', 'dark')->call('save')->assertHasNoErrors();
    });

    expect(brandColourStored())->toBe(['primary' => 'rgb(10, 20, 30)']);
});

/** A site with a header setting, so the phone menu card (and its brand swatch) is drawn. */
function brandColourHeader(): void
{
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'header'], ['value' => ['search' => true]]));
}

it('paints the menu accent swatch with the draft colour', function (): void {
    brandColourStore(['primary' => '#d1242a']);
    brandColourHeader();

    brandColourOnPage(brandColourAdmin(), fn ($page) => $page->set('brand', '#0a7d33')->assertSeeHtml('style="background: #0a7d33"'));
});

it('does not write an untouched colour over a newer one saved from another tab', function (): void {
    brandColourStore(['primary' => '#d1242a']);
    brandColourHeader();

    brandColourOnPage(brandColourAdmin(), function ($page): void {
        // Already inside the site's transaction: another tab's save, past the page.
        SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->update(['value' => ['primary' => '#0a7d33']]);
        $page->set('tone', 'dark')->call('save')->assertHasNoErrors();
    });

    expect(brandColourStored())->toBe(['primary' => '#0a7d33']);
});

it('is refused without settings.manage, on the page and on the action', function (): void {
    $admin = brandColourAdmin();

    brandColourOnPage($admin, function ($page) use ($admin): void {
        $admin->syncPermissions([]);
        $admin->syncRoles([]);
        app(TeamContext::class)->forget();
        $page->set('brand', '#0a7d33')->assertForbidden();
        expect(fn () => app(SetBrandColor::class)->handle('#0a7d33'))->toThrow(AuthorizationException::class);
    });

    expect(brandColourStored())->toBeNull();
});

it('refuses anything but # and 6 hex digits in the action', function (string $color): void {
    brandColourOnPage(brandColourAdmin(), function () use ($color): void {
        expect(fn () => app(SetBrandColor::class)->handle($color))->toThrow(SettingsChangeRejected::class);
    });

    expect(brandColourStored())->toBeNull();
})->with(['1a2b3c', '#abc', ' #1a2b3c', "#1a2b3c\n", 'red']);

it('changes the colour of this website only', function (): void {
    brandColourStore(['primary' => '#111111'], 2);

    brandColourOnPage(brandColourAdmin(), fn ($page) => $page->set('brand', '#0a7d33')->call('save')->assertHasNoErrors());

    expect(brandColourStored(2))->toBe(['primary' => '#111111'])->and(brandColourStored())->toBe(['primary' => '#0a7d33']);
});

it('paints the preview and the ten steps with the storefront\'s colours for the draft', function (string $color): void {
    $admin = brandColourAdmin();
    brandColourStore(['primary' => $color, 'ink' => '#0f172a']);
    $expected = app(Tenancy::class)->enter(1, function (): array {
        app(StorefrontSettings::class)->forget();

        return app(ThemeResolver::class)->cssVariables();
    });
    // Drawn as a draft over another stored colour: nothing of that one is left.
    brandColourStore(['primary' => '#777777', 'ink' => '#0f172a']);

    brandColourOnPage($admin, function ($page) use ($color, $expected): void {
        $page->set('brand', $color);
        foreach ([
            'brand' => $color, 'on-brand' => $expected['color-on-primary'], 'text' => $expected['primary-text'],
            'on-ink' => $expected['primary-on-ink'], 'tint' => $expected['brand-50'], 'line' => $expected['brand-100'],
            'ink' => '#0f172a', 'foot' => $expected['sch-dark-body'],
            'page' => ReadableColor::mix($expected['surface'], $expected['ink'], ThemeResolver::PAGE_SURFACE_SHARE),
        ] as $role => $value) {
            $page->assertSeeHtml("--pv-{$role}: {$value};");
        }
        foreach ([50, 100, 200, 300, 400, 500, 600, 700, 800, 900] as $step) {
            $page->assertSeeHtml('background: '.$expected["brand-{$step}"].';')->assertSee("Bậc {$step}: ".$expected["brand-{$step}"]);
        }
        $page->assertSee($color.' · màu bạn chọn');
    });
})->with(['very light' => '#fefce8', 'very dark' => '#0b1020', 'middle' => '#3b82f6']);

it('prints the new colour on the storefront after the save', function (): void {
    $admin = brandColourAdmin();
    $home = fn (): string => app(PageRenderer::class)->render('page', null, 'X', ['blocks' => []]);

    brandColourOnPage($admin, function ($page) use ($home): void {
        expect($home())->toContain('--primary:#3b82f6;');
        $page->set('brand', '#0a7d33')->call('save')->assertHasNoErrors();
        expect($home())->toContain('--primary:#0a7d33;');
    });
});
