<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Testing\TestResponse;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

// The webhook's signing key on "Tích hợp & Theo dõi": the page holds only its last four characters; a member who
// may change the integrations sees, copies or renews it, and each of the three is audited without the key.

const IWK_URL = 'https://hooks.example.com/catch/abc';

const IWK_KEY = '14eab59ad683643ada69e0223ef0e6255157b67f4bcd80df17abde4d287e9c41';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableTrackingIntegrations(1, 2); // both websites may use tracking tools, as a paid plan gives
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function iwkAdmin(int $siteId = 1): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

function iwkHook(int $siteId = 1, string $key = IWK_KEY, bool $enabled = true): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteIntegration::query()->updateOrCreate(['provider' => 'webhook'], [
        'enabled' => $enabled,
        'secret_enc' => app(SecretBox::class)->encrypt(json_encode(['url' => IWK_URL, 'key' => $key], JSON_THROW_ON_ERROR)),
        'secret_last4' => '.com',
    ]));
}

/** @return array{enabled: bool, url: string, key: string}|null */
function iwkStored(int $siteId = 1): ?array
{
    return app(Tenancy::class)->enter($siteId, fn () => app(SiteIntegrations::class)->webhook());
}

/** Runs $do on the settings page of $siteId, opened by $user. */
function iwkPage(Closure $do, ?User $user = null, int $siteId = 1): void
{
    $user ??= iwkAdmin($siteId);
    app(Tenancy::class)->enter($siteId, fn () => $do(Livewire::actingAs($user)->test(IntegrationsSettings::class)));
}

/** What the page keeps after a call: its HTML and the snapshot sent to the browser. */
function iwkKept(Testable $page): string
{
    return $page->html().json_encode($page->snapshot, JSON_THROW_ON_ERROR);
}

/** @return list<string> the audited signing-key actions, oldest first */
function iwkAudits(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'settings.integrations.webhook_key_%')->orderBy('id')->pluck('action')->all();
}

it('opens with the last four characters only, and gives the whole key as the answer to «Hiện» and «Chép»', function (): void {
    iwkHook();
    iwkPage(function (Testable $page): void {
        $page->assertSet('webhookKeyEnd', '9c41')->assertSee('•••• •••• •••• 9c41')->assertSee('Khóa ký đang che, 4 ký tự cuối 9c41');
        expect(iwkKept($page))->not->toContain(IWK_KEY);

        $page->call('showWebhookKey')->assertReturned(['key' => IWK_KEY]);
        expect(iwkKept($page))->not->toContain(IWK_KEY);
        $page->call('copyWebhookKey')->assertReturned(['key' => IWK_KEY]);
        expect(iwkKept($page))->not->toContain(IWK_KEY);

        $page->call('save');
        expect(iwkKept($page))->not->toContain(IWK_KEY);
        $page->assertSet('webhookKeyEnd', '9c41');
    });
});

it('renews the key: another key, the same address and switch, and the answer never holds it', function (bool $enabled): void {
    iwkHook(enabled: $enabled);
    iwkPage(function (Testable $page): void {
        $page->call('renewWebhookKey')->assertReturned(['renewed' => true]);
        $new = app(SiteIntegrations::class)->webhook()['key'];
        $page->assertSet('webhookKeyEnd', substr($new, -4));
        expect($new)->toMatch('/\A[0-9a-f]{64}\z/')->not->toBe(IWK_KEY)
            ->and(iwkKept($page).json_encode($page->effects))->not->toContain($new)->not->toContain(IWK_KEY);
        $page->call('copyWebhookKey')->assertReturned(['key' => $new]);
    });
    expect(iwkStored())->toMatchArray(['enabled' => $enabled, 'url' => IWK_URL]);
})->with([true, false]);

