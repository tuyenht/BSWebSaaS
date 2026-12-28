<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Ai\AiPostDrafts;

it('says which texts the database can store as JSON', function (array $texts, bool $can): void {
    expect(AiPostDrafts::storable($texts))->toBe($can);
})->with([
    'plain words' => [['title' => 'Máy lọc nước', 'list' => ['một', 2, null, 1.5]], true],
    'the code of a character written out' => [['a' => 'JSON viết \u0000 cho ký tự rỗng'], true],
    'the same behind one more backslash' => [['a' => 'C:\\\\u0000'], true],
    'a NUL character' => [['a' => "x\0y"], false],
    'a NUL character behind a backslash' => [['a' => "x\\\0"], false],
    'a NUL character in a key' => [["a\0b" => 'x'], false],
    'a NUL character deep inside' => [['a' => [['b' => "\0"]]], false],
    'a text that is no UTF-8' => [['a' => "\xC3\x28"], false],
    'a key that is no UTF-8' => [["\xC3\x28" => 'x'], false],
    'a number without end' => [['a' => INF], false],
]);
