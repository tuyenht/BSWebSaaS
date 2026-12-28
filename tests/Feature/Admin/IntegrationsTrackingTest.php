<?php

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Livewire\Attributes\Authorize;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * The tracking part of «Tích hợp & Theo dõi»: each tool's switch, id, load strategy, tag scope and
 * sample share go to site_integrations through SiteIntegrations; the consent mode and the
 * server-side switch go to site_settings tracking/config. A pasted snippet becomes the id with a
 * notice, another tool's id is named, refused values are field errors, a token is write-only, the
 * server-side switch needs the plan's feature, writes are settings.manage-gated, audited without the
 * token, and every value belongs to the current website.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function itrAdmin(int $siteId = 1): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @return array<string, SiteIntegration> */
function itrRows(int $siteId = 1): array
{
    return app(Tenancy::class)->enter($siteId, fn () => SiteIntegration::query()->get()->keyBy('provider')->all());
}

/** @return array<string, mixed>|null */
function itrTracking(int $siteId = 1): ?array
{
    return app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()
        ->where('group_name', 'tracking')->where('key', 'config')->first()?->value);
}

/** @return list<array{action: string, meta: mixed}> */
function itrAudits(): array
{
    return app(Tenancy::class)->enter(1, fn () => AuditLog::query()->orderBy('id')->get(['action', 'meta'])
        ->filter(fn (AuditLog $row): bool => $row->action === 'settings.integrations.changed')
        ->map(fn (AuditLog $row): array => ['action' => (string) $row->action, 'meta' => $row->meta])->values()->all());
}

function itrServerSide(bool $on, int $siteId = 1): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'tracking.server_side'], ['value' => $on]));
}

const ITR_TOKEN = 'EAAGm0PX4ZCpsBAKZCtoken-9876543210';

const ITR_JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

it('saves a switched-on tool with its id and the recommended choices, and audits it', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'ga4')->assertSet('strategy.ga4', 'idle')
            ->call('toggle', 'clarity')->assertSet('sample.clarity', 25)
            ->call('toggle', 'linkedin')->assertSet('scope.linkedin', 'campaign')
            ->set('ids.ga4', 'G-8XY2AVML7Q')->set('ids.clarity', 'abcdefghij')->set('ids.linkedin', '1234567')
            ->set('sample.clarity', '50')
            ->call('save')->assertHasNoErrors()->assertSee('Đã lưu cấu hình tích hợp')
            ->assertSet('on.ga4', true)->assertSet('sample.clarity', 50);
    });

    $rows = itrRows();
    expect($rows['ga4']->only(['enabled', 'public_id', 'load_strategy', 'tag_scope', 'sample_rate']))
        ->toBe(['enabled' => true, 'public_id' => 'G-8XY2AVML7Q', 'load_strategy' => 'idle', 'tag_scope' => null, 'sample_rate' => null])
        ->and($rows['clarity']->sample_rate)->toBe(50)
        ->and($rows['linkedin']->tag_scope)->toBe('campaign')
        ->and(itrTracking())->toEqual(['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]);

    $audits = itrAudits();
    expect($audits)->toHaveCount(1)
        ->and($audits[0]['meta']['tools']['ga4'])->toMatchArray(['enabled' => true, 'public_id' => 'G-8XY2AVML7Q', 'token_set' => false])
        ->and($audits[0]['meta']['consent_mode'])->toBe('mode');
});

it('switching a tool off keeps its id and forgets its choices', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'tawk')->set('ids.tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde')->set('strategy.tawk', 'now')->call('save')
            ->call('toggle', 'tawk')->assertSet('strategy', [])->call('save')->assertHasNoErrors();
    });

    expect(itrRows()['tawk']->only(['enabled', 'public_id', 'load_strategy']))->toBe(['enabled' => false, 'public_id' => '64f1a2b3c4d5e6f7a8b9c0d1/1habcde', 'load_strategy' => null]);
});

