<?php

use App\Modules\Admin\Livewire\Platform\Settings\Branding;
use App\Modules\Admin\Support\PlatformBrandSettings;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * The platform's «Thương hiệu trắng» on the console: the colour of its admin and the footer's «Phát
 * triển bởi» line. Only the changed fields are stored, over the server's configuration; every admin,
 * sign-in, sign-up and error page follows; only a super_admin may open it or save.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    pbsClear();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    config([
        'admin.brand.color' => 'bao-son',
        'admin.brand.built_by' => ['show' => true, 'name' => 'Đội Máy Chủ', 'url' => 'https://example.test/doi'],
    ]);
});

afterEach(function (): void {
    pbsClear();
    Livewire::flushState();
});

function pbsClear(): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->delete();
}

function pbsStaff(string $role = 'super_admin'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function pbsOwner(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'owner', PermissionRegistry::TENANT_PERMISSIONS));

    return $user->fresh();
}

function pbsUrl(string $path = '/settings/branding'): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

/** @param  array<string, mixed>  $fields */
function pbsForm(array $fields = [], ?User $user = null): Testable
{
    $page = Livewire::actingAs($user ?? pbsStaff())->test(Branding::class);
    foreach ($fields as $field => $value) {
        $page->set('form.'.$field, $value);
    }

    return $page;
}

/** @return array<string, mixed>|null */
function pbsRow(): ?array
{
    $json = DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', PlatformBrand::GROUP)->value('value');

    return is_string($json) ? json_decode($json, true) : null;
}

function pbsStored(array $values): void
{
    app(PlatformBrandSettings::class)->save($values);
    app()->forgetInstance(PlatformBrand::class);
}

/** @return list<array<string, array{from: string, to: string}>> */
function pbsTrail(): array
{
    return AuditLog::query()->where('action', 'platform.brand.look_changed')->orderBy('id')->get()
        ->map(function (AuditLog $line): array {
            $changed = $line->meta['changed'];
            ksort($changed);

            return array_map(function (array $change): array {
                ksort($change);

                return $change;
            }, $changed);
        })->all();
}

/** The footer of a console page, as text. */
function pbsFooter(string $html): string
{
    return (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('footer')?->textContent;
}

it('shows the six colours, the switch and the name with the values in force', function (): void {
    $html = (string) $this->actingAs(pbsStaff())->get(pbsUrl())->assertOk()->getContent();
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $radios = iterator_to_array($page->querySelectorAll('input[type=radio][name=wl-color]'));

    expect(array_map(fn ($r): string => $r->getAttribute('value'), $radios))->toBe(Branding::COLORS)
        ->and($page->querySelector('input[name=wl-color][checked]')?->getAttribute('value'))->toBe('bao-son')
        ->and($page->getElementById('wl-name'))->not->toBeNull()
        ->and($html)->toContain(e(__('admin.whitelabel.g.console')), e(__('admin.whitelabel.hint.color')), 'Xanh hoàng gia', 'Than chì');

    pbsForm()->assertSet('form', ['color' => 'bao-son', 'built_by_show' => '1', 'built_by_name' => 'Đội Máy Chủ']);
});

it('gives the preview the tokens of each choice', function (): void {
    $page = pbsForm();
    $tokens = $page->viewData('tokens');

    expect(array_keys($tokens))->toBe(Branding::COLORS);
    foreach ($tokens as $key => $variables) {
        expect($variables)->toBe(AdminBrandColor::cssVariables($key));
    }
    $page->assertSeeHtml('x-data="brandPreview(')->assertSeeHtml('x-effect="paint($wire.form.color)"')
        ->assertSeeHtml('x-on:brand-saved.window="keep($event.detail.color, $event.detail.at)"');
});

it('tells the page the colour that was saved and when, and nothing when it was not', function (): void {
    $this->freezeTime();
    pbsForm(['color' => 'plum'])->call('save')->assertDispatched('brand-saved', color: 'plum', at: now()->getTimestampMs());
    pbsForm(['color' => 'hotdog'])->call('save')->assertNotDispatched('brand-saved');
});

it('ties the colour\'s error to its group', function (): void {
    $group = function (Testable $page): array {
        $node = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR)->querySelector('[role=radiogroup]');

        return [$node?->getAttribute('aria-invalid'), $node?->getAttribute('aria-describedby'), $node?->querySelector('#wl-color-err') !== null];
    };

    expect($group(pbsForm()))->toBe(['false', 'wl-color-d', false])
        ->and($group(pbsForm(['color' => 'hotdog'])->call('save')))->toBe(['true', 'wl-color-d wl-color-err', true]);
});

