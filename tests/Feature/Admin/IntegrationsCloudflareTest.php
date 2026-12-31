<?php

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * Cloudflare Web Analytics on «Tích hợp & Theo dõi» (site_settings storefront/web_analytics): the token
 * alone is stored, taken out of a pasted snippet; no other markup is stored or shown again. A stored
 * token is «on», switching it off removes it, and whatever else the setting holds stays. It needs
 * settings.manage and, to be switched on, the plan's tracking tools; the audit line never names the token.
 */

const ICF_TOKEN = '0123456789abcdef0123456789abcdef';

const ICF_OTHER = 'fedcba9876543210fedcba9876543210';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

/** @param  list<string>  $permissions */
function icfMember(array $permissions = ['settings.manage'], int $siteId = 1): User
{
    $member = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($member, 'icf-'.str_replace('.', '-', $permissions[0]), $permissions));

    return $member->fresh();
}

/** @param  array<string, mixed>  $value */
function icfStore(array $value, int $siteId = 1): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => 'storefront', 'key' => 'web_analytics'], ['value' => $value]));
}

/** @return array<string, mixed>|null */
function icfStored(int $siteId = 1): ?array
{
    return app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()
        ->where('group_name', 'storefront')->where('key', 'web_analytics')->first()?->value);
}

/** @return list<AuditLog> */
function icfAudits(): array
{
    return app(Tenancy::class)->enter(1, fn () => AuditLog::query()->where('action', 'settings.integrations.changed')->orderBy('id')->get()->all());
}

it('saves the token, prints it on the website and opens with it again', function (): void {
    seedHomepage(1, 'Trang chủ');
    $admin = icfMember();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->assertSet('cloudflareOn', false)
            ->assertSee('Cloudflare Web Analytics')
            ->call('toggleCloudflare')
            ->assertSee('Mã đo lượt xem Cloudflare')
            ->set('cloudflareToken', ICF_TOKEN)
            ->assertHasNoErrors()
            ->call('save')
            ->assertHasNoErrors()
            ->assertViewHas('changes', 0);

        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->assertSet('cloudflareOn', true)->assertSet('cloudflareToken', ICF_TOKEN)->assertViewHas('changes', 0);
    });

    expect(icfStored())->toBe(['cloudflare_token' => ICF_TOKEN]);

    app()->forgetScopedInstances();
    $response = $this->get('http://a.test/')->assertOk();
    $policy = (string) $response->headers->get('Content-Security-Policy');
    expect((string) $response->getContent())->toContain('data-sf-beacon=\'{"token": "'.ICF_TOKEN.'"}\'')
        ->and($policy)->toMatch('~(?:^|; )script-src [^;]*https://static\.cloudflareinsights\.com(?:[; ]|$)~')
        ->toMatch('~(?:^|; )connect-src [^;]*https://cloudflareinsights\.com(?:[; ]|$)~');
});

it('keeps only the token of what is pasted', function (string $pasted): void {
    $admin = icfMember();

    app(Tenancy::class)->enter(1, function () use ($admin, $pasted): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggleCloudflare')
            ->set('cloudflareToken', $pasted)
            ->assertSet('cloudflareToken', ICF_TOKEN)
            ->assertSet('toast', 'Đã tự nhận diện: '.ICF_TOKEN)
            ->assertDontSee('icf-marker')
            ->call('save')
            ->assertHasNoErrors();
    });

    expect(icfStored())->toBe(['cloudflare_token' => ICF_TOKEN]);
})->with([
    'the snippet' => ['<!-- icf-marker --><script defer src="https://static.cloudflareinsights.com/beacon.min.js" data-cf-beacon=\'{"token": "'.ICF_TOKEN.'"}\'></script>'],
    'the snippet with more settings' => ['<script data-cf-beacon=\'{"icf-marker": true, "token":"'.ICF_TOKEN.'", "spa": true}\'></script>'],
    'capital letters' => [strtoupper(ICF_TOKEN)],
]);

it('refuses what holds no token, and never keeps or shows pasted markup', function (string $typed, string $kept): void {
    $admin = icfMember();

    app(Tenancy::class)->enter(1, function () use ($admin, $typed, $kept): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggleCloudflare')
            ->set('cloudflareToken', $typed)
            ->assertHasErrors('cloudflareToken')
            ->assertSee('Chưa đúng định dạng — ')
            ->assertSet('cloudflareToken', $kept)
            ->assertDontSee('icf-marker')
            ->call('save')
            ->assertHasErrors('cloudflareToken')
            ->assertSee('Chưa lưu được: ô Cloudflare Web Analytics');
    });

    expect(icfStored())->toBeNull();
})->with([
    'too short' => [substr(ICF_TOKEN, 1), substr(ICF_TOKEN, 1)],
    'too long' => [ICF_TOKEN.'0', ICF_TOKEN.'0'],
    'not hexadecimal' => [str_repeat('g', 32), str_repeat('g', 32)],
    'another script' => ['<script>/* icf-marker */alert(1)</script>', ''],
    'a snippet with a broken token' => ['<script data-cf-beacon=\'{"token": "icf-marker"}\'></script>', ''],
]);

it('does not save it switched on without a token', function (): void {
    $admin = icfMember();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggleCloudflare')->assertHasNoErrors()->assertSee('Cần nhập ID')
            ->call('save')->assertHasErrors('cloudflareToken')->assertSee('Đang bật nhưng chưa nhập');
    });

    expect(icfStored())->toBeNull();
});