it('reduces a pasted snippet to the id and says so', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)->call('toggle', 'ga4')
            ->set('ids.ga4', '<script async src="https://www.googletagmanager.com/gtag/js?id=G-8xy2avml7q"></script>')
            ->assertSet('ids.ga4', 'G-8XY2AVML7Q')->assertHasNoErrors()
            ->assertSet('toast', 'Đã tự nhận diện: G-8XY2AVML7Q')->assertSee('Đã tự nhận diện: G-8XY2AVML7Q');
    });
});

it('names the tool another tool’s id belongs to, on the field and in a notice', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)->call('toggle', 'gads')
            ->set('ids.gads', 'G-8XY2AVML7Q')
            ->assertHasErrors('ids.gads')
            ->assertSee('Đây có vẻ là mã của &quot;Google Analytics 4&quot; — không phải Google Ads', false)
            ->assertSet('toast', 'Có vẻ đây là ID của Google Analytics 4 — không phải Google Ads')->assertSet('toastTone', 'info')
            ->call('save')->assertSet('toastTone', 'error');
    });

    expect(itrRows())->toBe([]);
});

it('turns a refused value into a field error and saves nothing', function (string $field, string $value, string $tool): void {
    $admin = itrAdmin();
    itrServerSide(true);

    app(Tenancy::class)->enter(1, function () use ($admin, $field, $value, $tool): void {
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)->call('toggle', $tool);
        if ($field === 'secrets') {
            $page->set('ids.'.$tool, '481920735560284');
        }
        $page->set($field.'.'.$tool, $value)->call('save')
            ->assertHasErrors($field.'.'.$tool)->assertSet('toastTone', 'error')
            ->assertSee('aria-invalid="true"', false)
            ->assertDispatched('int-first-error');
    });

    expect(itrRows())->toBe([])->and(itrTracking())->toBeNull();
})->with([
    'an id in the wrong form' => ['ids', 'abc', 'meta'],
    'a switched-on tool with no id' => ['ids', '', 'meta'],
    'a token too short' => ['secrets', 'short', 'meta'],
    'a token on two lines' => ['secrets', "EAAGm0PX4ZCps\nBAKZCtoken-98765", 'meta'],
]);

it('falls back to what the tool offers when the browser sends a choice it does not', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'ga4')->set('ids.ga4', 'G-8XY2AVML7Q')
            ->set('strategy.ga4', 'facade')->assertSet('strategy.ga4', 'idle')
            ->set('scope.ga4', 'campaign')->assertSet('scope', [])
            ->set('sample.ga4', 10)->assertSet('sample', [])
            ->set('strategy.reddit', 'now')->assertSet('strategy', ['ga4' => 'idle'])
            ->set('consentMode', 'nope')->assertSet('consentMode', 'mode')
            ->set('ids', ['ga4' => 'G-8XY2AVML7Q', 'evil' => 'x', 'meta' => ['a']])->assertOk()
            ->call('save')->assertHasNoErrors();
    });

    expect(itrRows()['ga4']->only(['load_strategy', 'tag_scope', 'sample_rate']))->toBe(['load_strategy' => 'idle', 'tag_scope' => null, 'sample_rate' => null])
        ->and(itrRows())->not->toHaveKey('evil');
});

