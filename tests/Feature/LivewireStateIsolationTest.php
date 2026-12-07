<?php

use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Features\SupportDisablingBackButtonCache\SupportDisablingBackButtonCache;

// Pest runs a file's tests in order: the first leaves Livewire's "inject the scripts" and "no-cache"
// flags on, as a component rendered outside Livewire::test does; the second must start with them off,
// or the page it renders would carry Livewire's scripts, styles or no-cache headers.

it('leaves Livewire\'s asset flags on, as a component rendered outside Livewire::test does', function (): void {
    SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = true;
    SupportAutoInjectedAssets::$forceAssetInjection = true;
    SupportDisablingBackButtonCache::$disableBackButtonCache = true;

    expect(SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest)->toBeTrue();
});

it('starts the next test with Livewire\'s asset and no-cache flags off', function (): void {
    expect(SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest)->toBeFalse()
        ->and(SupportAutoInjectedAssets::$forceAssetInjection)->toBeFalse()
        ->and(SupportDisablingBackButtonCache::$disableBackButtonCache)->toBeFalse();
});
