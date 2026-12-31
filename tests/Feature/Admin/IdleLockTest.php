<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Admin\Support\IdleLock;
use App\Modules\Admin\Support\ScreenLock;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SupportAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Tự khóa màn hình quản trị khi không dùng» on a website's «Bảo mật & Nâng cao»: who chooses it, what is kept, and
 * what a page tells the browser. The counting itself: tests/js/admin-screen-idle.test.mjs; the lock: ScreenLockTest.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    $this->withCookie(config('session.cookie'), Str::random(40))->withCredentials();
});

afterEach(function (): void {
    forgetMonitoringKeys('screen_lock');
    forgetMonitoringKeys('signed_in_device');
});

const ILK_EXEMPT = 'Thành viên chưa đặt mật khẩu và chưa bật ứng dụng xác thực thì không bị khóa.';

function ilkMember(string $role = 'owner', int $site = 1): User
{
    return blockLibraryUser($site, $role);
}

function ilkStore(mixed $value, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => app(SettingsRepository::class)->put(IdleLock::GROUP, IdleLock::KEY, $value));
    app()->forgetScopedInstances();
}

/** From here on the cache answers as the server's does: a number comes back as a string. */
function ilkStringCache(): void
{
    app()->instance('cache.store', new Repository(new class extends ArrayStore
    {
        public function get($key): mixed
        {
            $value = parent::get($key);

            return is_int($value) || is_float($value) ? (string) $value : $value;
        }
    }));
    app()->forgetScopedInstances();
}

function ilkRow(int $site = 1): ?array
{
    return app(Tenancy::class)->enter($site, fn (): ?array => app(SettingsRepository::class)->get(IdleLock::GROUP, IdleLock::KEY));
}

function ilkPage(User $user, Closure $work): void
{
    app(Tenancy::class)->enter(1, fn () => $work(Livewire::actingAs($user)->test(AdvancedSettings::class)));
}

/** A password kept as '' (the model would hash it) is none; with $app the authenticator app is on. */
function ilkWithoutPassword(User $user, bool $app): User
{
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update(['password' => '', 'two_factor_confirmed_at' => $app ? now() : null]);

    return $user->fresh() ?? $user; // without the roles read for another website
}

/** @return list<array{minutes: int, was: int}> */
function ilkAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'settings.idle_lock.changed')->orderBy('id')
        ->pluck('meta')->map(fn (string $meta): array => array_intersect_key(json_decode($meta, true), ['minutes' => 1, 'was' => 1]))->all();
}

/** The minutes the page's <body> tells the browser; null where it says nothing. */
function ilkTold(string $html): ?int
{
    return preg_match('/<body[^>]* data-idle-lock="(\d+):\d{13}"/', $html, $found) === 1 ? (int) $found[1] : null;
}

it('is off until the owner chooses, saves with the save bar and records the old and the new minutes', function (): void {
    $owner = ilkMember();

    ilkPage($owner, function (Testable $page): void {
        $page->assertSet('idle', '0')->assertSeeInOrder(['Tự khóa màn hình quản trị khi không dùng', 'Tắt', 'Sau 15 phút', 'Sau 30 phút', 'Sau 60 phút', 'Bắt buộc thành viên bật xác thực 2 lớp'])
            ->assertSee('Mở lại bằng mật khẩu, chữ đang soạn không mất. Áp cho mọi thành viên.')
            ->assertSeeHtml('<label for="adv-idle-min">')->assertSeeHtml('id="adv-idle" data-adv-idle data-idle-lock="0:')
            ->set('idle', '30')->assertViewHas('changes', 1);
        expect(app(SettingsRepository::class)->get(IdleLock::GROUP, IdleLock::KEY))->toBeNull();
        $page->call('resetChanges')->assertSet('idle', '0')->assertViewHas('changes', 0)
            ->set('idle', '30')->call('save')->assertReturned(true)->assertViewHas('changes', 0)->assertSeeHtml('data-idle-lock="30:');
    });
    expect(ilkRow())->toBe(['minutes' => 30])->and(ilkRow(2))->toBeNull();

    ilkPage($owner, fn (Testable $page) => $page->assertSet('idle', '30')->set('idle', '15')->set('idle', '30')->call('save')->assertReturned(true));
    ilkPage($owner, fn (Testable $page) => $page->set('idle', '0')->call('save')->assertReturned(true));
    expect(ilkRow())->toBe(['minutes' => 0])
        ->and(ilkAudit())->toEqual([['minutes' => 30, 'was' => 0], ['minutes' => 0, 'was' => 30]]);
});

