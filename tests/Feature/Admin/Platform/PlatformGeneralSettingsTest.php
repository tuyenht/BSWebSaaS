<?php

use App\Modules\Admin\Livewire\Dashboard;
use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Admin\Livewire\Platform\Settings\General;
use App\Modules\Admin\Notifications\DomainHelpRequestNotification;
use App\Modules\Admin\Notifications\TrackingHelpRequestNotification;
use App\Modules\Admin\Support\PlatformBrandSettings;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SiteDomains;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Services\SiteCounters;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Fixtures\StorefrontCards;

/*
 * The platform's «Thông tin» on the console (design: settings section `p-general`): its name, tagline and
 * support channels. Only the changed fields are stored, over the server's configuration; every
 * page and mail that shows them follows; only a super_admin may open it or save.
 */

/** The page opened a second time, on warm caches (measured); one of them is the console bell's unread count. */
const PGS_BUDGET_PAGE = 6;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    pgsClear();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    config([
        'admin.brand.name' => 'Máy chủ', 'admin.brand.tagline' => 'Khẩu hiệu máy chủ',
        'support.mailbox' => 'may-chu@nen-tang.test', 'support.phone' => '1900 0000', 'support.zalo' => '0900 000 000',
    ]);
});

afterEach(function (): void {
    pgsClear();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'email')->delete();
    Livewire::flushState();
});

function pgsClear(): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->delete();
}

