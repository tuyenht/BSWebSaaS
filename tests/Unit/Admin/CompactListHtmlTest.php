<?php

use App\Modules\Admin\Support\CompactListHtml;

it('sends the list as it is when a pattern fails, never an empty one', function () {
    $rows = str_repeat("<div  class=\"a   b\">\n   <svg><path d=\"M0 0\"/></svg>\n</div>\n   <p>row</p>\n", 200);
    $html = '<div wire:id="x">'.$rows.'</div>';
    $backtrack = ini_get('pcre.backtrack_limit');
    $jit = ini_get('pcre.jit');
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '1');
    try {
        $out = CompactListHtml::apply($html);
    } finally {
        ini_set('pcre.backtrack_limit', (string) $backtrack);
        ini_set('pcre.jit', (string) $jit);
    }

    expect($out)->toBe($html)->and($out)->toContain('<p>row</p>');
});

it('makes a run of white space between two tags one character, a line break when the run held one', function () {
    $out = CompactListHtml::apply("<div wire:id=\"x\"><ul>\n    <li>a</li>   <li>b</li>\n\n  </ul></div>");

    expect($out)->toBe("<div wire:id=\"x\"><ul>\n<li>a</li> <li>b</li>\n</ul></div>");
});

it('leaves text with words, <pre>, <textarea>, <script>, <style>, comments and a quoted value as they are', function () {
    // each holds tags or white space between tags that the rules would change anywhere else
    $keep = "<p>two  words   here</p><pre><b>a</b>   <i>b</i>\n\n</pre><textarea>  <b>x</b>\n\n  <i>y</i></textarea>"
        ."<script>if (a  <  b) {\n    go()\n}</script><style>.a  <  .b { color:  red }</style><!--  <b>a</b>\n\n  <i>note</i>  -->"
        .'<p data-class="a  b">x</p>';
    $out = CompactListHtml::apply('<div wire:id="x">'.$keep.'</div>');

    expect($out)->toBe('<div wire:id="x">'.$keep.'</div>');
});

it('puts one space between a tag\'s attributes and between its class names, never inside another quoted value', function () {
    $out = CompactListHtml::apply("<div wire:id=\"x\"><a  class=\"  a\n   b  \"   title=\"two  spaces\"\n   data-x='one  two'>t</a></div>");

    expect($out)->toBe("<div wire:id=\"x\"><a class=\"a b\" title=\"two  spaces\" data-x='one  two'>t</a></div>");
});

it('points every copy of a repeated icon at one shared path kept at the end, and leaves a single icon whole', function () {
    $icon = fn (string $cls, string $d): string => '<svg class="'.$cls.'" viewBox="0 0 24 24" aria-hidden="true"><path d="'.$d.'"/></svg>';
    $html = '<div wire:id="x">'.$icon('size-4', 'M1 1').$icon('size-5 text-danger', 'M1 1').$icon('size-4', 'M2 2').'</div>';
    $out = CompactListHtml::apply($html);
    $id = 'lmi-'.substr(md5('M1 1'), 0, 10);

    expect($out)->toContain('<svg class="size-4" viewBox="0 0 24 24" aria-hidden="true"><use href="#'.$id.'"/></svg>')
        // each copy keeps its own attributes (size, colour)
        ->toContain('<svg class="size-5 text-danger" viewBox="0 0 24 24" aria-hidden="true"><use href="#'.$id.'"/></svg>')
        // an icon drawn once keeps its own path
        ->toContain($icon('size-4', 'M2 2'))
        ->and(substr_count($out, 'd="M1 1"'))->toBe(1)
        ->and($out)->toContain('<defs><path id="'.$id.'" d="M1 1"/></defs></svg></div>')
        ->and($out)->not->toContain('d="M2 2"/></defs>');
});

it('changes nothing from the menu kit on, which the rows\' menus copy as it is', function () {
    $icon = '<svg class="size-4"><path d="M1 1"/></svg>';
    $kit = "<template data-lm-kit=\"row\" wire:key=\"lmk-1\">\n    ".$icon.$icon."\n</template>";
    $out = CompactListHtml::apply("<div wire:id=\"x\">\n   ".$icon.$icon."\n   ".$kit.'</div>');

    expect($out)->toEndWith($kit.'</div>')
        ->and(substr_count($out, 'd="M1 1"'))->toBe(3)
        ->and($out)->toStartWith("<div wire:id=\"x\">\n<svg class=\"size-4\"><use href=");
});

