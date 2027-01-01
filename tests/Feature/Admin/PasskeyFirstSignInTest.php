<?php

use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Notifications\VerifyEmailLinkNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\PasskeyFirstSwitch;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PasskeySignInResult;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyCheck;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;

/*
 * Signing in with a passkey instead of the password and the second step: only where its switch is on,
 * only when the device checked who is using it, and through every gate the password form has. The
 * authenticator is a real key (SoftPasskey); the server checks it with the WebAuthn library.
 */

const PF_SITE = 'a.test';
const PF_CONSOLE = 'website.baoson.net';

/** What the website's sign-in page reads on a warm visit: 7 before this way of signing in existed, and its switch. */
const PF_LOGIN_QUERIES = 8;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs restart identity cascade');
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config([
        'services.turnstile.site_key' => '',
        'services.turnstile.secret_key' => '',
        'tenancy.base_domains' => ['baoson.net'],
        'tenancy.primary_base' => 'baoson.net',
        'tenancy.platform_host' => PF_CONSOLE,
    ]);
    RateLimiter::clear(pfIpKey());
    Notification::fake();
    Http::fake();
});

function pfIpKey(): string
{
    return 'admin-login-ip:'.sha1('127.0.0.1');
}

function pfEmailKey(string $email): string
{
    return 'admin-login:'.sha1(mb_strtolower($email).'|127.0.0.1');
}

/** Runs $work as a request to $host's sign-in page, inside the website it serves. */
function pfOn(string $host, Closure $work): mixed
{
    URL::forceRootUrl('https://'.$host);
    app()->instance('request', Request::create('https://'.$host.'/admin/login'));

    return match ($host) {
        PF_CONSOLE => $work(),
        'b.test' => app(Tenancy::class)->enter(2, $work),
        default => app(Tenancy::class)->enter(1, $work),
    };
}

function pfSwitchOn(string $host = PF_SITE): void
{
    pfOn($host, fn () => $host === PF_CONSOLE
        ? app(PlatformSettings::class)->put('security', 'passkey_first', ['enabled' => true])
        : app(SettingsRepository::class)->put('admin_access', 'passkey_first', ['enabled' => true]));
}

/** A passkey of $user for $host, added through the account side. */
function pfKey(User $user, string $host = PF_SITE, bool $synced = false): SoftPasskey
{
    return pfOn($host, function () use ($user, $host, $synced): SoftPasskey {
        $key = new SoftPasskey($host, backupEligible: $synced);
        $options = app(AccountPasskeys::class)->options($user, 'password');
        expect(app(AccountPasskeys::class)->add($user, $key->create((string) $options), 'Điện thoại'))->toBeInstanceOf(Passkey::class);
        Auth::logout();

        return $key;
    });
}

function pfStaff(string $role = 'super_admin'): User
{
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $staff;
}

/** What the browser got from the last call. */
function pfReturned(Testable $page): array
{
    return $page->effects['returns'][0];
}

/** The options the sign-in page hands out on the current host. */
function pfOptions(?string $email = null): string
{
    $answer = pfReturned(Livewire::test(Login::class)->call('passkeyFirstOptions', $email));
    expect($answer['result'])->toBe('ready');

    return $answer['options'];
}

function pfVerify(string $response, string $token = ''): Testable
{
    return Livewire::test(Login::class)->set('turnstileToken', $token)->call('passkeyFirstVerify', $response);
}

/** One whole try with $key; the result the browser got. */
function pfTry(SoftPasskey $key, ?string $email = null, string $host = PF_SITE): string
{
    return pfOn($host, fn (): string => pfReturned(pfVerify($key->get(pfOptions($email))))['result']);
}

/** @return list<array{action: string, label: string|null, meta: array<string, mixed>}> */
function pfAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'auth.%')
        ->whereNotIn('action', ['auth.passkey.added'])->orderBy('id')->get()
        ->map(fn (object $row): array => ['action' => $row->action, 'label' => $row->actor_label, 'meta' => json_decode($row->meta, true)])->all();
}

function pfActions(): array
{
    return array_column(pfAudit(), 'action');
}

// ── the switch ────────────────────────────────────────────────────────────────────────

it('refuses both calls while the switch is off, and looks at no passkey', function (string $host): void {
    $user = $host === PF_CONSOLE ? pfStaff() : User::factory()->create();
    $key = pfKey($user, $host);

    pfOn($host, function () use ($host, $key, $user): void {
        Livewire::test(Login::class)->call('passkeyFirstOptions', $user->email)->assertReturned(['result' => 'switched_off']);
        // options made while it was on are worth nothing once it is off
        $options = app(PasskeyService::class)->primaryOptions($host);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        pfVerify($key->get($options))->assertReturned(['result' => 'switched_off'])->assertNoRedirect();
        expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'user_passkeys')))->toBe([]);
    });

    $this->assertGuest();
    expect(pfActions())->toBe([]);
})->with([PF_SITE, PF_CONSOLE]);

