<?php

declare(strict_types=1);

use App\Modules\Cms\Navigation\MenuItemOptions;

it('offers a source\'s own text as plain words, a sign smaller than and what follows it kept', function (string $text, ?string $words): void {
    expect(MenuItemOptions::suggestedDescription($text))->toBe($words);
})->with([
    'a sign before a number' => ['Dung sai <5 mm cho mọi chi tiết', 'Dung sai <5 mm cho mọi chi tiết'],
    'the same between tags' => ['<p>Dung sai <5 mm cho <b>mọi</b> chi tiết</p>', 'Dung sai <5 mm cho mọi chi tiết'],
    'tags alone' => ['<p><br></p>', null],
]);