it('sends a list holding another Livewire component as it is, since that one is drawn on its own later', function () {
    $html = "<div wire:id=\"x\">\n    <div wire:id=\"y\">  <svg><path d=\"M1 1\"/></svg><svg><path d=\"M1 1\"/></svg></div>\n</div>";

    expect(CompactListHtml::apply($html))->toBe($html);
});

it('keeps the shared icon paths in a hidden <svg> that screen readers skip and Livewire keys by its content', function () {
    $out = CompactListHtml::apply('<div wire:id="x"><svg><path d="M1 1"/></svg><svg><path d="M1 1"/></svg></div>');
    $defs = '<path id="lmi-'.substr(md5('M1 1'), 0, 10).'" d="M1 1"/>';

    expect($out)->toContain('<svg aria-hidden="true" focusable="false" width="0" height="0" style="position:absolute" wire:key="lmi-'.md5($defs).'"><defs>'.$defs.'</defs></svg></div>');
});

it('sends text with no closing tag as it is', function () {
    expect(CompactListHtml::apply("<div wire:id=\"x\">\n   <br>\n   <br>"))->toBe("<div wire:id=\"x\">\n   <br>\n   <br>");
});

it('leaves an icon inside a wire:ignore element whole and uncounted, since the page keeps that element from an earlier answer', function () {
    $icon = '<svg class="size-4"><path d="M1 1"/></svg>';
    $kept = '<div hidden wire:ignore data-guide-box><template data-guide-icons><span>'.$icon.'</span></template><div>'.$icon.'</div></div>';
    $out = CompactListHtml::apply('<div wire:id="x">'.$kept.$icon.'</div>');

    // the one icon outside is drawn once there, so it stays whole too and no shared copy is sent
    expect($out)->toBe('<div wire:id="x">'.$kept.$icon.'</div>');

    $out = CompactListHtml::apply('<div wire:id="x">'.$kept.$icon.$icon.'</div>');
    $use = '<svg class="size-4"><use href="#lmi-'.substr(md5('M1 1'), 0, 10).'"/></svg>';

    // the element left alone ends at its own end tag, past the <div> inside it
    expect($out)->toStartWith('<div wire:id="x">'.$kept.$use.$use.'<svg aria-hidden="true"');
});

it('reads wire:ignore only as an attribute: a quoted value holding it or a ">" is skipped, and wire:ignore.self is redrawn', function () {
    $icon = '<svg class="size-4"><path d="M1 1"/></svg>';
    $use = '<svg class="size-4"><use href="#lmi-'.substr(md5('M1 1'), 0, 10).'"/></svg>';
    $out = CompactListHtml::apply('<div wire:id="x"><div x-show="a > b" title=" wire:ignore">'.$icon.'</div>'
        .'<p wire:ignore.self>'.$icon.'</p><span class="a" wire:ignore.children>'.$icon.'</span></div>');

    expect($out)->toStartWith('<div wire:id="x"><div x-show="a > b" title=" wire:ignore">'.$use.'</div><p wire:ignore.self>'.$use.'</p>'
        .'<span class="a" wire:ignore.children>'.$icon.'</span><svg aria-hidden="true"');
});

it('leaves every icon whole when wire:ignore shows up outside a start tag, where the element it would name is unknown', function () {
    $icon = '<svg class="size-4"><path d="M1 1"/></svg>';
    $html = '<div wire:id="x"><p>add wire:ignore to it</p>'.$icon.$icon.'</div>';

    expect(CompactListHtml::apply($html))->toBe($html)
        // a "<" inside a quoted value before it is not a start tag either
        ->and(CompactListHtml::apply('<div wire:id="x"><div x-show="a < b" wire:ignore>'.$icon.'</div>'.$icon.$icon.'</div>'))
        ->toBe('<div wire:id="x"><div x-show="a < b" wire:ignore>'.$icon.'</div>'.$icon.$icon.'</div>');
});

it('points an icon inside a <template> at a copy even when it is drawn once, since what the browser drew from it stays', function () {
    $icon = '<svg class="size-4"><path d="M1 1"/></svg>';
    $use = '<svg class="size-4"><use href="#lmi-'.substr(md5('M1 1'), 0, 10).'"/></svg>';
    $once = '<svg class="size-5"><path d="M2 2"/></svg>';
    $out = CompactListHtml::apply('<div wire:id="x"><template x-if="open"><p>'.$icon.'</p></template>'.$once.'</div>');

    expect($out)->toStartWith('<div wire:id="x"><template x-if="open"><p>'.$use.'</p></template>'.$once.'<svg aria-hidden="true"')
        ->toContain('<defs><path id="lmi-'.substr(md5('M1 1'), 0, 10).'" d="M1 1"/></defs>')
        // the icon outside any template, drawn once, keeps its own path
        ->and(substr_count($out, 'd="M2 2"'))->toBe(1);
});

