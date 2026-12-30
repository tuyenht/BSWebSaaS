<?php

use App\Modules\Storefront\Markdown\MarkdownWriter;
use App\Modules\Storefront\Markdown\PageDocument;
use App\Modules\Storefront\Markdown\PageFormat;
use App\Modules\Storefront\Markdown\PageSize;
use Dom\HTMLDocument;

/*
 * A page's HTML read as Markdown, element by element: what a visitor reads, once, with every address
 * absolute and nothing a customer typed able to become a mark, a script or an unsafe link.
 */

/** The blocks a piece of `<main>` turns into, joined as the document prints them. */
function markdownOf(string $html, string $page = 'https://an.test/tin/bai?page=2'): string
{
    $main = HTMLDocument::createFromString('<!doctype html><html><body><main>'.$html.'</main></body></html>', LIBXML_NOERROR, 'UTF-8')->querySelector('main');
    assert($main !== null);
    $writer = new MarkdownWriter($page);
    $writer->prune($main);

    return implode("\n\n", $writer->blocks($main));
}

it('writes one element as its Markdown', function (string $html, string $markdown): void {
    expect(markdownOf($html))->toBe($markdown);
})->with([
    'headings' => ['<h2>Một</h2><h3>Hai <em>ba</em></h3><h6>Sáu</h6>', "## Một\n\n### Hai *ba*\n\n###### Sáu"],
    'a second h1 is not a second title' => ['<h1>Một</h1>', '## Một'],
    'a heading that ends in #' => ['<h2>Học C #</h2>', '## Học C \#'],
    'an empty heading' => ['<h2> </h2><p>Chữ</p>', 'Chữ'],
    'paragraphs and a line break' => ["<p>Dòng\n  một<br>dòng hai</p><p>Ba</p>", "Dòng một  \ndòng hai\n\nBa"],
    'words with no paragraph' => ['Chữ <b>đậm</b><p>Đoạn</p>cuối', "Chữ **đậm**\n\nĐoạn\n\ncuối"],
    'emphasis keeps its spaces outside' => ['<p>Giá <strong> rẻ </strong>nhất, <i>đẹp</i></p>', 'Giá **rẻ** nhất, *đẹp*'],
    'emphasis inside itself, and side by side' => ['<p><b>Một <strong>hai</strong></b><strong> ba</strong></p>', '**Một hai ba**'],
    'emphasis a reader would print as asterisks' => ['<p><strong>Giá:</strong>100</p>', 'Giá:100'],
    'inline code' => ['<p>Lệnh <code>a `b` *c*</code></p>', 'Lệnh ``a `b` *c*``'],
    'a block of code' => ["<pre><code class=\"language-php\">if (\$a) {\n    ```x\n}</code></pre>", "````php\nif (\$a) {\n    ```x\n}\n````"],
    'a block of code with drawn line breaks' => ['<pre>a<br>b<br/>c</pre>', "```\na\nb\nc\n```"],
    'inline code and a link label with a line break' => ['<p><code>a<br>b</code></p>', '`a b`'],
    'an exclamation mark right before a link' => ['<p>Mua ngay!<a href="/x">Xem</a> Nhanh! <a href="/x">Xem</a></p>', 'Mua ngay\![Xem](https://an.test/x) Nhanh! [Xem](https://an.test/x)'],
    'an exclamation mark in another element before a link' => ['<p><span>Mua!</span><a href="/x">Xem!</a><a href="/y">Y</a></p>', 'Mua\![Xem!](https://an.test/x)[Y](https://an.test/y)'],
    'an exclamation mark before a picture, and emphasis that ends in one' => ['<p>Đẹp!<img src="/a.webp" alt="A"> <b>Chào!</b> bạn <b>Mua!</b>ngay</p>', 'Đẹp!![A](https://an.test/a.webp) **Chào!** bạn Mua!ngay'],
    'a tag or a character name written in pieces' => ['<p>a&lt;<span>b&gt;</span> &amp;<span>lt;</span></p>', 'a\<b> \&lt;'],
    'the number of posts after a category' => ['<a href="/tin"><span class="slot-categories__name">Tin công ty</span><span class="slot-categories__count">2<span class="sr-only"> bài viết</span></span></a>', '[Tin công ty (2)](https://an.test/tin)'],
    'a rule' => ['<p>A</p><hr><p>B</p>', "A\n\n---\n\nB"],
    'a quote' => ['<blockquote><p>Một</p><p>Hai</p></blockquote>', "> Một\n>\n> Hai"],
    'nested lists' => ['<ul><li>Một<ol start="3"><li>Ba</li><li>Bốn</li></ol></li><li><p>Hai</p><p>thêm</p></li><li></li></ul>', "- Một\n  3. Ba\n  4. Bốn\n- Hai\n\n  thêm"],
    'a list that lays out cards' => ['<ul><li><h3>A</h3><p>x</p></li><li><h3>B</h3></li></ul>', "### A\n\nx\n\n### B"],
    'definitions' => ['<dl><div><dt>Vật liệu</dt><dd>Thép</dd><dd>Nhôm</dd></div><dt>Nặng</dt><dd>2 kg</dd></dl>', "- **Vật liệu**: Thép; Nhôm\n- **Nặng**: 2 kg"],
    'definitions inside a definition' => ['<dl><dt>Máy</dt><dd>Tiện <dl><dt>Trục</dt><dd>Hai</dd></dl></dd><dt>Nặng</dt><dd>2 kg</dd></dl>', "- **Máy**: Tiện Trục Hai\n- **Nặng**: 2 kg"],
    'a question that folds' => ['<details><summary>Bao lâu?</summary><p>Ba ngày.</p></details>', "**Bao lâu?**\n\nBa ngày."],
    'a table' => ['<table><caption>Thông số</caption><thead><tr><th>Tên</th><th>Giá</th></tr></thead><tbody><tr><td>A|B</td><td>1.000<br>đ</td></tr></tbody></table>', "Thông số\n\n| Tên | Giá |\n| --- | --- |\n| A\\|B | 1.000 đ |"],
    'a table whose first row is its header' => ['<table><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2</td></tr></table>', "| A | B |\n| --- | --- |\n| 1 | 2 |"],
    'a table with no header row' => ['<table><tr><th>Dài</th><td>2 m</td></tr></table>', "|  |  |\n| --- | --- |\n| Dài | 2 m |"],
    'cells over several columns and rows' => ['<table><tr><th colspan="2">AB</th><th>C</th></tr><tr><td rowspan="2">1</td><td>2</td><td>3</td></tr><tr><td>4</td><td>5</td></tr></table>', "| AB |  | C |\n| --- | --- | --- |\n| 1 | 2 | 3 |\n|  | 4 | 5 |"],
    'lists and paragraphs in a cell' => ['<table><tr><th>A</th></tr><tr><td><p>x</p><ul><li>y</li></ul></td></tr></table>', "| A |\n| --- |\n| x y |"],
    'a picture' => ['<p><img src="/a b.webp" alt="Máy [to]"></p>', '![Máy \[to\]](https://an.test/a%20b.webp)'],
    'a picture loaded late' => ['<img src="data:image/gif;base64,AA" data-src="//media.test/a.webp" alt="A">', '![A](https://media.test/a.webp)'],
    'a picture that opens itself' => ['<a href="/lon.jpg"><img src="/nho.jpg" alt="A"></a>', '![A](https://an.test/nho.jpg)'],
    'links' => ['<p><a href="/a">Một</a>, <a href="b?x=1&amp;y=2">hai</a>, <a href="tel:0901 234">gọi</a></p>', '[Một](https://an.test/a), [hai](https://an.test/tin/b?x=1&y=2), [gọi](tel:0901%20234)'],
    'a link around a card' => ['<a href="/a"><img src="/a.webp" alt=""><h3>Tên</h3><p>Lời</p></a>', "![](https://an.test/a.webp)\n\n### [Tên](https://an.test/a)\n\nLời"],
    'a link around a card whose name holds typed brackets' => ['<a href="/a"><h3>Thép [A](B</h3><p>Lời</p></a>', "### [Thép \\[A\\](B](https://an.test/a)\n\nLời"],
    'a link around a card that holds a link' => ['<a href="/a"><h3>Xem <iframe src="https://www.youtube.com/embed/aqz-KE-bpKQ" title="Phim"></iframe></h3></a>', '### Xem [Phim](https://www.youtube.com/watch?v=aqz-KE-bpKQ)'],
    'a link named by its label' => ['<a href="/a" aria-label="Trang A"><svg></svg></a>', '[Trang A](https://an.test/a)'],
    'a link with other words on a wide screen than on a phone' => ['<p><a href="/tep"><svg></svg><span class="sf-legal__wide">Toàn màn hình</span> <span class="sf-legal__narrow">Xem tệp PDF (1,2 MB)</span><span class="sr-only"> (mở thẻ mới)</span></a></p>', '[Xem tệp PDF (1,2 MB)](https://an.test/tep)'],
    'a link to a place on the page' => ['<p>Xem <a href="#hai">phần hai</a></p>', 'Xem phần hai'],
    'a film of a known host' => ['<iframe src="https://www.youtube.com/embed/aqz-KE-bpKQ" title="Xưởng"></iframe><iframe src="https://evil.test/x"></iframe>', '[Xưởng](https://www.youtube.com/watch?v=aqz-KE-bpKQ)'],
    'a number drawn for the eye with a hidden copy' => ['<p><span aria-hidden="true"><span>500</span><span class="a__b">+</span></span><span class="sr-only">500+</span></p>', '500+'],
    'theme parts written side by side' => ['<p><span class="x__a">Tên</span><span class="x__b">Giá</span></p>', 'Tên Giá'],
    'a word an editor styled in pieces' => ['<p><span style="color:red">Chí</span><span>nh</span></p>', 'Chính'],
]);