it('removes the token when switched off, and keeps what else the setting holds', function (): void {
    $admin = icfMember();
    icfStore(['cloudflare_token' => ICF_TOKEN, 'kept' => ['a' => 1]]);

    $page = app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)
        ->set('cloudflareToken', ICF_OTHER)->call('save')->assertHasNoErrors());
    expect(icfStored())->toEqual(['cloudflare_token' => ICF_OTHER, 'kept' => ['a' => 1]]);

    app(Tenancy::class)->enter(1, function () use ($page): void {
        $page->call('toggleCloudflare')->assertViewHas('changes', 1)->call('save')->assertHasNoErrors()
            ->assertSet('cloudflareOn', false)->assertSet('cloudflareToken', '');
    });

    expect(icfStored())->toBe(['kept' => ['a' => 1]]);
});

it('leaves the setting alone when only something else is saved', function (): void {
    $admin = icfMember();

    $page = app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)->set('consentMode', 'strict'));
    icfStore(['cloudflare_token' => ICF_OTHER]);   // saved elsewhere while this page is open
    app(Tenancy::class)->enter(1, fn () => $page->call('save')->assertHasNoErrors()->assertSet('cloudflareToken', ICF_OTHER));

    expect(icfStored())->toBe(['cloudflare_token' => ICF_OTHER]);
});

it('puts the saved token back on «Đặt lại»', function (): void {
    $admin = icfMember();
    icfStore(['cloudflare_token' => ICF_TOKEN]);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->set('cloudflareToken', 'abc')->assertHasErrors('cloudflareToken')
            ->call('toggleCloudflare')
            ->call('resetChanges')
            ->assertHasNoErrors()
            ->assertSet('cloudflareOn', true)->assertSet('cloudflareToken', ICF_TOKEN)->assertViewHas('changes', 0);
    });
});

it('records whether it is on, never the token', function (): void {
    $admin = icfMember();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggleCloudflare')->set('cloudflareToken', ICF_TOKEN)->call('save')
            ->call('toggleCloudflare')->call('save');
    });

    $audits = icfAudits();
    expect($audits)->toHaveCount(2)
        ->and($audits[0]->meta['web_analytics'])->toBeTrue()
        ->and($audits[1]->meta['web_analytics'])->toBeFalse()
        ->and((string) json_encode(array_map(fn (AuditLog $row): array => $row->getAttributes(), $audits)))->not->toContain(ICF_TOKEN);
});

it('is closed to a member without the right', function (): void {
    $member = icfMember(['entries.view']);

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($member)->test(IntegrationsSettings::class)->assertForbidden());
});

it('refuses each step to a member who has lost the right', function (string $action): void {
    icfStore(['cloudflare_token' => ICF_TOKEN]);
    $admin = icfMember();
    $member = icfMember(['entries.view']);

    app(Tenancy::class)->enter(1, function () use ($admin, $member, $action): void {
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)->assertOk();
        Livewire::actingAs($member);
        $page->call($action)->assertForbidden();
    });

    expect(icfStored())->toBe(['cloudflare_token' => ICF_TOKEN]);
})->with(['toggleCloudflare', 'save', 'resetChanges']);

it('switches on only through its action', function (): void {
    $admin = icfMember();

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)->set('cloudflareOn', true));
})->throws(CannotUpdateLockedPropertyException::class);

it('reads and writes only the website it is opened on', function (): void {
    icfStore(['cloudflare_token' => ICF_OTHER], 2);
    $admin = icfMember();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->assertSet('cloudflareToken', '')->assertDontSee(ICF_OTHER)
            ->call('toggleCloudflare')->set('cloudflareToken', ICF_TOKEN)->call('save')->assertHasNoErrors();
    });

    expect(icfStored(1))->toBe(['cloudflare_token' => ICF_TOKEN])
        ->and(icfStored(2))->toBe(['cloudflare_token' => ICF_OTHER]);
});

it('without the plan’s tracking tools is not switched on or changed, and may be switched off', function (): void {
    $admin = icfMember();
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => SiteIntegrations::FEATURE_INTEGRATIONS], ['value' => false]));
    app()->forgetScopedInstances();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggleCloudflare')->assertSet('cloudflareOn', false)->assertSet('toast', __('admin.int.tools_locked'));
    });
    icfStore(['cloudflare_token' => ICF_TOKEN]);

    // the saved token shows as paused, not as running: the website does not print it
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $html = Livewire::actingAs($admin)->test(IntegrationsSettings::class)->html();
        $row = strstr((string) strstr($html, 'data-int-cloudflare'), '</section>', true); // the last row of its group
        expect($row)->toContain('data-paused-chip')->toContain('data-paused-status')->not->toContain(__('admin.int.conn_browser'));
    });

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->set('cloudflareToken', ICF_OTHER)->call('save')->assertSet('toast', __('admin.int.tools_locked'));
    });
    expect(icfStored())->toBe(['cloudflare_token' => ICF_TOKEN]);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggleCloudflare')->call('save')->assertHasNoErrors();
    });

    expect(icfStored())->toBe([]);
});

it('has its words in every language of the admin', function (string $key): void {
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        expect(Lang::has('admin.int.cfwa.'.$key, $locale, false))->toBeTrue();
    }
})->with(['label', 'hint', 'note', 'about', 'test', 'step1', 'step2', 'step3']);