it('is off unless a true is stored, and each plane reads its own switch', function (): void {
    $on = fn (string $host): bool => pfOn($host, fn (): bool => app(PasskeyFirstSwitch::class)->on());
    expect($on(PF_SITE))->toBeFalse()->and($on(PF_CONSOLE))->toBeFalse();

    foreach ([['enabled' => 1], ['enabled' => 'true'], []] as $stored) {
        pfOn(PF_SITE, fn () => app(SettingsRepository::class)->put('admin_access', 'passkey_first', $stored));
        app(PlatformSettings::class)->put('security', 'passkey_first', $stored);
        expect($on(PF_SITE))->toBeFalse()->and($on(PF_CONSOLE))->toBeFalse();
    }

    app(PlatformSettings::class)->put('security', 'passkey_first', []);
    pfSwitchOn(PF_SITE);
    expect($on(PF_SITE))->toBeTrue()->and($on('b.test'))->toBeFalse()->and($on(PF_CONSOLE))->toBeFalse();

    pfSwitchOn(PF_CONSOLE);
    expect($on(PF_CONSOLE))->toBeTrue()->and($on('b.test'))->toBeFalse();
    // a host that is neither the console nor a website
    app()->instance('request', Request::create('https://nowhere.test/admin/login'));
    expect(app(PasskeyFirstSwitch::class)->on())->toBeFalse();
});

it('lets only the website’s owner turn its switch, on record once per change', function (): void {
    [$owner, $admin] = pfOn(PF_SITE, function (): array {
        [$owner, $admin] = User::factory()->count(2)->create()->all();
        grantRole($owner, 'owner', []);
        grantRole($admin, 'admin', []);

        return [$owner, $admin];
    });
    $set = fn (User $actor, bool $on): bool => pfOn(PF_SITE, fn (): bool => app(PasskeyFirstSwitch::class)->setWebsite($actor, $on));

    expect(fn () => $set($admin, true))->toThrow(AuthorizationException::class)
        ->and(fn () => $set(User::factory()->create(), true))->toThrow(AuthorizationException::class)
        ->and(pfOn(PF_SITE, fn (): bool => app(PasskeyFirstSwitch::class)->onWebsite()))->toBeFalse()
        ->and($set($owner, false))->toBeFalse()
        ->and($set($owner, true))->toBeTrue()
        ->and($set($owner, true))->toBeFalse()
        ->and(pfOn(PF_SITE, fn (): bool => app(PasskeyFirstSwitch::class)->onWebsite()))->toBeTrue()
        ->and(pfOn('b.test', fn (): bool => app(PasskeyFirstSwitch::class)->onWebsite()))->toBeFalse();

    // platform staff signed in as the owner for support may not
    $staff = pfStaff();
    pfOn(PF_SITE, function () use ($owner, $staff): void {
        request()->setLaravelSession(session()->driver());
        Auth::login($owner);
        app(SupportSession::class)->start($staff, $owner, 1, 'Kiểm tra', now()->addHour());
        expect(fn () => app(PasskeyFirstSwitch::class)->setWebsite($owner, false))->toThrow(AuthorizationException::class, __('admin.support.locked'));
        expect(app(PasskeyFirstSwitch::class)->onWebsite())->toBeTrue();
    });

    $rows = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'settings.passkey_first.changed')->get();
    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]->actor_id)->toBe($owner->id)
        ->and((int) $rows[0]->site_id)->toBe(1)
        ->and(json_decode($rows[0]->meta, true))->toEqual(['enabled' => true, 'was' => false]);
});

it('lets only a super admin of the platform turn the console’s switch, on record once per change', function (): void {
    $super = pfStaff();
    $support = pfStaff('support');
    $set = fn (User $actor, bool $on): bool => pfOn(PF_CONSOLE, fn (): bool => app(PasskeyFirstSwitch::class)->setConsole($actor, $on));

    expect(fn () => $set($support, true))->toThrow(AuthorizationException::class)
        ->and(app(PasskeyFirstSwitch::class)->onConsole())->toBeFalse()
        ->and($set($super, true))->toBeTrue()
        ->and($set($super, true))->toBeFalse()
        ->and(app(PasskeyFirstSwitch::class)->onConsole())->toBeTrue()
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'platform.security.passkey_first')->count())->toBe(1);
});

// ── the page ──────────────────────────────────────────────────────────────────────────

