<?php

use App\Modules\Media\Support\SvgIconCheck;
use App\Modules\Theme\Chrome\FloatingContact;

/*
 * The refuse-only check of an SVG icon: it answers with the picture's size when every part of the file
 * is on its lists, and with nothing otherwise. It never changes the file.
 */

const SVGI_NS = 'xmlns="http://www.w3.org/2000/svg"';

/** An otherwise accepted icon around the given inside, with extra attributes on the root. */
function svgiFile(string $inside = '<path d="M0 0h24v24H0z"/>', string $root = ''): string
{
    return '<svg '.SVGI_NS.' viewBox="0 0 24 24"'.($root === '' ? '' : ' '.$root).'>'.$inside.'</svg>';
}

it('takes the plain exports of common drawing tools', function (string $svg, array $size): void {
    expect(SvgIconCheck::size($svg))->toBe($size);
})->with([
    'one path, as icon sets ship' => ['<svg role="img" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><title>Zalo</title><path d="M12.49 10.27v-.35h1.05v4.93h-.6a.44.44 0 0 1-.45-.43zM0 0l1.5e-3-2"/></svg>', [24, 24]],
    'clip path and gradient' => ['<svg width="48" height="40" viewBox="0 0 48 40" fill="none" xmlns="http://www.w3.org/2000/svg">
<g clip-path="url(#clip0_12_34)"><path fill-rule="evenodd" clip-rule="evenodd" d="M48 24C48 37 37 48 24 48Z" fill="url(#paint0_linear_12_34)"/>
<circle cx="24" cy="24" r="8.5" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" fill-opacity="0.5"/></g>
<defs><linearGradient id="paint0_linear_12_34" x1="24" y1="0" x2="24" y2="48" gradientUnits="userSpaceOnUse"><stop stop-color="#0084FF"/><stop offset="1" stop-color="rgb(0, 60, 255)" stop-opacity="0.8"/></linearGradient>
<clipPath id="clip0_12_34"><rect width="48" height="48" rx="12" fill="white" transform="translate(0 0.5) rotate(-45)"/></clipPath></defs></svg>', [48, 40]],
    'layers, data names and old attributes' => ['<?xml version="1.0" encoding="utf-8"?>
<!-- Generator: a drawing tool 27.0.0, SVG Export Plug-In . SVG Version: 6.00 Build 0)  -->
<svg version="1.1" id="Layer_1" data-name="Layer 1" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" x="0px" y="0px" viewBox="0 0 512 256" enable-background="new 0 0 512 256" xml:space="preserve">
<g id="Logo"><polygon class="cls-1" fill="#FFFFFF" points="10,10 20,20 10,30 "/><rect x="1" y="2" fill="#E60012" width="10" height="10"/></g>
</svg>
', [512, 256]],
    'millimetres and a second name for the same namespace' => ['<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<svg width="100mm" height="50mm" viewBox="0 0 100 50" version="1.1" id="svg1" xmlns="http://www.w3.org/2000/svg" xmlns:svg="http://www.w3.org/2000/svg">
  <defs id="defs1"><radialGradient id="rg" cx="5" cy="5" r="5" fx="4" fy="4" gradientTransform="matrix(1,0,0,1,-2.5,0)"><stop offset="0%" stop-color="black"/></radialGradient></defs>
  <g id="layer1" transform="translate(-10.5,-20)"><ellipse cx="5" cy="5" rx="3" ry="2" fill="url(#rg)"/><line x1="0" y1="0" x2="5" y2="5" stroke="currentColor" stroke-dasharray="none"/><polyline points="0 0 1 1" opacity=".5"/></g>
</svg>', [100, 50]],
    'width and height only' => ['<svg xmlns="http://www.w3.org/2000/svg" width="64.4px" height="32"><desc>Biểu tượng &amp; tên</desc><path d="M0 0"/></svg>', [64, 32]],
    'keywords other tools write' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" zoomAndPan="magnify" baseProfile="tiny" shape-rendering="geometricPrecision" aria-hidden="true" focusable="false" aria-labelledby="t" overflow="visible" display="inline" visibility="visible" color-rendering="auto" image-rendering="auto" text-rendering="auto" color-interpolation="sRGB" aria-describedby="t" data-old_color="#fff">
<title id="t">A</title><path d="M0 0" fill="" vector-effect="none"/><linearGradient id="g" spreadMethod="pad"/></svg>', [24, 24]],
    'gradients named in the language of the tool' => [svgiFile('<linearGradient id="未命名的渐变_5"/><linearGradient id="Màu_1"/><path d="M0 0" fill="url(#未命名的渐变_5)"/><path d="M0 0" fill="url(#Màu_1)" stroke="url(#Màu-2)"/>'), [24, 24]],
    'drawn ten times larger and scaled back, as tracing tools do' => ['<svg version="1.0" xmlns="http://www.w3.org/2000/svg" width="1280pt" height="640pt" viewBox="0 0 1280 640" preserveAspectRatio="xMidYMid meet"><g transform="translate(0,640) scale(0.1,-0.1)" fill="#000000" stroke="none"><path d="M6400 5120 c-352 -23 -651 -104 -950 -255 l12800 0z"/></g></svg>', [1280, 640]],
    'arcs with their flags against the next number' => [svgiFile('<path d="'.str_repeat('M2 2a2 2 0 012-2 2 2 0 1110.5 1A2 2 0 0114 2', 200).'"/>'), [24, 24]],
    'one long path' => [svgiFile('<path d="M0 0'.str_repeat('c.5.25-.5 1 .75-.5', 2_600).'"/>'), [24, 24]],
    'a dozen clipped frames' => [svgiFile(str_repeat('<g clip-path="url(#a)"/><clipPath id="a" clipPathUnits="userSpaceOnUse"><rect width="24" height="24"/></clipPath>', 12)), [24, 24]],
    'transforms glued, spaced and with old exponents' => [svgiFile('<g transform=" matrix(1-1 .5.5,0 , 0)  , scale (2)rotate(6.123e-017 1 1)translate(1)skewX(5) "><path transform="" d="M0 0h1"/></g>'), [24, 24]],
    'one long path of many parts' => [svgiFile('<path d="'.str_repeat('M2 2c9 9 9 9 9 9z', 2_500).'"/>'), [24, 24]],
    'pixels said on a shape' => [svgiFile('<g stroke-width=" 2px "><path stroke-width="1pt"/><rect x="1px" y="12." width="4 " height="4"/></g><linearGradient id="a" x1="0%" x2="1in"/>'), [24, 24]],
    'a very small picture' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 0.2 20"><path d="M0 0"/></svg>', [1, 20]],
    'a very large picture' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 90 9000"><path d="M0 0"/></svg>', [90, 4096]],
]);

it('reads a file of nothing but spaces between two numbers at once', function (): void {
    foreach (['transform="scale(1'.str_repeat(' ', 49_000).'x)"', 'd="M0 0A1'.str_repeat(' ', 49_000).'x"', 'transform="'.str_repeat(' ', 49_000).'x"', 'fill="'.str_repeat(' ', 49_000).'(x"',
        'stroke-width="1'.str_repeat(' ', 49_000).'x"', 'transform="scale(1)'.str_repeat(' ', 49_000).'x"'] as $attribute) {
        $from = hrtime(true);
        SvgIconCheck::size(svgiFile("<path $attribute/>"));
        expect((hrtime(true) - $from) / 1e6)->toBeLessThan(200);
    }
});

it('refuses anything that is not on its lists', function (string $svg): void {
    expect(SvgIconCheck::size($svg))->toBeNull();
})->with(function (): Generator {
    yield 'empty' => [''];
    yield 'no svg at all' => ['hello'];

    foreach (['script' => '<script>alert(1)</script>', 'empty script' => '<script/>', 'style' => '<style>path{fill:red}</style>', 'foreignObject' => '<foreignObject><p>x</p></foreignObject>',
        'use inside' => '<use href="#a"/>', 'use without address' => '<use/>', 'use outside' => '<use href="https://evil.test/a.svg#a"/>', 'image' => '<image href="data:image/png;base64,AA=="/>',
        'a' => '<a href="https://evil.test"><path d="M0 0"/></a>', 'animate' => '<animate attributeName="x" to="1"/>', 'set' => '<set attributeName="href" to="javascript:alert(1)"/>',
        'filter' => '<filter id="f"/>', 'mask' => '<mask id="m"/>', 'text' => '<text>chữ</text>', 'pattern' => '<pattern id="p"/>', 'symbol' => '<symbol id="s"/>', 'switch' => '<switch/>', 'metadata' => '<metadata/>',
        'mixed case script' => '<ScRiPt>alert(1)</ScRiPt>', 'mixed case path' => '<Path d="M0 0"/>', 'deep script' => '<g><g><title>a</title><script/></g></g>', 'script in a title' => '<title><script/></title>',
        'prefixed script' => '<s:script xmlns:s="http://www.w3.org/2000/svg">alert(1)</s:script>', 'prefixed path' => '<s:path xmlns:s="http://www.w3.org/2000/svg" d="M0 0"/>',
        'undeclared prefix' => '<s:path d="M0 0"/>', 'xhtml child' => '<script xmlns="http://www.w3.org/1999/xhtml">alert(1)</script>', 'xhtml path' => '<path xmlns="http://www.w3.org/1999/xhtml" d="M0 0"/>',
        'namespace taken away' => '<path xmlns="" d="M0 0"/>', 'xinclude' => '<xi:include xmlns:xi="http://www.w3.org/2001/XInclude" href="file:///etc/hostname" parse="text"/>',
        'cdata' => '<title><![CDATA[<script>]]></title>', 'instruction' => '<?xml-stylesheet href="https://evil.test/a.css"?>', 'php tag' => '<?php echo 1; ?>', 'short php tag' => '<title><?= 1 ?></title>',
        'instruction in a comment' => '<!-- <?php echo 1; ?> -->', 'loose words' => 'chữ', 'words in a group' => '<g>chữ</g>', 'unknown entity' => '<title>&nbsp;</title>', 'open element' => '<g>',
        'clip path naming another from inside' => '<clipPath id="a"><path clip-path="url(#b)" d="M0 0"/></clipPath>', 'clip path two levels inside a clip path' => '<clipPath id="a"><g><path clip-path="url(#b)" d="M0 0"/></g></clipPath>',
        'tag in a comment' => '<!-- <path d="M0 0"/> -->', 'comment that a page would end at once' => '<!--><script>alert(1)</script>-->', 'the same with a dash' => '<!---><script>alert(1)</script>-->',
        'allowed name under another prefix' => '<path xmlns:q="http://www.w3.org/2000/svg" q:fill="red" d="M0 0"/>',
        'very short dashes' => '<g stroke="red" fill="none" stroke-dasharray=".001"><path d="M0 0C20 9 9 20 24 24"/></g>', 'any dash' => '<path stroke-dasharray="1 2" d="M0 0"/>',
        'clip path on a clip path' => '<clipPath id="a" clip-path="url(#b)"><path d="M0 0"/></clipPath>',
    ] as $name => $inside) {
        yield $name => [svgiFile($inside)];
    }

    foreach (['onload', 'onclick', 'onerror', 'onbegin', 'onend', 'onfocus', 'onmouseover', 'onfocusin', 'onactivate', 'ontransitionend', 'ONLOAD', 'OnClick',
        'href', 'src', 'style', 'xlink', 'filter', 'mask', 'cursor', 'tabindex', 'lang', 'nonce', 'Fill', 'viewbox', 'viewBOX', 'marker-end', 'font-family', 'data-', 'data-A'] as $name) {
        yield "attribute $name" => [svgiFile('<path d="M0 0" '.$name.'="1"/>')];
    }
    yield 'handler on the root' => [svgiFile(root: 'onload="alert(1)"')];
    foreach (['javascript:alert(1)', 'data:text/html,x', 'http://evil.test', '#id'] as $to) {
        yield "href $to" => [svgiFile('<path d="M0 0" href="'.$to.'"/>')];
        yield "xlink:href $to" => [svgiFile('<path d="M0 0" xmlns:xlink="http://www.w3.org/1999/xlink" xlink:href="'.$to.'"/>')];
    }
    yield 'link under another prefix' => [svgiFile('<path d="M0 0" xmlns:q="http://www.w3.org/1999/xlink" q:href="#a"/>')];
    yield 'xml:base' => [svgiFile(root: 'xml:base="https://evil.test/"')];
    yield 'xml:space with another word' => [svgiFile(root: 'xml:space="x"')];
    yield 'editor namespace' => [svgiFile(root: 'xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape"')];
    yield 'xlink name for another namespace' => [svgiFile(root: 'xmlns:xlink="http://evil.test/"')];
    yield 'attribute twice' => [svgiFile('<path d="M0 0" d="M1 1"/>')];

    foreach (['url(https://evil.test/a)', 'url(//evil.test/a)', 'url( #a )', 'url (#a)', "url('#a')", 'url(&quot;#a&quot;)', 'url(#a', 'url(#a) url(https://evil.test/)', 'url(#a) red', 'u\\72l(#a)', 'url/**/(#a)', 'red/**/',
        'URL(#a)', 'src(#a)', 'image-set(#a 1x)', 'var(--a)', 'expression(alert(1))', 'javascript:alert(1)', 'java&#115;cript:alert(1)', 'data:text/html', 'red;behavior:x', 'url(#a&#10;)', 'rgb(url(#a))'] as $value) {
        yield "fill $value" => [svgiFile('<path d="M0 0" fill="'.$value.'"/>')];
    }
    yield 'inside address in an attribute that takes none' => [svgiFile('<path d="M0 0" color="url(#a)"/>')];
    yield 'inside address in a gradient colour' => [svgiFile('<linearGradient id="a"><stop stop-color="url(#a)"/></linearGradient>')];
    yield 'address in a shape' => [svgiFile('<path d="url(#a)"/>')];
    yield 'address in a transform' => [svgiFile('<g transform="url(#a)"/>')];
    yield 'outside address in a clip path' => [svgiFile('<path clip-path="url(//evil.test/a)" d="M0 0"/>')];
    yield 'shape in a clip path' => [svgiFile('<path clip-path="circle(5px)" d="M0 0"/>')];
    yield 'more than a word where one belongs' => [svgiFile('<path display="none;x" d="M0 0"/>')];
    yield 'address where a word belongs' => [svgiFile('<path display="url(#a)" d="M0 0"/>')];
    yield 'comment opened in a label' => [svgiFile(root: 'aria-label="a/*b"')];
    yield 'tag in a comment before the picture' => ['<!-- <a> -->'.svgiFile()];
    // each of these reaches too far, or could: a few kilobytes of such curves keep a browser busy for seconds
    $curve = '<path stroke="red" fill="none" d="M0 0C20 9 9 20 24 24"/>';
    foreach (['curve far outside' => '<path d="M0 0C20000000 9000000 9000000 20000000 24000000 24000000"/>', 'far outside by an exponent' => '<path d="M0 0C2e7 9e6 9e6 2e7 24 24"/>',
        'far outside in small steps' => '<path d="M0 0'.str_repeat('c900 0 900 900 0 900', 20).'"/>', 'far outside by arcs' => '<path d="M0 0A9e6 9e6 0 0 1 24 24"/>', 'large circle' => '<circle r="1e7" cx="1e7"/>', 'wide points' => '<polyline points="0 0 1e7 1e7"/>',
        'very wide line' => '<g stroke-width="1e9">'.$curve.'</g>', 'wide line at a scale' => '<g stroke-width="300"><g transform="scale(100)">'.$curve.'</g></g>',
        'scale' => '<g transform="scale(1e6)">'.$curve.'</g>', 'nested scales' => str_repeat('<g transform="scale(10)">', 6).$curve.str_repeat('</g>', 6), 'scale beside another' => '<g transform="scale(1000) translate(1) scale(9)">'.$curve.'</g>',
        'matrix' => '<path transform="matrix(1 0 1e6 1 0 0)" d="M0 0V24"/>', 'skew' => '<path transform="skewX(89.9999)" d="M0 0V24"/>', 'shift' => '<path transform="translate(0 1e6)" d="M0 0V24"/>', 'scaled shift' => '<g transform="scale(900)"><path transform="translate(90)" d="M0 0"/></g>',
        'turn around a far point' => '<path transform="rotate(90 1e6 0)" d="M0 0"/>', 'picture in the picture' => '<svg viewBox="0 0 .001 .001">'.$curve.'</svg>', 'large clip path' => '<clipPath id="a"><circle r="1e7"/></clipPath>',
        'clip path used at a scale' => '<clipPath id="a"><circle r="2000"/></clipPath><g transform="scale(100)"><path clip-path="url(#a)" d="M0 0"/></g>', 'numbers past what browsers keep' => '<path d="M0 0H1e-100"/>', 'digits without end' => '<path d="M0 0H.'.str_repeat('0', 30).'1"/>',
        'inches on a circle' => '<circle r="20in"/>', 'em on a circle' => '<circle r="20em"/>', 'share of the picture on a shape' => '<rect width="90%" height="9"/>', 'wide line in inches' => '<g stroke-width="4in"/>',
        'arcs with endless digits' => '<path d="M0 0A9 9 0 0 1 9 9 '.str_repeat('2', 400).'"/>', 'steps after a new start' => '<path d="M0 0h1M0 0'.str_repeat('h900', 30).'"/>', 'clip path measured by its user' => '<clipPath id="a" clipPathUnits="objectBoundingBox"/>',
    ] as $name => $inside) {
        yield "drawing: $name" => [svgiFile($inside)];
    }
    yield 'drawing: tiny view box' => ['<svg '.SVGI_NS.' viewBox="0 0 .00001 .00001">'.$curve.'</svg>'];
    yield 'drawing: tiny size without a view box' => ['<svg '.SVGI_NS.' width=".00001" height="24">'.$curve.'</svg>'];
    // a browser drops a transform it cannot read and draws at full size
    foreach (['scale()', 'scale(1 1 1)', 'scale(.1.)', 'scale(.1,)', 'scale(,.1)', 'scale(.1,,.1)', 'scale(.1),', ',scale(.1)', 'scale(.1),,scale(.1)', 'scale(1e-300)', 'scale(1.)', 'translate()', 'translate(1 1 1)', 'rotate()', 'rotate(1 1)',
        'rotate(1 1 1 1)', 'skewX()', 'skewY(1 1)', 'matrix(1 0 0 1 0)', 'matrix(1 0 0 1 0 0 0)', 'scaleX(1)', 'Scale(1)', 'scale(1px)', 'scale(1'] as $transform) {
        yield "transform $transform" => [svgiFile('<g transform="'.$transform.'"/>')];
    }
    yield 'a skew near its limit after a tiny scale' => [svgiFile('<g transform="scale(1e-9)"><path transform="skewX(89.99999999)" d="M0 0h9v9z"/></g>')];
    yield 'a skew by three quarters of a turn' => [svgiFile('<path transform="skewX(270)" d="M0 0h1"/>')];
    yield 'a scale below what browsers keep' => [svgiFile('<path transform="scale(.71e-45)scale(1e15)scale(1e15)scale(1.4e15)" d="M0 0h1"/>')];
    yield 'a line width left out at a great scale' => [svgiFile('<path transform="scale(24001)" d="M0 0h.1"/>')];
    yield 'a skew over 80 degrees' => [svgiFile('<path transform="skewY(-81)" d="M0 0h1"/>')];
    yield 'a shift hidden by tiny scales' => [svgiFile('<path transform="scale(1e-30)scale(1e-30)translate(9e38)" d="M0 0h1"/>')];
    yield 'a drawing hidden by a tiny scale' => [svgiFile('<g transform="scale(1e-30)scale(1e30)"><path d="M0 0h1"/></g>')];
    yield 'a line that ignores the scale' => [svgiFile('<path transform="scale(.000001)" vector-effect="non-scaling-stroke" stroke-width="900000" d="M0 0h1"/>')];
    yield 'matrices that stretch with a turn between' => [svgiFile('<path transform="'.str_repeat('matrix(.98 .98 .02 -.02 0 0)rotate(-45)', 45).'" d="M0 0H1"/>')];
    yield 'unknown transform' => [svgiFile('<g transform="calc(1)"/>')];
    yield 'web address in an id' => [svgiFile('<g id="https://evil.test"/>')];
    yield 'script address in a label' => [svgiFile(root: 'aria-label="JavaScript:alert(1)"')];
    yield 'data address in a class' => [svgiFile(root: 'class="data:x"')];
    yield 'address in a data attribute' => [svgiFile(root: 'data-name="url(#a)"')];
    yield 'backslash in a label' => [svgiFile(root: 'aria-label="a\\62"')];

    $svg = svgiFile();
    yield 'doctype' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">'.$svg];
    yield 'lower case doctype' => ['<!doctype svg>'.$svg];
    yield 'internal entity' => ['<!DOCTYPE svg [<!ENTITY a "x">]>'.svgiFile('<title>&a;</title>')];
    yield 'external entity' => ['<!DOCTYPE svg [<!ENTITY a SYSTEM "file:///etc/hostname">]>'.svgiFile('<title>&a;</title>')];
    yield 'entity from outside' => ['<!DOCTYPE svg [<!ENTITY % a SYSTEM "http://evil.test/a.dtd"> %a;]>'.$svg];
    yield 'entities that multiply' => ['<!DOCTYPE svg [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;"><!ENTITY c "&b;&b;&b;&b;&b;&b;&b;&b;">]>'.svgiFile('<title>&c;</title>')];
    yield 'entity without doctype' => ['<!ENTITY a "x">'.$svg];
    yield 'style sheet instruction' => ['<?xml version="1.0"?><?xml-stylesheet type="text/css" href="https://evil.test/a.css"?>'.$svg];
    yield 'instruction first' => ['<?xml-stylesheet href="a.css"?>'.$svg];
    yield 'declaration twice' => ['<?xml version="1.0"?><?xml version="1.0"?>'.$svg];
    yield 'declaration after the start' => [' <?xml version="1.0"?>'.$svg];
    foreach (['UTF-16', 'UTF-7', 'ISO-8859-1', 'windows-1252'] as $encoding) {
        yield "declared $encoding" => ['<?xml version="1.0" encoding="'.$encoding.'"?>'.$svg];
    }
    yield 'xml 1.1' => ['<?xml version="1.1"?>'.$svg];
    yield 'no namespace' => ['<svg viewBox="0 0 24 24"><path d="M0 0"/></svg>'];
    yield 'other namespace' => ['<svg xmlns="http://www.w3.org/1999/xhtml" viewBox="0 0 24 24"/>'];
    yield 'nearly the namespace' => ['<svg xmlns="https://www.w3.org/2000/svg" viewBox="0 0 24 24"/>'];
    yield 'prefixed root' => ['<svg:svg xmlns:svg="http://www.w3.org/2000/svg" viewBox="0 0 24 24"/>'];
    yield 'mixed case root' => ['<SVG '.SVGI_NS.' viewBox="0 0 24 24"/>'];
    yield 'other root' => ['<g '.SVGI_NS.' viewBox="0 0 24 24"/>'];
    yield 'second root' => [$svg.$svg];
    yield 'trailing words' => [$svg.'x'];
    yield 'trailing html' => [$svg.'<script>alert(1)</script>'];
    yield 'html around' => ['<html><body>'.$svg.'</body></html>'];
    yield 'php before' => ['<?php echo 1; ?>'.$svg];
    yield 'php after' => [$svg.'<?php echo 1;'];
    yield 'nul inside' => [svgiFile("<title>a\0b</title>")];
    yield 'nul after' => [$svg."\0"];
    yield 'control character' => [svgiFile("<title>a\x01b</title>")];
    yield 'broken utf-8' => [svgiFile("<title>\xC3\x28</title>")];
    yield 'overlong utf-8' => [svgiFile("<title>\xC0\xBCscript</title>")];
    yield 'utf-8 byte order mark' => ["\xEF\xBB\xBF".$svg];
    yield 'utf-16 with mark' => ["\xFF\xFE".mb_convert_encoding($svg, 'UTF-16LE', 'UTF-8')];
    yield 'utf-16 without mark' => [(string) mb_convert_encoding($svg, 'UTF-16BE', 'UTF-8')];
    yield 'utf-7' => ['+ADw-svg xmlns=+ACI-http://www.w3.org/2000/svg+ACI-/+AD4-'];
    yield 'compressed' => [(string) gzencode($svg)];
    yield 'png before' => ["\x89PNG\r\n\x1A\n".$svg];
    yield 'gif before' => ['GIF89a'.$svg];

    foreach (['0 0 0 24', '0 0 24 0', '0 0 -1 24', '0 0 NaN 24', '0 0 Infinity 24', '0 0 1e999 24', '0 0 1e9 24', '1e9 0 24 24', '0 1e9 24 24', '0 0 24', '0 0 24 24 24', '', 'none', '0,,0,24,24', '0 0 1000000. 1000000.', '0 0 .'.str_repeat('0', 28).'1e129 24', '0 0 1e+100 24', '0 0 1'.str_repeat('0', 30).'e-29 24', '0 0 24px 24px', '0 0 0x18 24'] as $box) {
        yield "viewBox [$box]" => ['<svg '.SVGI_NS.' viewBox="'.$box.'" width="24" height="24"><path d="M0 0"/></svg>'];
    }
    foreach ([['0', '24'], ['-1', '24'], ['24', 'NaN'], ['1e999', '24'], ['24', '1e9'], ['24', ''], ['100%', '100%'], ['2em', '2em'], ['24 24', '24'], ['1000000.', '1000000.'], ['auto', 'auto']] as [$w, $h]) {
        yield "size only [$w] [$h]" => ['<svg '.SVGI_NS.' width="'.$w.'" height="'.$h.'"><path d="M0 0"/></svg>'];
    }
    yield 'a thread for a view box' => ['<svg '.SVGI_NS.' width="24" height="24" viewBox="0 0 24 2401"><path d="M0 0"/></svg>'];
    yield 'a thread for a size' => ['<svg '.SVGI_NS.' width="1" height="1000000" viewBox="0 0 24 24" preserveAspectRatio="xMidYMid slice"><path d="M0 0"/></svg>'];
    yield 'a thread in millimetres' => ['<svg '.SVGI_NS.' width="1mm" height="101mm" viewBox="0 0 24 24"><path d="M0 0"/></svg>'];
    yield 'a size in two units' => ['<svg '.SVGI_NS.' width="24" height="24in" viewBox="0 0 24 24"><path d="M0 0"/></svg>'];
    yield 'no size' => ['<svg '.SVGI_NS.'><path d="M0 0"/></svg>'];
    yield 'width only' => ['<svg '.SVGI_NS.' width="24"><path d="M0 0"/></svg>'];
    yield 'nothing wide beside a view box' => [svgiFile(root: 'width="0" height="24"')];
});

it('holds its limits exactly: bytes, elements and depth', function (): void {
    $pad = static fn (int $bytes): string => svgiFile('<!--'.str_repeat('a', $bytes - strlen(svgiFile('<!---->'))).'-->');
    expect(strlen($pad(51_200)))->toBe(51_200)
        ->and(SvgIconCheck::size($pad(51_200)))->toBe([24, 24])
        ->and(SvgIconCheck::size($pad(51_201)))->toBeNull()
        ->and(SvgIconCheck::MAX_BYTES)->toBe(51_200)->and(FloatingContact::ICON_MAX_BYTES)->toBe(51_200);

    // the root counts as one element and as the first level
    expect(SvgIconCheck::size(svgiFile(str_repeat('<g/>', 1_999))))->toBe([24, 24])
        ->and(SvgIconCheck::size(svgiFile(str_repeat('<g/>', 2_000))))->toBeNull()
        ->and(SvgIconCheck::size(svgiFile(str_repeat('<g>', 31).str_repeat('</g>', 31))))->toBe([24, 24])
        ->and(SvgIconCheck::size(svgiFile(str_repeat('<g>', 32).str_repeat('</g>', 32))))->toBeNull()
        ->and(SvgIconCheck::size(svgiFile(str_repeat('<g>', 5_000).str_repeat('</g>', 5_000))))->toBeNull();
});

it('holds the limits of the drawing exactly: how far a shape reaches, and what clip paths hold', function (): void {
    $takes = static fn (string $inside): bool => SvgIconCheck::size(svgiFile($inside)) !== null;
    // 1,000 times the smaller side of a 24 x 24 view box
    expect($takes('<path d="M0 0H24000"/>'))->toBeTrue()->and($takes('<path d="M0 0H24000.1"/>'))->toBeFalse()
        ->and($takes('<g transform="scale(100)"><path transform="scale(-2 1)" d="M0 0H-120"/></g>'))->toBeTrue()
        ->and($takes('<g transform="scale(100)"><path transform="scale(-2 1)" d="M0 0H-121"/></g>'))->toBeFalse();

    // a view box drawn at a size of another shape may be enlarged by the difference, one of the same shape is not
    $long = static fn (string $size, string $box, string $to): bool => SvgIconCheck::size('<svg '.SVGI_NS." $size viewBox=\"0 0 $box\"><path d=\"M0 0H$to\"/></svg>") !== null;
    expect($long('width="1cm" height="10cm"', '24 24', '2400'))->toBeTrue()->and($long('width="1cm" height="10cm"', '24 24', '2401'))->toBeFalse()
        ->and($long('width="24" height="24"', '240 24', '2400'))->toBeTrue()->and($long('width="24" height="24"', '240 24', '2401'))->toBeFalse()
        ->and($long('width="10" height="1"', '24 240', '240'))->toBeTrue()->and($long('width="10" height="1"', '24 240', '241'))->toBeFalse()
        ->and($long('width="100" height="10"', '240 24', '24000'))->toBeTrue()->and($long('', '240 24', '24000'))->toBeTrue()
        ->and($long('width="100"', '240 24', '24000'))->toBeTrue()->and($long('width="100" height="10"', '240 24', '24001'))->toBeFalse();
    // sides so small that their product is nothing
    expect($long('width="1e-200" height="1e-200"', '1e-200 1e-200', '1'))->toBeFalse()->and($long('width="1e-320" height="1e-320"', '1e-320 1e-320', '1'))->toBeFalse();
    // a transform on the picture itself, which not every browser heeds
    expect(SvgIconCheck::size('<svg '.SVGI_NS.' viewBox="0 0 24 24" transform="scale(1)"><path d="M0 0h1"/></svg>'))->toBeNull();
    // a clip path takes no scale and no shift from what stands around it
    $within = static fn (string $transform, string $r): bool => $takes('<g transform="'.$transform.'"><clipPath id="a"><circle r="'.$r.'"/></clipPath></g><path clip-path="url(#a)" d="M0 0h1"/>');
    expect($within('scale(.001)', '24000'))->toBeTrue()->and($within('scale(.001)', '24001'))->toBeFalse()
        ->and($within('scale(100)', '24000'))->toBeTrue()->and($within('translate(24000)', '24000'))->toBeTrue();
    // its own transform counts
    $own = static fn (string $r): bool => $takes('<clipPath id="a" transform="scale(10)"><circle r="'.$r.'"/></clipPath><path clip-path="url(#a)" d="M0 0h1"/>');
    expect($own('2400'))->toBeTrue()->and($own('2401'))->toBeFalse();
    // the limits of the numbers
    expect($takes('<path transform="skewX(80)" d="M0 0h1"/>'))->toBeTrue()->and($takes('<path transform="skewX(80.1)" d="M0 0h1"/>'))->toBeFalse()
        ->and($takes('<linearGradient x1="1000000"/>'))->toBeTrue()->and($takes('<linearGradient x1="1000001"/>'))->toBeFalse()
        ->and($takes('<path transform="scale(1e-6)scale(1e6)" d="M0 0h1"/>'))->toBeTrue()
        ->and($takes('<path transform="scale(1e-6)scale(1e-6)scale(1e6)scale(1e6)" d="M0 0h1"/>'))->toBeFalse();

    $clip = static fn (string $inside): string => '<clipPath id="a">'.$inside.'</clipPath>';
    $path = static fn (int $length): string => '<path d="'.str_pad('M0 0', $length).'"/>';
    expect($takes(str_repeat($clip('<circle r="1"/>'), 50)))->toBeTrue()
        ->and($takes(str_repeat($clip('<circle r="1"/>'), 51)))->toBeFalse()
        // two shapes in one clip path are joined, at a cost that has no measure
        ->and($takes($clip('<circle r="1"/><circle r="1"/>')))->toBeFalse()
        ->and($takes($clip('<g><circle r="1"/><circle r="1"/></g>')))->toBeFalse()
        ->and($takes($clip($path(2_000)).$clip('<g>'.$path(2_000).'</g>')))->toBeTrue()
        ->and($takes($clip($path(2_000)).$clip('<g>'.$path(2_001).'</g>')))->toBeFalse()
        // a clip shape counts for 40 beside its characters, times the shapes cut: 500 of them, or 5 where it has 3,960 characters
        ->and($takes($clip('<circle r="1"/>').'<g clip-path="url(#a)">'.str_repeat('<path d="M0 0"/>', 499).'</g>'))->toBeTrue()
        ->and($takes($clip('<circle r="1"/>').'<g clip-path="url(#a)">'.str_repeat('<path d="M0 0"/>', 500).'</g>'))->toBeFalse()
        ->and($takes($clip('<circle r="1"/>').str_repeat('<path clip-path="url(#a)" d="M0 0"/>', 500)))->toBeTrue()
        ->and($takes($clip('<circle r="1"/>').str_repeat('<path clip-path="url(#a)" d="M0 0"/>', 501)))->toBeFalse()
        // a shape under two cuts counts twice
        ->and($takes($clip('<circle r="1"/>').'<g clip-path="url(#a)"><g clip-path="url(#a)">'.str_repeat('<path d="M0 0"/>', 249).'</g></g>'))->toBeTrue()
        ->and($takes($clip('<circle r="1"/>').'<g clip-path="url(#a)"><g clip-path="url(#a)">'.str_repeat('<path d="M0 0"/>', 250).'</g></g>'))->toBeFalse()
        ->and($takes($clip('<path d="'.str_pad('M0 0', 3_960, 'h1').'"/>').str_repeat('<path clip-path="url(#a)" d="M0 0"/>', 5)))->toBeTrue()
        ->and($takes($clip('<path d="'.str_pad('M0 0', 3_960, 'h1').'"/>').str_repeat('<path clip-path="url(#a)" d="M0 0"/>', 6)))->toBeFalse()
        ->and($takes($clip('<polygon points="'.str_repeat('1 ', 2_001).'"/>')))->toBeFalse();
});

it('leaves the parser’s error handling as it found it', function (bool $before): void {
    $start = libxml_use_internal_errors($before);
    try {
        foreach ([svgiFile(), svgiFile('<g>'), svgiFile('<s:g/>'), 'x', ''] as $svg) {
            SvgIconCheck::size($svg);
            expect(libxml_get_errors())->toBe([])
                ->and(libxml_use_internal_errors($before))->toBe($before);
        }
    } finally {
        libxml_use_internal_errors($start);
    }
})->with([true, false]);
