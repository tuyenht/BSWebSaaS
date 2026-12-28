<?php

declare(strict_types=1);

use App\Modules\Theme\Components\MapLink;

/* Which pasted map a page can show in its frame, and the one address it is kept as. */

it('keeps the embed address, bare or inside the whole code', function (string $pasted, string $kept): void {
    expect(MapLink::embed($pasted))->toBe($kept)
        ->and(MapLink::embed($kept))->toBe($kept);
})->with([
    'bare' => [' https://www.google.com/maps/embed?pb=!1m18 ', 'https://www.google.com/maps/embed?pb=!1m18'],
    'code' => ['<iframe src="https://www.google.com/maps/embed?pb=!1m18&amp;hl=vi" width="600"></iframe>', 'https://www.google.com/maps/embed?pb=!1m18&hl=vi'],
    'code with other attributes first' => ["<p><iframe width='600' data-src='x' src='https://www.google.com/maps/embed?pb=1'></iframe></p>", 'https://www.google.com/maps/embed?pb=1'],
    'my maps' => ['https://www.google.com/maps/d/u/0/embed?mid=1a&ll=1', 'https://www.google.com/maps/d/u/0/embed?mid=1a&ll=1'],
    'search embed on another host' => ['https://maps.google.com/maps?q=Ha%20Noi&output=embed', 'https://www.google.com/maps?q=Ha%20Noi&output=embed'],
    'country host' => ['https://www.google.com.vn/maps/embed?pb=1', 'https://www.google.com/maps/embed?pb=1'],
]);

it('refuses what a frame would not show', function (string $pasted): void {
    expect(MapLink::embed($pasted))->toBeNull();
})->with([
    'blank' => [''],
    'share link' => ['https://maps.app.goo.gl/abc123'],
    'place page' => ['https://www.google.com/maps/place/Ha+Noi/@21.0,105.8,12z'],
    'place page naming the embed' => ['https://www.google.com/maps/place/x?a=output=embed'],
    'empty embed' => ['https://www.google.com/maps/embed'],
    'another site' => ['https://google.com.evil.example/maps/embed?pb=1'],
    'another site in the code' => ['<iframe src="https://evil.example/maps/embed?pb=1"></iframe>'],
    'plain http' => ['http://www.google.com/maps/embed?pb=1'],
    'script' => ['javascript:alert(1)//https://www.google.com/maps/embed?pb=1'],
    'quote inside' => ['https://www.google.com/maps/embed?pb=1"onload=x'],
    'text' => ['Số 1 Đường Ợ'],
]);