it('changes nothing on the sign-in page while the switch is off: the same parts, and one query to read the switch', function (): void {
    $read = function (): array {
        $queries = 0;
        $bindings = [];
        DB::listen(function (QueryExecuted $query) use (&$queries, &$bindings): void {
            $queries++;
            $bindings = [...$bindings, ...$query->bindings];
        });
        $html = (string) $this->get('https://'.PF_SITE.'/admin/login')->assertOk()->getContent();

        return [$html, $queries, $bindings];
    };
    $read(); // warm: the website and its look are cached from here on
    [$html, $queries, $bindings] = $read();

    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $found);
    $snapshots = array_map(fn (string $json): array => json_decode(html_entity_decode($json), true), $found[1]);
    $login = collect($snapshots)->first(fn (array $snapshot): bool => $snapshot['memo']['name'] === 'admin.login');

    expect(array_keys($login['data']))->toEqualCanonicalizing(['email', 'status', 'password', 'turnstileToken', 'botCheck'])
        ->and($html)->not->toMatch('/pk\.|asskey|webauthn|auth-note/')
        ->and(array_count_values(array_filter($bindings, is_string(...)))['passkey_first'])->toBe(1)
        ->and($queries)->toBe(PF_LOGIN_QUERIES);
});

// ── signing in ────────────────────────────────────────────────────────────────────────

