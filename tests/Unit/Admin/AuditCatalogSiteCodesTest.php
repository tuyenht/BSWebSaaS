<?php

declare(strict_types=1);

use App\Modules\Admin\Support\AuditCatalog;
use Tests\Fixtures\AuditCodesWritten;

/*
 * What a website sees of its own log is decided code by code: a code added to the catalog must be put
 * in the visible or in the hidden list, on purpose. And every code the product writes is decided: one
 * that is in no list would be seen by nobody, and nothing would say so.
 */

/** The codes put together from parts where they are written, which the scan of the source cannot read. */
const CODES_FROM_PARTS = [
    'app/Modules/Admin/Notifications/TwoFactorDisabledNotification.php: \'auth.2fa.\' . $this->event() . \'_notice_failed\'' => [
        'auth.2fa.disabled_notice_failed', 'auth.2fa.enabled_notice_failed', 'auth.2fa.moved_notice_failed',
        'auth.2fa.passkey_added_notice_failed', 'auth.2fa.passkey_removed_notice_failed', 'auth.2fa.passkey_alone_notice_failed',
    ],
    'app/Modules/Provisioning/Console/RecheckDomainsCommand.php: \'tenancy.domain.\' . $event[\'event\']' => [
        'tenancy.domain.failing', 'tenancy.domain.expiring', 'tenancy.domain.recovered', 'tenancy.domain.lost', 'tenancy.domain.wait_expired',
    ],
];

it('has decided, for every code the product writes, whether a website sees it', function (): void {
    $written = new AuditCodesWritten(dirname(__DIR__, 3));
    $decided = [...array_keys(AuditCatalog::SITE_VISIBLE), ...AuditCatalog::SITE_HIDDEN, ...AuditCatalog::SITE_HIDDEN_UNNAMED, ...AuditCatalog::GROUPS[AuditCatalog::PLANS]];
    $codes = $written->codes;
    foreach (CODES_FROM_PARTS as $where => $parts) {
        $codes += array_fill_keys($parts, $where);
    }

    // the scan reads what it should: a literal, a constant, a `match`, a ternary, a helper's parameter, a static helper
    expect(array_diff(['cms.menu.saved', 'rbac.owner.recovered', 'settings.admin_ip.off', 'cms.content_block.unpublished', 'tenancy.domain.taken_over',
        'cms.redirect.external_added', 'billing.checkout.cancelled', 'audit.month_deleted', 'cms.entry.dates_changed'], array_keys($written->codes)))->toBe([])
        ->and(array_keys($written->unread))->toEqualCanonicalizing(array_keys(CODES_FROM_PARTS), 'write the whole code where it is passed, or name the codes here')
        ->and(array_diff_key($codes, array_flip($decided)))->toBe([], 'put these codes in SITE_VISIBLE or SITE_HIDDEN of AuditCatalog')
        // and the list of codes without a sentence holds none that has one, or that nothing writes
        ->and(array_values(array_intersect(AuditCatalog::SITE_HIDDEN_UNNAMED, array_merge(...array_values(AuditCatalog::GROUPS)))))->toBe([])
        ->and(array_values(array_diff(AuditCatalog::SITE_HIDDEN_UNNAMED, array_keys($codes))))->toBe([]);
});

it('puts every catalogued code in exactly one of the visible and the hidden list', function (): void {
    $catalogued = array_merge(...array_values(AuditCatalog::GROUPS));
    $visible = array_keys(AuditCatalog::SITE_VISIBLE);
    $hidden = [...AuditCatalog::SITE_HIDDEN, ...AuditCatalog::GROUPS[AuditCatalog::PLANS]];

    expect(array_values(array_diff($catalogued, $visible, $hidden)))->toBe([], 'decide whether a website sees these codes')
        ->and(array_values(array_intersect($visible, $hidden)))->toBe([])
        ->and(array_values(array_diff([...$visible, ...$hidden], $catalogued)))->toBe([])
        ->and(array_values(array_diff(AuditCatalog::SITE_MEMBERS_ONLY, $visible)))->toBe([])
        ->and(array_values(array_diff(AuditCatalog::SITE_DONE_ELSEWHERE, $visible)))->toBe([]);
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
