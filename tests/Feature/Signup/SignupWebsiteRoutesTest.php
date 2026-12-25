<?php

use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Signup\Http\Controllers\SignupController;
use App\Modules\Signup\Http\Controllers\SignupWebsiteController;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Support\SignupMade;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\SignupHost;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * The sign-up host's step-3 endpoints and the hand-off into the new website's admin. The proved sign-up
 * is read from the browser's session only; the progress, the retry and the hand-off trust only the
 * account and customer made in that same session. The hand-off is a one-time link, two minutes long,
 * bound to the account and the website, used once per account ever, and never for an account with a
 * second factor of its own; it leaves the address bar at once.
 *
 * Their pages are tested in SignupWebsitePagesTest: here the progress is read as JSON, as signup.js reads it.
 */

require_once __DIR__.'/SignupProvisionerHelpers.php';

beforeEach(function (): void {
    spSetUp();
    $GLOBALS['swSession'] = null;
});

afterEach(function (): void {
    spReset();
});

/** A request on the sign-up host that keeps its session from one request to the next, as a browser does. */
function swSend(string $method, string $path, array $data = [], array $headers = []): TestResponse
{
    $test = test();
    // the session store is shared by the test's requests: each request reads only its browser's session
    app('session')->driver()->flush();
    $test->withServerVariables(['REMOTE_ADDR' => SP_IP]);
    if (is_string($GLOBALS['swSession'])) {
        $test->withCookie(SignupHost::SESSION_COOKIE, $GLOBALS['swSession']);
    } else {
        (fn () => $this->defaultCookies = [])->call($test->target);
    }
    $response = $method === 'GET'
        ? $test->get('https://signup.test'.$path, $headers)
        : $test->post('https://signup.test'.$path, $data, $headers);

    $id = $response->getCookie(SignupHost::SESSION_COOKIE)?->getValue();
    if (is_string($id) && $id !== '') {
        $GLOBALS['swSession'] = $id;
    }

    return $response;
}

/** Writes into the browser's session from outside a request. */
function swSessionPut(string $key, mixed $value): void
{
    if (! is_string($GLOBALS['swSession'])) {
        swSend('GET', '/dang-ky')->assertOk();
    }
    $session = app('session')->driver();
    $session->flush();
    $session->setId((string) $GLOBALS['swSession']);
    $session->start();
    $session->put($key, $value);
    $session->save();
}

/** A browser whose session holds a proved sign-up (step 2 done). */
function swProved(?string $email = null): string
{
    $token = spProved($email);
    swSessionPut(SignupController::VERIFIED, $token);

    return $token;
}

