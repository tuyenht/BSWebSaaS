<?php

use App\Modules\Cms\Navigation\MenuGroupCodes;

it('keeps the saved codes and numbers the other rows by their place', function (array $metas, array $codes): void {
    expect(MenuGroupCodes::of($metas))->toBe($codes);
})->with([
    'none saved' => [[7 => null, 9 => [], 4 => ['hidden' => true]], [7 => 'g1', 9 => 'g2', 4 => 'g3']],
    'a saved one is never given twice' => [[1 => null, 2 => null, 3 => ['code' => 'g2']], [1 => 'g1', 2 => 'g3', 3 => 'g2']],
    'a skipped number moves the next on' => [[1 => ['code' => 'g3'], 2 => null, 3 => null], [1 => 'g3', 2 => 'g2', 3 => 'g4']],
    'a copied row reads as one without' => [[1 => ['code' => 'ho-tro'], 2 => ['code' => 'ho-tro']], [1 => 'ho-tro', 2 => 'g2']],
    'not a code' => [[1 => ['code' => 'a b'], 2 => ['code' => 5]], [1 => 'g1', 2 => 'g2']],
]);
