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