it('signs a member in on a website with a passkey alone', function (bool $typed): void {
    pfSwitchOn();
    $user = User::factory()->create(['email' => 'Someone.'.fake()->unique()->numerify('######').'@Example.test']);
    $key = pfKey($user, synced: true); // a synced passkey is fine for anyone but platform staff
    $email = $typed ? ' '.mb_strtoupper($user->email).' ' : null;
    // a step begun earlier with Google has no part in this one, and is over
    pfOn(PF_SITE, fn () => session()->put('2fa', ['user_id' => User::factory()->create()->id, 'via' => 'google']));
    RateLimiter::hit(SecondFactorGuesses::key($user), 600);

    pfOn(PF_SITE, function () use ($email, $key): void {
        $answer = $key->get(pfOptions($email));
        $before = session()->getId();
        pfVerify($answer)->assertReturned(['result' => 'signed_in'])->assertRedirect(route('admin.dashboard'))
            ->assertCookieMissing(Auth::guard()->getRecallerName());
        expect(session()->getId())->not->toBe($before);
    });

    $passkey = Passkey::query()->where('user_id', $user->id)->sole();
    expect(Auth::id())->toBe($user->id)
        ->and(session()->has('2fa'))->toBeFalse()
        ->and(session()->has(AccountPasskeys::FRESH_GRANT))->toBeFalse()
        ->and($passkey->last_used_at)->not->toBeNull()
        ->and($passkey->credential['counter'])->toBe(1)
        // the count of wrong codes at step two is not this way's to clear
        ->and(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(1)
        ->and(pfAudit())->toBe([['action' => 'auth.login.succeeded', 'label' => $user->email, 'meta' => ['factor' => 'passkey_primary']]]);
})->with(['no email typed' => false, 'email typed first' => true]);

it('signs platform staff in on the console with a passkey that cannot be copied', function (string $role): void {
    pfSwitchOn(PF_CONSOLE);
    $staff = pfStaff($role);

    expect(pfTry(pfKey($staff, PF_CONSOLE), host: PF_CONSOLE))->toBe('signed_in')
        ->and(Auth::id())->toBe($staff->id)
        ->and(pfAudit())->toBe([['action' => 'auth.login.succeeded', 'label' => $staff->email, 'meta' => ['factor' => 'passkey_primary']]]);
})->with(['super_admin', 'support']);

it('goes back to the page that asked to sign in', function (): void {
    pfSwitchOn();
    $key = pfKey(User::factory()->create());

    pfOn(PF_SITE, function () use ($key): void {
        session()->put('url.intended', 'https://a.test/admin/entries');
        pfVerify($key->get(pfOptions()))->assertRedirect('https://a.test/admin/entries');
    });
});

it('leaves who may enter a website to the check every signed-in member meets', function (): void {
    pfSwitchOn();
    $member = User::factory()->create();
    pfOn('b.test', fn () => grantRole($member, 'owner', []));

    // as after a password: signed in, and refused by the website they are no member of
    expect(pfTry(pfKey($member)))->toBe('signed_in');
    $this->get('https://'.PF_SITE.'/admin')->assertForbidden();
});

it('refuses both calls while somebody is signed in, counts nothing and leaves them signed in', function (): void {
    pfSwitchOn();
    [$here, $other] = User::factory()->count(2)->create()->all();
    $key = pfKey($other);

    pfOn(PF_SITE, function () use ($here, $key, $other): void {
        $answer = $key->get(pfOptions($other->email));
        Auth::login($here);
        pfVerify($answer)->assertReturned(['result' => 'refused'])->assertNoRedirect();
        Livewire::test(Login::class)->call('passkeyFirstOptions', $other->email)->assertReturned(['result' => 'refused']);
    });

    expect(Auth::id())->toBe($here->id)
        ->and(pfActions())->toBe([])
        ->and(RateLimiter::attempts(pfEmailKey($other->email)))->toBe(0)
        ->and(RateLimiter::attempts(pfIpKey()))->toBe(0);
});

it('lets a used-up ceiling answer before a challenge that ran out', function (): void {
    pfSwitchOn();
    foreach (range(1, 30) as $ignored) {
        RateLimiter::hit(pfIpKey(), 60);
    }

    expect(pfOn(PF_SITE, fn (): string => pfReturned(pfVerify('{}'))['result']))->toBe('too_many_tries');
});

// ── options ───────────────────────────────────────────────────────────────────────────

it('gives every email the same options, with nothing looked up', function (): void {
    pfSwitchOn();
    $holder = User::factory()->create();
    pfKey($holder);

    pfOn(PF_SITE, function () use ($holder): void {
        $shapes = [];
        foreach ([null, '', $holder->email, 'nobody@example.test'] as $email) {
            $sql = [];
            DB::listen(function (QueryExecuted $query) use (&$sql): void {
                $sql[] = $query->sql;
            });
            $options = json_decode(pfOptions($email), true);
            expect($options['userVerification'])->toBe('required')
                ->and($options['rpId'])->toBe(PF_SITE)
                ->and($options['allowCredentials'] ?? [])->toBe([])
                ->and(array_filter($sql, fn (string $one): bool => str_contains($one, '"users"') || str_contains($one, 'user_passkeys')))->toBe([]);
            unset($options['challenge']);
            $shapes[] = $options;
        }
        expect(array_unique($shapes, SORT_REGULAR))->toHaveCount(1);

        Livewire::test(Login::class)->call('passkeyFirstOptions', 'not an email')->assertReturned(['result' => 'refused']);
    });
});

// ── the answer ────────────────────────────────────────────────────────────────────────

it('refuses an answer whose device did not check who is using it', function (): void {
    pfSwitchOn();
    $key = pfKey(User::factory()->create());

    pfOn(PF_SITE, function () use ($key): void {
        pfVerify($key->get(pfOptions(), userVerified: false))->assertReturned(['result' => 'not_user_verified'])->assertNoRedirect();
    });
    $this->assertGuest();
    expect(pfAudit())->toBe([['action' => 'auth.login.failed', 'label' => null, 'meta' => ['reason' => 'passkey_not_user_verified']]]);
});

it('refuses a passkey on any host but the one that made it', function (): void {
    pfSwitchOn();
    pfSwitchOn('b.test');
    $key = pfKey(User::factory()->create());

    // answered on b.test, for b.test: nobody holds this passkey there
    expect(pfOn('b.test', fn (): array => pfReturned(pfVerify($key->get(pfOptions(), 'https://b.test')))))
        ->toBe(['result' => 'removed_key', 'rpId' => 'b.test', 'credentialId' => $key->id()]);
    // a challenge of a.test answered on b.test
    $answer = pfOn(PF_SITE, fn (): string => $key->get(pfOptions()));
    expect(pfOn('b.test', fn (): array => pfReturned(pfVerify($answer))))->toBe(['result' => 'expired']);
    // signed on another origin, or for another host
    pfOn(PF_SITE, function () use ($key): void {
        pfVerify($key->get(pfOptions(), 'https://b.test'))->assertReturned(['result' => 'refused']);
        pfVerify($key->get(pfOptions(), rpId: 'b.test'))->assertReturned(['result' => 'refused']);
    });
    $this->assertGuest();
});

it('takes a challenge once, for five minutes, in the session it was given to', function (): void {
    pfSwitchOn();
    $key = pfKey(User::factory()->create());

    pfOn(PF_SITE, function () use ($key): void {
        // no challenge at all
        pfVerify($key->get(json_encode(['challenge' => 'AAAA', 'rpId' => PF_SITE])))->assertReturned(['result' => 'expired']);

        // taken by a try that failed
        $answer = $key->get(pfOptions());
        pfVerify('{"broken":')->assertReturned(['result' => 'refused']);
        pfVerify($answer)->assertReturned(['result' => 'expired']);

        // replaced by a newer one, whose answer is good
        $older = $key->get(pfOptions());
        $newer = pfOptions();
        pfVerify($older)->assertReturned(['result' => 'refused']);
        pfVerify($key->get($newer))->assertReturned(['result' => 'expired']);
        // counted: the two that were checked
        expect(RateLimiter::attempts(pfIpKey()))->toBe(2);

        // ran out
        $answer = $key->get(pfOptions());
        $this->travel(PasskeyService::TTL + 1)->seconds();
        pfVerify($answer)->assertReturned(['result' => 'expired']);
        $this->travelBack();

        // another session
        $answer = $key->get(pfOptions());
        session()->flush();
        pfVerify($answer)->assertReturned(['result' => 'expired']);
        $this->assertGuest();

        // a second request that read the session before the first one saved it
        $answer = $key->get(pfOptions(), counter: 0);
        $kept = session('passkey.primary');
        pfVerify($answer)->assertReturned(['result' => 'signed_in']);
        Auth::logout();
        session()->put('passkey.primary', $kept);
        pfVerify($answer)->assertReturned(['result' => 'expired']);
    });
    $this->assertGuest();
    // only the answers that were checked are on record: two refused, one right
    expect(array_count_values(pfActions()))->toBe(['auth.login.failed' => 2, 'auth.login.succeeded' => 1]);
});

it('keeps the challenges of step two and of this way apart', function (): void {
    pfSwitchOn();
    $user = User::factory()->create();
    $key = pfKey($user);

    pfOn(PF_SITE, function () use ($key, $user): void {
        stageSecondStep($user);
        $stepTwo = (string) app(PasskeySignIn::class)->options();
        pfVerify($key->get($stepTwo))->assertReturned(['result' => 'expired']);
        // moved to the other place in the session, it still names a member and does not require the check
        session()->put('passkey.primary', session('passkey.assert'));
        pfVerify($key->get($stepTwo))->assertReturned(['result' => 'expired']);
        $this->assertGuest();

        $primary = pfOptions();
        stageSecondStep($user);
        app(PasskeySignIn::class)->options();
        expect(app(PasskeySignIn::class)->attempt($key->get($primary)))->toBe(PasskeySignInResult::Refused);
    });
    $this->assertGuest();
});

it('says when nobody here holds the passkey, and hands back its id', function (?string $email): void {
    pfSwitchOn();
    $gone = User::factory()->create();
    $key = pfKey($gone);
    // the account was deleted, and its passkeys with it
    DB::connection('pgsql_admin')->table('users')->where('id', $gone->id)->delete();

    pfOn(PF_SITE, function () use ($email, $key): void {
        pfVerify($key->get(pfOptions($email)))
            ->assertReturned(['result' => 'removed_key', 'rpId' => PF_SITE, 'credentialId' => $key->id()]);
    });
    $this->assertGuest();
    expect(pfAudit())->toBe([['action' => 'auth.login.failed', 'label' => $email, 'meta' => ['reason' => 'passkey_unknown']]]);
})->with([null, 'someone@example.test']);

it('refuses an answer that names no member, or another one', function (): void {
    pfSwitchOn();
    $other = User::factory()->create();
    $key = pfKey(User::factory()->create());

    pfOn(PF_SITE, function () use ($key, $other): void {
        pfVerify($key->get(pfOptions(), userHandle: ''))->assertReturned(['result' => 'refused']);
        pfVerify($key->get(pfOptions(), userHandle: $other->ulid))->assertReturned(['result' => 'refused']);
    });
    $this->assertGuest();
});

it('refuses another signature, and a sign counter that went backwards', function (): void {
    pfSwitchOn();
    $user = User::factory()->create();
    $key = pfKey($user);

    pfOn(PF_SITE, function () use ($key): void {
        $answer = json_decode($key->get(pfOptions()), true);
        $answer['response']['signature'] = json_decode($key->get(pfOptions()), true)['response']['signature'];
        pfOptions();
        pfVerify(json_encode($answer))->assertReturned(['result' => 'refused']);
        pfVerify($key->get(pfOptions(), counter: 9))->assertReturned(['result' => 'signed_in']);
        Auth::logout();
        pfVerify($key->get(pfOptions(), counter: 4))->assertReturned(['result' => 'refused']);
    });
    $this->assertGuest();
});

it('refuses a passkey of someone other than the email typed, the same whether that email has an account', function (): void {
    pfSwitchOn();
    $holder = User::factory()->create();
    $key = pfKey($holder);
    $other = User::factory()->create();

    expect(pfTry($key, $other->email))->toBe('refused')
        ->and(pfTry($key, 'nobody@example.test'))->toBe('refused')
        ->and(pfAudit())->toBe([
            ['action' => 'auth.login.failed', 'label' => $other->email, 'meta' => ['reason' => 'passkey_other_account', 'user_id' => $holder->id]],
            ['action' => 'auth.login.failed', 'label' => 'nobody@example.test', 'meta' => ['reason' => 'passkey_other_account', 'user_id' => $holder->id]],
        ]);
    $this->assertGuest();
});

// ── the gates of the password form ────────────────────────────────────────────────────

it('signs nobody in on an email not verified yet, and sends a fresh link at most six times an hour', function (): void {
    pfSwitchOn();
    $user = User::factory()->create();
    $key = pfKey($user);
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update(['email_verified_at' => null]);

    foreach (range(1, 7) as $ignored) {
        expect(pfTry($key))->toBe('email_unverified');
    }
    Notification::assertSentToTimes($user, VerifyEmailLinkNotification::class, 6);
    $this->assertGuest();
    expect(array_unique(pfAudit(), SORT_REGULAR))->toBe([['action' => 'auth.login.failed', 'label' => $user->email, 'meta' => ['reason' => 'email_unverified']]]);
});

it('stops at the ceiling per address, with or without an email, and at the one per email', function (): void {
    pfSwitchOn();
    $user = User::factory()->create();
    $key = pfKey($user);

    // five wrong tries on one email: the sixth waits, right or not; another email does not
    foreach (range(1, 5) as $ignored) {
        pfOn(PF_SITE, function () use ($user): void {
            pfOptions($user->email);
            pfVerify('{}')->assertReturned(['result' => 'refused']);
        });
    }
    pfOn(PF_SITE, function () use ($key, $user): void {
        $refused = pfReturned(Livewire::test(Login::class)->call('passkeyFirstOptions', $user->email));
        expect($refused['result'])->toBe('too_many_tries')->and($refused['seconds'])->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
        // options handed out before the ceiling was reached
        $options = app(PasskeyService::class)->primaryOptions(PF_SITE, $user->email);
        $refused = pfReturned(pfVerify($key->get($options)));
        expect($refused['result'])->toBe('too_many_tries')->and($refused['seconds'])->toBeGreaterThan(0);
    });
    $this->assertGuest();
    expect(array_count_values(pfActions()))->toBe(['auth.login.failed' => 5, 'auth.login.throttled' => 1])
        // the password form reads the same counts
        ->and(RateLimiter::attempts(pfEmailKey($user->email)))->toBe(5)
        ->and(RateLimiter::attempts(pfIpKey()))->toBe(5);

    foreach (range(6, 30) as $ignored) {
        RateLimiter::hit(pfIpKey(), 60);
    }
    pfOn(PF_SITE, function () use ($key): void {
        expect(pfReturned(Livewire::test(Login::class)->call('passkeyFirstOptions'))['result'])->toBe('too_many_tries');
        $options = app(PasskeyService::class)->primaryOptions(PF_SITE);
        expect(pfReturned(pfVerify($key->get($options)))['result'])->toBe('too_many_tries');
    });
    $this->assertGuest();
});

it('counts a try before its passkey is checked, so tries sent side by side are all counted', function (): void {
    pfSwitchOn();
    $user = User::factory()->create();
    $key = pfKey($user);
    foreach (range(1, 4) as $ignored) {
        RateLimiter::hit(pfEmailKey($user->email), 60);
        RateLimiter::hit(pfIpKey(), 60);
    }

    pfOn(PF_SITE, function () use ($key, $user): void {
        $options = pfOptions($user->email);
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen, $user): void {
            if (str_contains($query->sql, '"user_passkeys"') && str_contains($query->sql, 'for update')) {
                $seen = [RateLimiter::attempts(pfEmailKey($user->email)), RateLimiter::attempts(pfIpKey())];
            }
        });
        pfVerify($key->get($options))->assertReturned(['result' => 'signed_in']);
        // the fifth and last try the email has: counted when the passkey was read, given back once right
        expect($seen)->toBe([5, 5])
            ->and(RateLimiter::attempts(pfEmailKey($user->email)))->toBe(0)
            ->and(RateLimiter::attempts(pfIpKey()))->toBe(4);
    });
});