it('offers the colour in force first when it is not one of the six', function (): void {
    config(['admin.brand.color' => 'navy']);
    $page = pbsForm();

    expect(array_keys($page->viewData('choices')))->toBe(['navy', ...Branding::COLORS]);
    $page->set('form.color', 'green')->set('form.color', 'navy')->call('save')->assertHasNoErrors();
    expect(pbsRow())->toBeNull();

    // another colour saved: the server's stays within reach
    $page->set('form.color', 'green')->call('save')->assertHasNoErrors();
    $again = pbsForm();
    expect(array_keys($again->viewData('choices')))->toBe(['navy', ...Branding::COLORS]);
    $again->set('form.color', 'navy')->call('save')->assertHasNoErrors()->assertSet('form.color', 'navy');
});

it('stores only the changed field, the others still following the server, and notes who changed what', function (): void {
    $staff = pbsStaff();
    pbsForm(['color' => 'graphite'], $staff)->call('save')
        ->assertHasNoErrors()->assertSet('form.color', 'graphite')->assertSet('toast', __('admin.whitelabel.saved'));

    expect(pbsRow())->toBe(['color' => 'graphite'])
        ->and(pbsTrail())->toBe([['color' => ['from' => 'bao-son', 'to' => 'graphite']]])
        ->and(AuditLog::query()->where('action', 'platform.brand.look_changed')->value('actor_id'))->toBe($staff->id);

    config(['admin.brand.built_by.name' => 'Đội Mới']);
    pbsForm()->assertSet('form.built_by_name', 'Đội Mới')->assertSet('form.color', 'graphite');

    // back to the server's colour: said explicitly, so it is kept
    pbsForm(['color' => 'bao-son'])->call('save')->assertHasNoErrors()->assertSet('form.color', 'bao-son');
    expect(pbsRow())->toBe(['color' => 'bao-son']);
});

it('writes nothing when nothing was changed', function (): void {
    expect(pbsForm()->instance()->save())->toBeFalse();
    pbsForm(['built_by_name' => '  Đội   Máy Chủ '])->call('save');

    expect(pbsRow())->toBeNull()->and(pbsTrail())->toBe([]);
});

it('saves the switch and the name, and puts the server\'s name back when it is saved blank', function (): void {
    pbsForm(['built_by_name' => "  Xưởng\tWeb "])->call('save')->assertHasNoErrors()->assertSet('form.built_by_name', 'Xưởng Web');
    pbsForm()->call('toggleBuiltBy')->assertSet('form.built_by_show', '0')->call('save')->assertHasNoErrors();
    expect(pbsRow())->toEqualCanonicalizing(['built_by_name' => 'Xưởng Web', 'built_by_show' => '0'])
        ->and(pbsTrail()[1])->toBe(['built_by_show' => ['from' => '1', 'to' => '0']]);

    pbsForm()->call('toggleBuiltBy')->set('form.built_by_name', '')->call('save')->assertHasNoErrors()->assertSet('form.built_by_name', 'Đội Máy Chủ');
    expect(pbsRow())->toBe(['built_by_show' => '1']);
});

it('hides the name\'s field with the line off and drops what was typed in it', function (): void {
    pbsForm(['built_by_name' => str_repeat('a', 61)])->assertHasErrors('form.built_by_name')
        ->call('toggleBuiltBy')->assertHasNoErrors()->assertSet('form.built_by_name', 'Đội Máy Chủ')
        ->assertDontSeeHtml('id="wl-name"');
});

it('refuses a name that is too long, in plain words', function (): void {
    pbsForm(['built_by_name' => str_repeat('ấ', 61)])->call('save')->assertHasErrors('form.built_by_name')
        ->assertSee(__('admin.gs.err_long', ['max' => 60]))->assertDispatched('branding-first-error');

    expect(pbsRow())->toBeNull();
});

it('gives the plain tampered message for a value no browser sends, and stores nothing', function (string $field, mixed $value): void {
    pbsForm([$field => $value])->call('save')->assertHasErrors('form.'.$field)->assertSee(__('admin.gs.err_tampered'));

    expect(pbsRow())->toBeNull()->and(pbsTrail())->toBe([]);
})->with([
    'an unknown colour' => ['color', 'hotdog'],
    'a table colour that is not offered' => ['color', 'violet'],
    'css for a colour' => ['color', 'bao-son;}</style>'],
    'a list for a colour' => ['color', ['bao-son']],
    'a number for a colour' => ['color', 7],
    'another word for the switch' => ['built_by_show', 'yes'],
    'a list for the switch' => ['built_by_show', ['1']],
    'a list for the name' => ['built_by_name', ['x']],
]);

