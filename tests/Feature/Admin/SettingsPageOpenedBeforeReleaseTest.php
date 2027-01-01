<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\AdminUiSettings;
use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Livewire\CatalogSettings;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Livewire\EmailSettings;
use App\Modules\Admin\Livewire\FloatingContactSettings;
use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Admin\Livewire\LanguageSettings;
use App\Modules\Admin\Livewire\LoginSecuritySettings;
use App\Modules\Admin\Livewire\Platform\Settings\Branding;
use App\Modules\Admin\Livewire\Platform\Settings\General;
use App\Modules\Admin\Livewire\SocialSettings;
use App\Modules\Admin\Support\IdleLock;
use App\Modules\Admin\Support\LoginTurnstile;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SignInRules;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Support\TermsPageLink;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\Checksum;

/*
 * A settings page stays open through a release, and its next request reaches code that may keep a field the
 * page was never loaded with. Such a field is read from storage first (TracksSavedState): saving something
 * else leaves it as it is stored, and a change made to it afterwards is saved like any other.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::forget('security:password-min');
    app()->setLocale('vi');
    enableTrackingIntegrations(1);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    Cache::forget('security:password-min');
});

/** The fields that may have no saved value on a page just loaded: rows, and what is kept only while it holds something. */
const SOR_MAY_LACK = '/\A(messages\..+|ip\.rows|secret\..+|rows|channels|phone_bar|bar_raise_call|notifyTo)\z/';

function sorOperator(): User
{
    $operator = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    return $operator->fresh() ?? $operator;
}

/**
 * The page as a tab from before $keys were kept has it: neither those saved values nor $properties.
 *
 * @param  list<string>  $properties
 * @param  list<string>  $keys
 */
function sorAge(Testable $tab, array $properties, array $keys): void
{
    $snapshot = $tab->snapshot;
    foreach ($properties as $property) {
        expect($snapshot['data'])->toHaveKey($property);
        unset($snapshot['data'][$property]);
    }
    foreach ($keys as $key) {
        expect(isset($snapshot['data']['savedState'][0][$key]))->toBeTrue();
        unset($snapshot['data']['savedState'][0][$key]);
    }
    sorOpen($tab, $snapshot);
}

/** @param  array<string, mixed>  $snapshot */
function sorOpen(Testable $tab, array $snapshot): void
{
    unset($snapshot['checksum']);
    $snapshot['checksum'] = Checksum::generate($snapshot);
    $tab->snapshot = $snapshot;
}

function sorAgeAdvanced(Testable $tab): void
{
    sorAge($tab, ['addresses', 'loadedAddresses', 'loadedIps', 'policyPage', 'termsPage', 'idle', 'idleExempt'], ['addresses', 'legal.policy', 'legal.terms', 'idle.minutes']);
}

/** @return array<string, mixed>|null */
function sorRow(string $group, string $key): ?array
{
    $read = fn (): ?array => app(SettingsRepository::class)->get($group, $key);

    return app(CurrentSite::class)->hasId() ? $read() : app(Tenancy::class)->enter(1, $read);
}

function sorPage(string $title): string
{
    $entry = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => Str::slug($title), 'status' => 'published', 'body' => ['blocks' => []]]);

    return (string) $entry->ulid;
}

/** @return list<string> what was recorded: inside a website on its own connection, which alone sees the rows of its open transaction */
function sorAudits(): array
{
    $rows = app(CurrentSite::class)->hasId() ? AuditLog::query()->toBase() : DB::connection('pgsql_admin')->table('audit_logs');

    return $rows->orderBy('id')->pluck('action')->map(strval(...))->all();
}