it('leaves out what a visitor does not read', function (string $html): void {
    expect(markdownOf('<p>Trước</p>'.$html.'<p>Sau</p>'))->toBe("Trước\n\nSau");
})->with([
    'a script' => '<script>alert(1)</script>', 'a style' => '<style>p{}</style>', 'a template' => '<template><p>x</p></template>',
    'noscript' => '<noscript><p>x</p></noscript>', 'an icon' => '<svg><title>x</title></svg>', 'a form' => '<form><label>Tên</label><input></form>',
    'a button' => '<button>x</button>', 'a dialog' => '<dialog open>x</dialog>', 'a hidden part' => '<div hidden><p>x</p></div>',
    'a decoration' => '<span aria-hidden="true">→</span>', 'words for screen readers' => '<span class="sr-only">x</span>',
    'words styled away' => '<p style="color:red; display: none">x</p>', 'the breadcrumb' => '<nav class="sf-crumbs"><ol><li>x</li></ol></nav>',
    'share buttons' => '<div class="post-share"><a href="https://x.test">x</a></div>', 'a table of contents' => '<nav class="post-toc"><ol><li><a href="#a">x</a></li></ol></nav>',
    'a comment' => '<!-- x -->', 'a frame of an unknown host' => '<iframe src="https://evil.test"></iframe>',
]);

