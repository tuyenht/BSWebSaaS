<?php

declare(strict_types=1);

use App\Modules\Theme\Chrome\Rows\ChromeDraft;

/*
 * A header and footer not saved yet, read from what a browser sent: nothing of it is trusted, and laid over the
 * stored values it changes only what the screen may change.
 */

const CDR_ROWS = ['rows_version' => 1, 'rows' => [['id' => 'r', 'bg' => 'dark', 'cells' => [[['id' => 'a', 't' => 'email']]]]]];

it('reads no draft from what is not one', function (string $json): void {
    expect(ChromeDraft::fromJson($json, 'vi'))->toBeNull();
})->with([
    'not JSON' => '{"header":',
    'words' => '"header"',
    'a header that is no list' => '{"header":"x"}',
    'rows of another version' => '{"footer":{"rows_version":2,"rows":[]}}',
    'too deep' => str_repeat('[', 40).str_repeat(']', 40),
    'too long' => '{"header":null,"x":"'.str_repeat('a', ChromeDraft::MAX_BYTES).'"}',
]);

it('leaves out what is unknown or misplaced, and takes no key that is not the screen’s', function (): void {
    $rows = CDR_ROWS;
    array_push($rows['rows'][0]['cells'][0], ['id' => 'b', 't' => 'burger'], ['id' => 'c', 't' => 'script', 'html' => '<script>']);
    $draft = ChromeDraft::of(['footer' => [...$rows, 'factories' => [['title' => 'Lạ']], 'about' => 'Lạ'], 'menu' => ['drawer_products' => false, 'drawer_accent' => 'red', 'search' => false], 'tokens' => ['x' => 1]], 'vi');

    expect($draft->footer)->toEqual(CDR_ROWS)
        ->and($draft->menu)->toBe(['drawer_products' => false])
        ->and(ChromeDraft::of($draft->toArray(), 'vi'))->toEqual($draft);
});

it('lies over the stored values, each part alone, and is nothing where nothing was given', function (): void {
    $stored = ['about' => ['vi' => 'Cũ'], 'places_only' => true, 'factories' => [['key' => 'kho', 'title' => 'Kho']]];
    $none = ChromeDraft::of([], 'vi');
    $footer = ChromeDraft::of(['footer' => CDR_ROWS, 'last_line' => ['copyright' => ['start_year' => 2010]]], 'vi')->footerValue($stored);

    expect([$none->headerValue(null), $none->footerValue($stored), $none->noticeValue(['on' => true]), $none->identity(['name' => 'A'], 'vi')])->toBe([null, $stored, ['on' => true], ['name' => 'A']])
        ->and($footer)->toEqual([...CDR_ROWS, 'about' => ['vi' => 'Cũ'], 'factories' => $stored['factories'], 'columns_fallback' => 'primary', 'copyright' => ['start_year' => 2010]])
        // the last line alone is not for a footer without rows, nor a choice of the phone menu for a website without a header
        ->and(ChromeDraft::of(['last_line' => ['copyright' => ['start_year' => 2010]]], 'vi')->footerValue($stored))->toBe($stored)
        ->and(ChromeDraft::of(['menu' => ['drawer_products' => false]], 'vi')->headerValue(null))->toBeNull()
        ->and(ChromeDraft::of(['menu' => ['drawer_products' => false]], 'vi')->headerValue(['search' => false]))->toBe(['search' => false, 'drawer_products' => false])
        // a language that is not named keeps its words, an emptied one loses them
        ->and(ChromeDraft::of(['notice' => ['on' => true, 'texts' => ['vi' => 'Mới', 'en' => '']]], 'vi')->noticeValue(['on' => false, 'texts' => ['vi' => 'Cũ', 'en' => 'Old', 'ko' => '옛']])['texts'])->toEqual(['vi' => 'Mới', 'ko' => '옛']);
});

it('leaves the notice switched as it is stored where the draft does not say', function (bool $stored, mixed $given, bool $on): void {
    $draft = ChromeDraft::of(['notice' => ['texts' => ['vi' => 'Mới'], ...($given === null ? [] : ['on' => $given])]], 'vi');

    expect($draft->noticeValue(['on' => $stored, 'texts' => ['vi' => 'Cũ']]))->toBe(['on' => $on, 'texts' => ['vi' => 'Mới']])
        ->and($draft->noticeValue(null)['on'])->toBe($given === true);
})->with([[true, null, true], [false, null, false], [true, false, false], [false, true, true], [true, 'x', true]]);

it('shows the changed contact lines, in a language without words of its own those of the default one', function (): void {
    $draft = ChromeDraft::of(['contact' => [
        'phone' => '0900 111 222', 'email' => '', 'address_line' => ['vi' => "Số 2\u{202E}"], 'description' => ['en' => 'New'],
        'app_store' => 'javascript:alert(1)', 'name' => 'Lạ', 'more_phones' => [['key' => 'kd', 'number' => '0900 333 444', 'label' => ['vi' => 'Kinh doanh']], 'x'],
    ]], 'vi');
    $vi = ['name' => 'A', 'phone' => '1', 'email' => 'a@b.vn', 'address_line' => 'Số 1', 'province' => 'Huế', 'address' => 'Số 1, Huế', 'description' => 'Cũ', 'apps' => ['app_store' => 'https://apps.apple.com/a']];

    expect($draft->identity($vi, 'vi'))->toEqual([
        'name' => 'A', 'phone' => '0900 111 222', 'hotline' => '0900 111 222', 'address_line' => 'Số 2', 'province' => 'Huế', 'address' => 'Số 2, Huế', 'description' => 'Cũ',
        'more_phones' => [['key' => 'kd', 'number' => '0900 333 444', 'label' => 'Kinh doanh']],
    ])
        ->and($draft->identity($vi, 'en', $vi))->toMatchArray(['address' => 'Số 2, Huế', 'description' => 'New'])
        ->and($draft->identity([...$vi, 'address_line' => 'No. 1', 'address' => 'No. 1, Hue'], 'en', $vi))->toMatchArray(['address' => 'No. 1, Hue']);
});
