<?php

use App\Modules\Admin\Support\Catalog\ProductVersion;

/*
 * When a save of the product editor has to ask first: another save changed a value since the form read it, and
 * this save would store something else there.
 */

it('names only the values another save changed and this one would replace', function (array $stored, array $read, array $mine, array $untouched, array $names): void {
    expect(ProductVersion::replaced(ProductVersion::print($stored), ProductVersion::print($read), ProductVersion::print($mine), $untouched))->toBe($names);
})->with([
    'nothing changed' => [['price' => 5], ['price' => 5], ['price' => 5], [], []],
    'changed only here' => [['price' => 5], ['price' => 5], ['price' => 9], [], []],
    'changed only there' => [['price' => 7], ['price' => 5], ['price' => 5], [], ['price']],
    'changed in both to different values' => [['price' => 7], ['price' => 5], ['price' => 9], [], ['price']],
    'changed in both to the same value' => [['price' => 9], ['price' => 5], ['price' => 9], [], []],
    'a stock an order lowered, not touched here' => [['stock' => 3], ['stock' => 5], ['stock' => 5], ['stock'], []],
    'a stock an order lowered, changed here too' => [['stock' => 3], ['stock' => 5], ['stock' => 20], [], ['stock']],
    'no price is not a price of 0' => [['price' => 0], ['price' => null], ['price' => null], [], ['price']],
    'the same categories, another main one' => [['categories' => [2, 1]], ['categories' => [1, 2]], ['categories' => [1, 2]], [], ['categories']],
    'a value the form never read' => [['name' => 'Mới'], [], ['name' => ''], [], ['name']],
]);

it('holds a chosen version to every value asked about', function (): void {
    $shown = ProductVersion::print(['price' => 5, 'stock' => 3]);

    expect(ProductVersion::same(['price', 'stock'], $shown, $shown))->toBeTrue()
        ->and(ProductVersion::same(['price'], ProductVersion::print(['price' => 5, 'stock' => 2]), $shown))->toBeTrue()
        ->and(ProductVersion::same(['price', 'stock'], ProductVersion::print(['price' => 5, 'stock' => 2]), $shown))->toBeFalse()
        ->and(ProductVersion::same(['price'], $shown, []))->toBeFalse();
});
