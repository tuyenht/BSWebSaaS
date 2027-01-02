<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Lang;
use Tests\Fixtures\StorefrontCards;

/*
 * A website may write in more languages than the product has words of its own in. Those words are then the
 * fallback language's: a visitor never reads the key of a text.
 */

/** @return list<string> the languages a website may write in that lang/ has no file for */
function languagesWithoutWords(): array
{
    return array_values(array_filter(Cast::strings(config('locales.content')), static fn (string $code): bool => ! is_file(lang_path($code.'.json'))));
}

it('gives the words of the fallback language where a language has none', function (): void {
    expect($codes = languagesWithoutWords())->not->toBe([]);

    foreach ($codes as $code) {
        app()->setLocale($code);
        expect(__('storefront.hotline'))->toBe(__('storefront.hotline', [], 'en'))->not->toBe('storefront.hotline')
            ->and(__('storefront.phones_more', ['count' => 3]))->toBe(__('storefront.phones_more', ['count' => 3], 'en'))->toContain('3')
            ->and(Lang::has('storefront.hotline', $code, false))->toBeFalse();
    }
});

it('keeps a key that no language has, and the words of a language that has them', function (): void {
    app()->setLocale('vi');
    expect(__('storefront.no_such_words'))->toBe('storefront.no_such_words')
        ->and(__('storefront.menu_open'))->not->toBe(__('storefront.menu_open', [], 'en'))
        ->and(Lang::has('storefront.no_such_words'))->toBeFalse();
});

it('prints no key of a text on a page in such a language', function (): void {
    StorefrontCards::reset();
    $code = languagesWithoutWords()[0];
    $site = StorefrontCards::site('Xưởng Mẫu', 'nhieu-tieng.platform.test');
    app(Tenancy::class)->enter($site, function () use ($code): void {
        SiteLocale::query()->create(['locale' => $code, 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'brand'], ['value' => ['name' => 'Xưởng Mẫu', 'license' => '0100000001', 'phone' => '0900 000 001']]);
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        foreach (['vi' => '/gioi-thieu', $code => '/about'] as $locale => $path) {
            $entry->translations()->create(['locale' => $locale, 'title' => 'Mẫu', 'slug' => ltrim($path, '/'), 'status' => 'published', 'body' => ['blocks' => [['type' => 'hero', 'props' => ['heading' => 'Mẫu']]]]]);
            SiteRoute::query()->create(['locale' => $locale, 'path' => $path, 'entry_id' => $entry->id]);
        }
    });

    $html = (string) $this->get('http://nhieu-tieng.platform.test/'.$code.'/about')->assertOk()->getContent();

    expect($html)->toContain('<html lang="'.$code.'"')->not->toMatch('/[>"]\s*storefront\.[a-z_.]+/');
});