it('leaves a website field the open tab does not know as it is stored, then saves a change made to it', function (string $group, string $key, Closure $values, string $property, string $audit): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $group, $key, $values, $property, $audit): void {
        [$stored, $shown, $typed, $changed] = $values();
        $tab = Livewire::actingAs($owner)->test(AdvancedSettings::class)->set('messages.vi', 'Đang bảo trì');   // typed before the release
        sorAgeAdvanced($tab);
        app(SettingsRepository::class)->put($group, $key, $stored);

        $tab->call('save')->assertReturned(true)->assertHasNoErrors();
        expect(sorRow($group, $key))->toEqual([...$stored, ...($key === 'maintenance' ? ['messages' => ['vi' => 'Đang bảo trì']] : [])])
            ->and(sorRow('storefront', 'maintenance')['messages'])->toBe(['vi' => 'Đang bảo trì'])
            ->and(sorAudits())->not->toContain($audit);

        $tab->assertSet($property, $shown)->set($property, $typed)->assertSee('1 thay đổi chưa lưu')->call('save')->assertReturned(true)->assertHasNoErrors();
        expect(array_intersect_key(sorRow($group, $key) ?? [], $changed))->toEqual($changed)
            ->and(sorAudits())->toContain($audit);
    });
})->with([
    'the lock without use' => [IdleLock::GROUP, IdleLock::KEY, fn (): array => [['minutes' => 15], '15', '60', ['minutes' => 60]], 'idle', 'settings.idle_lock.changed'],
    'the privacy page' => [PrivacyPolicyLink::SETTING_GROUP, PrivacyPolicyLink::SETTING_KEY, function (): array {
        [$one, $two] = [sorPage('Trang một'), sorPage('Trang hai')];

        return [['ulid' => $one], $one, $two, ['ulid' => $two]];
    }, 'policyPage', 'settings.consent_policy_page.changed'],
    'the terms page' => [TermsPageLink::SETTING_GROUP, TermsPageLink::SETTING_KEY, function (): array {
        [$one, $two] = [sorPage('Trang một'), sorPage('Trang hai')];

        return [['ulid' => $one], $one, $two, ['ulid' => $two]];
    }, 'termsPage', 'settings.terms_page.changed'],
    'the addresses that see the closed website' => ['storefront', 'maintenance',
        fn (): array => [['on' => false, 'messages' => [], 'reopens_at' => null, 'addresses' => ['203.0.113.7', '203.0.113.8']], "203.0.113.7\n203.0.113.8", '203.0.113.8', ['addresses' => ['203.0.113.8']]],
        'addresses', 'settings.maintenance.addresses_changed'],
]);

it('saves such a field when it is the first thing changed after the release', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $tab = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        sorAgeAdvanced($tab);
        app(SettingsRepository::class)->put(IdleLock::GROUP, IdleLock::KEY, ['minutes' => 15]);

        $tab->set('idle', '0')->call('save')->assertReturned(true);
        expect(sorRow(IdleLock::GROUP, IdleLock::KEY))->toBe(['minutes' => 0]);
    });
});

it('takes an address off the list when that is the first thing changed after the release', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $tab = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        sorAgeAdvanced($tab);
        app(SettingsRepository::class)->put('storefront', 'maintenance', ['on' => false, 'messages' => [], 'reopens_at' => null, 'addresses' => ['203.0.113.7', '203.0.113.8']]);

        $tab->set('addresses', '203.0.113.8')->call('save')->assertReturned(true)->assertHasNoErrors();
        expect(sorRow('storefront', 'maintenance')['addresses'])->toBe(['203.0.113.8'])
            ->and(sorAudits())->toContain('settings.maintenance.addresses_changed');
    });
});

it('shows the stored value with nothing to save, and goes back to it when such a tab drops its changes', function (): void {
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $tab = Livewire::actingAs($owner)->test(AdvancedSettings::class);
        sorAgeAdvanced($tab);
        app(SettingsRepository::class)->put(IdleLock::GROUP, IdleLock::KEY, ['minutes' => 15]);

        $tab->call('$refresh')->assertSet('idle', '15')->assertSee('Chưa có thay đổi')
            ->set('idle', '60')->assertSee('1 thay đổi chưa lưu')->call('resetChanges')->assertSet('idle', '15')->assertSee('Chưa có thay đổi');
    });
});

it('reads nothing for a member who may no longer open the page', function (): void {
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'site-admin', ['settings.manage']));
    $member = $member->fresh();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $tab = Livewire::actingAs($member)->test(AdvancedSettings::class);
        sorAgeAdvanced($tab);
        $member->roles()->detach();
        $asked = 0;
        DB::listen(function ($query) use (&$asked): void {
            $asked += in_array(IdleLock::KEY, $query->bindings, true) ? 1 : 0;
        });
        auth()->setUser($member->fresh());

        $tab->call('$refresh')->assertForbidden();
        expect($asked)->toBe(0);
    });
});