function pgsStaff(string $role = 'super_admin'): User
{
    // the console opens only to staff with an authenticator app turned on
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function pgsOwner(int $site = 1): User
{
    $user = User::factory()->create(['name' => 'Chị Lan']);
    app(Tenancy::class)->enter($site, fn () => grantRole($user, 'owner', PermissionRegistry::TENANT_PERMISSIONS));

    return $user->fresh();
}

function pgsUrl(string $path = '/settings/general'): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

/** @param  array<string, mixed>  $fields */
function pgsForm(array $fields = [], ?User $user = null): Testable
{
    $page = Livewire::actingAs($user ?? pgsStaff())->test(General::class);
    foreach ($fields as $field => $value) {
        $page->set('form.'.$field, $value);
    }

    return $page;
}

/** What the row holds; null when there is none. @return array<string, mixed>|null */
function pgsRow(): ?array
{
    $json = DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->value('value');

    return is_string($json) ? json_decode($json, true) : null;
}

/** The platform's own mail account, without which a sign-up code is not sent. */
function pgsOutbox(): void
{
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    app(PlatformSettings::class)->put('email', 'config', [
        'method' => 'smtp_password',
        'from_address' => 'khong-tra-loi@nen-tang.test',
        'smtp' => ['host' => 'smtp.nen-tang.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'relay', 'password' => SecretCipher::encrypt('pw')],
    ]);
}

/** The changes each audit line names, keys sorted (jsonb keeps an order of its own). @return list<array<string, array{from: string, to: string}>> */
function pgsTrail(): array
{
    return AuditLog::query()->where('action', 'platform.brand.info_changed')->orderBy('id')->get()
        ->map(function (AuditLog $line): array {
            $changed = $line->meta['changed'];
            ksort($changed);

            return array_map(function (array $change): array {
                ksort($change);

                return $change;
            }, $changed);
        })->all();
}

/** Stores the values as a save on the console does, and starts the next request. */
function pgsStored(array $values): void
{
    app(PlatformBrandSettings::class)->save($values);
    app()->forgetInstance(PlatformBrand::class);
}

/** Counts the reads of the platform's row from here on. */
function pgsCountReads(): stdClass
{
    $seen = (object) ['queries' => 0, 'cache' => 0];
    DB::listen(function (QueryExecuted $q) use ($seen): void {
        $seen->queries += (int) (str_contains($q->sql, 'platform_settings') && in_array(PlatformBrand::GROUP, $q->bindings, true));
    });
    Event::listen(RetrievingKey::class, function (RetrievingKey $e) use ($seen): void {
        $seen->cache += (int) str_contains($e->key, 'platform-brand');
    });

    return $seen;
}

it('shows the board\'s two groups with the values in force, the root domain only to read', function (): void {
    pgsStored(['tagline' => 'Đã lưu']);

    $html = (string) $this->actingAs(pgsStaff())->get(pgsUrl())->assertOk()->getContent();
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $labels = array_map(fn ($l): string => trim($l->textContent), iterator_to_array($page->querySelectorAll('[data-set-form] label')));

    expect($labels)->toBe(['Tên nền tảng', 'Khẩu hiệu', 'Tên miền gốc', 'Email hỗ trợ', 'Hotline', 'Zalo hỗ trợ'])
        ->and($html)->toContain('Nhận diện nền tảng', 'Kênh hỗ trợ khách', e(__('admin.sysinfo.support_note')), e(__('admin.set.desc.system-info')));
    $root = $page->getElementById('si-root_domain');
    expect($root->getAttribute('value'))->toBe(config('tenancy.primary_base'))
        ->and($root->hasAttribute('readonly'))->toBeTrue()
        ->and(implode(' ', $root->getAttributeNames()))->not->toContain('wire:');

    pgsForm()->assertSet('form', ['name' => 'Máy chủ', 'tagline' => 'Đã lưu', 'support_email' => 'may-chu@nen-tang.test',
        'support_phone' => '1900 0000', 'support_zalo' => '0900 000 000']);
});

it('is the first section of the console\'s settings, in a group of its own', function (): void {
    $html = (string) $this->actingAs(pgsStaff())->get(pgsUrl())->assertOk()->getContent();

    expect($html)->toContain('Nền tảng', e(__('admin.set.sd.system-info')))
        ->and(strpos($html, 'href="'.route('platform.settings.general').'"'))->toBeLessThan((int) strpos($html, 'href="'.route('platform.settings.email').'"'));
});

it('writes nothing when nothing was changed', function (): void {
    expect(pgsForm()->call('save')->instance()->save())->toBeFalse()
        ->and(pgsRow())->toBeNull()->and(pgsTrail())->toBe([]);

    // typed and put back, or only spaces added
    pgsForm(['name' => '  Máy   chủ '])->call('save');
    expect(pgsRow())->toBeNull()->and(pgsTrail())->toBe([]);
});

it('stores only the changed field, the others still following the server, and notes who changed what', function (): void {
    $staff = pgsStaff();
    pgsForm(['name' => "  Nền\tTảng\u{0007}  Mới\n"], $staff)->call('save')
        ->assertHasNoErrors()->assertSet('form.name', 'Nền Tảng Mới')->assertSet('toast', __('admin.sysinfo.saved'))->assertSet('toastTone', 'success');

    expect(pgsRow())->toBe(['name' => 'Nền Tảng Mới'])
        ->and(pgsTrail())->toBe([['name' => ['from' => 'Máy chủ', 'to' => 'Nền Tảng Mới']]])
        ->and(AuditLog::query()->where('action', 'platform.brand.info_changed')->value('actor_id'))->toBe($staff->id);

    config(['support.phone' => '1900 9999']);
    pgsForm()->assertSet('form.support_phone', '1900 9999');
});

it('puts the server\'s name and tagline back when they are saved blank', function (): void {
    pgsStored(['name' => 'Tên cũ', 'tagline' => 'Khẩu hiệu cũ']);

    pgsForm(['name' => '', 'tagline' => "\u{200B} "])->call('save')->assertHasNoErrors()
        ->assertSet('form.name', 'Máy chủ')->assertSet('form.tagline', 'Khẩu hiệu máy chủ');

    expect(pgsRow())->toBe([])->and(pgsTrail()[1])->toBe([
        'name' => ['from' => 'Tên cũ', 'to' => 'Máy chủ'], 'tagline' => ['from' => 'Khẩu hiệu cũ', 'to' => 'Khẩu hiệu máy chủ'],
    ]);
});

it('keeps a support channel saved blank as not shown', function (): void {
    pgsForm(['support_email' => '', 'support_zalo' => ' '])->call('save')->assertHasNoErrors()->assertSet('form.support_email', '');

    expect(pgsRow())->toEqualCanonicalizing(['support_email' => '', 'support_zalo' => ''])
        ->and(array_keys(pgsRow()))->toEqualCanonicalizing(['support_email', 'support_zalo']);
});

it('refuses a value that cannot be used, in plain words, and stores nothing', function (string $field, string $value, string $error): void {
    pgsForm([$field => $value])->assertHasErrors('form.'.$field)
        ->call('save')->assertHasErrors('form.'.$field)
        ->assertSee(__($error, ['max' => PlatformBrandSettings::MAX[$field]]))
        ->assertSet('toastTone', 'error')->assertSet('form.'.$field, $value)
        ->assertDispatched('system-info-first-error', group: str_starts_with($field, 'support_') ? 'support' : 'identity');

    expect(pgsRow())->toBeNull()->and(pgsTrail())->toBe([]);
})->with([
    'a long name' => ['name', str_repeat('ấ', 61), 'admin.gs.err_long'],
    'a long tagline' => ['tagline', str_repeat('a', 121), 'admin.gs.err_long'],
    'an address with no domain' => ['support_email', 'ho-tro@nen-tang', 'admin.gs.err.email'],
    'two addresses' => ['support_email', 'a@b.vn,c@d.vn', 'admin.gs.err.email'],
    'words for a phone' => ['support_phone', 'gọi tổng đài', 'admin.sysinfo.err.phone'],
    'a phone too short' => ['support_phone', '0901 234', 'admin.sysinfo.err.phone'],
    'a service number too short' => ['support_phone', '1900 123', 'admin.sysinfo.err.phone'],
    'a service number for Zalo' => ['support_zalo', '1900 1234', 'admin.sysinfo.err.zalo'],
    'a link for Zalo' => ['support_zalo', 'https://zalo.me/0901234567', 'admin.sysinfo.err.zalo'],
]);

it('takes the ways a number is written, as typed', function (string $field, string $value): void {
    pgsForm([$field => $value])->call('save')->assertHasNoErrors();

    expect(pgsRow())->toBe([$field => $value]);
})->with([
    'the board\'s hotline' => ['support_phone', '1900 1234'],
    'a free line' => ['support_phone', '1800.123456'],
    'a mobile' => ['support_phone', '0901-234-567'],
    'an international mobile' => ['support_phone', '+84 901 234 567'],
    'a landline' => ['support_phone', '028 1234 5678'],
    'the board\'s Zalo' => ['support_zalo', '0901 234 567'],
    'an international Zalo' => ['support_zalo', '+84901234567'],
    'a name of 60 characters' => ['name', str_repeat('ấ', 60)],
]);

it('does not hold back a save over a server value nobody touched', function (): void {
    config(['support.phone' => 'gọi lễ tân']);

    pgsForm(['name' => 'Tên mới'])->call('save')->assertHasNoErrors();

    expect(pgsRow())->toBe(['name' => 'Tên mới']);
});

it('refuses a value of another kind and ignores a field it does not know', function (): void {
    pgsForm()->set('form.name', ['x' => 'y'])->call('save')->assertHasErrors('form.name')->assertSee(__('admin.gs.err_tampered'));
    pgsForm()->set('form.root_domain', 'ke-gian.test')->set('form.tagline', 'Mới')->call('save')->assertHasNoErrors();

    expect(pgsRow())->toBe(['tagline' => 'Mới']);
    expect(fn () => pgsForm()->set('savedState', []))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('puts the values in force back with «Bỏ thay đổi»', function (): void {
    pgsForm(['name' => 'Bỏ dở', 'support_phone' => 'sai'])->call('resetChanges')
        ->assertHasNoErrors()->assertSet('form.name', 'Máy chủ')->assertSet('form.support_phone', '1900 0000');

    expect(pgsRow())->toBeNull();
});

it('keeps both changes of two open forms, and a key it does not know', function (): void {
    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['later' => ['kept' => true]]);
    $staff = pgsStaff();
    $first = pgsForm(['name' => 'Từ thẻ một'], $staff);
    $second = pgsForm(['support_phone' => '1900 1234'], $staff);
    $first->call('save')->assertHasNoErrors();
    $second->call('save')->assertHasNoErrors()->assertSet('form.name', 'Từ thẻ một');

    expect(pgsRow())->toEqual(['later' => ['kept' => true], 'name' => 'Từ thẻ một', 'support_phone' => '1900 1234']);
});

it('makes the row before locking it, so two first saves queue on it instead of failing', function (): void {
    $sql = [];
    DB::listen(function (QueryExecuted $q) use (&$sql): void {
        if (str_contains($q->sql, 'platform_settings')) {
            $sql[] = $q->sql;
        }
    });
    app(PlatformBrandSettings::class)->save(['name' => 'Tên']);

    $insert = array_find_key($sql, fn (string $s): bool => str_contains($s, 'on conflict do nothing'));
    $lock = array_find_key($sql, fn (string $s): bool => str_contains($s, 'for update'));
    expect($insert)->not->toBeNull()->and($lock)->toBeGreaterThan($insert);

    // a save with nothing to change leaves no empty row behind
    pgsClear();
    expect(app(PlatformBrandSettings::class)->save(['name' => 'Máy chủ']))->toBeFalse()->and(pgsRow())->toBeNull();
});

it('leaves the row, the trail and the shared copy as they were when the save is rolled back', function (): void {
    app(PlatformBrand::class)->name();
    $shared = Cache::get('platform-brand:v1');

    try {
        DB::transaction(function (): void {
            app(PlatformBrandSettings::class)->save(['name' => 'Bỏ dở']);
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect(pgsRow())->toBeNull()->and(pgsTrail())->toBe([])->and(Cache::get('platform-brand:v1'))->toBe($shared)
        ->and(app(PlatformBrand::class)->name())->toBe('Máy chủ');
});

it('names the change in the console\'s log and never in a website\'s', function (): void {
    pgsStored(['name' => 'Tên mới']);

    $this->actingAs(pgsStaff())->get(pgsUrl('/audit'))->assertOk()->assertSee(__('admin.audit.act.platform.brand.info_changed'));
    $this->actingAs(pgsOwner())->get('http://a.test/admin/activity')->assertOk()->assertDontSee(__('admin.audit.act.platform.brand.info_changed'));
});

it('answers only a super_admin, on the page and in every action', function (?string $role): void {
    $user = $role === null ? pgsOwner() : pgsStaff($role);
    $this->actingAs($user)->get(pgsUrl())->assertForbidden();
    Livewire::actingAs($user)->test(General::class)->assertForbidden();

    // someone who lost the role with the page open
    foreach (['save', 'resetChanges'] as $action) {
        $page = pgsForm(['name' => 'Không được'], pgsStaff());
        app(PlatformAccess::class)->forgetMemo();
        $this->actingAs($user);
        $page->call($action)->assertForbidden();
    }
    $page = pgsForm([], pgsStaff());
    $this->actingAs($user);
    app(PlatformAccess::class)->forgetMemo();
    $page->set('form.name', 'Không được')->assertForbidden();

    // each public method refuses by itself, without the check every request starts with
    foreach (['save' => [], 'resetChanges' => [], 'updated' => ['form.name']] as $method => $arguments) {
        $screen = pgsForm(['name' => 'Không được'], pgsStaff())->instance();
        $this->actingAs($user);
        app(PlatformAccess::class)->forgetMemo();
        expect(fn () => $screen->{$method}(...$arguments))->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(403));
    }

    expect(pgsRow())->toBeNull();
})->with(['support' => ['support'], 'billing' => ['billing'], 'a website owner' => [null]]);

it('is not there under a website\'s host, and asks a guest to sign in', function (): void {
    $this->get(pgsUrl())->assertRedirect(route('platform.login'));
    $this->actingAs(pgsStaff())->get('http://a.test/settings/general')->assertNotFound();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs(pgsStaff())->test(General::class)->assertNotFound());
});

it('shows the saved name and channels everywhere people see them', function (): void {
    pgsStored(['name' => 'Nền <Tảng> Mới', 'tagline' => 'Khẩu hiệu mới', 'support_email' => 'giup@nen-tang.test', 'support_phone' => '1900 1234', 'support_zalo' => '+84 901 234 567']);
    $name = e('Nền <Tảng> Mới');

    $this->get(route('platform.login'))->assertOk()->assertSee($name, false)->assertSee('Khẩu hiệu mới')->assertDontSee('Máy chủ')->assertDontSee('<Tảng>', false);
    $console = (string) $this->actingAs(pgsStaff())->get(pgsUrl('/tenants'))->assertOk()->getContent();
    expect(HTMLDocument::createFromString($console, LIBXML_NOERROR)->title)->toContain('Nền <Tảng> Mới');

    $dashboard = (string) $this->actingAs(pgsOwner())->get('http://a.test/admin')->assertOk()->getContent();
    $links = ['href="tel:19001234"', 'href="https://zalo.me/84901234567"', 'href="mailto:giup@nen-tang.test"'];
    expect($dashboard)->toContain(...$links);
    $guide = substr($dashboard, (int) strpos($dashboard, '<template data-guide-support>'));
    $guide = substr($guide, 0, (int) strpos($guide, '</template>'));
    expect($guide)->toContain(__('errors.support'), ...$links);
});

it('puts the saved name in a signup mail and in the platform\'s own mails', function (): void {
    pgsStored(['name' => 'Nền Tảng Mới']);
    pgsOutbox();

    $signup = (new SignupCodeNotification('Nguyễn Văn An', '123456', 10))->toMail(new AnonymousNotifiable);
    expect($signup->subject)->toContain('Nền Tảng Mới')->and((string) $signup->render())->toContain('Nền Tảng Mới')->not->toContain('Máy chủ');
    $mail = (new TrackingHelpRequestNotification('A', 'a.example.test', 'Chị Lan', 'lan@khach.test'))->toMail(new AnonymousNotifiable);
    expect((string) $mail->render())->toContain('Nền Tảng Mới')->not->toContain('Máy chủ');
});

it('writes no empty e-mail link anywhere once the support e-mail is hidden', function (): void {
    pgsStored(['support_email' => '', 'support_phone' => '', 'support_zalo' => '']);
    app(Tenancy::class)->enter(1, function (): void {
        SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => 100]);
        app(SiteCounters::class)->add(MediaStorage::BYTES, 100 * 1048576);
    });
    $owner = pgsOwner();

    foreach (['/admin', '/admin/media'] as $path) {
        $html = (string) $this->actingAs($owner)->get('http://a.test'.$path)->assertOk()->getContent();
        // one call per word: `not` with several passes as soon as one of them is absent
        foreach (['mailto:', 'href="tel:', 'zalo.me/', 'data-guide-support', 'dash-help', 'tq-h-help', e(__('dash.help_text'))] as $absent) {
            expect($html)->not->toContain($absent);
        }
    }
    expect(Blade::render('<x-bs-admin::plan-lock />'))->not->toContain('mailto:');

    config(['media.storage_enforce' => true]);
    expect((string) $this->actingAs($owner)->get('http://a.test/admin/media')->assertOk()->getContent())->toContain('id="tv-full"')->not->toContain('mailto:');
});

it('keeps the help card for its «show again» button alone once every support channel is hidden', function (): void {
    pgsStored(['support_email' => '', 'support_phone' => '', 'support_zalo' => '']);
    $owner = pgsOwner();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(Dashboard::class)
            ->call('hideStart')
            ->assertSee(__('dash.start_show'))
            ->assertDontSee(__('dash.help_text'));
    });

    $html = (string) $this->actingAs($owner->fresh())->get('http://a.test/admin')->assertOk()->getContent();
    // the button stays, and the guide names no help part
    expect($html)->toContain(e(__('dash.start_show')))->not->toContain('dash-help');
});

