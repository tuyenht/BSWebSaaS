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
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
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
            // No page colour stored: the storefront's own mix of the surface and the ink.
            ->assertSeeHtml('--pv-page: '.ReadableColor::mix('#ffffff', '#111111', ThemeResolver::PAGE_SURFACE_SHARE).';')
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
            ->assertSee('Nhập mã màu gồm dấu # và 6 ký tự, ví dụ #1a7f5a.')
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
    $site = ['ink' => '#0f172a', 'surface' => '#fdfcf8', 'body' => '#374151', 'page' => '#eef2f7'];
    brandColourStore(['primary' => $color, ...$site]);
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => ['name' => 'Xưởng Mẫu']]));
    $expected = app(Tenancy::class)->enter(1, function (): array {
        app(StorefrontSettings::class)->forget();

        return app(ThemeResolver::class)->cssVariables();
    });
    // Drawn as a draft over another stored colour: nothing of that one is left.
    brandColourStore(['primary' => '#777777', ...$site]);

    brandColourOnPage($admin, function ($page) use ($color, $expected): void {
        $page->set('brand', $color);
        foreach ([
            'brand' => $expected['color-primary'], 'on-brand' => $expected['color-on-primary'], 'text' => $expected['primary-text'],
            'on-ink' => $expected['primary-on-ink'], 'tint' => $expected['brand-50'], 'line' => $expected['brand-100'],
            'ink' => '#0f172a', 'foot' => $expected['sch-dark-body'],
            'surface' => '#fdfcf8', 'body' => '#374151', 'page' => '#eef2f7',
        ] as $role => $value) {
            $page->assertSeeHtml("--pv-{$role}: {$value};");
        }
        foreach ([50, 100, 200, 300, 400, 500, 600, 700, 800, 900] as $step) {
            $page->assertSeeHtml('background: '.$expected["brand-{$step}"].';')->assertSee("Bậc {$step}: ".$expected["brand-{$step}"]);
        }
        // The chip is brand text on the pale step: its own colour, fitted on what it sits on.
        preg_match('/--pv-chip: (#[0-9a-f]{6});/', $page->html(), $chip);
        expect(ReadableColor::ratio($chip[1] ?? '', $expected['brand-100']))->toBeGreaterThanOrEqual(ReadableColor::AA_NORMAL_TEXT);
        $page->assertSee($color.' · màu bạn chọn')->assertSeeHtml('<span class="look-pv-logo">Xưởng Mẫu</span>');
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

it('saves no colour when the rest of the page cannot be saved', function (): void {
    brandColourStore(['primary' => '#d1242a']);
    brandColourHeader();

    brandColourOnPage(brandColourAdmin(), function ($page): void {
        $page->set('brand', '#0a7d33')->set('tone', 'dark');
        // The header setting goes after the screen opened.
        SiteSetting::query()->where('group_name', 'storefront')->where('key', 'header')->delete();
        $page->call('save')->assertSet('savedBrand', '#d1242a');
    });

    expect(brandColourStored())->toBe(['primary' => '#d1242a']);
});

/**
 * The error badge of each card that shows one.
 *
 * @return array<string, string>
 */
function brandColourBadges(string $html): array
{
    preg_match_all('/aria-controls="look-g-(\w+)">(.*?)<\/button>/s', $html, $cards, PREG_SET_ORDER);
    expect($cards)->toHaveCount(4);
    $badges = [];
    foreach ($cards as [, $group, $head]) {
        if (preg_match('/\d+ lỗi/u', $head, $badge) === 1) {
            $badges[$group] = $badge[0];
        }
    }

    return $badges;
}

it('puts an error badge only on the card that has the error', function (string $field, string $value, string $card): void {
    brandColourHeader();
    $admin = brandColourAdmin();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage', 'media.view']));

    brandColourOnPage($admin->fresh(), function ($page) use ($field, $value, $card): void {
        $page->set($field, $value)->call('save');
        expect(brandColourBadges($page->html()))->toBe([$card => '1 lỗi']);
    });
})->with([
    'a wrong colour code' => ['brand', 'red', 'color'],
    'a refused image' => ['images.logo', 'no-such-picture', 'brand'],
    'a wrong menu choice' => ['tone', 'purple', 'menu'],
]);

it('draws the code box and the pin of the chosen step as the other fields and the design do', function (): void {
    brandColourOnPage(brandColourAdmin(), function ($page): void {
        // Sent on leaving the field, not copied at every key; the example is readable when the box is empty.
        $page->assertSeeHtml('wire:model.blur.live.blur="brand"')->assertSeeHtml('placeholder:text-placeholder')
            // The filled pin of the design (Remix map-pin-2-fill).
            ->assertSeeHtml('M18.364 17.364L12 23.7279L5.63604 17.364C2.12132');
    });
});

it('links the preview\'s styles in the head of this page only', function (): void {
    $admin = brandColourAdmin();
    // Name each Vite entry a page asks for (the suite's stub draws nothing).
    $this->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null): HtmlString
        {
            return new HtmlString('<link data-entry="'.implode(' ', (array) $entrypoints).'">');
        }
    });

    // Each request starts clean, as Octane starts each one (Livewire puts an @assets block in a head once).
    Livewire::flushState();
    $page = (string) $this->actingAs($admin)->get('http://a.test/admin/settings/appearance')->assertOk()->getContent();
    Livewire::flushState();
    $other = (string) $this->actingAs($admin)->get('http://a.test/admin/settings/general')->assertOk()->getContent();

    expect(Str::before($page, '</head>'))->toContain('<link data-entry="resources/css/admin-website-look.css">')
        ->and($other)->not->toContain('admin-website-look.css')
        ->and((string) file_get_contents(resource_path('css/admin-look.css')))->not->toContain('look-pv')
        ->and((string) file_get_contents(base_path('vite.config.js')))->toContain("'resources/css/admin-website-look.css'");
});
