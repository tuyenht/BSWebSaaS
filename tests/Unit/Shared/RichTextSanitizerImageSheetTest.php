<?php

use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Theme\Rendering\RichHtml;

/*
 * What the writing frame's image sheet (board 06 «Thuộc tính ảnh») stores, and what it must never let
 * through. The sheet writes a picture as
 *     <figure><a href="…"><img … data-size="md" data-align="left" alt="…"></a><figcaption>…</figcaption></figure>
 * (the link and the caption optional). The product profile (`full`) keeps the picture's address; the
 * page and post profile (`cms`) names a library picture by id. Both get the same caption, size,
 * alignment and link — and the same hostile inputs are thrown at both.
 */

function sheetSanitizer(): RichTextSanitizer
{
    static $sanitizer = null;

    return $sanitizer ??= new RichTextSanitizer;
}

/**
 * Each link and picture address left in $html, read the way a browser reads it: character references
 * decoded (a numeric one even without its semicolon), then the tabs, line breaks and other controls a
 * URL parser skips removed. Percent escapes are left alone: a browser never decodes them in a scheme.
 *
 * @return list<string>
 */
function sheetAddresses(string $html): array
{
    preg_match_all('~\s(?:href|src)\s*=\s*"([^"]*)"~i', $html, $m);

    return array_map(static function (string $v): string {
        $v = (string) preg_replace_callback('~&#(x[0-9a-f]+|[0-9]+);?~i', static fn (array $r): string => mb_chr(
            str_starts_with(strtolower($r[1]), 'x') ? (int) hexdec(substr($r[1], 1)) : (int) $r[1]) ?: '', $v);

        return strtolower((string) preg_replace('~[\x00-\x20\x7F]+~', '', html_entity_decode($v, ENT_QUOTES | ENT_HTML5)));
    }, $m[1]);
}

dataset('sheet profiles', [
    'product (full)' => ['full'],
    'page or post (cms)' => ['cms'],
]);

it('keeps the sheet\'s picture, caption, size, alignment and link in the product profile', function (): void {
    $html = '<figure><a href="https://an-vinh.test/san-pham"><img src="https://files.test/a.png" alt="Máy phay" data-size="md" data-align="left" /></a>'
        .'<figcaption>Ảnh: xưởng CNC, tháng 7/2026</figcaption></figure>';

    expect(sheetSanitizer()->full($html))->toBe($html);
});

it('keeps the same shape in the page and post profile (a library picture by id)', function (): void {
    $html = '<figure><a href="/lien-he"><img data-media-id="12" data-size="sm" data-align="right" alt="Xưởng" /></a>'
        .'<figcaption>Chú thích</figcaption></figure>';

    $clean = sheetSanitizer()->cms($html);

    expect($clean)->toBe($html)
        ->and(RichHtml::looksSanitized($clean))->toBeTrue();
});

it('round-trips every size and alignment the sheet offers, with and without a caption and a link', function (string $profile, string $size, string $align): void {
    $img = $profile === 'full'
        ? '<img src="https://files.test/a.png" alt="a" data-size="'.$size.'" data-align="'.$align.'" />'
        : '<img data-media-id="3" data-size="'.$size.'" data-align="'.$align.'" alt="a" />';
    $shapes = [
        $img,
        '<a href="https://x.test/">'.$img.'</a>',
        '<figure>'.$img.'<figcaption>c</figcaption></figure>',
        '<figure><a href="/x">'.$img.'</a><figcaption>c <b>đậm</b></figcaption></figure>',
    ];
    foreach ($shapes as $html) {
        $once = sheetSanitizer()->{$profile}($html);
        expect($once)->toBe($html)
            ->and(sheetSanitizer()->{$profile}($once))->toBe($once);
    }
})->with('sheet profiles')->with(RichTextSanitizer::IMAGE_SIZES)->with(RichTextSanitizer::IMAGE_ALIGNS);

it('drops a size or an alignment outside the sheet\'s lists in the product profile', function (): void {
    expect(sheetSanitizer()->full('<img src="https://files.test/a.png" alt="a" data-size="huge" data-align="middle" data-x="1">'))
        ->toBe('<img src="https://files.test/a.png" alt="a" />');
});

it('keeps a caption only inside a figure in the product profile', function (): void {
    $figure = '<figure><img src="https://files.test/a.png" alt="a" /><figcaption>c</figcaption></figure>';

    expect(sheetSanitizer()->full('<p><figcaption>lạc</figcaption></p>'))->toBe('<p>lạc</p>')
        ->and(sheetSanitizer()->full($figure))->toBe($figure);
});