it('keeps a token write-only: never in the page, its data or the audit, and shown only as saved', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'meta')->set('ids.meta', '481920735560284')->set('secrets.meta', ITR_TOKEN)
            ->call('save')->assertHasNoErrors()
            ->assertSet('secrets', [])->assertSet('secretSaved.meta', true);
        expect($page->html())->not->toContain(ITR_TOKEN)->toContain('Không xem lại được.')
            ->and(json_encode($page->getData(), ITR_JSON))->not->toContain(ITR_TOKEN);

        $fresh = Livewire::actingAs($admin)->test(IntegrationsSettings::class)->assertSet('secretSaved.meta', true)->assertSet('secrets', []);
        $cipher = (string) SiteIntegration::query()->where('provider', 'meta')->value('secret_enc');
        // the snapshot in the page is JSON with «/» escaped, and a ciphertext is base64, often with «/» in it:
        // look in the decoded page and the unescaped data, or the check would pass with the leak present
        $html = html_entity_decode(str_replace('\\/', '/', $fresh->html()), ENT_QUOTES | ENT_HTML5);
        expect($cipher)->not->toBe('')
            ->and($html)->not->toContain(ITR_TOKEN)->not->toContain($cipher)
            ->and(json_encode($fresh->getData(), ITR_JSON))->not->toContain(ITR_TOKEN)->not->toContain($cipher);

        // «Thay» opens an empty field; leaving it empty keeps the stored token
        $fresh->call('replaceSecret', 'meta')->assertSet('secretReplace.meta', true)->assertSee('Để trống thì giữ khóa đã lưu.')
            ->call('save')->assertHasNoErrors();
        expect(app(SiteIntegrations::class)->secret('meta'))->toBe(ITR_TOKEN);

        expect(fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)->set('secretSaved.meta', false))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    });

    expect(json_encode(itrAudits()))->not->toContain(ITR_TOKEN)
        ->and(itrAudits()[0]['meta']['tools']['meta']['token_set'])->toBeTrue();
});

it('shows a token that can no longer be read as missing, to be typed again', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        test()->actingAs($admin);
        app(SiteIntegrations::class)->save('meta', true, '481920735560284', ITR_TOKEN);
        SiteIntegration::query()->where('provider', 'meta')->update(['secret_enc' => 'not-a-ciphertext']);

        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->assertSet('secretSaved.meta', false)->assertDontSee('Không xem lại được.')
            ->assertSee('id="int-secret-meta"', false);
    });
});

it('lets the server-side switch on only while the plan has it', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggleServerSide')->assertSet('serverSide', false)->assertSet('toastTone', 'error')
            ->assertSee('Gói hiện tại của website chưa có gửi sự kiện từ máy chủ.');

        expect(fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)->set('serverSide', true))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    });
    expect(itrTracking())->toBeNull();

    itrServerSide(true);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggleServerSide')->assertSet('serverSide', true)
            ->call('toggle', 'ga4')->set('ids.ga4', 'G-8XY2AVML7Q')
            ->assertSee('id="int-secret-ga4"', false)   // GA4's secret is asked for only with server-side on
            ->call('save')->assertHasNoErrors();
    });
    expect(itrTracking()['server_side'])->toBeTrue();

    // the plan loses the feature: the saved switch can still be turned off, never back on
    itrServerSide(false);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)->assertSet('serverSide', true)
            ->call('toggleServerSide')->assertSet('serverSide', false)
            ->call('toggleServerSide')->assertSet('serverSide', false)->assertSet('toastTone', 'error');
    });
});

it('refuses a server-side switch the plan lost between switching it on and saving', function (): void {
    $admin = itrAdmin();
    itrServerSide(true);
    $page = app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($admin)->test(IntegrationsSettings::class)
        ->call('toggleServerSide')->assertSet('serverSide', true)
        ->call('toggle', 'ga4')->set('ids.ga4', 'G-ABC123DEF4')->set('secrets.ga4', 'ga4-api-secret-0123456789'));

    itrServerSide(false);
    // the server-only token field hides with the switch: what was typed into it is forgotten
    app(Tenancy::class)->enter(1, fn () => $page->call('save')
        ->assertSet('serverSide', false)->assertSet('toastTone', 'error')->assertSet('secrets', []));
    expect(itrTracking()['server_side'] ?? false)->toBeFalse();
});

