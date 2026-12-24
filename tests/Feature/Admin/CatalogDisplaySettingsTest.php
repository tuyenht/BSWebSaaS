<?php

use App\Modules\Admin\Livewire\CatalogSettings;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Settings › Products: the reference price, the stock count, what happens when a product is out of
 * stock and the contact button's words in each language, saved together for the current site only.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->admin = User::factory()->create();
    app(Tenancy::class)->enter(1, function (): void {
        grantRole($this->admin, 'site-admin', ['settings.manage']);
        SiteLocale::query()->updateOrCreate(['locale' => 'vi'], ['is_default' => true, 'enabled' => true, 'is_public' => true]);
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    });
    app()->forgetScopedInstances();
});

function displayPage(): Testable
{
    return Livewire::actingAs(test()->admin->fresh())->test(CatalogSettings::class);
}

/** @return array<string, mixed>|null */
function displayStored(int $siteId = 1): ?array
{
    return app(Tenancy::class)->enter($siteId, fn (): ?array => SiteSetting::query()->where('group_name', 'catalog')->where('key', CatalogMode::DISPLAY)->first()?->value);
}

it('draws in each mode only the fields of that mode', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        displayPage()
            ->assertSee(__('catalog.reference_price_label'))->assertSee(__('catalog.contact_label_label'))
            ->assertDontSee(__('catalog.stock_count_label'))->assertDontSee(__('catalog.out_of_stock_label'))
            ->set('mode', 'commerce')
            ->assertDontSee(__('catalog.reference_price_label'))->assertSee(__('catalog.contact_label_label'))
            ->assertSee(__('catalog.stock_count_label'))->assertSee(__('catalog.out_of_stock_label'));
    });
});

it('starts from today\'s website and writes nothing until it is saved', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        displayPage()
            ->assertSet('referencePrice', false)->assertSet('stockCount', false)->assertSet('outOfStock', 'show')
            ->assertSet('contactLabel', ['vi' => __('storefront.request_quote', [], 'vi'), 'en' => ''])
            ->toggle('referencePrice')
            ->assertViewHas('changes', 1);
    });
    expect(displayStored())->toBeNull();
});

it('saves every field and reads it back', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        displayPage()
            ->set('mode', 'commerce')->set('referencePrice', true)->set('stockCount', true)->set('outOfStock', 'hide')
            ->set('contactLabel.vi', "  Hỏi \n giá ")->call('setLang', 'en')->set('contactLabel.en', 'Ask us')
            ->call('save')->assertHasNoErrors()->assertViewHas('changes', 0);

        displayPage()->assertSet('stockCount', true)->assertSet('outOfStock', 'hide')->assertSet('contactLabel', ['vi' => 'Hỏi giá', 'en' => 'Ask us']);
        expect(app(CatalogMode::class)->hidesOutOfStock())->toBeTrue()
            ->and(app(CatalogMode::class)->contactLabel('en'))->toBe('Ask us');
    });
    expect(displayStored())->toEqual(['reference_price' => true, 'stock_count' => true, 'out_of_stock' => 'hide', 'contact_label' => ['vi' => 'Hỏi giá', 'en' => 'Ask us']])
        ->and(displayStored(2))->toBeNull();
});

it('does not keep the standard words as the site\'s own', function (): void {
    app(Tenancy::class)->enter(1, fn () => displayPage()->call('save')->assertHasNoErrors());

    expect(displayStored()['contact_label'] ?? null)->toBe([]);
});

it('asks for the button words of the default language and shows that language', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        displayPage()->set('contactLabel.vi', '   ')->call('setLang', 'en')->call('save')
            ->assertHasErrors('contactLabel.vi')->assertSet('lang', 'vi')->assertSee(__('catalog.contact_label_required', ['button' => __('storefront.request_quote', [], 'vi')]));
    });
    expect(displayStored())->toBeNull();
});

it('refuses words too long and values it does not offer, and drops a language the site does not have', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        displayPage()->set('contactLabel.en', str_repeat('a', CatalogMode::LABEL_MAX + 1))->call('save')->assertHasErrors('contactLabel.en')->assertSet('lang', 'en');
        displayPage()->set('outOfStock', 'delete')->call('save')->assertHasErrors('outOfStock');
        displayPage()->call('setLang', 'fr')->assertSet('lang', 'vi');
    });
    expect(displayStored())->toBeNull();

    app(Tenancy::class)->enter(1, fn () => displayPage()->set('contactLabel.fr', 'Demander')->call('save')->assertHasNoErrors());
    expect(displayStored()['contact_label'] ?? null)->toBe([]);
});

it('refuses a member without the settings right', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($member): void {
        grantRole($member, 'plain-member', ['entries.view']);
        Livewire::actingAs($member->fresh())->test(CatalogSettings::class)->assertForbidden();
    });
    expect(displayStored())->toBeNull();
});

it('puts everything back with the section\'s reset, and undoes it', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        displayPage()->set('mode', 'commerce')->set('stockCount', true)->call('save');
        displayPage()->call('restoreDefaults')->assertSet('stockCount', false)->assertSet('mode', 'brochure')
            ->call('undoRestore')->assertSet('stockCount', true)->assertSet('mode', 'commerce');
    });
});

it('keeps the button words of a language that is turned off when the page is saved', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        displayPage()->set('contactLabel.en', 'Ask us')->call('save')->assertHasNoErrors();
        SiteLocale::query()->where('locale', 'en')->update(['enabled' => false, 'is_public' => false]);
    });
    app()->forgetScopedInstances();

    app(Tenancy::class)->enter(1, function (): void {
        displayPage()->set('contactLabel.vi', 'Hỏi giá')->call('save')->assertHasNoErrors();
    });

    expect(displayStored()['contact_label'])->toEqual(['en' => 'Ask us', 'vi' => 'Hỏi giá']);
});

it('quotes the button by the words the website prints', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $standard = __('storefront.request_quote', [], 'vi');
        displayPage()
            ->assertSee(__('catalog.reference_price_help', ['button' => $standard]))
            ->assertSee(__('catalog.mode_brochure_desc', ['button' => $standard]))
            ->set('contactLabel.vi', 'Hỏi giá')
            ->assertSee(__('catalog.reference_price_help', ['button' => 'Hỏi giá']))
            // with a reference price the presenting card no longer says prices are hidden
            ->set('referencePrice', true)
            ->assertSee(__('catalog.mode_brochure_desc_priced', ['button' => 'Hỏi giá']))
            ->assertDontSee(__('catalog.mode_brochure_desc', ['button' => 'Hỏi giá']));
    });
});
