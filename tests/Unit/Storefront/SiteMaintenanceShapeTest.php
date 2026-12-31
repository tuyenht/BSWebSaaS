<?php

use App\Modules\Storefront\Support\SiteMaintenance;

/*
 * The one reading of a website's stored maintenance setting: unknown keys dropped, and of the network
 * addresses that still see the website only real ones, each once, at most fifty.
 */

it('reads a value saved before the addresses as one with none', function (mixed $stored): void {
    expect(SiteMaintenance::shape($stored))->toBe(['on' => false, 'messages' => [], 'reopens_at' => null, 'addresses' => []]);
})->with([
    'nothing stored' => [null],
    'no key' => [['on' => false, 'messages' => [], 'reopens_at' => null]],
    'not a list' => [['addresses' => '203.0.113.24']],
]);

it('keeps each address once, in its one written form, and drops what is none', function (): void {
    expect(SiteMaintenance::shape(['on' => true, 'other' => 1, 'addresses' => [
        '203.0.113.77/24', ' 198.51.100.7 ', '::ffff:198.51.100.7', '0.0.0.0/0', '0.0.0.0/1', 'văn phòng', '', 7, null, ['203.0.113.24'], '2001:DB8:1234:5678::1/64',
    ]]))->toBe(['on' => true, 'messages' => [], 'reopens_at' => null, 'addresses' => ['203.0.113.0/24', '198.51.100.7', '2001:db8:1234:5678::/64']]);
});

it('keeps fifty addresses at most', function (): void {
    $many = array_map(fn (int $n): string => '203.0.113.'.$n, range(1, 60));

    expect(SiteMaintenance::shape(['addresses' => $many])['addresses'])->toBe(array_slice($many, 0, SiteMaintenance::MAX_ADDRESSES));
});