/** @param  array<string, string>  $overrides */
function swComplete(array $overrides = []): TestResponse
{
    return swSend('POST', '/dang-ky/website', $overrides + ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate']);
}

/** @return array<string, mixed> */
function swProgress(): array
{
    return (array) swSend('GET', '/dang-ky/tien-do', [], ['Accept' => 'application/json'])->assertOk()->json();
}

/** «Mở trang quản trị»: the hand-off link the sign-up host sends the browser to. */
function swHandoffUrl(): string
{
    $response = swSend('POST', '/dang-ky/vao-quan-tri')->assertStatus(303);
    $url = (string) $response->headers->get('Location');
    expect($url)->toStartWith('https://tanphat.platform.test/admin/signup/enter?token=');

    return $url;
}

function swEnter(string $url, ?string $userAgent = null): TestResponse
{
    $test = test();
    (fn () => $this->defaultCookies = [])->call($test->target);
    // a browser that never visited the website
    app('session')->driver()->flush();
    auth()->forgetGuards();
    if ($userAgent !== null) {
        $test->withHeader('User-Agent', $userAgent);
    }

    return $test->get($url);
}

function swUser(): User
{
    return User::query()->sole();
}

it('finishes step 3 from the sign-up the session proved, and reports the website ready', function (): void {
    $this->freezeSecond();
    swProved();

    swComplete()->assertStatus(303)->assertRedirect(route('signup.progress'));

    $user = swUser();
    $customer = Tenant::query()->where('owner_user_id', $user->id)->sole();
    $made = app('session')->driver()->get(SignupWebsiteController::MADE);
    expect($made)->toBe(['customer' => $customer->ulid, 'user' => $user->id, 'stamp' => SignupMade::stampOf($user), 'at' => now()->getTimestamp()])
        ->and(app('session')->driver()->get(SignupController::VERIFIED))->toBeNull();
    $site = Site::query()->where('tenant_id', $customer->id)->sole();
    expect(swProgress())->toMatchArray([
        'state' => SignupProgress::READY, 'reason' => null, 'site' => $site->ulid, 'hostname' => 'tanphat.platform.test',
        // what step 3 asked for, for the retry form to start from
        'input' => ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate', 'template' => null],
    ]);
});

it('never takes the proved sign-up from the request: a token carried in the form makes nothing', function (): void {
    Queue::fake();
    $other = spProved();
    swSend('GET', '/dang-ky')->assertOk();

    swComplete(['token' => $other, SignupController::VERIFIED => $other, 'pending' => $other])
        ->assertRedirect(route('signup.start'))
        ->assertSessionHasErrors('form');

    expect(User::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('checks the website fields before anything is made', function (array $fields, string $error): void {
    Queue::fake();
    swProved();

    swComplete($fields)->assertRedirect(route('signup.start'))->assertSessionHasErrors($error);

    expect(User::query()->count())->toBe(0)
        ->and(app('session')->driver()->get(SignupController::VERIFIED))->toBeString();
    Queue::assertNothingPushed();
})->with([
    'no name' => [['name' => ''], 'name'],
    'an address with spaces' => [['slug' => 'tan phat'], 'slug'],
    'an address too short' => [['slug' => 'ab'], 'slug'],
    'an address kept for the platform' => [['slug' => 'www'], 'slug'],
    'an address ending in a dash' => [['slug' => 'tanphat-'], 'slug'],
    'an unknown kind of website' => [['type' => 'casino'], 'type'],
]);

it('shows the progress only to the browser that made the account', function (): void {
    Queue::fake();
    swProved();
    swComplete()->assertStatus(303);
    expect(swProgress()['state'])->toBe(SignupProgress::QUEUED);

    // another browser
    $GLOBALS['swSession'] = null;
    swSend('GET', '/dang-ky/tien-do')->assertNotFound();

    // a session naming a customer that is not its account's
    swSessionPut(SignupWebsiteController::MADE, ['customer' => 'TENANT0000000000000000001', 'user' => swUser()->id, 'stamp' => SignupMade::stampOf(swUser()), 'at' => now()->getTimestamp()]);
    swSend('GET', '/dang-ky/tien-do', [], ['Accept' => 'application/json'])->assertNotFound()->assertExactJson(['state' => 'unknown']);
    swSend('GET', '/dang-ky/tien-do')->assertRedirect(route('signup.start'));
});

it('retries a failed run from the browser that made the account, and from no other', function (): void {
    Queue::fake();
    swProved();
    swComplete()->assertStatus(303);
    $made = app('session')->driver()->get(SignupWebsiteController::MADE);
    app(SignupProgress::class)->failed($made['customer'], 'error');
    $mine = $GLOBALS['swSession'];

    $fields = ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'];

    $GLOBALS['swSession'] = null;
    swSend('POST', '/dang-ky/thu-lai', $fields)->assertRedirect(route('signup.start'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);

    $GLOBALS['swSession'] = $mine;
    // the fields are checked as step 3 checks them
    swSend('POST', '/dang-ky/thu-lai', ['slug' => 'ab'] + $fields)->assertRedirect(route('signup.progress'))->assertSessionHasErrors('slug');
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);

    swSend('POST', '/dang-ky/thu-lai', $fields)->assertStatus(303)->assertRedirect(route('signup.progress'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 2);
    expect(swProgress())->toMatchArray(['state' => SignupProgress::QUEUED, 'notice' => 'queued']);
});

it('signs the new owner in on the website once, by a one-time link that leaves the address bar at once', function (): void {
    swProved();
    swComplete();
    $user = swUser();

    $url = swHandoffUrl();
    $response = swEnter($url)->assertStatus(303);

    expect($response->headers->get('Location'))->toBe('https://tanphat.platform.test/admin')
        ->and($response->headers->get('Location'))->not->toContain('token');
    $this->assertAuthenticatedAs($user);
    expect(session('signed_in_host'))->toBe('tanphat.platform.test');
    expect(DB::table('audit_logs')->where('action', 'auth.login.succeeded')->where('actor_id', $user->id)->exists())->toBeTrue();

    // the same link again
    swEnter($url)->assertRedirect(route('admin.login'));
    $this->assertGuest();
});

it('hands off once per account: a second link for the same account is refused', function (): void {
    swProved();
    swComplete();
    $first = swHandoffUrl();
    $second = swHandoffUrl();

    swEnter($first)->assertStatus(303);
    swEnter($second)->assertRedirect(route('admin.login'));
    $this->assertGuest();

    // and the sign-up host issues no new one
    swSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'));
});

it('refuses a hand-off link on another website, after its two minutes, in another browser, for an account with a second factor or with no role on the website, or entered another way since', function (string $case): void {
    swProved();
    swComplete();
    $user = swUser();
    $url = swHandoffUrl();
    $agent = null;

    match ($case) {
        'site' => $url = str_replace('tanphat.platform.test', 'a.test', $url),
        'expired' => $this->travel(121)->seconds(),
        'browser' => $agent = 'Another browser/1.0',
        '2fa' => $user->forceFill(['two_factor_secret' => 'x', 'two_factor_confirmed_at' => now()])->save(),
        'passkey' => DB::table('user_passkeys')->insert(spPasskeyRow($user->id)),
        // set by «Quên mật khẩu», or its email proved again: the link was for the way in before that
        'password' => $user->forceFill(['password' => 'mot cau khac han 2027'])->save(),
        'proof' => $user->forceFill(['email_verified_at' => now()->addMinute()])->save(),
        'role' => DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $user->id)->delete(),
    };

    swEnter($url, $agent)->assertRedirect(route('admin.login'));
    $this->assertGuest();
})->with(['site', 'expired', 'browser', '2fa', 'passkey', 'password', 'proof', 'role']);

it('issues no hand-off half an hour after the account was made', function (): void {
    swProved();
    swComplete();
    expect(swProgress()['state'])->toBe(SignupProgress::READY);

    $this->travel(31)->minutes();

    swSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'));
    expect(swProgress()['notice'])->toBe('handoff_refused');
});

it('issues a hand-off only for the account and website made in this browser, once the website is ready', function (): void {
    Queue::fake();
    swProved();
    swComplete();
    $made = app('session')->driver()->get(SignupWebsiteController::MADE);

    // not ready yet
    swSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'));

    // ready, but the session names another account
    app(SignupProgress::class)->ready($made['customer'], 'SITEA000000000000000000001', 'a.test');
    $other = User::factory()->create();
    swSessionPut(SignupWebsiteController::MADE, ['user' => $other->id, 'stamp' => SignupMade::stampOf($other)] + $made);
    swSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.start'));

    // its own account, but the website named is another customer's
    swSessionPut(SignupWebsiteController::MADE, $made);
    swSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'));

    // no session at all
    $GLOBALS['swSession'] = null;
    swSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.start'));
});

/** @return array<string, mixed> */
function spPasskeyRow(int $user): array
{
    return [
        'ulid' => (string) Str::ulid(), 'user_id' => $user, 'rp_id' => 'tanphat.platform.test',
        'credential_id' => 'cred-'.$user, 'credential' => '{}', 'name' => 'Laptop', 'created_at' => now(), 'updated_at' => now(),
    ];
}

it('says an address another customer took meanwhile is taken, when the run is tried again with it', function (): void {
    Queue::fake();
    swProved();
    swComplete()->assertStatus(303);
    $made = app('session')->driver()->get(SignupWebsiteController::MADE);
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Công ty khác', siteName: 'Tân Phát khác', hostname: 'tanphat.platform.test', ownerEmail: 'khac@example.test', ownerName: 'Người khác',
    ));
    app(SignupProgress::class)->failed($made['customer'], 'address');

    swSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress'))->assertSessionHasErrors('slug');
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('issues no hand-off from a session that does not say when the account was made', function (): void {
    swProved();
    swComplete();
    expect(swProgress()['state'])->toBe(SignupProgress::READY);
    $made = app('session')->driver()->get(SignupWebsiteController::MADE);
    swSessionPut(SignupWebsiteController::MADE, array_diff_key($made, ['at' => 1]));

    swSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'));
    expect(swProgress()['notice'])->toBe('handoff_refused');
});

it('stands for nobody when the session does not say how the account was entered', function (): void {
    Queue::fake();
    swProved();
    swComplete();
    $made = app('session')->driver()->get(SignupWebsiteController::MADE);
    app(SignupProgress::class)->failed($made['customer'], 'error');
    swSessionPut(SignupWebsiteController::MADE, array_diff_key($made, ['stamp' => 1]));

    swSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])->assertRedirect(route('signup.start'));
    swSend('GET', '/dang-ky/tien-do')->assertRedirect(route('signup.start'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('lets a run be tried again on the address its own website holds: it is not taken from the customer', function (): void {
    swProved();
    swComplete()->assertStatus(303);
    $made = app('session')->driver()->get(SignupWebsiteController::MADE);
    expect(Site::query()->whereHas('domains', fn ($q) => $q->where('hostname', 'tanphat.platform.test'))->exists())->toBeTrue();
    // the website was made, then its run failed (a judgement that threw on every try, say)
    spFailedAfterRun($made['customer'], 'error');
    Queue::fake();

    swSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress'))->assertSessionHasNoErrors();
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
    expect(swProgress())->toMatchArray(['state' => SignupProgress::QUEUED, 'notice' => 'queued']);
});