it('audits each show, copy and renewal without any part of the key', function (): void {
    iwkHook();
    iwkPage(function (Testable $page): void {
        $page->call('showWebhookKey')->call('copyWebhookKey')->call('renewWebhookKey');
    });
    expect(iwkAudits())->toBe(['settings.integrations.webhook_key_shown', 'settings.integrations.webhook_key_copied', 'settings.integrations.webhook_key_renewed']);
    $trail = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'settings.integrations.webhook_key_%')->get(['meta', 'site_id']);
    expect($trail->pluck('site_id')->unique()->all())->toBe([1])
        ->and($trail->pluck('meta')->implode(''))->not->toContain('9c41')->not->toContain(substr((string) iwkStored()['key'], -4));
});

it('refuses the three actions without settings.manage', function (string $method): void {
    $attrs = (new ReflectionMethod(IntegrationsSettings::class, $method))->getAttributes(Authorize::class);
    expect($attrs)->toHaveCount(1)->and($attrs[0]->getArguments()[0])->toBe('settings.manage')
        ->and((new ReflectionMethod(IntegrationsSettings::class, $method))->getAttributes(Renderless::class))->toHaveCount(1);

    iwkHook();
    $admin = iwkAdmin();
    iwkPage(function (Testable $page) use ($method, $admin): void {
        // the right is taken away while the page is open
        $admin->syncRoles([]);
        test()->actingAs($admin->fresh());
        $page->call($method)->assertForbidden();
        expect(fn () => app(SiteIntegrations::class)->renewWebhookKey())->toThrow(HttpException::class);
    }, $admin);
    expect(iwkStored()['key'])->toBe(IWK_KEY)->and(iwkAudits())->toBe([]);
})->with(['showWebhookKey', 'copyWebhookKey', 'renewWebhookKey']);

it('shows support staff signed in as a member the masked key only', function (): void {
    iwkHook();
    $admin = iwkAdmin();
    iwkPage(fn (Testable $page) => $page->assertSeeHtml('bsWebhookKey(')->assertDontSee(__('admin.support.locked')), $admin);

    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($admin);
    app(SupportSession::class)->start($staff, $admin, 1, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware: hand each one this session, as StartSession does
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });

    iwkPage(function (Testable $page): void {
        $page->assertSee('•••• •••• •••• 9c41')->assertSee(__('admin.support.locked'))->assertDontSeeHtml('bsWebhookKey(')->assertDontSee(__('admin.int.wh_key_renew'));
    }, $admin);
    foreach (['showWebhookKey', 'copyWebhookKey', 'renewWebhookKey'] as $method) {
        iwkPage(fn (Testable $page) => $page->call($method)->assertForbidden(), $admin);
    }
    expect(iwkStored()['key'])->toBe(IWK_KEY)->and(iwkAudits())->toBe([]);
});

it('reads and renews only the current website’s key', function (): void {
    $other = str_repeat('b', 60).'0123';
    iwkHook();
    iwkHook(2, $other);
    iwkPage(function (Testable $page) use ($other): void {
        $page->call('showWebhookKey')->assertReturned(['key' => $other]);
        $page->call('renewWebhookKey')->assertReturned(['renewed' => true]);
    }, siteId: 2);
    expect(iwkStored()['key'])->toBe(IWK_KEY)->and(iwkStored(2)['key'])->not->toBe($other);
});

it('has no key without a saved address, or once what is stored can no longer be read', function (Closure $store): void {
    $store();
    iwkPage(function (Testable $page): void {
        $page->assertSet('webhookKeyEnd', '')->set('ids.webhook', '');
        if (! ($page->get('on')['webhook'] ?? false)) {
            $page->call('toggle', 'webhook');
        }
        $page->assertSee('Khóa ký có sau khi lưu địa chỉ nhận.')->assertDontSeeHtml('data-bs-lazy="bsWebhookKey"');
        foreach (['showWebhookKey', 'copyWebhookKey', 'renewWebhookKey'] as $method) {
            $page->call($method)->assertReturned(['problem' => 'none']);
        }
    });
    expect(iwkAudits())->toBe([]);
})->with([
    'nothing saved' => fn () => fn () => null,
    'unreadable' => fn () => fn () => app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->create(['provider' => 'webhook', 'enabled' => true, 'secret_enc' => 'not-a-ciphertext', 'secret_last4' => '.com'])),
]);

