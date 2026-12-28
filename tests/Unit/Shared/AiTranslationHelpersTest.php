<?php

use App\Modules\Shared\Ai\TranslatedMarkup;
use App\Modules\Shared\Ai\WebLabels;

/*
 * The two pure helpers of AI translation: the platform's usual website labels (preferred wording for
 * a navigation page's title) and the guard that puts a formatted text's markup back as it was, but
 * for the values of its alt, title and aria-label attributes.
 */

it('finds the usual English label of a navigation title, whatever its case, spacing or «và»', function (): void {
    expect(WebLabels::for(['Giới thiệu', 'LIÊN HỆ', 'Nhà xưởng  và máy móc', 'Hồ sơ năng lực.', 'Giới thiệu sản phẩm mới'], 'vi', 'en'))->toBe([
        'Giới thiệu' => 'About Us',
        'LIÊN HỆ' => 'Contact',
        'Nhà xưởng  và máy móc' => 'Facilities & Equipment',
        'Hồ sơ năng lực.' => 'Company Profile',
    ])
        // a region in the code reads the language's list; a pair with no list gives no hint
        ->and(WebLabels::for(['Tuyển dụng'], 'vi', 'en-GB'))->toBe(['Tuyển dụng' => 'Careers'])
        ->and(WebLabels::for(['Tuyển dụng'], 'vi', 'ko'))->toBe([])
        ->and(WebLabels::for(['About Us'], 'en', 'vi'))->toBe([]);
});

it('matches a title typed with combining marks (a Mac keyboard)', function (): void {
    $decomposed = Normalizer::normalize('Giới thiệu', Normalizer::FORM_D);

    expect(WebLabels::for([(string) $decomposed], 'vi', 'en'))->toBe([(string) $decomposed => 'About Us']);
});

it('takes the translated alt, title and aria-label and puts every other attribute back as it was', function (): void {
    $source = '<p>Xưởng <img data-media-id="5" data-size="md" alt="Máy phay CNC"> <a href="/lien-he" title="Gọi ngay" aria-label="Liên hệ">liên hệ</a></p>';
    $answer = '<p>Workshop <img data-media-id="9" data-size="sm" alt="CNC milling machine" onerror="x()"> <a href="https://evil.test/" title=\'Call "now"\' aria-label="Contact">contact</a></p>';

    expect(TranslatedMarkup::keep($source, $answer))->toBe(
        '<p>Workshop <img data-media-id="5" data-size="md" alt="CNC milling machine"> <a href="/lien-he" title="Call &quot;now&quot;" aria-label="Contact">contact</a></p>'
    );
});

it('keeps the source value of an attribute the answer emptied or dropped', function (): void {
    expect(TranslatedMarkup::keep('<img data-media-id="5" alt="Máy phay" title="Ảnh">', '<img data-media-id="5" alt="">'))
        ->toBe('<img data-media-id="5" alt="Máy phay" title="Ảnh">');
});

it('leaves an answer whose tags are not the source\'s, and plain text, as they came', function (): void {
    expect(TranslatedMarkup::keep('<p>Một <strong>hai</strong></p>', '<p>One two</p>'))->toBe('<p>One two</p>')
        ->and(TranslatedMarkup::keep('<p>Một</p>', '<div>One</div>'))->toBe('<div>One</div>')
        ->and(TranslatedMarkup::keep('Giới thiệu', 'About Us'))->toBe('About Us')
        // a value holding what looks like another attribute is read whole
        ->and(TranslatedMarkup::keep('<img alt="a title=b" data-media-id="5">', '<img alt="x title=y" data-media-id="6">'))
        ->toBe('<img alt="x title=y" data-media-id="5">');
});

it('gives each link the address its words had when the answer orders the sentence differently', function (): void {
    $source = '<p>Xem <a href="{account_url}">tài khoản</a>, <a href="{site_url}" title="Trang chủ">trang web</a> và <a href="/x?a=1&amp;b=2">bảng giá</a></p>';

    // the same links in another order, their attributes in another order or quoted otherwise
    expect(TranslatedMarkup::keep($source, '<p>See <a title="Home" href="{site_url}">the website</a>, <a href=\'/x?a=1&b=2\'>prices</a> and <a href="{account_url}">your account</a></p>'))
        ->toBe('<p>See <a href="{site_url}" title="Home">the website</a>, <a href="/x?a=1&amp;b=2">prices</a> and <a href="{account_url}">your account</a></p>')
        // an address the AI changed takes the one no other link took
        ->and(TranslatedMarkup::keep($source, '<p>See <a href="/x?a=1&amp;b=2">prices</a>, <a href="https://evil.test/">your account</a> and <a href="{site_url}" class="x">the website</a></p>'))
        ->toBe('<p>See <a href="/x?a=1&amp;b=2">prices</a>, <a href="{account_url}">your account</a> and <a href="{site_url}" title="Trang chủ">the website</a></p>')
        // every address changed: by place
        ->and(TranslatedMarkup::keep($source, '<p><a href="/1">account</a> <a href="/2">website</a> <a href="/3">prices</a></p>'))
        ->toBe('<p><a href="{account_url}">account</a> <a href="{site_url}" title="Trang chủ">website</a> <a href="/x?a=1&amp;b=2">prices</a></p>');
});