it('draws no empty row for a member with neither a shortcut nor a help card', function (): void {
    $row = 'minmax(min(100%,16.25rem),1fr))] items-start gap-4';
    $member = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'viewer', ['entries.view']));

    expect((string) $this->actingAs($member->fresh())->get('http://a.test/admin')->assertOk()->getContent())->toContain($row);

    pgsStored(['support_email' => '', 'support_phone' => '', 'support_zalo' => '']);
    expect((string) $this->actingAs($member->fresh())->get('http://a.test/admin')->assertOk()->getContent())->not->toContain($row);
});

it('still sends requests for help to a mailbox: the saved one, or the server\'s while the address is hidden', function (string $saved, string $to): void {
    Notification::fake();
    RateLimiter::clear('tracking-help:1');
    DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 1, 'hostname' => 'tencongty.vn', 'kind' => 'custom',
        'is_primary' => false, 'is_redirect' => false, 'created_at' => now(), 'updated_at' => now()]);
    pgsStored(['support_email' => $saved]);
    $owner = pgsOwner();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(IntegrationsSettings::class)->call('requestHelp')->assertSet('toastTone', 'success');
        app(SiteDomains::class)->requestHelp($owner, 'tencongty.vn');
    });
    foreach ([TrackingHelpRequestNotification::class, DomainHelpRequestNotification::class] as $request) {
        Notification::assertSentTo(new AnonymousNotifiable, $request,
            fn ($n, array $channels, AnonymousNotifiable $who): bool => $who->routes['mail'] === $to);
    }
})->with(['saved' => ['giup@nen-tang.test', 'giup@nen-tang.test'], 'hidden' => ['', 'may-chu@nen-tang.test']]);