it('takes no value the select does not offer', function (mixed $value): void {
    ilkPage(ilkMember(), function (Testable $page) use ($value): void {
        $page->set('idle', $value)->assertStatus(422);
    });
    expect(ilkRow())->toBeNull();
})->with([['16'], ['-1'], ['45'], ['015'], ['15 '], [''], [15], [15.0], [true], [null], [['15']]]);

it('keeps only the four times, and reads anything else as off', function (): void {
    $owner = ilkMember();
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        foreach ([-1, 1, 45, 61] as $minutes) {
            expect(fn () => app(IdleLock::class)->set($owner, $minutes))->toThrow(InvalidArgumentException::class);
        }
    });
    expect(ilkRow())->toBeNull();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        expect(app(IdleLock::class)->set($owner, 0))->toBeFalse()->and(app(IdleLock::class)->set($owner, 15))->toBeTrue()
            ->and(app(IdleLock::class)->set($owner, 15))->toBeFalse();
    });
    expect(ilkRow())->toBe(['minutes' => 15])->and(ilkAudit())->toEqual([['minutes' => 15, 'was' => 0]]);

    foreach (['15', 15.5, true, [15], -15, 45, null] as $minutes) {
        expect(IdleLock::minutesIn(['minutes' => $minutes]))->toBe(0);
    }
    expect(IdleLock::minutesIn(null))->toBe(0)->and(IdleLock::minutesIn([15]))->toBe(0)->and(IdleLock::minutesIn(['minutes' => 15]))->toBe(15);
});

it('is read by every other member who may open the page and changed by none of them', function (): void {
    $admin = ilkMember('admin');
    ilkPage($admin, function (Testable $page): void {
        expect($page->html())->toMatch('/<select id="adv-idle-min"[^>]*\sdisabled/');
        $page->assertSee('việc tự khóa màn hình khi không dùng');
    });
    ilkPage($admin, fn (Testable $page) => $page->set('idle', '15')->assertForbidden());
    ilkPage($admin, fn (Testable $page) => $page->call('save')->assertForbidden());
    ilkPage($admin, fn (Testable $page) => expect(fn () => $page->set('idleExempt', true))->toThrow(CannotUpdateLockedPropertyException::class));
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs(ilkMember('editor'))->test(AdvancedSettings::class)->assertForbidden();
        expect(fn () => app(IdleLock::class)->set($admin, 15))->toThrow(AuthorizationException::class);
    });
    expect(ilkRow())->toBeNull()->and(ilkAudit())->toBe([]);
});

it('is shown and not changed inside a support session, whose pages never lock by themselves', function (): void {
    $owner = ilkMember();
    ilkStore(['minutes' => 15]);
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $support = ['support_session' => [
        'staff_id' => $staff->getKey(), 'staff_label' => 'Hỗ trợ', 'member_id' => $owner->getKey(), 'reason' => 'Kiểm tra',
        'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp(), 'session_ulid' => null,
    ]];

    $html = (string) $this->actingAs($owner)->withSession($support)->get('http://a.test/admin/settings/advanced')->assertOk()
        ->assertSeeHtml('data-adv-idle-locked')->getContent();
    expect(ilkTold($html))->toBe(0)->and($html)->toMatch('/<select id="adv-idle-min"[^>]*\sdisabled/')->toContain('data-adv-idle data-idle-lock="0:');

    expect(preg_match('/wire:snapshot="([^"]*advanced-settings[^"]*)"/', $html, $found))->toBe(1);
    $refused = $this->withSession($support)->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => html_entity_decode($found[1]), 'updates' => ['idle' => '60'], 'calls' => [['method' => 'save', 'params' => [], 'metadata' => []]],
    ]]])->assertForbidden();
    expect($refused->exception?->getMessage())->toBe(__('admin.support.locked'))
        ->and(ilkRow())->toBe(['minutes' => 15])->and(ilkAudit())->toBe([]);
});