it('reads a template to its own end tag past a template inside it, and to the end when it is not closed', function () {
    $icon = fn (string $d): string => '<svg><path d="'.$d.'"/></svg>';
    $id = fn (string $d): string => '<svg><use href="#lmi-'.substr(md5($d), 0, 10).'"/></svg>';
    $html = '<div wire:id="x"><template x-for="r in rows"><template x-if="r.a">'.$icon('M1 1').'</template>'.$icon('M2 2')
        .'</template>'.$icon('M3 3').'<template x-if="b > c">'.$icon('M4 4').'</div>';
    $out = CompactListHtml::apply($html);

    expect($out)->toStartWith('<div wire:id="x"><template x-for="r in rows"><template x-if="r.a">'.$id('M1 1').'</template>'.$id('M2 2')
        .'</template>'.$icon('M3 3').'<template x-if="b > c">'.$id('M4 4').'<svg aria-hidden="true"');

    // an end tag with no start tag before it is skipped: the icons after it are counted as drawn
    expect(CompactListHtml::apply('<div wire:id="x"></template>'.$icon('M3 3').'</div>'))
        ->toBe('<div wire:id="x"></template>'.$icon('M3 3').'</div>');
});

it('takes "template" only as a tag name: a longer name or a word in text is not one', function () {
    $icon = '<svg><path d="M1 1"/></svg>';
    $html = '<div wire:id="x"><templates>'.$icon.'</templates><p>a template here</p><template-x>'.$icon.'</template-x></div>';
    $out = CompactListHtml::apply($html);

    // two icons outside any template: one copy, both pointing at it, the same as without the template rule
    expect(substr_count($out, 'd="M1 1"'))->toBe(1)
        ->and(substr_count($out, '<use href='))->toBe(2);
    expect(CompactListHtml::apply('<div wire:id="x"><templates>'.$icon.'</templates></div>'))
        ->toBe('<div wire:id="x"><templates>'.$icon.'</templates></div>');
});

it('leaves an icon in a template inside a wire:ignore element whole, since the page keeps that element as it was', function () {
    $icon = '<svg><path d="M1 1"/></svg>';
    $html = '<div wire:id="x"><div wire:ignore><template data-i>'.$icon.'</template></div></div>';

    expect(CompactListHtml::apply($html))->toBe($html);
});

it('reads past a wire:ignore element inside another one to the next element left alone', function () {
    $icon = '<svg><path d="M1 1"/></svg>';
    $use = '<svg><use href="#lmi-'.substr(md5('M1 1'), 0, 10).'"/></svg>';
    $kept = '<div wire:ignore><p wire:ignore>'.$icon.'</p></div><span wire:ignore>'.$icon.'</span>';
    $out = CompactListHtml::apply('<div wire:id="x">'.$kept.$icon.$icon.'</div>');

    expect($out)->toStartWith('<div wire:id="x">'.$kept.$use.$use.'<svg aria-hidden="true"');
});

it('leaves an icon inside an island whole and uncounted, since a later answer may skip the island and the page keeps it', function () {
    $icon = '<svg><path d="M1 1"/></svg>';
    $use = '<svg><use href="#lmi-'.substr(md5('M1 1'), 0, 10).'"/></svg>';
    $meta = 'type=island|name=picker|token=ab12-1|mode=morph';
    $island = '<!--[if FRAGMENT:'.$meta.']><![endif]--><div>'.$icon.'<template x-if="a">'.$icon.'</template></div><!--[if ENDFRAGMENT:'.$meta.']><![endif]-->';

    // the only other copy is outside: drawn once, kept whole
    expect(CompactListHtml::apply('<div wire:id="x">'.$island.$icon.'</div>'))->toBe('<div wire:id="x">'.$island.$icon.'</div>');
    // two outside point at a copy, the island's stay whole
    expect(CompactListHtml::apply('<div wire:id="x">'.$island.$icon.$icon.'</div>'))
        ->toStartWith('<div wire:id="x">'.$island.$use.$use.'<svg aria-hidden="true"');
    // an island with no end marker keeps everything after its start
    $open = '<!--[if FRAGMENT:'.$meta.']><![endif]--><p>'.$icon.'</p>';
    expect(CompactListHtml::apply('<div wire:id="x">'.$icon.$open.$icon.'</div>'))->toBe('<div wire:id="x">'.$icon.$open.$icon.'</div>');
    // another fragment (not an island) is redrawn with the rest
    $frag = '<!--[if FRAGMENT:type=other|name=n]><![endif]-->'.$icon.'<!--[if ENDFRAGMENT:type=other|name=n]><![endif]-->';
    expect(CompactListHtml::apply('<div wire:id="x">'.$frag.$icon.'</div>'))
        ->toStartWith('<div wire:id="x"><!--[if FRAGMENT:type=other|name=n]><![endif]-->'.$use.'<!--[if ENDFRAGMENT:type=other|name=n]><![endif]-->'.$use.'<svg aria-hidden="true"');
});