it('never keeps a link or picture address with a script scheme', function (string $profile, string $dirty): void {
    $clean = sheetSanitizer()->{$profile}($dirty);

    foreach (sheetAddresses($clean) as $address) {
        expect($address)->not->toStartWith('javascript:')
            ->not->toStartWith('vbscript:')
            ->not->toStartWith('data:')
            ->not->toStartWith('livescript:')
            ->not->toStartWith('file:');
    }
    expect(strtolower($clean))->not->toContain('script:');
})->with('sheet profiles')->with([
    'javascript link' => '<a href="javascript:alert(1)">x</a>',
    'upper-case scheme' => '<a href="JaVaScRiPt:alert(1)">x</a>',
    'leading spaces and controls' => "<a href=\" \t\njavascript:alert(1)\">x</a>",
    'tab inside the scheme' => "<a href=\"java\tscript:alert(1)\">x</a>",
    'entity tab inside the scheme' => '<a href="java&#x09;script:alert(1)">x</a>',
    'decimal entities' => '<a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;alert(1)">x</a>',
    'hex entities without semicolons' => '<a href="&#x6A&#x61&#x76&#x61&#x73&#x63&#x72&#x69&#x70&#x74&#x3A;alert(1)">x</a>',
    'named colon entity' => '<a href="javascript&colon;alert(1)">x</a>',
    'percent-encoded scheme' => '<a href="%6A%61%76%61%73%63%72%69%70%74%3Aalert(1)">x</a>',
    'null byte' => "<a href=\"jav\0ascript:alert(1)\">x</a>",
    'vbscript' => '<a href="vbscript:msgbox(1)">x</a>',
    'livescript' => '<a href="livescript:alert(1)">x</a>',
    'data html link' => '<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>',
    'data link, upper case' => '<a href="DATA:text/html,<script>alert(1)</script>">x</a>',
    'file link' => '<a href="file:///etc/passwd">x</a>',
    'javascript around a picture' => '<figure><a href="javascript:alert(1)"><img data-media-id="5" src="https://files.test/a.png" alt="a"></a><figcaption>c</figcaption></figure>',
    'nested scheme in a picture link' => '<a href="javascript:javascript:alert(1)"><img src="https://files.test/a.png" alt="a"></a>',
    'scheme hidden after a fake http' => '<a href="javascript://http://x.test/%0Aalert(1)">x</a>',
    'javascript picture' => '<img src="javascript:alert(1)" alt="a" data-media-id="5">',
    'data picture' => '<img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+" alt="a" data-media-id="5">',
    'vbscript picture' => '<img src="vbscript:msgbox(1)" alt="a" data-media-id="5">',
    'caption link' => '<figure><img data-media-id="5" src="https://files.test/a.png" alt="a"><figcaption><a href="javascript:alert(1)">c</a></figcaption></figure>',
]);

it('strips event handlers, styles and foreign attributes from the sheet\'s elements', function (string $profile, string $dirty, string $gone): void {
    expect(strtolower(sheetSanitizer()->{$profile}($dirty)))->not->toContain($gone);
})->with('sheet profiles')->with([
    'onerror on the picture' => ['<img src="https://files.test/a.png" data-media-id="5" alt="a" onerror="alert(1)">', 'onerror'],
    'onload on the picture' => ['<img src="https://files.test/a.png" data-media-id="5" alt="a" onload="alert(1)">', 'onload'],
    'onclick on the link' => ['<a href="https://x.test/" onclick="alert(1)"><img src="https://files.test/a.png" data-media-id="5" alt="a"></a>', 'onclick'],
    'onmouseover on the figure' => ['<figure onmouseover="alert(1)"><img src="https://files.test/a.png" data-media-id="5" alt="a"></figure>', 'onmouseover'],
    'onfocus on the caption' => ['<figure><img src="https://files.test/a.png" data-media-id="5" alt="a"><figcaption tabindex="0" onfocus="alert(1)">c</figcaption></figure>', 'onfocus'],
    'upper-case handler' => ['<img src="https://files.test/a.png" data-media-id="5" alt="a" ONERROR="alert(1)">', 'onerror'],
    'handler smuggled in the alignment' => ['<img src="https://files.test/a.png" data-media-id="5" alt="a" data-align=\'left" onerror="alert(1)\'>', 'onerror'],
    'handler smuggled in the alt' => ['<img src="https://files.test/a.png" data-media-id="5" alt=\'x" onerror="alert(1)\'>', 'onerror="'],
    'style on the picture' => ['<img src="https://files.test/a.png" data-media-id="5" alt="a" style="position:fixed;inset:0">', 'position'],
    'style on the figure' => ['<figure style="background:url(javascript:alert(1))"><img src="https://files.test/a.png" data-media-id="5" alt="a"></figure>', 'url('],
    'style expression on the caption' => ['<figure><img src="https://files.test/a.png" data-media-id="5" alt="a"><figcaption style="width:expression(alert(1))">c</figcaption></figure>', 'expression'],
    'class on the figure' => ['<figure class="sf-hero"><img src="https://files.test/a.png" data-media-id="5" alt="a"></figure>', 'sf-hero'],
    'align class on the picture' => ['<img class="sf-prose__img--left" src="https://files.test/a.png" data-media-id="5" alt="a">', 'sf-prose__img'],
    'target and rel on the link' => ['<a href="https://x.test/" target="_top" rel="opener">x</a>', 'target'],
    'srcset on the picture' => ['<img src="https://files.test/a.png" data-media-id="5" alt="a" srcset="javascript:alert(1) 1x">', 'srcset'],
    'formaction on the link' => ['<a href="https://x.test/" formaction="javascript:alert(1)">x</a>', 'formaction'],
    'id on the caption' => ['<figure><img src="https://files.test/a.png" data-media-id="5" alt="a"><figcaption id="lb-panel">c</figcaption></figure>', 'lb-panel'],
]);