it('keeps typed text as text', function (string $typed, string $markdown): void {
    expect(markdownOf('<p>'.e($typed).'</p>'))->toBe($markdown);
})->with([
    ['# Không phải tiêu đề', '\# Không phải tiêu đề'], ['> trích', '\> trích'], ['- gạch', '\- gạch'], ['+ cộng', '\+ cộng'], ['1. một', '1\. một'], ['12) mười hai', '12\) mười hai'],
    ['---', '\---'], ['===', '\==='], ['| a | b |', '| a | b |'], ['|---|---|', '\|---|---|'], ['*sao* _gạch_ ~x~', '\*sao\* \_gạch\_ \~x\~'], ['MA_SO_1', 'MA_SO_1'],
    ['[chữ](javascript:alert(1))', '\[chữ\](javascript:alert(1))'], ['<script>alert(1)</script>', '\<script>alert(1)\</script>'], ['a < b && c', 'a < b && c'], ['&lt;b&gt;', '\&lt;b\&gt;'],
    ['C:\thu muc', 'C:\\\\thu muc'], ['`lệnh`', '\`lệnh\`'], ["\u{E000}x\u{E001}", 'x'],
]);

it('drops an address that is not http, https, mail or phone and keeps the words', function (string $address): void {
    expect(markdownOf('<p><a href="'.e($address).'">Chữ</a><img alt="A" src="'.e($address).'"></p>'))->toBe('Chữ');
})->with(['javascript:alert(1)', ' JaVaScRiPt:alert(1)', "java\nscript:alert(1)", "\x01javascript:alert(1)", 'data:text/html,x', 'vbscript:x', 'file:///etc/passwd', 'blob:https://a.test/1', 'http:khong', '#x', '']);

it('never lets an address close its own brackets', function (): void {
    expect(markdownOf('<a href="/a)%20[x](javascript:alert(1)">Chữ</a>'))->toBe('[Chữ](https://an.test/a%29%20%5Bx%5D%28javascript:alert%281%29)');
});

it('reads no page without a canonical address, with a noindex, or without content', function (string $head, string $body): void {
    expect(PageDocument::read("<html><head>{$head}</head><body>{$body}</body></html>"))->toBeNull();
})->with([
    'no canonical' => ['', '<main>x</main>'],
    'a relative canonical' => ['<link rel="canonical" href="/x">', '<main>x</main>'],
    'noindex' => ['<link rel="canonical" href="https://an.test/x"><meta name="robots" content="NOINDEX,follow">', '<main>x</main>'],
    'none' => ['<link rel="canonical" href="https://an.test/x"><meta name="robots" content="none">', '<main>x</main>'],
    'no main' => ['<link rel="canonical" href="https://an.test/x">', '<div>x</div>'],
]);