it('refuses a try beside others that used up a ceiling after its first look', function (string $ceiling): void {
    pfSwitchOn();
    $user = User::factory()->create();
    $key = pfKey($user);
    [$limit, $max] = $ceiling === 'email' ? [pfEmailKey($user->email), 5] : [pfIpKey(), 30];
    config(['services.turnstile.site_key' => 'test-site', 'services.turnstile.secret_key' => 'test-secret', 'tenancy.base_domains' => ['test']]);
    // the other tries land while this one waits for Cloudflare
    Http::swap(new Factory);
    Http::fake(['*siteverify*' => function () use ($limit, $max) {
        foreach (range(1, $max) as $ignored) {
            RateLimiter::hit($limit, 60);
        }

        return Http::response(['success' => true, 'hostname' => PF_SITE]);
    }]);

    pfOn(PF_SITE, function () use ($key, $user): void {
        expect(pfReturned(pfVerify($key->get(pfOptions($user->email)), 'a-token'))['result'])->toBe('too_many_tries');
    });
    $this->assertGuest();
    expect(pfActions())->toBe(['auth.login.throttled']);
})->with(['email', 'address']);

it('asks the bot check before the passkey, and a fresh one after any refusal', function (): void {
    pfSwitchOn();
    config(['services.turnstile.site_key' => 'test-site', 'services.turnstile.secret_key' => 'test-secret', 'tenancy.base_domains' => ['test']]);
    Http::swap(new Factory);
    Http::fake(['*siteverify*' => Http::sequence()
        ->push(['success' => false])
        ->push(['success' => true, 'hostname' => PF_SITE])
        ->push(['success' => true, 'hostname' => PF_SITE])]);
    $key = pfKey(User::factory()->create());

    pfOn(PF_SITE, function () use ($key): void {
        pfVerify($key->get(pfOptions()))->assertReturned(['result' => 'bot_check'])->assertDispatched('bs-turnstile-reset');
        pfVerify($key->get(pfOptions()), 'token-1')->assertReturned(['result' => 'bot_check'])->assertSet('turnstileToken', '');
        expect(RateLimiter::attempts(pfIpKey()))->toBe(0);
        pfVerify('{}', 'token-2')->assertReturned(['result' => 'refused'])->assertDispatched('bs-turnstile-reset');
        pfVerify($key->get(pfOptions()), 'token-3')->assertReturned(['result' => 'signed_in']);
    });
    expect(pfActions())->toBe(['auth.login.captcha_failed', 'auth.login.captcha_failed', 'auth.login.failed', 'auth.login.succeeded'])
        ->and(array_column(array_column(pfAudit(), 'meta'), 'token'))->toBe(['missing', 'refused']);
});