it('keeps a fitting id edited on a switched-off tool and never lets a hidden one hold up the save', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'tawk')->set('ids.tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde')->call('save')->assertHasNoErrors()
            // a wrong id typed while on, then the tool switched off: its field hides and the saved id comes back
            ->set('ids.tawk', 'abc')->assertHasErrors(['ids.tawk'])
            ->call('toggle', 'tawk')->assertHasNoErrors()->assertSet('ids.tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde')
            ->call('save')->assertHasNoErrors();
        expect(SiteIntegration::query()->where('provider', 'tawk')->value('public_id'))->toBe('64f1a2b3c4d5e6f7a8b9c0d1/1habcde');

        // a hidden field that still holds a wrong id (no field to show it on) leaves the saved id as it was
        $page->set('ids.tawk', 'abc')->call('save')->assertHasNoErrors();
        expect(SiteIntegration::query()->where('provider', 'tawk')->value('public_id'))->toBe('64f1a2b3c4d5e6f7a8b9c0d1/1habcde');

        // one that fits is kept, not dropped
        $page->set('ids.tawk', '64f1a2b3c4d5e6f7a8b9c0d2/1hzzzzz')->call('save')->assertHasNoErrors();
    });
    expect(itrRows()['tawk']->public_id)->toBe('64f1a2b3c4d5e6f7a8b9c0d2/1hzzzzz')
        ->and(itrRows()['tawk']->enabled)->toBeFalse();

    // a stored id the rules no longer take does not block switching the tool off: it is cleared
    DB::connection('pgsql_admin')->table('site_integrations')->where('provider', 'tawk')->update(['public_id' => 'abc', 'enabled' => true]);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'tawk')->assertSet('ids.tawk', '')->call('save')->assertHasNoErrors()->assertSet('toastTone', 'success');
    });
    expect(itrRows()['tawk']->public_id)->toBeNull()->and(itrRows()['tawk']->enabled)->toBeFalse();
    DB::connection('pgsql_admin')->table('site_integrations')->where('provider', 'tawk')->update(['public_id' => '64f1a2b3c4d5e6f7a8b9c0d2/1hzzzzz']);

    // an id emptied before switching the tool off is removed
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'tawk')->set('ids.tawk', '')->call('toggle', 'tawk')->call('save')->assertHasNoErrors();
    });
    expect(itrRows()['tawk']->public_id)->toBeNull();
});

it('forgets a token whose field hides, so «Đã lưu» never hides a dropped one', function (): void {
    $admin = itrAdmin();
    itrServerSide(true);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'meta')->set('ids.meta', '481920735560284')->call('save')->assertHasNoErrors()
            ->set('secrets.meta', ITR_TOKEN)->call('toggle', 'meta')->assertSet('secrets', [])
            ->call('toggle', 'meta')->call('save')->assertHasNoErrors()->call('toggleServerSide')
            ->call('toggle', 'ga4')->set('ids.ga4', 'G-ABC123DEF4')->set('secrets.ga4', 'ga4-api-secret-0123456789')
            ->call('toggleServerSide')->assertSet('secrets', []);
    });
    // switching meta off and back on with its token forgotten changes nothing: only the first save is audited
    expect(itrAudits())->toHaveCount(1);
});

it('takes a token only for a tool that has one, and a server-only one only with server-side on', function (): void {
    $admin = itrAdmin();
    itrServerSide(true);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'clarity')->set('ids.clarity', 'abcd123456')->set('secrets.clarity', ITR_TOKEN)
            ->assertSet('secrets', [])
            ->call('toggle', 'ga4')->set('ids.ga4', 'G-ABC123DEF4')->set('secrets.ga4', 'ga4-api-secret-0123456789')
            ->assertSet('secrets', [])->call('save')->assertHasNoErrors();
        expect(SiteIntegration::query()->where('provider', 'ga4')->value('secret_last4'))->toBeNull();

        $page->call('toggleServerSide')->set('secrets.ga4', 'ga4-api-secret-0123456789')->call('save')->assertHasNoErrors();
    });
    expect(itrRows()['ga4']->secret_last4)->toBe('6789')
        ->and(itrRows()['clarity']->secret_last4)->toBeNull();
});

