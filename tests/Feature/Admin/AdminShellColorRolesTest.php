<?php

use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\DB;

/*
 * The admin shell around every page — sidebar, footer, Customizer, list headers — paints text a
 * reader needs with roles that stay readable in both schemes (values + ratios:
 * scripts/contrast-check.mjs). Rendered through real pages, as the site owner.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement(
        'truncate tenant_probes, site_profile_translations, site_profiles, site_settings,
         platform_settings, site_locales, site_modules, content_sections, domains, sites, tenants,
         tenant_users, users restart identity cascade'
    );
    truncateRbac();

    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Demo', siteName: 'Demo', hostname: 'demo.platform.test',
        ownerEmail: 'owner@demo.test', ownerName: 'Demo Owner',
        ownerPassword: 'a-strong-password', locales: ['vi'], modules: ['cms', 'media'],
    ));
});

function shellOwner(): User
{
    return User::query()->where('email', 'owner@demo.test')->firstOrFail();
}

it('titles every group of the look panel in one text role', function (): void {
    $html = (string) $this->actingAs(shellOwner())->get('http://demo.platform.test/admin')->assertOk()->getContent();

    preg_match('/<header class="cz-head">.*?<footer class="cz-foot">/s', $html, $panel);
    preg_match_all('/<h3\b[^>]*class="([^"]*)"/', $panel[0] ?? '', $titles);

    expect($titles[1])->not->toBeEmpty()
        ->each->toMatch('/^cz-h( cz-h-solo)?$/');
    expect((string) file_get_contents(resource_path('css/admin-look.css')))
        ->toMatch('/(^|\n)\.cz-h \{[^}]*color: var\(--color-text(-strong|-muted)?\);/');
});

it('keeps the look panel\'s header on the plain surface, with the shared focus ring', function (): void {
    $html = (string) $this->actingAs(shellOwner())->get('http://demo.platform.test/admin')->assertOk()->getContent();

    // a navy header would need a ring of its own (the accent is not seen on it)
    preg_match('/<header class="cz-head">.*?<\/header>/s', $html, $header);

    expect($header)->not->toBeEmpty()
        ->and($header[0])->not->toContain('bg-primary')->not->toContain('--color-focus');
    $css = (string) file_get_contents(resource_path('css/admin-look.css'));
    preg_match_all('/[^{}]*\.cz-head\b[^{}]*\{[^}]*\}/', $css, $rules);
    expect($rules[0])->not->toBeEmpty()
        ->each->not->toContain('background');
    expect($css)->not->toMatch('/outline(-width|-style)?:\s*(none|0)/');
});

it('heads a list table in the muted role', function (): void {
    // the operator's website list draws the shared list's header row, which the list stylesheet paints muted
    $this->artisan('rbac:sync')->assertSuccessful();
    $operator = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $html = $this->actingAs($operator->fresh() ?? $operator)->get('http://'.(string) config('tenancy.platform_host').'/sites')->assertOk()->getContent();

    expect((string) $html)->toMatch('/<div role="row" class="list-r list-hd">/')
        ->not->toMatch('/class="[^"]*list-hd[^"]*text-body-faint/');
    expect((string) file_get_contents(resource_path('css/admin-list.css')))
        ->toMatch('/\.list-hd \{[^}]*color: var\(--color-text-muted\);/');
});