it('signs in while too many wrong codes pause step two, and leaves step two paused', function (): void {
    pfSwitchOn();
    $user = User::factory()->create();
    $key = pfKey($user);
    foreach (range(1, SecondFactorGuesses::ATTEMPTS) as $ignored) {
        SecondFactorGuesses::take($user);
    }

    expect(pfTry($key))->toBe('signed_in')
        ->and(Auth::id())->toBe($user->id)
        ->and(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(SecondFactorGuesses::ATTEMPTS)
        ->and(pfActions())->toBe(['auth.login.succeeded'])
        ->and(SecondFactorGuesses::take($user))->toBeFalse();
});

// ── console and website ───────────────────────────────────────────────────────────────

it('refuses on the console whoever is not platform staff, and keeps the try counted', function (): void {
    pfSwitchOn(PF_CONSOLE);
    $member = User::factory()->create();

    expect(pfTry(pfKey($member, PF_CONSOLE), $member->email, PF_CONSOLE))->toBe('refused')
        ->and(pfAudit())->toBe([['action' => 'auth.login.platform_denied', 'label' => $member->email, 'meta' => ['user_id' => $member->id]]])
        ->and(RateLimiter::attempts(pfEmailKey($member->email)))->toBe(1)
        ->and(RateLimiter::attempts(pfIpKey()))->toBe(1);
    $this->assertGuest();
});

it('answers platform staff on a website exactly like a passkey that did not prove it', function (bool $synced, string $role): void {
    pfSwitchOn();
    $staff = pfStaff($role);
    $key = pfKey($staff, synced: $synced);

    $wrong = pfOn(PF_SITE, function () use ($key): array {
        pfOptions();

        return pfReturned(pfVerify($key->get(json_encode(['challenge' => 'AAAA', 'rpId' => PF_SITE]))));
    });
    $right = pfOn(PF_SITE, fn (): array => pfReturned(pfVerify($key->get(pfOptions()))));
    $this->assertGuest();
    expect($right)->toBe($wrong)->toBe(['result' => 'refused'])
        // whose passkey it was is on the platform's record alone
        ->and(pfAudit())->toBe([
            ['action' => 'auth.login.failed', 'label' => null, 'meta' => ['reason' => 'passkey_refused']],
            ['action' => 'auth.login.failed', 'label' => null, 'meta' => ['reason' => 'passkey_refused', 'user_id' => $staff->id]],
        ])
        // a website reads these codes alone (AuditLogFilter)
        ->and(array_keys(AuditCatalog::SITE_VISIBLE))->not->toContain('auth.login.failed')
        ->and(RateLimiter::attempts(pfIpKey()))->toBe(2);
})->with(['kept on one device' => false, 'synced' => true])->with(['super_admin', 'support']);

it('refuses platform staff whose passkey may be copied', function (string $role): void {
    pfSwitchOn(PF_CONSOLE);
    $staff = pfStaff($role);
    $synced = pfKey($staff, PF_CONSOLE, synced: true);
    expect(pfTry($synced, host: PF_CONSOLE))->toBe('synced_key')
        ->and(pfAudit())->toBe([['action' => 'auth.login.failed', 'label' => $staff->email, 'meta' => ['reason' => 'passkey_synced']]])
        ->and(RateLimiter::attempts(pfIpKey()))->toBe(1);
    $this->assertGuest();
})->with(['super_admin', 'support']);

it('goes by the signed copy flag when the record has none, the same at every try', function (bool $synced, string $result): void {
    pfSwitchOn(PF_CONSOLE);
    $key = pfKey(pfStaff(), PF_CONSOLE, synced: $synced);
    DB::connection('pgsql_admin')->table('user_passkeys')->update(['credential' => DB::raw("credential - 'backupEligible'")]);

    expect(pfTry($key, host: PF_CONSOLE))->toBe($result);
    pfOn(PF_CONSOLE, fn () => Auth::logout());
    expect(pfTry($key, host: PF_CONSOLE))->toBe($result);
})->with(['kept on one device' => [false, 'signed_in'], 'synced' => [true, 'synced_key']]);

it('refuses an answer whose copy flag is not the one kept', function (bool $kept): void {
    pfSwitchOn(PF_CONSOLE);
    $key = pfKey(pfStaff(), PF_CONSOLE, synced: $kept);

    pfOn(PF_CONSOLE, function () use ($kept, $key): void {
        pfVerify($key->get(pfOptions(), backupEligible: ! $kept))->assertReturned(['result' => 'refused']);
    });
    $this->assertGuest();
})->with(['kept on one device' => false, 'synced' => true]);

it('signs in with a passkey the browser offers, whatever was said of it when it was made, and keeps that it is discoverable', function (string $host, ?bool $said, bool $typed): void {
    $user = $host === PF_CONSOLE ? pfStaff() : User::factory()->create();
    pfSwitchOn($host);
    $key = pfKey($user, $host);
    Passkey::query()->where('user_id', $user->id)->update(['is_discoverable' => $said]);
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (str_starts_with($query->sql, 'update "user_passkeys"')) {
            $writes[] = $query->sql;
        }
    });

    expect(pfTry($key, $typed ? $user->email : null, $host))->toBe('signed_in')
        ->and(count($writes))->toBe(1) // with the counter, in one statement
        ->and(Passkey::query()->where('user_id', $user->id)->sole()->is_discoverable)->toBeTrue();
    $this->assertAuthenticatedAs($user);
})->with([PF_SITE, PF_CONSOLE])
    ->with(['discoverable' => [true], 'not discoverable' => [false], 'it did not say' => [null]])
    ->with(['no email typed' => [false], 'an email typed first' => [true]]);