it('lets support save the rest of such a page, though these fields are never support’s to change', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $this->actingAs($owner)->withSession(['locale' => 'vi', 'support_session' => [
        'staff_id' => $staff->id, 'staff_label' => 'Hỗ trợ', 'member_id' => $owner->id, 'reason' => 'Kiểm tra', 'site_id' => 1,
        'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => null,
    ]]);
    $snapshot = json_decode(screenSnapshot((string) $this->get('http://a.test/admin/settings/advanced')->assertOk()->getContent(), app('livewire.finder')->normalizeName(AdvancedSettings::class)), true);
    unset($snapshot['checksum'], $snapshot['data']['idle'], $snapshot['data']['policyPage'], $snapshot['data']['savedState'][0]['idle.minutes'], $snapshot['data']['savedState'][0]['legal.policy']);
    $snapshot['checksum'] = Checksum::generate($snapshot);
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put(IdleLock::GROUP, IdleLock::KEY, ['minutes' => 15]));

    $next = (string) postLivewire('http://a.test/livewire/update', (string) json_encode($snapshot), 'toggleMaintenance')->assertOk()->json('components.0.snapshot');
    expect(json_decode($next, true)['data']['idle'])->toBe('15');
    postLivewire('http://a.test/livewire/update', $next, 'save')->assertOk();
    postLivewire('http://a.test/livewire/update', $next, 'toggleSupport')->assertForbidden();   // still inside the support session

    expect(sorRow('storefront', 'maintenance')['on'])->toBeTrue()->and(sorRow(IdleLock::GROUP, IdleLock::KEY))->toBe(['minutes' => 15]);
});

it('leaves the website’s counter code as it is stored, then saves a change made to it', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $code = str_repeat('a1', 16);

    app(Tenancy::class)->enter(1, function () use ($owner, $code): void {
        $tab = Livewire::actingAs($owner)->test(IntegrationsSettings::class);
        sorAge($tab, ['cloudflareOn', 'cloudflareToken'], ['cloudflare']);
        app(SettingsRepository::class)->put('storefront', 'web_analytics', ['cloudflare_token' => $code]);

        $tab->set('consentMode', 'strict')->call('save')->assertReturned(true)->assertHasNoErrors();
        expect(sorRow('storefront', 'web_analytics'))->toBe(['cloudflare_token' => $code])
            ->and(sorRow('tracking', 'config')['consent_mode'])->toBe('strict');

        $tab->assertSet('cloudflareOn', true)->set('cloudflareToken', str_repeat('b2', 16))->call('save')->assertReturned(true);
        expect(sorRow('storefront', 'web_analytics'))->toBe(['cloudflare_token' => str_repeat('b2', 16)]);
        $tab->call('toggleCloudflare')->call('save')->assertReturned(true);
        expect(sorRow('storefront', 'web_analytics')['cloudflare_token'] ?? null)->toBeNull();
    });
});

it('leaves the sign-in numbers as they are stored, then saves a change made to them', function (): void {
    $operator = sorOperator();
    $tab = Livewire::actingAs($operator)->test(LoginSecuritySettings::class);
    sorAge($tab, ['passwordMin', 'tries', 'idleMinutes'], ['passwordMin', 'tries', 'idleMinutes']);
    app(SignInRules::class)->change($operator, [SignInRules::PASSWORD_MIN => 14, SignInRules::TRIES => 7, SignInRules::IDLE_MINUTES => 45]);
    $before = count(sorAudits());

    $on = LoginTurnstile::enabled();
    $tab->set('turnstileLogin', ! $on)->call('save')->assertReturned(true)->assertHasNoErrors();
    expect(LoginTurnstile::enabled())->toBe(! $on)
        ->and(app(SignInRules::class)->all())->toBe(['password_min' => 14, 'tries' => 7, 'idle_minutes' => 45])
        ->and(array_slice(sorAudits(), $before))->toBe(['platform.security.turnstile_login']);

    $tab->set('passwordMin', '16')->call('save')->assertReturned(true)->assertHasNoErrors();
    expect(app(SignInRules::class)->all())->toBe(['password_min' => 16, 'tries' => 7, 'idle_minutes' => 45]);
});