it('closes an island at its own end marker only, the island after it read on its own', function () {
    $icon = '<svg><path d="M1 1"/></svg>';
    $use = '<svg><use href="#lmi-'.substr(md5('M1 1'), 0, 10).'"/></svg>';
    $a = 'type=island|name=a|token=t-1|mode=morph';
    $b = 'type=island|name=b|token=t-2|mode=morph';
    $isl = fn (string $m, string $in): string => '<!--[if FRAGMENT:'.$m.']><![endif]-->'.$in.'<!--[if ENDFRAGMENT:'.$m.']><![endif]-->';
    $html = '<div wire:id="x">'.$isl($a, $icon).$icon.$icon.$isl($b, $icon).'</div>';

    expect(CompactListHtml::apply($html))->toStartWith('<div wire:id="x">'.$isl($a, $icon).$use.$use.$isl($b, $icon).'<svg aria-hidden="true"');
});

it('leaves what looks like an icon in the text of a <script>, <textarea> or <style> as it was written', function () {
    $icon = '<svg><path d="M1 1"/></svg>';
    $use = '<svg><use href="#lmi-'.substr(md5('M1 1'), 0, 10).'"/></svg>';
    $texts = '<script type="text/x">'.$icon.$icon.'</script><TEXTAREA name="t">'.$icon.'</textarea ><style>'.$icon.'</style>';

    expect(CompactListHtml::apply('<div wire:id="x">'.$texts.$icon.'</div>'))->toBe('<div wire:id="x">'.$texts.$icon.'</div>')
        ->and(CompactListHtml::apply('<div wire:id="x">'.$texts.$icon.$icon.'</div>'))
        ->toStartWith('<div wire:id="x">'.$texts.$use.$use.'<svg aria-hidden="true"');
    // a name that only starts like one is an element, and a <script> left open keeps the rest
    expect(CompactListHtml::apply('<div wire:id="x"><scripts>'.$icon.'</scripts>'.$icon.'</div>'))->toContain($use)
        ->and(CompactListHtml::apply('<div wire:id="x">'.$icon.'<script>'.$icon.$icon.'</div>'))->toBe('<div wire:id="x">'.$icon.'<script>'.$icon.$icon.'</div>');
});

it('counts an icon after a part left alone inside a template as in the template', function () {
    $icon = '<svg><path d="M1 1"/></svg>';
    $use = '<svg><use href="#lmi-'.substr(md5('M1 1'), 0, 10).'"/></svg>';
    $html = '<div wire:id="x"><template x-if="a"><b wire:ignore>k</b>'.$icon.'</template></div>';

    expect(CompactListHtml::apply($html))->toStartWith('<div wire:id="x"><template x-if="a"><b wire:ignore>k</b>'.$use.'</template><svg aria-hidden="true"');
});

it('keeps a part left alone inside another one whole to the farther end of the two', function () {
    $icon = '<svg><path d="M1 1"/></svg>';
    $use = '<svg><use href="#lmi-'.substr(md5('M1 1'), 0, 10).'"/></svg>';
    $meta = 'type=island|name=p|token=t-1|mode=morph';
    // an island opened inside a wire:ignore element and closed after it: all of it stays as it was
    $kept = '<div wire:ignore><!--[if FRAGMENT:'.$meta.']><![endif]-->'.$icon.'</div>'.$icon.'<!--[if ENDFRAGMENT:'.$meta.']><![endif]-->';

    expect(CompactListHtml::apply('<div wire:id="x">'.$kept.$icon.$icon.'</div>'))
        ->toStartWith('<div wire:id="x">'.$kept.$use.$use.'<svg aria-hidden="true"');
});