it('learns nothing of a passkey from an answer that proves nothing', function (?bool $said): void {
    $user = User::factory()->create();
    pfSwitchOn();
    $key = pfKey($user);
    Passkey::query()->where('user_id', $user->id)->update(['is_discoverable' => $said]);

    pfOn(PF_SITE, function () use ($key): void {
        expect(pfReturned(pfVerify($key->get(pfOptions(), origin: 'https://b.test')))['result'])->toBe('refused')
            ->and(pfReturned(pfVerify($key->get(pfOptions(), userVerified: false)))['result'])->toBe('not_user_verified');
    });

    expect(Passkey::query()->where('user_id', $user->id)->sole())
        ->is_discoverable->toBe($said)->last_used_at->toBeNull();
    $this->assertGuest();
})->with(['not discoverable' => [false], 'it did not say' => [null]]);

it('learns nothing from a prompt that listed the member’s passkeys', function (): void {
    $user = User::factory()->create();
    $key = pfKey($user);

    pfOn(PF_SITE, function () use ($user, $key): void {
        $passkeys = app(PasskeyService::class);
        $options = (string) $passkeys->assertionOptions($user, PF_SITE);
        expect(json_decode($options, true)['allowCredentials'])->toHaveCount(1)
            ->and($passkeys->verify($user, PF_SITE, $key->get($options), mayGain: true)->check)->toBe(PasskeyCheck::Passed);
    });

    expect(Passkey::query()->where('user_id', $user->id)->sole())
        ->is_discoverable->toBeNull()->last_used_at->not->toBeNull();
});
