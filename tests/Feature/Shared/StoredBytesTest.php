<?php

use App\Modules\Shared\Support\StoredBytes;
use Illuminate\Support\Facades\DB;

/*
 * The measure of a stored value in PHP (StoredBytes, what a write adds to a website's content total)
 * against the one the nightly recount uses: octet_length of the value's text in real PostgreSQL.
 */

/** The bytes PostgreSQL finds in this JSON text once stored as jsonb. */
function sbtJsonb(string $json): int
{
    return (int) DB::scalar('SELECT octet_length((?::jsonb)::text)', [$json]);
}

it('gives a decoded value the length PostgreSQL gives it as jsonb', function (mixed $value): void {
    $json = json_encode($value, JSON_THROW_ON_ERROR); // as a model's array cast writes it

    expect(StoredBytes::jsonb($json))->toBe(sbtJsonb($json))
        // and the same once read back from the database, spaces and key order its own
        ->and(StoredBytes::jsonb((string) DB::scalar('SELECT (?::jsonb)::text', [$json])))->toBe(sbtJsonb($json));
})->with([
    'nested' => [['blocks' => [['type' => 'hero', 'props' => ['title' => 'A', 'items' => [1, 2, [3, ['x' => []]]]]], ['type' => 'text', 'props' => []]]]],
    'empty object' => [new stdClass],
    'empty array' => [[]],
    'empty object in an object' => [['a' => new stdClass, 'b' => []]],
    'one key' => [['a' => 1]],
    'numeric keys' => [(object) ['0' => 'a', '1' => 'b']],
    'empty key' => [['' => 'x']],
    'Vietnamese' => [['tiêu đề' => 'Gia công cơ khí chính xác — Đồ gá, khuôn mẫu ₫']],
    'emoji' => [['e' => 'Xin chào 👋🏽 👨‍👩‍👧']],
    'quotes' => [['q' => 'nói "có" và \'không\'', '"k"' => '"']],
    'backslashes' => [['b' => 'C:\\Temp\\new \\u00e9 \\"']],
    'slashes' => [['u' => 'https://a.test/b/c', 'h' => '<p class="x">a</p>']],
    'control characters' => [['c' => implode('', array_map(chr(...), range(1, 31))).chr(127)]],
    'newlines and tabs' => [['n' => "a\nb\r\n\tc"]],
    'line separators' => [['n' => "a\u{2028}b\u{2029}c\u{00A0}d"]],
    'ints' => [[0, 7, -12, PHP_INT_MAX, PHP_INT_MIN]],
    'floats' => [[1.5, 1.0, 1e3, 0.1, -2.75, 0.30000000000000004, -0.0, 0.0]],
    'large and small floats' => [[1.0e+25, 1.5e+30, 1.234e+20, 1.0e-7, -1.25e-10, 1.7976931348623157e+308]],
    'one float' => [1.0e+25],
    'null and booleans' => [[null, true, false, ['a' => null]]],
    'a string' => ['chỉ là chữ'],
    'null' => [null],
]);

it('reads JSON text however it was written', function (string $json): void {
    expect(StoredBytes::jsonb($json))->toBe(sbtJsonb($json));
})->with([
    'spaced' => ["{ \"b\" :1 ,\n \"a\":[ 1,2 ] }"],
    'escaped unicode and slashes' => ['{"a":"Ti\u1ebfng \ud83d\udc4b \/x\/ \u0041"}'],
    'a key twice' => ['{"a":"long text","b":2,"a":1}'],
]);

it('measures a text column in bytes, and nothing as 0', function (): void {
    $text = 'Tiếng Việt 👋 "x"';

    expect(StoredBytes::text($text))->toBe((int) DB::scalar('SELECT octet_length(?::text)', [$text]))
        ->and(StoredBytes::text(null))->toBe(0)
        ->and(StoredBytes::text(''))->toBe(0)
        ->and(StoredBytes::jsonb(null))->toBe(0);
});
