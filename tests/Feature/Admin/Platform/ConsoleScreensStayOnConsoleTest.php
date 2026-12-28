<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\EmailSettings;
use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\NotMe;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Livewire\Settings\Domains;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Routing\Route;
use Livewire\Component;

/*
 * The console's screens, and the console face of a screen websites share (e-mail, social sign-in,
 * a site's domains or approval flow, sign-in security), answer only on the console: an update sent
 * under a website's host is answered 404, whoever is signed in. Every such screen carries one
 * shared guard (ConsoleOnly); the checks below fail for a new console screen without it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    fakePwnedVerifier();
    app()->setLocale('vi');
});

/**
 * Screens both hosts serve to every member, for their own account and their sign-in.
 *
 * @return list<class-string>
 */
function cscBothHosts(): array
{
    return [Account::class, Login::class, ForgotPassword::class, NotMe::class, ResetPassword::class, EmailOtpChallenge::class, TwoFactorChallenge::class];
}

/** @return list<class-string> every Livewire component class under Livewire\Platform */
function cscPlatformComponents(): array
{
    $root = app_path('Modules/Admin/Livewire/Platform');
    $classes = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $relative = substr($file->getPathname(), strlen($root) + 1, -4);
            $class = 'App\\Modules\\Admin\\Livewire\\Platform\\'.str_replace('/', '\\', $relative);
            if (is_subclass_of($class, Component::class)) {
                $classes[] = $class;
            }
        }
    }
    sort($classes);

    return $classes;
}

it('puts the console-only guard on every screen under Livewire\\Platform', function (): void {
    $classes = cscPlatformComponents();
    expect(count($classes))->toBeGreaterThanOrEqual(12);

    $missing = array_values(array_filter($classes, fn (string $class): bool => ! in_array(ConsoleOnly::class, class_uses_recursive($class), true)));
    expect($missing)->toBe([]);
});

it('puts the console-only guard on every screen a console route opens, but the account and sign-in screens', function (): void {
    $host = (string) config('tenancy.platform_host');
    $screens = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => $route->getDomain() === $host)
        ->map(fn (Route $route): ?string => $route->getControllerClass())
        ->filter(fn (?string $class): bool => is_string($class) && is_subclass_of($class, Component::class))
        ->unique()->values()->all();

    expect($screens)->toContain(EmailSettings::class)
        ->toContain(Domains::class);
    $missing = array_values(array_filter($screens, fn (string $class): bool => ! in_array($class, cscBothHosts(), true)
        && ! in_array(ConsoleOnly::class, class_uses_recursive($class), true)));
    expect($missing)->toBe([]);
});

it('answers 404 to every console screen\'s update sent under a website\'s host, even for staff with the app', function (): void {
    $operator = User::factory()->create(['two_factor_confirmed_at' => now()]);
    app(PlatformAccess::class)->onPlatform(fn () => $operator->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $tenant = trim(Tenant::query()->firstOrFail()->ulid);
    $site = trim(Site::query()->orderBy('id')->firstOrFail()->ulid);
    $pages = ['/', '/tenants', "/tenants/{$tenant}", '/sites', "/sites/{$site}", "/sites/{$site}/domains", "/sites/{$site}/workflows",
        '/audit', '/support', '/notifications', '/search?q=website', '/plans', '/plans/new', '/payments', '/promotions', '/promotions/new', '/pricing', '/staff', '/ai',
        '/settings/general', '/settings/email', '/settings/social', '/settings/security'];

    // every component drawn on the console's pages but the member's own account page and bell
    $snapshots = [];
    foreach ($pages as $path) {
        $html = (string) $this->actingAs($operator)->get('http://'.config('tenancy.platform_host').$path)->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
        foreach ($found[1] as $raw) {
            $json = html_entity_decode($raw, ENT_QUOTES);
            $name = (string) (json_decode($json, true)['memo']['name'] ?? '');
            if (! in_array($name, ['admin.account', 'admin.notification-bell'], true)) {
                $snapshots[$name] ??= $json;
            }
        }
    }
    expect(array_keys($snapshots))->toContain('admin.platform.settings.general', 'admin.email-settings', 'admin.social-settings', 'admin.login-security-settings', 'admin.platform.overview', 'admin.platform.tenants.index', 'admin.platform.search-results');
    expect(count($snapshots))->toBeGreaterThanOrEqual(18);

    $answered = [];
    foreach ($snapshots as $name => $snapshot) {
        $response = $this->actingAs($operator)->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [
            ['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'metadata' => []]]],
        ]]);
        $this->flushHeaders();
        $answered[$name] = $response->status();
        expect((string) $response->getContent())->not->toContain($tenant);
    }
    expect(array_unique(array_values($answered)))->toBe([404], json_encode($answered, JSON_PRETTY_PRINT) ?: '');
});
