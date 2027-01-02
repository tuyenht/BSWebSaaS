<?php

declare(strict_types=1);

use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteProfileTranslation;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\SitePlaces;
use App\Modules\Theme\Chrome\StorefrontChrome;
use Tests\Fixtures\StorefrontCards;

/*
 * The one reader of the places of the business: the head office (the address of «Thông tin chung») and the
 * places of «Địa điểm & chi nhánh», for the footer, the map, the block and the structured data.
 */

/** @return list<string> the keys a page gets for $pick */
function placeKeysOf(string $pick, array $list, ?array $business = ['address' => 'Số 1 Đường Thử, Phường Một, Tỉnh Mẫu', 'address_line' => 'Số 1 Đường Thử', 'province' => 'Tỉnh Mẫu']): array
{
    return array_column(SitePlaces::of(['factories' => $list], $business, $pick, 'vi', 'vi'), 'key');
}

it('gives the head office, the other places or one of them, by what is asked', function (): void {
    $list = [['key' => 'kho', 'title' => 'Kho'], ['key' => 'xuong', 'title' => 'Xưởng']];

    expect(placeKeysOf('allhq', $list))->toBe(['hq', 'kho', 'xuong'])
        ->and(placeKeysOf('all', $list))->toBe(['kho', 'xuong'])
        ->and(placeKeysOf('hq', $list))->toBe(['hq'])
        ->and(placeKeysOf('xuong', $list))->toBe(['xuong'])
        ->and(placeKeysOf('da-xoa', $list))->toBe([])
        ->and(placeKeysOf('allhq', $list, null))->toBe(['kho', 'xuong'])
        ->and(placeKeysOf('hq', $list, ['name' => 'Mẫu']))->toBe([])
        ->and(placeKeysOf('allhq', []))->toBe(['hq']);
});

it('reads none, nine, fifty and all the places the list holds, and the first ones alone when asked', function (int $count): void {
    $list = $count === 0 ? [] : array_map(static fn (int $n): array => ['key' => 'noi-'.$n, 'title' => 'Nơi '.$n], range(1, $count));
    $business = ['address' => 'Số 1 Đường Thử'];

    expect(placeKeysOf('all', $list))->toHaveCount($count)
        ->and(placeKeysOf('allhq', $list))->toHaveCount($count + 1)
        ->and(SitePlaces::of(['factories' => $list], $business, 'allhq', 'vi', 'vi', limit: 12))->toHaveCount(min($count + 1, 12));
    if ($count > 0) {
        expect(array_column(SitePlaces::of(['factories' => $list], $business, 'noi-'.$count, 'vi', 'vi', limit: 1), 'title'))->toBe(['Nơi '.$count]);
    }
})->with([0, 1, 9, 50, StorefrontChrome::MAX_BRANCHES]);

it('names the head office as the website does, else in the words of the page’s language', function (): void {
    $title = static fn (array $business, string $locale): string => SitePlaces::of(null, ['address' => 'Số 1'] + $business, 'hq', $locale, 'vi')[0]['title'];

    expect($title(['address_label' => 'Cửa hàng Hà Nội'], 'vi'))->toBe('Cửa hàng Hà Nội')
        ->and($title([], 'vi'))->toBe('Trụ sở chính')
        ->and($title([], 'en'))->toBe(__('storefront.head_office', [], 'en'));
});

it('puts a head office on a map only once it has a street', function (array $business, ?string $search): void {
    $office = SitePlaces::of(null, $business, 'hq', 'vi', 'vi')[0];

    expect($office['address'])->toBe($business['address'])->and($office['map_query'])->toBe($search);
})->with([
    'a street' => [['address' => 'Số 1 Đường Thử, Phường Một, Tỉnh Mẫu', 'address_line' => 'Số 1 Đường Thử', 'ward' => 'Phường Một', 'province' => 'Tỉnh Mẫu'], 'Số 1 Đường Thử, Phường Một, Tỉnh Mẫu'],
    'an older address, whole in one line' => [['address' => 'Số 1 Đường Thử, Tỉnh Mẫu'], 'Số 1 Đường Thử, Tỉnh Mẫu'],
    'a province alone' => [['address' => 'Tỉnh Mẫu', 'province' => 'Tỉnh Mẫu'], null],
    'a ward and its province' => [['address' => 'Phường Một, Tỉnh Mẫu', 'ward' => 'Phường Một', 'province' => 'Tỉnh Mẫu'], null],
]);