it('shows and copies the key on a plan without the tools, and renews it only with them', function (): void {
    iwkHook();
    DB::connection('pgsql_admin')->table('site_features')->where('site_id', 1)->where('feature_key', 'tracking.integrations')->delete();
    Cache::flush();
    iwkPage(function (Testable $page): void {
        $page->call('showWebhookKey')->assertReturned(['key' => IWK_KEY]);
        $page->call('copyWebhookKey')->assertReturned(['key' => IWK_KEY]);
        $page->call('renewWebhookKey')->assertReturned(['problem' => 'plan']);
        expect(fn () => app(SiteIntegrations::class)->renewWebhookKey())->toThrow(InvalidArgumentException::class);
    });
    expect(iwkStored()['key'])->toBe(IWK_KEY);
});

it('limits how often a member reads and renews the key', function (): void {
    iwkHook();
    iwkPage(function (Testable $page): void {
        for ($i = 0; $i < IntegrationsSettings::KEY_READS_PER_MINUTE; $i++) {
            $page->call($i % 2 === 0 ? 'showWebhookKey' : 'copyWebhookKey')->assertReturned(['key' => IWK_KEY]);
        }
        $page->call('showWebhookKey')->assertReturned(['problem' => 'wait']);
        $page->call('copyWebhookKey')->assertReturned(['problem' => 'wait']);
        for ($i = 0; $i < IntegrationsSettings::KEY_RENEWALS_PER_MINUTE; $i++) {
            $page->call('renewWebhookKey')->assertReturned(['renewed' => true]);
        }
        $page->call('renewWebhookKey')->assertReturned(['problem' => 'wait']);
    });
    // another member has a count of their own
    iwkPage(fn (Testable $page) => $page->call('showWebhookKey')->assertReturned(['key' => iwkStored()['key']]));
});

it('follows the address once it is saved, not while it is typed', function (): void {
    iwkHook();
    iwkPage(function (Testable $page): void {
        $page->call('replaceSecret', 'webhook')->set('ids.webhook', 'https://crm.example.org/new')->assertSet('webhookKeyEnd', '9c41');
        $page->call('showWebhookKey')->assertReturned(['key' => IWK_KEY]);
        $page->call('save')->assertHasNoErrors();
        $stored = app(SiteIntegrations::class)->webhook();
        expect($stored['url'])->toBe('https://crm.example.org/new')->and($stored['key'])->not->toBe(IWK_KEY);
        $page->assertSet('webhookKeyEnd', substr($stored['key'], -4))->assertSee('•••• •••• •••• '.substr($stored['key'], -4));
        expect(iwkKept($page))->not->toContain($stored['key']);
    });
});

it('forgets the last characters when another member has taken the address away', function (): void {
    iwkHook();
    iwkPage(function (Testable $page): void {
        $page->assertSet('webhookKeyEnd', '9c41');
        SiteIntegration::query()->where('provider', 'webhook')->delete();
        $page->call('showWebhookKey')->assertReturned(['problem' => 'none'])->assertSet('webhookKeyEnd', '');
    });
});

it('waits for a write of the same row before it saves the address or renews the key', function (Closure $write): void {
    iwkHook();
    $this->actingAs(iwkAdmin());
    $other = DB::connection('pgsql_admin');
    $other->beginTransaction();
    try {
        $other->table('site_integrations')->where('provider', 'webhook')->lockForUpdate()->get(['id']);
        app(Tenancy::class)->enter(1, function () use ($write): void {
            DB::connection((new SiteIntegration)->getConnectionName())->statement("set local lock_timeout = '200ms'");
            expect(fn () => $write(app(SiteIntegrations::class)))->toThrow(QueryException::class, 'for update');
        });
    } finally {
        $other->rollBack();
    }
    expect(iwkStored())->toMatchArray(['url' => IWK_URL, 'key' => IWK_KEY]);
})->with([
    'renewal' => [fn (SiteIntegrations $box) => $box->renewWebhookKey()],
    'save' => [fn (SiteIntegrations $box) => $box->saveWebhook(true, 'https://crm.example.org/new')],
]);

