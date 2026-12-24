<?php

use App\Modules\Import\WordPress\WpHtml;

/*
 * An old WordPress text made ready for the editor's own cleaning.
 */

it('drops what is no text and counts the forms', function (): void {
    $result = WpHtml::of(
        '<style>p{}</style><p>Giới thiệu</p><script>x()</script><noscript><img src="a.jpg"></noscript>'
        .'<svg viewBox="0 0 1 1"><text>hình</text></svg><form action="/gui"><input name="a"></form><div><form></form></div>',
        ['cu.example'],
    );

    expect($result->html)->toBe('<p>Giới thiệu</p><div></div>')->and($result->forms)->toBe(2);
});

it('gives a picture that loads late its real address', function (string $image, string $src): void {
    expect(WpHtml::of($image, [])->html)->toContain('src="'.$src.'"');
})->with([
    'data address' => ['<img src="data:image/gif;base64,R0lGOD" data-src="https://cu.example/a.jpg">', 'https://cu.example/a.jpg'],
    'a placeholder file' => ['<img src="https://cu.example/wp-content/plugins/x/blank.gif" data-lazy-src="https://cu.example/b.jpg">', 'https://cu.example/b.jpg'],
    'no address yet' => ['<img data-src="https://cu.example/c.jpg">', 'https://cu.example/c.jpg'],
    'a real address is kept' => ['<img src="https://cu.example/lazy-boy-chair.jpg" data-src="https://cu.example/d.jpg">', 'https://cu.example/lazy-boy-chair.jpg'],
]);

it('takes the old host off links, and off nothing else', function (string $href, string $becomes): void {
    expect(WpHtml::of('<a href="'.$href.'">xem</a>', ['www.cu.example'])->html)->toBe('<a href="'.$becomes.'">xem</a>');
})->with([
    'a page' => ['https://cu.example/lien-he', '/lien-he'],
    'with www, query and anchor' => ['http://WWW.cu.example:80/tin?id=2#cuoi', '/tin?id=2#cuoi'],
    'the home page' => ['//cu.example', '/'],
    'two slashes in the path' => ['https://cu.example//la.example/x', '/la.example/x'],
    'another website' => ['https://la.example/lien-he', 'https://la.example/lien-he'],
    'a host that only starts alike' => ['https://cu.example.la.example/x', 'https://cu.example.la.example/x'],
    'a user name' => ['https://ai@cu.example/x', 'https://ai@cu.example/x'],
    'another port' => ['https://cu.example:8080/x', 'https://cu.example:8080/x'],
    'mail' => ['mailto:a@cu.example', 'mailto:a@cu.example'],
]);

it('keeps picture addresses whole and never fails on broken bytes', function (): void {
    expect(WpHtml::of('<img src="https://cu.example/a.jpg">', ['cu.example'])->html)->toBe('<img src="https://cu.example/a.jpg">')
        ->and(WpHtml::of("<p>a\xC3\x28</p>", [])->html)->toStartWith('<p>a');
});