it('draws the maintenance and database-fault pages from the last known values, asking the database nothing', function (string $fault): void {
    config(['app.debug' => false]);
    Exceptions::fake();
    // phone and Zalo hidden: the maintenance page links only the first channel, here the e-mail
    pgsStored(['name' => 'Đã lưu', 'support_email' => 'giup@nen-tang.test', 'support_phone' => '', 'support_zalo' => '']);
    warmPlatformBrand();
    $this->travel(PlatformBrand::FRESH + 60)->seconds(); // too old for a normal page
    Route::middleware(['web', SetCurrentSite::class])->get('admin/_fault/'.$fault, fn () => $fault === 'down' ? abort(503)
        : throw new QueryException('pgsql', 'select 1', [], new PDOException('SQLSTATE[08006] could not connect to server')));
    $seen = pgsCountReads();

    $html = (string) $this->get('http://a.test/admin/_fault/'.$fault)->assertStatus($fault === 'down' ? 503 : 500)->getContent();

    expect($html)->toContain('Đã lưu', 'mailto:giup@nen-tang.test')->not->toContain('href="tel:')->and($seen->queries)->toBe(0);
})->with(['down', 'database']);

it('reads the row at most once in a request that starts cold, and not at all once it is shared', function (string $page): void {
    $user = str_starts_with($page, 'console') ? pgsStaff() : pgsOwner();
    config(['signup.enabled' => true, 'signup.store' => null]);
    $url = ['console plans' => pgsUrl('/plans'), 'dashboard' => 'http://a.test/admin', 'list' => 'http://a.test/admin/content',
        'sign-in' => 'http://a.test/admin/login', 'signup' => 'https://signup.test/dang-ky'][$page];
    $load = function () use ($url, $user, $page): void {
        app()->forgetInstance(PlatformBrand::class);
        in_array($page, ['sign-in', 'signup'], true) ? $this->get($url)->assertOk() : $this->actingAs($user)->get($url)->assertOk();
    };
    $seen = pgsCountReads();
    $load();
    expect($seen->queries)->toBe(1);
    $load();
    expect($seen->queries)->toBe(1);
})->with(['console plans', 'dashboard', 'list', 'sign-in', 'signup']);