it('keeps the locked colour in force and ignores a field it does not know', function (): void {
    expect(fn () => pbsForm()->set('inForce', 'navy'))->toThrow(CannotUpdateLockedPropertyException::class);
    pbsForm()->set('form.name', 'Khác')->set('form.color', 'plum')->call('save')->assertHasNoErrors();

    expect(pbsRow())->toBe(['color' => 'plum']);
});

it('never lets a colour outside the table into storage, and prints the default for one found there', function (): void {
    app(PlatformBrandSettings::class)->save(['color' => 'hotdog', 'built_by_show' => 'x']);
    expect(pbsRow())->toBeNull();

    app(PlatformSettings::class)->put(PlatformBrand::GROUP, PlatformBrand::KEY, ['color' => 'hotdog']);
    $this->actingAs(pbsStaff())->get(pbsUrl())->assertOk()
        ->assertSee('--color-primary:'.AdminBrandColor::table()['bao-son']['solid'].';', false);
    pbsForm()->assertSet('form.color', 'bao-son')->call('save');
    expect(pbsRow())->toBe(['color' => 'hotdog']);
});

it('puts the values in force back with «Bỏ thay đổi»', function (): void {
    pbsForm(['color' => 'plum', 'built_by_name' => 'Bỏ dở'])->call('resetChanges')
        ->assertSet('form.color', 'bao-son')->assertSet('form.built_by_name', 'Đội Máy Chủ');

    expect(pbsRow())->toBeNull();
});

it('prints the saved colour on every page of the admin, signing in and signing up', function (): void {
    pbsStored(['color' => 'graphite']);
    config(['signup.enabled' => true, 'signup.store' => null]);
    $token = '--color-primary:'.AdminBrandColor::table()['graphite']['solid'].';';

    $this->get(route('platform.login'))->assertOk()->assertSee($token, false);
    $this->get('http://a.test/admin/login')->assertOk()->assertSee($token, false);
    $this->get('https://signup.test/dang-ky')->assertOk()->assertSee($token, false);
    $this->actingAs(pbsStaff())->get(pbsUrl('/tenants'))->assertOk()->assertSee($token, false);
    $this->actingAs(pbsOwner())->get('http://a.test/admin')->assertOk()->assertSee($token, false);
});

it('says on every page left without a reload when its colour block was made', function (): void {
    $this->freezeTime();
    $block = '<style data-brand-at="'.now()->getTimestampMs().'">:root{--color-primary-base:#2050a0;';

    $this->get(route('platform.login'))->assertOk()->assertSee($block, false);
    $this->get('http://a.test/admin/login')->assertOk()->assertSee($block, false);
    $this->actingAs(pbsStaff())->get(pbsUrl())->assertOk()->assertSee($block, false);
    $this->actingAs(pbsOwner())->get('http://a.test/admin')->assertOk()->assertSee($block, false);
});

it('draws the maintenance and database-fault pages in the last known colour, asking the database nothing', function (string $fault): void {
    config(['app.debug' => false]);
    Exceptions::fake();
    pbsStored(['color' => 'graphite']);
    warmPlatformBrand();
    $this->travel(PlatformBrand::FRESH + 60)->seconds();
    Route::middleware(['web', SetCurrentSite::class])->get('admin/_fault/'.$fault, fn () => $fault === 'down' ? abort(503)
        : throw new QueryException('pgsql', 'select 1', [], new PDOException('SQLSTATE[08006] could not connect to server')));
    $reads = 0;
    DB::listen(function (QueryExecuted $q) use (&$reads): void {
        $reads += (int) (str_contains($q->sql, 'platform_settings') && in_array(PlatformBrand::GROUP, $q->bindings, true));
    });

    $this->get('http://a.test/admin/_fault/'.$fault)->assertStatus($fault === 'down' ? 503 : 500)
        ->assertSee('--color-primary:'.AdminBrandColor::table()['graphite']['solid'].';', false);
    expect($reads)->toBe(0);
})->with(['down', 'database']);