dataset('pages with a save bar', [
    'advanced' => [AdvancedSettings::class],
    'admin panel appearance' => [AdminUiSettings::class],
    'catalog' => [CatalogSettings::class],
    'floating contact' => [FloatingContactSettings::class],
    'integrations' => [IntegrationsSettings::class],
    'email' => [EmailSettings::class],
    'languages' => [LanguageSettings::class],
    'quick sign-in' => [SocialSettings::class],
    'platform email' => [EmailSettings::class, ['scope' => 'platform'], true],
    'platform quick sign-in' => [SocialSettings::class, ['scope' => 'platform'], true],
    'login security' => [LoginSecuritySettings::class, [], true],
    'platform look' => [Branding::class, [], true],
    'platform information' => [General::class, [], true],
]);

/** Runs $test on the page as its reader opens it: on the console, or inside website 1. */
function sorOn(string $page, array $params, bool $console, Closure $test): void
{
    $user = $console ? sorOperator() : blockLibraryUser(1, 'owner');
    $run = fn () => $test(Livewire::actingAs($user)->test($page, $params));
    $console ? $run() : app(Tenancy::class)->enter(1, $run);
}

/** @return array<string, mixed> what a protected method of the page answers */
function sorAsk(Testable $tab, string $method): array
{
    return (new ReflectionMethod($tab->instance(), $method))->invoke($tab->instance());
}

it('reads every field of the page from storage when the tab has no saved value of it', function (string $page, array $params = [], bool $console = false): void {
    sorOn($page, $params, $console, function (Testable $tab): void {
        $opened = $tab->snapshot;
        $saved = $opened['data']['savedState'][0];
        $known = sorAsk($tab, 'storedFields');
        $tracked = array_filter(array_keys(sorAsk($tab, 'trackedState')), fn (string $field): bool => preg_match(SOR_MAY_LACK, $field) !== 1);
        // a field added to the page says where its stored value goes, or it is one that may have none
        expect(array_values(array_diff($tracked, array_keys($known))))->toBe([]);

        foreach ($known as $field => $paths) {
            $snapshot = $opened;
            $keys = array_filter(array_keys($saved), fn (string $key): bool => $key === $field || preg_match('/\A'.preg_quote($field, '/').'\.\d+\z/', $key) === 1);
            expect($keys)->not->toBe([], $field);
            foreach ($keys as $key) {
                unset($snapshot['data']['savedState'][0][$key]);
            }
            $at = fn (string $path): string => 'data.'.(str_contains($path, '.') ? Str::before($path, '.').'.0.'.Str::after($path, '.') : $path);
            foreach ($paths as $path) {
                $was = data_get($snapshot, $at($path));
                data_set($snapshot, $at($path), match (true) {   // some other value than the stored one
                    is_bool($was) => ! $was,
                    is_int($was) => $was + 1,
                    is_string($was) => $was.'x',
                    is_array($was) => [[], ['s' => 'arr']],
                    default => str_contains($path, '.') ? 'x' : null,
                });
            }
            sorOpen($tab, $snapshot);
            $tab->call('$refresh');

            expect($tab->snapshot['data']['savedState'][0])->toEqual($saved, $field);
            foreach ($paths as $path) {
                expect(data_get($tab->snapshot, $at($path)))->toEqual(data_get($opened, $at($path)), $path);
            }
        }
    });
})->with('pages with a save bar');

it('asks the database nothing more for a tab that knows every field', function (string $page, array $params = [], bool $console = false): void {
    sorOn($page, $params, $console, function (Testable $tab): void {
        $tab->call('$refresh');
        app(SiteLocale::class)->enabled();   // every page reads it to draw itself
        $asked = [];
        DB::listen(function ($query) use (&$asked): void {
            $asked[] = $query->sql;
        });
        $tab->instance()->hydrateTracksSavedState();

        expect($asked)->toBe([]);
    });
})->with('pages with a save bar');

it('checks every page that has the save bar’s record', function (): void {
    $using = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Modules/Admin/Livewire'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $class = 'App\\Modules\\Admin\\Livewire\\'.str_replace('/', '\\', Str::before(Str::after($file->getPathname(), 'Modules/Admin/Livewire/'), '.php'));
        if (class_exists($class) && in_array(TracksSavedState::class, class_uses_recursive($class), true)) {
            $using[] = $class;
        }
    }
    $checked = [
        AdvancedSettings::class, AdminUiSettings::class, CatalogSettings::class, FloatingContactSettings::class, IntegrationsSettings::class,
        EmailSettings::class, LanguageSettings::class, SocialSettings::class, LoginSecuritySettings::class, Branding::class, General::class,
    ];
    sort($using);
    sort($checked);

    expect($using)->toBe($checked);
});
