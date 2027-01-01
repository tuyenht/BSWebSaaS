<?php

use App\Modules\Theme\Chrome\Rows\ChromeRows;
use App\Modules\Theme\Chrome\Rows\RowsCheck;
use App\Modules\Theme\Chrome\StorefrontChrome;

/*
 * The rows as they are drawn, from the stored value. The cases in tests/Fixtures/chrome-rows are shared
 * with whoever draws them: `stored` is the setting, `drawn` what is read from it in `locale`.
 */

/** @return array<string, array{array<string, mixed>}> */
function chromeRowCases(): array
{
    $cases = [];
    foreach (glob(__DIR__.'/../../../Fixtures/chrome-rows/*.json') ?: [] as $file) {
        $cases[basename($file, '.json')] = [json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)];
    }

    return $cases;
}

it('reads each shared case as written in it', function (array $case) {
    $drawn = $case['part'] === 'header'
        ? ChromeRows::header($case['stored'], $case['locale'], $case['default'])
        : ChromeRows::footer($case['stored'], $case['locale'], $case['default']);

    expect(json_decode((string) json_encode($drawn), true))->toBe($case['drawn']);

    $own = array_intersect_key($case['stored'], array_flip(['rows_version', 'rows', 'phone_row', 'drawer']));
    if ($case['saves']) {
        expect($case['part'] === 'header' ? RowsCheck::header($own, $case['default']) : RowsCheck::footer($own, $case['default']))->toBe($own);
    }
})->with(chromeRowCases());

it('reads a website without rows as having none, and its header and footer as before', function () {
    foreach ([null, [], 'x', ['sticky' => true], ['rows' => []], ['rows_version' => 1], ['rows_version' => 2, 'rows' => []], ['rows_version' => '1', 'rows' => []], ['rows_version' => 1, 'rows' => 'x'], ['rows_version' => 1, 'rows' => ['a' => []]]] as $raw) {
        expect(ChromeRows::header($raw, 'vi', 'vi'))->toBeNull()->and(ChromeRows::footer($raw, 'vi', 'vi'))->toBeNull();
    }
    // an empty list is a saved one
    expect(ChromeRows::footer(['rows_version' => 1, 'rows' => []], 'vi', 'vi')?->rows)->toBe([]);

    $old = ['sticky' => true, 'text_size' => true, 'mobile_corner' => 'cart'];
    $rows = ['rows_version' => 1, 'rows' => [['id' => 'a', 'cells' => [[], [], []]]], 'phone_row' => [], 'drawer' => []];
    expect(StorefrontChrome::header([...$old, ...$rows], 'vi', 'vi'))->toBe(StorefrontChrome::header($old, 'vi', 'vi'))
        ->and(StorefrontChrome::footer(['about' => 'x', ...$rows], 'vi', 'vi'))->toBe(StorefrontChrome::footer(['about' => 'x'], 'vi', 'vi'));
});

it('reads the words in the language of the page, else in the default one', function () {
    $read = static fn (array $text, string $locale): ?string => (ChromeRows::footer(['rows_version' => 1, 'rows' => [['id' => 'r', 'cells' => [[['id' => 'a', 't' => 'text', 'text' => $text]]]]]], $locale, 'vi')->rows[0]->cells[0][0] ?? null)?->text;
    expect($read(['vi' => 'Chào', 'en' => 'Hello'], 'en'))->toBe('Hello')
        ->and($read(['vi' => 'Chào', 'en' => ' '], 'en'))->toBe('Chào')
        ->and($read(['en' => 'Hello'], 'en'))->toBe('Hello')
        ->and($read(['en' => 'Hello'], 'vi'))->toBeNull();
});

it('never throws on a damaged value, whatever stands in whatever place', function () {
    $case = chromeRowCases()['header-shop-three-languages'][0]['stored'];
    $footer = chromeRowCases()['footer-branches-two-languages'][0]['stored'];
    $junk = [null, true, 0, -1.5, '', 'x', [], ['x'], [[]], ['a' => ['b' => []]], [null, [null, [null]]]];
    $damage = function (array $value, callable $read) use (&$damage, $junk): int {
        $n = 0;
        foreach (array_keys($value) as $key) {
            foreach ($junk as $bad) {
                $read([...$value, $key => $bad]);
                $n++;
            }
            if (is_array($value[$key])) {
                $n += $damage($value[$key], static fn (array $inner) => $read(array_replace($value, [$key => $inner])));
            }
        }

        return $n;
    };
    expect($damage($case, static fn (array $v) => ChromeRows::header($v, 'en', 'vi')))->toBeGreaterThan(500)
        ->and($damage($footer, static fn (array $v) => ChromeRows::footer($v, 'en', 'vi')))->toBeGreaterThan(300);
});

it('gives a phone its menu button and logo when the phone row is damaged', function () {
    $header = ChromeRows::header(['rows_version' => 1, 'rows' => [], 'phone_row' => 'x', 'drawer' => null], 'vi', 'vi');
    expect(array_map(static fn (array $cell): array => array_map(static fn ($item): string => $item->type->value, $cell), $header->phoneRow->cells))->toBe([['burger'], ['logo'], []])
        ->and($header->drawer)->toBe([]);
});