it('writes the footer line on, off and renamed', function (): void {
    $staff = pbsStaff();
    $footer = function () use ($staff): string {
        app()->forgetInstance(PlatformBrand::class);

        return pbsFooter((string) $this->actingAs($staff)->get(pbsUrl('/tenants'))->assertOk()->getContent());
    };

    expect($footer())->toContain('Phát triển bởi', 'Đội Máy Chủ');
    pbsStored(['built_by_name' => 'Xưởng <Web>']);
    expect($footer())->toContain('Xưởng <Web>')->not->toContain('Đội Máy Chủ');
    expect((string) $this->actingAs($staff)->get(pbsUrl('/tenants'))->getContent())->toContain('href="https://example.test/doi"', e('Xưởng <Web>'));
    pbsStored(['built_by_show' => '0']);
    expect($footer())->not->toContain('Phát triển bởi')->not->toContain('Xưởng');

    config(['admin.brand.built_by.show' => false]);
    pbsStored(['built_by_show' => '1']);
    expect($footer())->toContain('Phát triển bởi', 'Xưởng <Web>');
});

it('reads the row at most once for a page, and not at all once it is shared', function (): void {
    $staff = pbsStaff();
    $reads = 0;
    DB::listen(function (QueryExecuted $q) use (&$reads): void {
        $reads += (int) (str_contains($q->sql, 'platform_settings') && in_array(PlatformBrand::GROUP, $q->bindings, true));
    });
    $load = function () use ($staff): void {
        app()->forgetInstance(PlatformBrand::class);
        $this->actingAs($staff)->get(pbsUrl('/tenants'))->assertOk();
    };
    $load();
    expect($reads)->toBe(1);
    $load();
    expect($reads)->toBe(1);
});

it('names the change in the console\'s log', function (): void {
    pbsForm(['color' => 'cyan'])->call('save');

    $this->actingAs(pbsStaff())->get(pbsUrl('/audit'))->assertOk()->assertSee(__('admin.audit.act.platform.brand.look_changed'));
});

it('is the section after «Thông tin» in the console\'s settings', function (): void {
    $html = (string) $this->actingAs(pbsStaff())->get(pbsUrl())->assertOk()->getContent();

    expect(strpos($html, 'href="'.route('platform.settings.general').'"'))->toBeLessThan((int) strpos($html, 'href="'.route('platform.settings.branding').'"'))
        ->and(strpos($html, 'href="'.route('platform.settings.branding').'"'))->toBeLessThan((int) strpos($html, 'href="'.route('platform.settings.email').'"'));
});

it('speaks the four languages', function (string $locale): void {
    app()->setLocale($locale);
    $page = pbsForm()->assertSee(__('admin.whitelabel.g.console'))->assertSee(__('admin.whitelabel.f.color'))
        ->assertSee(__('admin.whitelabel.f.built_by_show'))->assertSee(__('admin.whitelabel.f.built_by_name'));
    foreach (array_keys(AdminBrandColor::table()) as $key) {
        expect(__('admin.whitelabel.color.'.$key))->not->toBe('admin.whitelabel.color.'.$key);
    }
    foreach (['admin.system_branding', 'admin.set.sd.branding', 'admin.set.desc.branding', 'admin.audit.act.platform.brand.look_changed'] as $key) {
        expect(__($key))->not->toBe($key);
    }
    $page->assertOk();
})->with(['vi', 'en', 'ja', 'zh']);

it('answers only a super_admin, on the page and in every action', function (?string $role): void {
    $user = $role === null ? pbsOwner() : pbsStaff($role);
    $this->actingAs($user)->get(pbsUrl())->assertForbidden();
    Livewire::actingAs($user)->test(Branding::class)->assertForbidden();

    foreach (['save' => [], 'resetChanges' => [], 'toggleBuiltBy' => [], 'updated' => ['form.color']] as $method => $arguments) {
        $screen = pbsForm(['color' => 'plum'], pbsStaff())->instance();
        $this->actingAs($user);
        app(PlatformAccess::class)->forgetMemo();
        expect(fn () => $screen->{$method}(...$arguments))->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(403));
    }

    expect(pbsRow())->toBeNull();
})->with(['support' => ['support'], 'billing' => ['billing'], 'a website owner' => [null]]);

it('is not there under a website\'s host, and asks a guest to sign in', function (): void {
    $this->get(pbsUrl())->assertRedirect(route('platform.login'));
    $this->actingAs(pbsStaff())->get('http://a.test/settings/branding')->assertNotFound();
});
