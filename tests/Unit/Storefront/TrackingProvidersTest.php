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
    ['webhook', 'https://hooks.zapier.com/x/1', 'http://hooks.zapier.com/x/1'],
    ['webhook', 'https://hooks.zapier.com/x/1', 'https://a b'],
    ['reddit', 't2_abc123', 'abc123'],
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
    'webhook in a sentence' => ['webhook', 'Gửi về https://hooks.zapier.com/x/1 nhé', 'https://hooks.zapier.com/x/1'],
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

it('offers a click-to-load choice only for heavy widgets and campaign-only visits only for browser-only ad tags', function (): void {
    expect(TrackingProviders::strategies('zalo_oa'))->toBe(['facade', 'idle', 'now'])
        ->and(TrackingProviders::strategies('ga4'))->toBe(['idle', 'now'])
        ->and(TrackingProviders::strategies('webhook'))->toBe([])
        ->and(TrackingProviders::recommendedStrategy('messenger'))->toBe('facade')
        ->and(TrackingProviders::recommendedStrategy('webhook'))->toBeNull()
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