it('reads no page nested or filled past what the process can take', function (string $inside, bool $read): void {
    $page = PageDocument::read('<html lang="vi"><head><link rel="canonical" href="https://an.test/x"></head><body><main>'.$inside.'</main></body></html>');

    expect($page !== null)->toBe($read);
})->with([
    'as deep as allowed' => [fn (): string => str_repeat('<div>', 256).'x'.str_repeat('</div>', 256), true],
    'one deeper, after a shallow part' => [fn (): string => '<p>x</p>'.str_repeat('<div>', 257).'x'.str_repeat('</div>', 257), false],
    'deep in the middle' => [fn (): string => '<ul><li>x</li></ul>'.str_repeat('<div>', 300).'x'.str_repeat('</div>', 300).'<p>x</p>', false],
    'five thousand levels' => [fn (): string => str_repeat('<div>', 5000).'x'.str_repeat('</div>', 5000), false],
    'fifty thousand levels' => [fn (): string => str_repeat('<div>', 50_000).'x'.str_repeat('</div>', 50_000), false],
    'twenty thousand levels between closing tags of nothing' => [fn (): string => str_repeat('<div></x>', 20_000).'x', false],
    'levels between closing tags in a comment, an attribute or a script' => [fn (): string => str_repeat('<div title="</div>"><!-- </div> --><script></div></script>', 3000).'x', false],
    'tables in tables, whose rows nobody wrote' => [fn (): string => str_repeat('<table><td>', 20_000).'x', false],
    'levels a table keeps open, whatever closes in it' => [fn (): string => str_repeat('<div><table><td></div></table>', 15_000).'x', false],
    'more tags than a page may hold' => [fn (): string => str_repeat('<p>x</p>', 50_001), false],
    'a table of five thousand rows' => [fn (): string => '<table><tbody>'.str_repeat('<tr><td>Thép</td><td>2 mm</td><td>1.000</td><td>đ</td></tr>', 5000).'</tbody></table>', true],
    'three thousand icons and pictures' => [fn (): string => str_repeat('<p><svg viewBox="0 0 24 24"><path d="M0 0"/><circle r="2"></circle></svg><img src="/a.webp" alt=""><br></p>', 3000), true],
    'fifty thousand open tags' => [fn (): string => str_repeat('<b>', 50_000).'x', false],
    'five thousand parts side by side' => [fn (): string => str_repeat('<p>x</p>', 5000), true],
]);

it('judges the size of a page by the tags that stand open at once', function (string $html, bool $fits): void {
    expect(PageSize::fits($html))->toBe($fits);
})->with([
    'two thousand levels' => [fn (): string => str_repeat('<div>', 2000), true],
    'one more' => [fn (): string => str_repeat('<div>', 2001), false],
    'levels between closing tags of nothing' => [fn (): string => str_repeat('<div></x>', 2001), false],
    'levels between closing tags in a comment, an attribute or a script' => [fn (): string => str_repeat('<div title="</div>"><!-- </div> --><script></div></script>', 2001), false],
    'shapes closed by another name' => [fn (): string => '<svg>'.str_repeat('<path></x>', 2001).'</svg>', false],
    'shapes outside a drawing' => [fn (): string => '<svg-x>'.str_repeat('<path/>', 2001).'</svg>', false],
    'drawings opened inside an attribute\'s own sign' => [fn (): string => str_repeat('<svg title="></svg>">', 2001), false],
    'elements in the style of a drawing' => [fn (): string => '<svg><style>'.str_repeat('<g>', 2001).'</style></svg>', false],
    'shapes whose slash belongs to a value' => [fn (): string => '<svg>'.str_repeat('<path d=M0/>', 20_001).'</svg>', false],
    'shapes in a paragraph that ended the drawing' => [fn (): string => '<svg><p>'.str_repeat('<path/>', 20_001), false],
    'shapes in another language inside a drawing' => [fn (): string => '<svg><foreignObject>'.str_repeat('<path/>', 20_001), false],
    'shapes after a drawing that closed itself' => [fn (): string => '<svg/>'.str_repeat('<path/>', 20_001), false],
    'text of a title after a drawing left half open' => [fn (): string => '<svg><desc></svg></desc><title>'.str_repeat('<g>', 20_001), false],
    'one drawing of many shapes' => [fn (): string => '<svg>'.str_repeat('<path d="M0 0"/><circle r="2"></circle>', 3000).'</svg>', true],
    'a script with many comparisons' => [fn (): string => '<script>'.str_repeat('i<n;', 5000).'</script>', true],
]);

it('adds the reading to an address that may carry a query', function (): void {
    expect(PageFormat::url('https://an.test', 'markdown'))->toBe('https://an.test/?format=markdown')
        ->and(PageFormat::url('https://an.test/a?page=2', 'markdown'))->toBe('https://an.test/a?page=2&format=markdown')
        ->and(PageFormat::url('/a#b', 'llms'))->toBe('/a?format=llms');
});
