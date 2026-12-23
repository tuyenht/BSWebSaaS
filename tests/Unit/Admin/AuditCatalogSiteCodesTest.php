<?php

declare(strict_types=1);

use App\Modules\Admin\Support\AuditCatalog;

/*
 * What a website sees of its own log is decided code by code: a code added to the catalog must be put
 * in the visible or in the hidden list, on purpose.
 */

it('puts every catalogued code in exactly one of the visible and the hidden list', function (): void {
    $catalogued = array_merge(...array_values(AuditCatalog::GROUPS));
    $visible = array_keys(AuditCatalog::SITE_VISIBLE);
    $hidden = [...AuditCatalog::SITE_HIDDEN, ...AuditCatalog::GROUPS[AuditCatalog::PLANS]];

    expect(array_values(array_diff($catalogued, $visible, $hidden)))->toBe([], 'decide whether a website sees these codes')
        ->and(array_values(array_intersect($visible, $hidden)))->toBe([])
        ->and(array_values(array_diff([...$visible, ...$hidden], $catalogued)))->toBe([])
        ->and(array_values(array_diff(AuditCatalog::SITE_MEMBERS_ONLY, $visible)))->toBe([]);
});

it('keeps every own-account code among those shown for members only', function (): void {
    $personal = array_values(array_filter(array_keys(AuditCatalog::SITE_VISIBLE),
        fn (string $code): bool => str_starts_with($code, 'auth.') || str_starts_with($code, 'identity.')));

    expect($personal)->toEqualCanonicalizing(AuditCatalog::SITE_MEMBERS_ONLY);
});

it('shows a website no plan, billing or platform code, and of the site creation only that it was made', function (): void {
    $visible = array_keys(AuditCatalog::SITE_VISIBLE);

    expect(array_values(array_filter($visible, fn (string $code): bool => preg_match('/^(billing|platform|tenancy\.(plan|customer|site))\./', $code) === 1)))->toBe([])
        ->and(array_values(array_filter($visible, fn (string $code): bool => str_starts_with($code, 'provisioning.'))))->toBe(['provisioning.site.provisioned'])
        ->and(AuditCatalog::siteGroups())->not->toContain('plans')->toContain('settings', 'support', 'new_site');
});