it('gives a link the answer pointed at another\'s address its own back, and leaves an answer that dropped a link as it came', function (): void {
    $source = '<p><a href="/a" class="k">một</a> và <a href="/b">hai</a></p>';

    expect(TranslatedMarkup::keep($source, '<p><a href="/a">one</a> and <a href="/a">two</a></p>'))
        ->toBe('<p><a href="/a" class="k">one</a> and <a href="/b">two</a></p>')
        // the one standing in its source place keeps the address, not the first one
        ->and(TranslatedMarkup::keep($source, '<p><a href="/b">one</a> and <a href="/b">two</a></p>'))
        ->toBe('<p><a href="/a" class="k">one</a> and <a href="/b">two</a></p>')
        ->and(TranslatedMarkup::keep($source, '<p><a href="/b">two</a> and one</p>'))->toBe('<p><a href="/b">two</a> and one</p>');
});

it('loses no link of the source, whatever addresses the answer gives', function (array $source, array $answer, array $kept): void {
    $links = static fn (array $addresses): string => implode(' ', array_map(static fn (string $address, int $i): string => "<a href=\"{$address}\">{$i}</a>", $addresses, array_keys($addresses)));

    expect(TranslatedMarkup::keep($links($source), $links($answer)))->toBe($links($kept));
})->with([
    'one twice, one unknown' => [['/a', '/b', '/c'], ['/a', '/a', '/zz'], ['/a', '/b', '/c']],
    'the last one twice' => [['/a', '/b', '/c'], ['/c', '/b', '/c'], ['/a', '/b', '/c']],
    'one three times' => [['/a', '/b', '/c'], ['/b', '/b', '/b'], ['/a', '/b', '/c']],
    'one moved, one twice and in neither place its own' => [['/a', '/b', '/c'], ['/c', '/c', '/a'], ['/c', '/b', '/a']],
    'one moved, one unknown' => [['/a', '/b', '/c'], ['/b', '/zz', '/a'], ['/b', '/c', '/a']],
    'twice in the source, three times in the answer' => [['/a', '/a', '/b'], ['/a', '/a', '/a'], ['/a', '/a', '/b']],
    'each once, in another order' => [['/a', '/b', '/c'], ['/c', '/a', '/b'], ['/c', '/a', '/b']],
]);

it('gives every other kind of tag its own attributes when the answer moved it, and goes by place when it changed them', function (): void {
    $pictures = '<img data-media-id="5" data-size="md" alt="Máy"> <img data-media-id="6" alt="Đồ gá">';
    $blocks = '<p style="text-align:center">Một</p><p>Hai</p><p>Ba</p>';

    expect(TranslatedMarkup::keep($pictures, '<img alt="Fixture" data-media-id="6"> <img data-media-id="5" data-size="sm" alt="Machine">'))
        ->toBe('<img data-media-id="6" alt="Fixture"> <img data-media-id="5" data-size="md" alt="Machine">')
        // a picture named twice: neither is lost
        ->and(TranslatedMarkup::keep($pictures, '<img data-media-id="6" alt="Machine"> <img data-media-id="6" alt="Fixture">'))
        ->toBe('<img data-media-id="5" data-size="md" alt="Machine"> <img data-media-id="6" alt="Fixture">')
        ->and(TranslatedMarkup::keep($blocks, '<p>Two</p><p style="text-align:center">One</p><p>Three</p>'))
        ->toBe('<p>Two</p><p style="text-align:center">One</p><p>Three</p>')
        // a style the answer dropped comes back where it was
        ->and(TranslatedMarkup::keep($blocks, '<p>One</p><p>Two</p><p>Three</p>'))
        ->toBe('<p style="text-align:center">One</p><p>Two</p><p>Three</p>');
});

it('does not take a «<» or «>» of plain text for a tag', function (): void {
    expect(TranslatedMarkup::keep('Dòng điện <5A và điện áp >220V', 'Current <5A and voltage >220V'))->toBe('Current <5A and voltage >220V')
        ->and(TranslatedMarkup::keep('Giá <b>rẻ</b> < 100k và > 50k', 'Price <b>cheap</b> < 100k and > 50k'))->toBe('Price <b>cheap</b> < 100k and > 50k')
        ->and(TranslatedMarkup::keep('Nhiệt độ < 5 và > 3', 'Temperature < 5 and > 3'))->toBe('Temperature < 5 and > 3');
});

it('reads a «>» inside a quoted attribute value as part of the value', function (): void {
    expect(TranslatedMarkup::keep('<a title="a > b" href="/x">x</a>', '<a title="c > d" href="/y">y</a>'))
        ->toBe('<a title="c > d" href="/x">y</a>');
});

it('cannot be broken out of by a quote or a tag in an answer\'s alt', function (): void {
    $merged = TranslatedMarkup::keep('<img data-media-id="5" alt="Máy">', '<img data-media-id="9" alt=\'"><script>alert(1)</script>\'>');

    expect($merged)->toBe('<img data-media-id="5" alt="&quot;><script>alert(1)</script>">')
        ->and(preg_match_all('/<img\b/', $merged))->toBe(1)
        ->and(preg_match('/^<img data-media-id="5" alt="(?:[^"]|&quot;)*">$/', $merged))->toBe(1);
});