it('strips svg, math, scripts and frames wherever the sheet puts them', function (string $profile, string $dirty, string $gone): void {
    expect(strtolower(sheetSanitizer()->{$profile}($dirty)))->not->toContain($gone);
})->with('sheet profiles')->with([
    'svg in a figure' => ['<figure><svg onload="alert(1)"><circle r="5" /></svg><figcaption>c</figcaption></figure>', '<svg'],
    'svg with a script' => ['<svg><script>alert(1)</script></svg>', 'alert'],
    'svg link' => ['<svg><a xlink:href="javascript:alert(1)"><text>x</text></a></svg>', 'xlink'],
    'svg in the link' => ['<a href="https://x.test/"><svg><animate onbegin="alert(1)" /></svg></a>', 'onbegin'],
    'svg in the caption' => ['<figure><img src="https://files.test/a.png" data-media-id="5" alt="a"><figcaption><svg onload="alert(1)"></svg>c</figcaption></figure>', '<svg'],
    'math in the caption' => ['<figure><img src="https://files.test/a.png" data-media-id="5" alt="a"><figcaption><math><mtext>x</mtext></math></figcaption></figure>', '<math'],
    'script in the caption' => ['<figure><img src="https://files.test/a.png" data-media-id="5" alt="a"><figcaption><script>alert(1)</script>c</figcaption></figure>', '<script'],
    'iframe in a figure' => ['<figure><iframe src="https://evil.test/embed"></iframe></figure>', 'evil.test'],
    'object in a figure' => ['<figure><object data="x.swf"></object></figure>', '<object'],
    'embed in a figure' => ['<figure><embed src="x.swf"></figure>', '<embed'],
    'picture source' => ['<picture><source srcset="javascript:alert(1)"><img src="https://files.test/a.png" data-media-id="5" alt="a"></picture>', 'srcset'],
    'base tag' => ['<base href="javascript:alert(1)//"><a href="/x">x</a>', '<base'],
    'meta refresh' => ['<meta http-equiv="refresh" content="0;url=javascript:alert(1)">', '<meta'],
    'noscript break-out' => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>', 'onerror'],
    'comment break-out' => ['<!--><img src=x onerror=alert(1)>-->', 'onerror'],
]);

it('draws a product picture with an unknown size or alignment at the defaults, and never keeps a stored class', function (): void {
    expect(RichHtml::sheetPictures('<img src="x" data-size="zz" data-align="qq" class="evil">'))
        ->toBe('<img class="sf-prose__img sf-prose__img--full sf-prose__img--center" src="x">');
});

it('draws a product picture\'s size and alignment as the prose classes, dropping a stored class', function (): void {
    expect(RichHtml::sheetPictures('<p><img src="https://files.test/a.png" alt="a" data-size="sm" data-align="right" class="evil" /></p>'))
        ->toBe('<p><img class="sf-prose__img sf-prose__img--sm sf-prose__img--right" src="https://files.test/a.png" alt="a"></p>');
});
