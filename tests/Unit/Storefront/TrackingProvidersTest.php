<?php

use App\Modules\Storefront\Tracking\TrackingProviders;

/*
 * The tracking tools' catalog (board c-integrations-panel): what each id must look like, the id taken
 * out of a pasted snippet, the «looks like another tool's id» hint, and the load choices each offers.
 */

it('accepts each tool’s own id and refuses another’s', function (string $tool, string $good, string $bad): void {
    expect(TrackingProviders::accepts($tool, $good))->toBeTrue()
        ->and(TrackingProviders::accepts($tool, $bad))->toBeFalse();
})->with([
    ['ga4', 'G-8XY2AVML7Q', 'UA-1234-1'],
    ['meta', '481920735560284', '48192'],
    ['gads', 'AW-11223344', 'AW-12'],
    ['tiktok', 'CABCDEFGHIJK1', 'ABCDEFGHIJK1'],
    ['gtm', 'GTM-ABC12', 'GTM-A'],
    ['tiktok', 'CABCDEFGHIJK1', 'createElement'],
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde', "64f1a2b3c4d5e6f7a8b9c0d1/1h\nabc"],
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde', str_repeat('a', 2049)],
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde', "64f1a2b3c4d5e6f7a8b9c0d1/1h\u{0085}abc"],   // a C1 control character, refused by the table too
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde', "64f1a2b3c4d5e6f7a8b9c0d1/1h\xffabc"],       // not UTF-8
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/default', '64f1a2b3c4d5e6f7a8b9c0d1/1h"><script>'],   // a quote or < could break out when printed
    ['tawk', '64F1A2B3C4D5E6F7A8B9C0D1/1HABCDE', "64f1a2b3c4d5e6f7a8b9c0d1/1h'abc"],
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde', 'a1b2c3d4e5f6a7b8/1habcde'],                 // property id shorter than 24 hex
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde', 'property/widget'],
    ['tawk', '64f1a2b3c4d5e6f7a8b9c0d1/'.str_repeat('a', 32), '64f1a2b3c4d5e6f7a8b9c0d1/'.str_repeat('a', 33)],
    ['reddit', 't2_abc123', 'abc123'],
    ['reddit', 'a2_abc123', 'b2_abc123'],                                                // Reddit now issues a2_ pixel ids too
]);

it('takes the id out of a pasted snippet and leaves a bare id alone', function (string $tool, string $pasted, ?string $id): void {
    expect(TrackingProviders::extractId($tool, $pasted))->toBe($id);
})->with([
    'GA4 script' => ['ga4', '<script async src="https://www.googletagmanager.com/gtag/js?id=G-8xy2avml7q"></script>', 'G-8XY2AVML7Q'],
    'GA4 bare id' => ['ga4', 'G-8XY2AVML7Q', null],
    'GA4 bare id, lower case' => ['ga4', 'g-8xy2avml7q', null],
    'Meta init call' => ['meta', "fbq('init', '481920735560284');", '481920735560284'],
    'Meta id in a sentence' => ['meta', 'Pixel 481920735560284 của tôi', '481920735560284'],
    'Meta bare id' => ['meta', '481920735560284', null],
    'Google Ads tag' => ['gads', "gtag('config', 'aw-11223344');", 'AW-11223344'],
    'TikTok code' => ['tiktok', "ttq.load('CABCDEFGHIJK12');", 'CABCDEFGHIJK12'],
    'Zalo OA widget' => ['zalo_oa', '<div class="zalo-chat-widget" data-oaid="3388776655"></div>', '3388776655'],
    'Tawk property link' => ['tawk', 'https://embed.tawk.to/64f1a2b3c4d5e6f7a8b9c0d1/1habcde', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde'],
    'Tawk link with a longer hex run' => ['tawk', 'https://embed.tawk.to/ff64f1a2b3c4d5e6f7a8b9c0d1/1habcde', null],
    'Tawk link with a widget id cut short' => ['tawk', 'https://embed.tawk.to/64f1a2b3c4d5e6f7a8b9c0d1/1h-abcde', null],
    'TikTok full base code' => ['tiktok', "!function (w, d, t) { var o=d.createElement(t); ttq.load('CABCDEFGHIJK12'); ttq.page(); }(window, document, 'ttq');", 'CABCDEFGHIJK12'],
    'TikTok id in a sentence' => ['tiktok', 'Pixel ID: CABCDEFGHIJK12 nhé', 'CABCDEFGHIJK12'],
    'nothing to find' => ['ga4', 'xin chào', null],
    'a tool with no extractor' => ['linkedin', 'Partner 12345', null],
]);

it('says whose id a wrong one looks like', function (): void {
    expect(TrackingProviders::foreignOwner('meta', 'G-8XY2AVML7Q'))->toBe('Google Analytics 4')
        ->and(TrackingProviders::foreignOwner('ga4', 'GTM-ABC12'))->toBe('Google Tag Manager')
        ->and(TrackingProviders::foreignOwner('ga4', 'AW-11223344'))->toBe('Google Ads')
        ->and(TrackingProviders::foreignOwner('gtm', 'CABCDEFGHIJK12'))->toBe('TikTok')
        ->and(TrackingProviders::foreignOwner('ga4', 'G-8XY2AVML7Q'))->toBeNull()
        ->and(TrackingProviders::foreignOwner('ga4', 'hello'))->toBeNull();
});

it('offers a click-to-load choice only for the tag manager, no choice for a chat, and campaign-only visits only for browser-only ad tags', function (): void {
    expect(TrackingProviders::strategies('gtm'))->toBe(['facade', 'idle', 'now'])
        ->and(TrackingProviders::strategies('zalo_oa'))->toBe(['facade'])
        ->and(TrackingProviders::strategies('tawk'))->toBe(['facade'])
        ->and(TrackingProviders::strategies('ga4'))->toBe(['idle', 'now'])
        ->and(TrackingProviders::strategies('nope'))->toBe([])
        ->and(TrackingProviders::recommendedStrategy('tawk'))->toBe('facade')
        ->and(TrackingProviders::recommendedStrategy('nope'))->toBeNull()
        ->and(TrackingProviders::scopable('zalo'))->toBeTrue()
        ->and(TrackingProviders::scopable('meta'))->toBeFalse()      // sent from the server too
        ->and(TrackingProviders::scopable('ga4'))->toBeFalse()       // analytics, not ads
        ->and(TrackingProviders::recommendedScope('zalo'))->toBe('all')
        ->and(TrackingProviders::recommendedScope('x_ads'))->toBe('campaign');
});

it('lists only lower-case keys the table accepts, each with a pattern PHP can run', function (): void {
    foreach (TrackingProviders::all() as $key => $tool) {
        expect($key)->toMatch('/^[a-z][a-z0-9_]{1,31}$/')
            ->and(@preg_match($tool['pattern'], ''))->not->toBeFalse();
    }
});