it('compares addresses by their words, as people write them', function (string $address, string $locality, bool $same): void {
    $office = static fn (string $street, string $area): array => ['address' => "{$street}, {$area}", 'address_line' => $street];
    $business = match (true) {
        str_contains($address, 'Trãi') => $office('12 Nguyễn Trãi', 'Phường 10, TP Hà Nội'),
        str_contains($address, 'Lê Lợi') => $office('12 Lê Lợi', 'Xã Nga Sơn, Tỉnh Thanh Hóa'),
        str_contains($address, 'Trần Phú') => $office('12 Trần Phú', 'Phường Phú Thọ'),
        str_contains($address, 'Hùng') => $office('12 Hùng Vương', 'Phường Phú Thọ, Thành phố Hồ Chí Minh'),
        str_contains($address, 'Phủ') => $office('12 Điện Biên Phủ', 'Phường Tân Sơn Nhất, Thành phố Hải Phòng'),
        str_contains($address, 'Bình') => $office('12/3 Hoà Bình', 'Phường 10, Quận 1, Thành phố Hồ Chí Minh'),
        default => $office('Lô A12, đường số 3', 'Xã Hai, Thành phố Hà Nội'),
    };

    expect(SitePlaces::isHeadOffice($address, $locality, $business))->toBe($same);
})->with([
    'a stroke in the house number' => ['1/2 Nguyễn Trãi', '', false],
    'the ward whose number begins the same' => ['12 Nguyễn Trãi', 'Phường 1', false],
    'the ward itself' => ['12 Nguyễn Trãi', 'Phường 10', true],
    'the stroke elsewhere in the number' => ['1/23 Hòa Bình', '', false],
    'the tone mark in its other place' => ['12/3 Hòa Bình', 'Phường 10', true],
    'short forms of the areas' => ['12/3 Hòa Bình, P.10, Q.1, TP.HCM', '', true],
    'the short form of another district' => ['12/3 Hòa Bình, P.10, Q.10', '', false],
    'the city without its title, in the address itself' => ['12 Nguyễn Trãi, Hà Nội', '', true],
    'a ward whose name begins another’s' => ['12 Điện Biên Phủ', 'Phường Tân Sơn', false],
    'a province whose name is in the street’s' => ['12 Điện Biên Phủ', 'Điện Biên', false],
    'the ward without the word for it' => ['12 Điện Biên Phủ', 'Tân Sơn Nhất, Hải Phòng', true],
    'another area whose name ends the ward’s' => ['12 Điện Biên Phủ', 'Sơn Nhất, Hải Phòng', false],
    'the province that has the name of the office’s ward' => ['12 Hùng Vương', 'Tỉnh Phú Thọ', false],
    'that province without the word for it' => ['12 Hùng Vương, Phú Thọ', '', false],
    'the city that has the name of the office’s province' => ['12 Lê Lợi, TP Thanh Hóa', '', false],
    'that city, with the province after it' => ['12 Lê Lợi', 'TP Thanh Hóa, Tỉnh Thanh Hóa', false],
    'one name for two areas' => ['12 Lê Lợi, Thanh Hóa, Thanh Hóa', '', false],
    'the commune and the province, short' => ['12 Lê Lợi, Nga Sơn, Thanh Hoá', '', true],
    'the province’s name, where the office names a ward alone' => ['12 Trần Phú, Phú Thọ', '', false],
    'the ward that has the name of a province' => ['12 Hùng Vương, Phường Phú Thọ', '', true],
    'a street with a comma in it' => ['Lô A12, đường số 3, Xã Hai', 'Hà Nội', true],
    'that street in another commune' => ['Lô A12, đường số 3, Xã Ba', '', false],
]);