/** Opens the page over HTTP, then returns what sends one call of it as the browser does. */
function iwkOpenTab(): Closure
{
    config(['app.locale' => 'vi']);
    $html = test()->actingAs(iwkAdmin())->get('http://a.test/admin/settings/integrations')->assertOk()->assertDontSee(IWK_KEY)->getContent();
    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $html, $found);
    $snapshot = collect($found[1])->map(fn (string $s): string => html_entity_decode($s, ENT_QUOTES))->first(fn (string $s): bool => str_contains($s, 'webhookKeyEnd'));
    preg_match('/data-update-uri="([^"]+)"/', (string) $html, $uri);

    return fn (string $method): TestResponse => test()->withHeaders(['X-Livewire' => '1'])->postJson(str_starts_with($uri[1], 'http') ? $uri[1] : 'http://a.test'.$uri[1], [
        'components' => [['snapshot' => $snapshot, 'updates' => (object) [], 'calls' => [['method' => $method, 'params' => [], 'path' => '']]]],
    ]);
}

it('answers over HTTP with nothing a cache may keep', function (): void {
    iwkHook();
    $answer = iwkOpenTab()('showWebhookKey')->assertOk();
    expect($answer->json('components.0.effects.returns.0.key'))->toBe(IWK_KEY)
        ->and($answer->json('components.0.snapshot'))->not->toContain(IWK_KEY)
        ->and($answer->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($answer->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

it('gives no key and renews none when the activity log cannot be written', function (): void {
    iwkHook();
    $call = iwkOpenTab();
    // the log refuses the entry (the service is final: swap the facade's object)
    Audit::swap(new class
    {
        public function recordOrFail(): never
        {
            throw new RuntimeException('audit down');
        }

        /** @param  array<int, mixed>  $args */
        public function __call(string $method, array $args): mixed
        {
            return null;
        }
    });
    foreach (['showWebhookKey', 'copyWebhookKey', 'renewWebhookKey'] as $method) {
        expect((string) $call($method)->assertStatus(500)->getContent())->not->toContain(IWK_KEY);
    }
    expect(iwkStored()['key'])->toBe(IWK_KEY);
});

it('gives and renews nothing once the website is no longer open', function (): void {
    iwkHook();
    $call = iwkOpenTab();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);
    Cache::flush();
    foreach (['showWebhookKey', 'copyWebhookKey', 'renewWebhookKey'] as $method) {
        expect((string) $call($method)->assertForbidden()->getContent())->not->toContain(IWK_KEY);
    }
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
    expect(iwkStored()['key'])->toBe(IWK_KEY)->and(iwkAudits())->toBe([]);
});

it('has its words in all four languages', function (): void {
    $catalog = app(AuditCatalog::class);
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        foreach (['title', 'about', 'none', 'masked', 'full', 'show', 'hide', 'copy', 'renew', 'until', 'copied', 'renewed', 'lost', 'unsure', 'refused', 'retry', 'wait', 'manual', 'logged', 'ask', 'ask_line'] as $word) {
            expect(Lang::has('admin.int.wh_key_'.$word, $locale, false))->toBeTrue("{$locale}: {$word}");
        }
        foreach (['shown', 'copied', 'renewed'] as $done) {
            expect(Lang::has('admin.audit.act.settings.integrations.webhook_key_'.$done, $locale, false))->toBeTrue("{$locale}: {$done}");
        }
    }
    expect($catalog->label('settings.integrations.webhook_key_renewed'))->toBe('Làm khóa ký webhook mới');
});