it('leaves an untouched switched-off tool as stored, even an id the rules no longer take', function (): void {
    $admin = itrAdmin();
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'tawk')->set('ids.tawk', '64f1a2b3c4d5e6f7a8b9c0d1/1habcde')->call('toggle', 'tawk')->call('save')->assertHasNoErrors();
    });
    DB::connection('pgsql_admin')->table('site_integrations')->where('provider', 'tawk')->update(['public_id' => 'abc']);
    $before = count(itrAudits());

    // a save that changes something else writes nothing to that tool
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->set('consentMode', 'strict')->call('save')->assertHasNoErrors();
    });
    $audits = itrAudits();
    expect(itrRows()['tawk']->public_id)->toBe('abc')
        ->and($audits)->toHaveCount($before + 1)
        ->and($audits[$before]['meta']['tools'] ?? null)->toBe([]);
});

it('keeps no token sent in a whole list for a field that is not drawn', function (): void {
    $admin = itrAdmin();
    itrServerSide(true);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'meta')->call('toggle', 'ga4')
            ->set('secrets', ['ga4' => 'ga4-api-secret-0123456789', 'meta' => ITR_TOKEN, 'clarity' => ITR_TOKEN])
            ->assertSet('secrets', ['meta' => ITR_TOKEN]);
    });
});

it('«Khôi phục» resets the website-wide tracking choices and keeps the tools and their tokens', function (): void {
    $admin = itrAdmin();
    itrServerSide(true);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'meta')->set('ids.meta', '481920735560284')->set('secrets.meta', ITR_TOKEN)
            ->set('consentMode', 'strict')->call('toggleServerSide')->call('save')->assertHasNoErrors()
            ->call('restoreDefaults')->assertSet('consentMode', 'mode')->assertSet('serverSide', false);
    });
    // back to the defaults, not away: a page prints the website's Google tags only where this setting exists
    expect(itrTracking())->toEqual(['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null])
        ->and(itrRows()['meta']->public_id)->toBe('481920735560284')
        ->and(app(Tenancy::class)->enter(1, fn () => app(SiteIntegrations::class)->secret('meta')))->toBe(ITR_TOKEN);
});

it('«Khôi phục» on a website that never saved the page writes no tracking setting', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)->call('restoreDefaults')->assertSet('consentMode', 'mode');
    });
    // so its pages still read no tools (Storefront\Tracking\GoogleTag)
    expect(itrTracking())->toBeNull();
});

it('warns that data is collected unasked only for a tool that runs without consent', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)->set('consentMode', 'off')
            ->call('toggle', 'meta')->set('ids.meta', '481920735560284')
            ->call('toggle', 'gads')->set('ids.gads', 'AW-123456789')->assertDontSee(__('admin.int.consent_ga_unasked'))
            ->call('toggle', 'ga4')->assertDontSee(__('admin.int.consent_ga_unasked'))   // switched on, its id not typed yet
            ->set('ids.ga4', 'G-8XY2AVML7Q')->assertSee(__('admin.int.consent_ga_unasked'))
            ->set('consentMode', 'strict')->assertDontSee(__('admin.int.consent_ga_unasked'))->assertSee(__('admin.int.sec_consent_on'));
    });
});

it('stores the consent mode and when «Tắt hỏi» was chosen', function (): void {
    $admin = itrAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'meta')->set('ids.meta', '481920735560284')
            ->set('consentMode', 'off')->assertSee('không chạy với khách nào')->assertDontSee(__('admin.int.consent_ga_unasked'))
            ->call('save')->assertHasNoErrors();
    });
    $first = itrTracking();
    expect($first['consent_mode'])->toBe('off')->and($first['consent_off_at'])->toBeString();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)->assertSet('consentMode', 'off')
            ->call('toggle', 'clarity')->set('ids.clarity', 'abcdefghij')->call('save');
    });
    expect(itrTracking()['consent_off_at'])->toBe($first['consent_off_at']);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)->set('consentMode', 'strict')->call('save');
    });
    expect(itrTracking())->toEqual(['consent_mode' => 'strict', 'server_side' => false, 'consent_off_at' => null]);
});