it('refuses the choice itself inside a support session', function (): void {
    $owner = ilkMember();
    $session = app('session')->driver();
    $session->flush();
    request()->setLaravelSession($session);
    auth()->login($owner);
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    app(SupportSession::class)->start($staff, $owner, 1, 'Kiểm tra', now()->addMinutes(30), null);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        expect(fn () => app(IdleLock::class)->set($owner, 15))->toThrow(AuthorizationException::class);
    });
    $session->flush();
    expect(ilkRow())->toBeNull();
});

it('tells each page the minutes of its own website, and none to a member who could not open the box', function (): void {
    $owner = ilkMember();
    app(Tenancy::class)->enter(2, fn () => grantRole($owner, 'editor', ['entries.view']));
    ilkStore(['minutes' => 15]);
    ilkStore(['minutes' => 60], 2);
    $told = function (User $user, string $host = 'a.test'): ?int {
        $this->flushSession();
        app('auth')->forgetGuards();

        return ilkTold((string) $this->actingAs($user)->get('http://'.$host.'/admin/account')->assertOk()->getContent());
    };
    expect($told($owner))->toBe(15)->and($told($owner, 'b.test'))->toBe(60)->and($told($owner))->toBe(15);

    $member = ilkMember('editor');
    expect($told(ilkWithoutPassword($member, app: false)))->toBe(0)->and($told(ilkWithoutPassword($member, app: true)))->toBe(15);

    $this->flushSession();
    app('auth')->forgetGuards();
    expect((string) $this->get('http://a.test/admin/login')->assertOk()->getContent())->not->toContain('data-idle-lock');
});

it('says nothing on the page of a locked session, which stays locked when the time is turned off', function (): void {
    $owner = ilkMember();
    ilkStore(['minutes' => 15]);
    $this->actingAs($owner)->post('http://a.test/admin/session/lock')->assertNoContent();
    $page = $this->get('http://a.test/admin')->assertStatus(423);
    expect((string) $page->getContent())->not->toContain('data-idle-lock');

    ilkStore(['minutes' => 0]);
    $this->get('http://a.test/admin')->assertStatus(423);
    expect(app(ScreenLock::class)->locked($owner, session()->getId()))->toBeTrue();
});

it('says who is not locked only while a member of this website has neither a password nor the app', function (): void {
    $owner = ilkMember();
    ilkWithoutPassword(ilkMember('editor', 2), app: false);
    ilkWithoutPassword(User::factory()->create(), app: false); // no role anywhere
    $member = ilkWithoutPassword(ilkMember('editor'), app: true);
    $hint = 'Mở lại bằng mật khẩu, chữ đang soạn không mất. Áp cho mọi thành viên.';
    ilkPage($owner, fn (Testable $page) => $page->assertSeeHtml($hint.'</p>')->assertDontSee(ILK_EXEMPT));

    ilkWithoutPassword($member, app: false);
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked += (int) str_contains($query->sql, '"two_factor_confirmed_at" is null');
    });
    ilkPage($owner, function (Testable $page) use ($hint, &$asked): void {
        $page->assertSeeHtml($hint.' '.ILK_EXEMPT.'</p>')->set('idle', '15')->assertSee(ILK_EXEMPT);
        expect($asked)->toBe(1); // when the page opens, not at each step
    });
    ilkPage(ilkMember('admin'), fn (Testable $page) => $page->assertSeeHtml($hint.'</p>')->assertDontSee(ILK_EXEMPT));
    expect($asked)->toBe(1);
});