it('tells a head office typed a second time in the list from the same street elsewhere', function (array $place, bool $same): void {
    $business = ['address' => 'Số 1 Đường Thử, Phường Một, Tỉnh Mẫu', 'address_line' => 'Số 1 Đường Thử', 'province' => 'Tỉnh Mẫu'];

    expect(SitePlaces::isHeadOffice($place['address'] ?? '', $place['locality'] ?? '', $business))->toBe($same)
        ->and(SitePlaces::isHeadOffice($place['address'] ?? '', '', []))->toBeFalse()
        // a page leaves neither out
        ->and(placeKeysOf('allhq', [['key' => 'vp', 'title' => 'Văn phòng'] + $place], $business))->toBe(['hq', 'vp']);
})->with([
    'the whole address, written another way' => [['address' => 'số 1 đường thử - phường một - tỉnh mẫu'], true],
    'the street with its area beside it' => [['address' => 'Số 1 Đường Thử', 'locality' => 'Phường Một, Tỉnh Mẫu'], true],
    'the street with the province beside it' => [['address' => 'Số 1 Đường Thử', 'locality' => 'Tỉnh Mẫu'], true],
    'the whole address, its marks written apart' => [['address' => Normalizer::normalize('Số 1 Đường Thử, Phường Một, Tỉnh Mẫu', Normalizer::FORM_D)], true],
    'the street alone' => [['address' => 'Số 1 Đường Thử'], true],
    'the same street in another province' => [['address' => 'Số 1 Đường Thử', 'locality' => 'Tỉnh Khác'], false],
    'another house on the street' => [['address' => 'Số 11 Đường Thử'], false],
    'a place without an address' => [[], false],
]);

it('changes the footer, the contact page’s map and the structured data with one address, on that website only', function (): void {
    StorefrontCards::reset();
    $siteId = StorefrontCards::site();
    $otherId = StorefrontCards::site('Xưởng Hai', 'hai.platform.test');
    foreach ([$siteId => 'Kho Bắc', $otherId => 'Kho Nam'] as $id => $store) {
        app(Tenancy::class)->enter($id, function () use ($store): void {
            SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'footer', 'value' => ['contact_title' => 'Liên hệ', 'factories' => [['key' => 'kho', 'title' => $store, 'address' => 'Số 9 Đường Kho', 'map_query' => $store]]]]);
            StorefrontCards::page('/lien-he-moi', 'Liên hệ', [['type' => 'form', 'props' => ['form_key' => 'contact', 'map_source' => 'branches']]]);
        });
    }
    $move = fn (string $street, ?int $id = null) => app(Tenancy::class)->enter($id ?? $siteId, function () use ($street): void {
        $profile = SiteProfile::query()->firstOrFail();
        $profile->update(['address_line' => $street, 'ward' => null, 'province' => 'Tỉnh Mẫu']);
        SiteProfileTranslation::query()->updateOrCreate(['site_profile_id' => $profile->id, 'locale' => 'vi'], ['brand_name' => 'Xưởng Mẫu', 'address_line' => null]);
    });
    // the home page carries the business in its structured data
    $page = fn (string $host = 'mau', string $path = '/lien-he-moi'): string => $this->get("http://{$host}.platform.test{$path}")->assertOk()->getContent();
    $move('Số 7 Đường Hai', $otherId);

    $move('Số 1 Đường Cũ');
    expect($page())->toContain('Trụ sở chính: Số 1 Đường Cũ, Tỉnh Mẫu')
        ->toContain('<span class="sf-bmap__tab-name">Trụ sở chính</span>')->toContain('<span class="sf-bmap__tab-name">Kho Bắc</span>')
        ->toContain('q='.rawurlencode('Số 1 Đường Cũ, Tỉnh Mẫu'))
        ->and($page('mau', '/'))->toContain('"streetAddress":"Số 1 Đường Cũ"');

    $move('Số 2 Đường Mới');
    expect($page())->not->toContain('Đường Cũ')->toContain('Trụ sở chính: Số 2 Đường Mới, Tỉnh Mẫu')
        ->toContain('q='.rawurlencode('Số 2 Đường Mới, Tỉnh Mẫu'))
        ->and($page('mau', '/'))->not->toContain('Đường Cũ')->toContain('"streetAddress":"Số 2 Đường Mới"');
    expect($page('hai'))->toContain('Trụ sở chính: Số 7 Đường Hai, Tỉnh Mẫu')->toContain('<span class="sf-bmap__tab-name">Kho Nam</span>')
        ->not->toContain('Đường Mới')->not->toContain('Kho Bắc')
        ->and($page('hai', '/'))->toContain('"streetAddress":"Số 7 Đường Hai"')->not->toContain('Đường Mới');
});