it('reads and writes only the current website’s tools', function (): void {
    $admin = itrAdmin();
    $other = itrAdmin(2);
    app(Tenancy::class)->enter(2, function () use ($other): void {
        test()->actingAs($other);
        app(SiteIntegrations::class)->save('ga4', true, 'G-BBBB2222');
        app(SiteIntegrations::class)->save('meta', true, '481920735560284', ITR_TOKEN);
    });

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->assertSet('on.ga4', false)->assertSet('ids.ga4', '')->assertSet('secretSaved.meta', false)->assertDontSee('G-BBBB2222')
            ->call('toggle', 'ga4')->set('ids.ga4', 'G-AAAA1111')->call('save')->assertHasNoErrors();
    });

    expect(array_map(fn (SiteIntegration $r) => $r->public_id, itrRows(1)))->toBe(['ga4' => 'G-AAAA1111'])
        ->and(array_map(fn (SiteIntegration $r) => $r->public_id, itrRows(2)))->toEqual(['ga4' => 'G-BBBB2222', 'meta' => '481920735560284']);
});

it('puts settings.manage on every action', function (string $method): void {
    $attrs = (new ReflectionMethod(IntegrationsSettings::class, $method))->getAttributes(Authorize::class);
    expect($attrs)->toHaveCount(1)->and($attrs[0]->getArguments()[0])->toBe('settings.manage');
})->with(['toggle', 'toggleServerSide', 'replaceSecret', 'save', 'resetChanges', 'dismissToast']);

it('refuses every action to someone without settings.manage', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'plain-member', ['entries.view']));

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Livewire::actingAs($member->fresh())->test(IntegrationsSettings::class)->assertForbidden();
        test()->actingAs($member->fresh());
        expect(fn () => app(SiteIntegrations::class)->save('ga4', true, 'G-8XY2AVML7Q'))->toThrow(HttpException::class);
    });
    expect(itrRows())->toBe([]);
});

it('has every tool’s words in all four languages', function (): void {
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        foreach (array_keys(TrackingProviders::all()) as $tool) {
            foreach (['label', 'hint', 'note', 'about', 'step1', 'step2'] as $part) {
                expect(Lang::has('admin.int.t.'.$tool.'.'.$part, $locale, false))->toBeTrue("{$locale}: admin.int.t.{$tool}.{$part}");
            }
            expect(IntegrationsSettings::LINKS)->toHaveKey($tool);
        }
        foreach (['load_note.heavy_facade', 'load_note.heavy_idle', 'load_note.heavy_now', 'load_note.tag_idle', 'load_note.tag_now', 'scope_note.all', 'scope_note.campaign',
            'cm.off', 'cm.mode', 'cm.strict', 'server_locked', 'server_ask', 'secret_bad', 'foreign_msg', 'foreign_toast', 'need_on', 't.sgtm.name'] as $key) {
            expect(Lang::has('admin.int.'.$key, $locale, false))->toBeTrue("{$locale}: admin.int.{$key}");
        }
        expect(Lang::has('admin.audit.act.settings.integrations.changed', $locale, false))->toBeTrue();
    }
});

it('draws the board’s groups, summary column and law references', function (): void {
    $admin = itrAdmin();

    $this->actingAs($admin)->get('http://a.test/admin/settings/integrations')->assertOk()
        ->assertSee('Re‑marketing đa nền tảng — bám đuổi đúng khách')
        ->assertSeeInOrder(['Đo lường (Analytics)', 'Quảng cáo &amp; Re‑marketing', 'Hỗ trợ &amp; Chat', 'Xác minh &amp; Công cụ', 'Nâng cao &amp; Kết nối', 'Công cụ quốc tế'], false)
        ->assertSee('Google Analytics 4')->assertSee('Reddit Pixel')->assertSee('Đo lường nâng cao (máy chủ)')
        ->assertSee('Xin phép (Consent)')->assertSee('Tác động tốc độ')->assertSee('Đảm bảo bảo mật')
        ->assertSee('Luật 91/2025/QH15')->assertSee('356/2025/NĐ-CP')
        ->assertDontSee('Nghị định 13')->assertDontSee('CNAME')->assertDontSee('Gửi sự kiện thử');
});