it('leaves the choice as another tab saved it when only another part is saved', function (): void {
    ilkPage(ilkMember(), function (Testable $page): void {
        app(SettingsRepository::class)->put(IdleLock::GROUP, IdleLock::KEY, ['minutes' => 60]);
        $page->call('toggleSupport')->call('save')->assertReturned(true)->assertSet('idle', '60');
        expect(app(SupportAccess::class)->allowed())->toBeFalse();
    });
    expect(ilkRow())->toBe(['minutes' => 60])->and(ilkAudit())->toBe([]);
});

it('costs a page no query of its own, and drops the kept answer with a write', function (): void {
    ilkStringCache();
    $owner = ilkMember();
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked += (int) in_array(IdleLock::KEY, $query->bindings, true);
    });
    $open = fn (): ?int => ilkTold((string) $this->actingAs($owner)->get('http://a.test/admin')->assertOk()->getContent());
    expect($open())->toBe(0)->and($asked)->toBe(1); // read with the address limit
    expect($open())->toBe(0)->and($asked)->toBe(1);

    ilkStore(['minutes' => 30]);
    $asked = 0;
    expect($open())->toBe(30)->and($asked)->toBe(1);
    expect($open())->toBe(30)->and($asked)->toBe(1);
});

it('answers the value just written to the request that wrote it, and keeps none that was not saved', function (): void {
    $owner = ilkMember();
    $minutes = fn (): int => app(Tenancy::class)->enter(1, fn (): int => app(IdleLock::class)->minutes());
    $write = function (?Throwable $fails = null) use ($owner): void {
        app()->forgetScopedInstances();
        app(Tenancy::class)->enter(1, function () use ($owner, $fails): void {
            expect(app(IdleLock::class)->minutes())->toBe(0);
            app(IdleLock::class)->set($owner, 60);
            cache()->forget('admin-ip-limit:v1:1');
            app(AdminAddressLimit::class)->addresses(); // reads the same settings, and hands this one over
            expect(app(IdleLock::class)->minutes())->toBe(60);
            if ($fails !== null) {
                throw $fails;
            }
        });
    };

    expect(fn () => $write(new RuntimeException('not saved')))->toThrow(RuntimeException::class, 'not saved');
    app()->forgetScopedInstances(); // the next request
    expect($minutes())->toBe(0);

    $write();
    app()->forgetScopedInstances();
    expect($minutes())->toBe(60);
});

it('asks the database when the cache is down or holds something else', function (): void {
    ilkStore(['minutes' => 15]);
    $down = Mockery::mock(Cache::class);
    $down->shouldReceive('get')->andThrow(new RuntimeException('down'));
    $down->shouldReceive('put')->andThrow(new RuntimeException('down'));
    app(Tenancy::class)->enter(1, function () use ($down): void {
        $lock = new IdleLock(app(SettingsRepository::class), app(CurrentSite::class), app(SupportSession::class), $down);
        expect($lock->minutes())->toBe(15);
        foreach (['30', 30, true, ['minutes' => '30'], ['minutes' => 45], ['on' => true]] as $held) {
            cache()->put('admin-idle-lock:v1:1', $held, 60);
            expect(app(IdleLock::class)->minutes())->toBe(15);
        }
    });
});

it('has its words in the four languages', function (string $locale): void {
    foreach (['title', 'off', 'after', 'hint', 'exempt'] as $key) {
        expect(__('admin.adv.idle.'.$key, [], $locale))->not->toBe('admin.adv.idle.'.$key);
    }
    expect(__('admin.adv.idle.after', ['n' => 15], $locale))->toContain('15')
        ->and(__('admin.audit.act.settings.idle_lock.changed', [], $locale))->not->toContain('admin.audit');
})->with(['vi', 'en', 'ja', 'zh']);