it('is not asked for by a storefront page, cold or warm', function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    app(Tenancy::class)->enter(StorefrontCards::site(), function (): void {
        $photo = StorefrontCards::media('anh', 960, 720);
        $catalog = StorefrontCards::category('Sản phẩm', 'san-pham', null, null);
        StorefrontCards::catalog($catalog);
        StorefrontCards::post(StorefrontCards::news(), 'Bài 1', 'bai-1', CarbonImmutable::parse('2026-10-01 08:00', 'UTC'), excerpt: 'Tóm tắt.', cover: $photo);
        StorefrontCards::product('Sản phẩm 1', 'san-pham-1', $catalog, $photo, CarbonImmutable::parse('2026-10-01 08:00', 'UTC'));
    });
    $seen = pgsCountReads();
    foreach (['http://mau.platform.test/', 'http://mau.platform.test/tin-tuc', 'http://mau.platform.test/tin-tuc/bai-1', 'http://mau.platform.test/san-pham-1'] as $url) {
        foreach (['cold', 'warm'] as $ignored) {
            app()->forgetInstance(PlatformBrand::class);
            $this->get($url)->assertOk();
        }
    }

    expect([$seen->queries, $seen->cache])->toBe([0, 0]);

    // the counters do see the reader when it is asked
    app(PlatformBrand::class)->name();
    expect([$seen->queries, $seen->cache])->toBe([1, 1]);
});

it('opens within its query budget', function (): void {
    $staff = pgsStaff();
    $load = function () use ($staff): int {
        app(PlatformAccess::class)->forgetMemo();
        app()->forgetInstance(PlatformBrand::class);

        return countQueries(fn () => $this->actingAs($staff)->get(pgsUrl())->assertOk());
    };
    $load(); // warms the domain and role lookups

    expect($load())->toBeLessThanOrEqual(PGS_BUDGET_PAGE);
});
