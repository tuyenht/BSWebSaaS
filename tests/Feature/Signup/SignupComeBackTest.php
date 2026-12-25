<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Signup\Actions\ReopenSignup;
use App\Modules\Signup\Actions\RetrySignupWebsite;
use App\Modules\Signup\Http\Controllers\SignupController;
use App\Modules\Signup\Http\Controllers\SignupWebsiteController;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupHandoff;
use App\Modules\Signup\Support\SignupMade;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStore;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\SignupHost;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * A person who signed up, closed the browser before the first website was open, and signs up again with the
 * same email (board c-dang-ky-tao-website, 4d–4h): once the email is proved, step 4 opens again for the
 * account they have, and the way in they just chose is the account's only one. Before the proof nothing says
 * that there is one, and nothing of it changes.
 */

require_once __DIR__.'/SignupProvisionerHelpers.php';

const SB_NEW_PASSWORD = 'mot cau khac han 2027';

beforeEach(function (): void {
    spSetUp();
    Queue::fake();
    config(['signup.support_phone' => null, 'signup.support_url' => null, 'signup.sign_in_url' => null]);
    $GLOBALS['sbSession'] = null;
    forgetMonitoringKeys('signed_in_device');
});

afterEach(function (): void {
    forgetMonitoringKeys('signed_in_device');
    spReset();
});

/** A request of one browser on the sign-up host ($GLOBALS['sbSession'] is its session cookie). */
function sbSend(string $method, string $path, array $data = [], bool $json = false): TestResponse
{
    $test = test();
    app('session')->driver()->flush();
    $test->withServerVariables(['REMOTE_ADDR' => SP_IP]);
    (fn () => $this->defaultCookies = [])->call($test->target);
    if (is_string($GLOBALS['sbSession'])) {
        $test->withCookie(SignupHost::SESSION_COOKIE, $GLOBALS['sbSession']);
    }
    $headers = $json ? ['Accept' => 'application/json'] : [];
    $response = $method === 'GET'
        ? $test->get('https://signup.test'.$path, $headers)
        : $test->post('https://signup.test'.$path, $data, $headers);
    $id = $response->getCookie(SignupHost::SESSION_COOKIE)?->getValue();
    if (is_string($id) && $id !== '') {
        $GLOBALS['sbSession'] = $id;
    }

    return $response;
}

/** The person's account and customer, made some minutes ago in a browser that is closed now. */
function sbAccount(string $email): string
{
    $done = spComplete(spProved($email));
    expect($done->ok())->toBeTrue();
    test()->travel(5)->minutes();

    return (string) $done->customer;
}

/** Steps 1 and 2 again in a new browser, with other details; the answer to the proved code. */
function sbReturn(string $email, string $password = SB_NEW_PASSWORD): TestResponse
{
    $GLOBALS['sbSession'] = null;
    sbSend('GET', '/dang-ky')->assertOk();
    sbSend('POST', '/dang-ky', ['name' => 'Tên Khác', 'email' => $email, 'phone' => '0909 999 999', 'password' => $password, 'terms' => '1'])
        ->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    $token = (string) app('session')->driver()->get(SignupController::TOKEN);

    return sbSend('POST', '/dang-ky/xac-minh', ['code' => str_split(sbCode($email)), SignupController::FORM_KEY => SignupController::formKey($token)]);
}

/** Another browser signed in to the account: its session is in the store and in the index of devices. */
function sbDevice(User $user): string
{
    $sid = Str::random(40);
    app('session.store')->getHandler()->write($sid, 'a:0:{}');
    app(SignedInDevices::class)->record($user, $sid, 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0', null);

    return $sid;
}

/** Whether that browser is signed in still. */
function sbSignedIn(User $user, string $sid): bool
{
    return app('session.store')->getHandler()->read($sid) !== '' && ! app(SignedInDevices::class)->ended($user->id, SignedInDevices::keyOf($sid));
}

/** A new browser at step 3 with the proved sign-up $token. */
function sbAtWebsite(string $token): void
{
    $GLOBALS['sbSession'] = null;
    sbSend('GET', '/dang-ky');
    $session = app('session')->driver();
    $session->put(SignupController::VERIFIED, $token);
    $session->save();
}

/** Step 3 sent from the browser there is. */
function sbWebsite(string $slug = 'tanphat'): TestResponse
{
    return sbSend('POST', '/dang-ky/website', ['name' => 'Cơ khí Tân Phát', 'slug' => $slug, 'type' => 'corporate']);
}

/**
 * That browser no longer stands for the account: it reads no progress, has no website made, gets no
 * hand-off, and is at step 1 again with nothing kept.
 */
function sbStandsForNobody(string $browser): void
{
    $runs = Queue::pushed(ProvisionSignupWebsite::class)->count();
    $GLOBALS['sbSession'] = $browser;

    sbSend('GET', '/dang-ky/tien-do', json: true)->assertNotFound()->assertExactJson(['state' => 'unknown']);
    sbSend('POST', '/dang-ky/vao-quan-tri')->assertStatus(303)->assertRedirect(route('signup.start'));
    foreach ([[], ['name' => 'Tên khác', 'slug' => 'ten-khac', 'type' => 'corporate'], ['website' => '1', 'name' => 'Tên khác', 'slug' => 'ten-khac', 'type' => 'corporate']] as $fields) {
        sbSend('POST', '/dang-ky/thu-lai', $fields)->assertStatus(303)->assertRedirect(route('signup.start'));
    }
    sbSend('GET', '/dang-ky/kiem-dia-chi?slug=tanphat', json: true)->assertNotFound();
    expect(Queue::pushed(ProvisionSignupWebsite::class)->count())->toBe($runs)
        // still there until step 1 drops it: each answer above came from the pair itself
        ->and(sbMade())->toBeArray();
    sbSend('GET', '/dang-ky/tien-do')->assertStatus(303)->assertRedirect(route('signup.start'));
    expect(sbText(sbSend('GET', '/dang-ky')->assertOk()))->toContain(__('signup.page.account.title'))
        ->and(sbMade())->toBeNull();
}

/** The browser there is opens the website's admin by its link, signed in as the account. */
function sbOpensAdmin(User $user): void
{
    $enter = (string) sbSend('POST', '/dang-ky/vao-quan-tri')->assertStatus(303)->headers->get('Location');
    expect($enter)->toStartWith('https://tanphat.platform.test/admin/signup/enter?token=');
    app('session')->driver()->flush();
    auth()->forgetGuards();
    (fn () => $this->defaultCookies = [])->call(test()->target);
    test()->get($enter)->assertRedirect('https://tanphat.platform.test/admin');
    test()->assertAuthenticatedAs($user);
    auth()->forgetGuards();
}

/** The code mailed to $email last. */
function sbCode(string $email): string
{
    $code = '';
    Notification::assertSentOnDemand(SignupCodeNotification::class, function (SignupCodeNotification $mail, array $channels, object $to) use (&$code, $email): bool {
        if (($to->routes['mail'] ?? null) === $email) {
            $code = (fn (): string => $this->code)->call($mail);
        }

        return true;
    });

    return $code;
}

function sbPage(string $query = ''): TestResponse
{
    return sbSend('GET', '/dang-ky/tien-do'.$query)->assertOk();
}

function sbText(TestResponse $page): string
{
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $page->getContent()))));
}

function sbMade(): mixed
{
    return app('session')->driver()->get(SignupWebsiteController::MADE);
}

function sbTakenText(): string
{
    return __('signup.page.error.email_taken', ['sign_in' => __('signup.page.sign_in'), 'reset' => __('signup.page.reset')]);
}

/** The fields the form of «Tạo lại website» carries on $page, as a browser would send them. */
function sbRetryFields(TestResponse $page): array
{
    $html = (string) $page->getContent();
    expect(preg_match('~<form method="post" action="'.preg_quote(e(route('signup.retry')), '~').'".*?</form>~su', $html, $form))->toBe(1);
    preg_match_all('/<input\b[^>]*\bname="([^"]+)"[^>]*\bvalue="([^"]*)"/u', $form[0], $inputs);

    return array_diff_key(array_map(html_entity_decode(...), array_combine($inputs[1], $inputs[2])), ['_token' => 1]);
}

/** The person's website as a run that died before opening it leaves it. */
function sbHalfMade(string $customer): void
{
    spRun(spJob($customer));
    DB::connection('pgsql_admin')->table('sites')->where('id', '>', 2)->update(['status' => 'provisioning']);
}

/** How many websites the customer has, in the trash or not. */
function sbWebsites(string $customer): int
{
    return DB::table('sites')->where('tenant_id', Tenant::query()->where('ulid', $customer)->sole()->id)->count();
}

/**
 * Everything a new browser is told about $email before it proves it: the answers to step 1 and to a wrong
 * code, their pages, the mails and the number of queries. What names the email itself, and the digits typed, are taken out.
 *
 * @return list<mixed>
 */
function sbBeforeProof(string $email): array
{
    $GLOBALS['sbSession'] = null;
    sbSend('GET', '/dang-ky')->assertOk();
    $mails = fn (): int => collect(Notification::sentNotifications())->flatten(3)->count(); // by recipient's class, key, mail class
    $before = $mails();
    $told = [];
    $post = function (string $path, array $data) use (&$told, $email): TestResponse {
        $answer = null;
        $queries = countQueries(function () use (&$answer, $path, $data): void {
            $answer = sbSend('POST', $path, $data);
        });
        assert($answer instanceof TestResponse);
        $page = (string) sbSend('GET', '/dang-ky')->assertOk()->getContent();
        array_push(
            $told,
            $queries,
            $answer->getStatusCode(),
            $answer->headers->get('Location'),
            array_keys($answer->headers->all()),
            preg_replace(
                ['/name="_token" value="[^"]+"/', '/name="'.SignupController::FORM_KEY.'" value="[^"]+"/', '/value="\d"/'],
                '',
                str_replace([$email, SignupController::mask($email)], 'EMAIL', $page),
            ),
        );

        return $answer;
    };

    $post('/dang-ky', ['name' => 'Tên Khác', 'email' => $email, 'phone' => '0909 999 999', 'password' => SB_NEW_PASSWORD, 'terms' => '1'])
        ->assertRedirect('https://signup.test/dang-ky');
    // really taken, not refused by a field: a sign-up that waits for the one code mailed to this email
    $token = app('session')->driver()->get(SignupController::TOKEN);
    expect($token)->toBeString()->not->toBe('')
        ->and($mails() - $before)->toBe(1);

    $wrong = str_pad((string) (((int) sbCode($email) + 1) % 1000000), 6, '0', STR_PAD_LEFT);
    $post('/dang-ky/xac-minh', ['code' => str_split($wrong), SignupController::FORM_KEY => SignupController::formKey((string) $token)]);
    // compared with the code: it cost one of the five tries
    expect(end($told))->toContain(e(__('signup.page.error.code_wrong', ['count' => PendingSignups::WRONG_CODES - 1])))
        ->and($mails() - $before)->toBe(1)
        ->and(sbMade())->toBeNull();

    return $told;
}

/** A role of the account at $team (a website's id, or the platform's). */
function sbRole(User $user, int $team): void
{
    $admin = DB::connection('pgsql_admin');
    $role = $admin->table('roles')->insertGetId([
        'site_id' => $team, 'name' => 'sb-role', 'guard_name' => PermissionRegistry::GUARD, 'level' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('model_has_roles')->insert(['role_id' => $role, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'site_id' => $team]);
}

it('opens step 4 again for the account, and keeps only the password typed the second time', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    $kept = ['id', 'name', 'email', 'phone', 'terms_accepted_at', 'terms_version', 'marketing_opt_in_at'];
    $before = (array) DB::table('users')->first($kept);
    expect(Auth::validate(['email' => $email, 'password' => SP_PASSWORD]))->toBeTrue();

    sbReturn($email)->assertStatus(303)->assertRedirect(route('signup.progress'));

    // the pair the sign-up itself writes, marked as a return, and no sign-up left beside it
    $session = app('session')->driver();
    expect(sbMade())->toBe(['customer' => $customer, 'user' => $before['id'], 'stamp' => SignupMade::stampOf(User::query()->sole()), 'at' => now()->getTimestamp(), 'returned' => true, 'proved' => now()->getTimestamp()])
        ->and($session->has(SignupController::TOKEN))->toBeFalse()
        ->and($session->has(SignupController::VERIFIED))->toBeFalse()
        ->and($session->has(SignupController::UNSENT))->toBeFalse()
        ->and(auth()->check())->toBeFalse();

    expect((array) DB::table('users')->first($kept))->toBe($before)
        // the newest proof of the email
        ->and(User::query()->sole()->email_verified_at?->getTimestamp())->toBe(now()->getTimestamp())
        ->and(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeTrue()
        ->and(Auth::validate(['email' => $email, 'password' => SP_PASSWORD]))->toBeFalse()
        ->and(User::query()->count())->toBe(1)
        ->and(Tenant::query()->whereNotNull('owner_user_id')->count())->toBe(1);
});

it('ends what the earlier way in opened, and leaves the second step and the passkeys', function (string $had): void {
    $email = spEmail();
    sbAccount($email);
    $user = User::query()->sole();
    $user->setRawAttributes(['password' => $had === 'a password' ? $user->password : '', 'remember_token' => 'before', 'two_factor_confirmed_at' => now()] + $user->getAttributes())->save();
    $passkey = Passkey::query()->forceCreate([
        'user_id' => $user->id, 'rp_id' => 'www.example.test', 'credential_id' => Str::random(40), 'credential' => [], 'name' => 'Máy của tôi', 'is_first_factor' => true,
    ]);
    $devices = [sbDevice($user), sbDevice($user)];
    $someone = User::factory()->create();
    $theirs = sbDevice($someone);
    $link = Password::createToken($user);
    expect(Password::tokenExists($user, $link))->toBeTrue()
        ->and(array_map(fn (string $sid): bool => sbSignedIn($user, $sid), $devices))->toBe([true, true]);

    sbReturn($email)->assertRedirect(route('signup.progress'));

    $after = $user->fresh();
    expect($after?->getRememberToken())->toBeString()->not->toBe('before')->not->toBe('')
        ->and(array_map(fn (string $sid): bool => sbSignedIn($user, $sid), $devices))->toBe([false, false])
        ->and(Password::tokenExists($user, $link))->toBeFalse()
        ->and($after?->two_factor_confirmed_at)->not->toBeNull()
        ->and((bool) $passkey->fresh()?->getAttribute('is_first_factor'))->toBeFalse()
        ->and(sbSignedIn($someone, $theirs))->toBeTrue()
        ->and(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeTrue();
})->with(['a password', 'no password']);

it('leaves the password as the one way in of an account that was made with Google', function (): void {
    $email = spEmail();
    sbAccount($email);
    $user = User::query()->sole();
    $user->setRawAttributes(['password' => ''] + $user->getAttributes())->save();
    SocialIdentity::query()->create(['user_id' => $user->id, 'provider' => 'google', 'sub' => 'g-1', 'email' => $email]);
    $other = SocialIdentity::query()->create(['user_id' => User::factory()->create()->id, 'provider' => 'google', 'sub' => 'g-2', 'email' => 'khac@example.com']);

    sbReturn($email)->assertRedirect(route('signup.progress'));

    expect(SocialIdentity::query()->pluck('id')->all())->toBe([$other->id])
        ->and(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeTrue()
        ->and(json_decode((string) DB::table('audit_logs')->where('action', ReopenSignup::AUDIT)->sole()->meta, true))
        ->toEqual(['proof' => 'code', 'way_in' => 'password', 'social_links_removed' => 1]);
});

it('lets the later of two returns choose the way in', function (): void {
    $email = spEmail();
    sbAccount($email);
    sbReturn($email)->assertRedirect(route('signup.progress'));
    $this->travel(PendingSignups::RESEND_SECONDS + 1)->seconds();
    sbReturn($email, 'cau thu ba rat dai 2028')->assertRedirect(route('signup.progress'));

    expect(Auth::validate(['email' => $email, 'password' => 'cau thu ba rat dai 2028']))->toBeTrue()
        ->and(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeFalse();
});

it('changes nothing of the account before the code is proved', function (): void {
    $email = spEmail();
    sbAccount($email);
    $user = User::query()->sole();
    $device = sbDevice($user);
    $before = (array) DB::table('users')->first();
    $this->travel(PendingSignups::LOCK_MINUTES + 1)->minutes();

    sbBeforeProof($email);

    expect((array) DB::table('users')->first())->toBe($before)
        ->and(sbSignedIn($user, $device))->toBeTrue();
});

it('writes the return for the platform, with the account’s id, the way in and no email', function (): void {
    $email = spEmail();
    sbAccount($email);
    sbReturn($email);

    $row = DB::connection('pgsql_admin')->table('audit_logs')->where('action', ReopenSignup::AUDIT)->sole();
    expect($row->site_id)->toBeNull()
        ->and((int) $row->actor_id)->toBe(User::query()->sole()->id)
        ->and($row->meta)->toBe('{"proof": "code", "way_in": "password", "social_links_removed": 0}')
        ->and(json_encode($row))->not->toContain($email)->not->toContain(SB_NEW_PASSWORD);
});

it('says nothing before the proof: the same answers and the same mail with and without such an account', function (): void {
    $known = spEmail();
    sbAccount($known);
    // the code of the sign-up itself no longer counts among the tries of this person
    $this->travel(PendingSignups::LOCK_MINUTES + 1)->minutes();

    expect(sbBeforeProof($known))->toBe(sbBeforeProof(spEmail()))
        ->and(DB::table('audit_logs')->where('action', ReopenSignup::AUDIT)->count())->toBe(0);
});

it('greets the person whose website is being made, with their email and «Đăng xuất» in the header (4e)', function (): void {
    $email = spEmail();
    sbAccount($email);
    sbReturn($email);
    $page = sbPage();

    expect(sbText($page))->toContain(__('signup.page.progress.making', ['name' => 'Cơ khí Tân Phát']))
        ->toContain(__('signup.page.progress.back_lead'))
        ->toContain(__('signup.page.progress.preparing', ['host' => 'tanphat.platform.test']))
        ->and($page->getContent())->toContain('data-su-poll')
        ->toContain('<span class="su-hd__t">'.e($email).'</span>')
        ->toContain('action="'.route('signup.leave').'"')
        ->toContain('<button type="submit">'.__('signup.page.sign_out').'</button>');
});

it('does not greet a person whose account was made just now', function (): void {
    $token = spProved();
    sbSend('GET', '/dang-ky');
    $session = app('session')->driver();
    $session->put(SignupController::VERIFIED, $token);
    $session->save();
    sbSend('POST', '/dang-ky/website', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])->assertRedirect(route('signup.progress'));
    // still so when the page is drawn later
    $this->travel(3)->minutes();

    $page = sbPage();
    expect(sbText($page))->toContain(__('signup.page.progress.lead'))->not->toContain(__('signup.page.progress.back_lead'))
        ->and($page->getContent())->not->toContain(route('signup.leave'));
});

it('does not greet a first-time person whose second tab is sent minutes later, nor a pair that does not say it is a return', function (): void {
    $token = spProved();
    $send = function () use ($token): void {
        sbSend('GET', '/dang-ky');
        $session = app('session')->driver();
        // the second tab read the session before the first one's press changed it
        $session->put(SignupController::VERIFIED, $token);
        $session->save();
        sbSend('POST', '/dang-ky/website', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])->assertRedirect(route('signup.progress'));
    };
    $send();
    $first = sbMade();
    $this->travel(3)->minutes();
    $send();

    // the answer to the second is the first one's, its time too
    $made = sbMade();
    expect($made)->toBe($first)
        ->and($made)->toBe(['customer' => $made['customer'], 'user' => User::query()->sole()->id, 'stamp' => SignupMade::stampOf(User::query()->sole()), 'at' => $first['at']])
        ->and($made['at'])->toBeLessThanOrEqual(now()->getTimestamp() - 180)
        ->and(sbText(sbPage()))->toContain(__('signup.page.progress.lead'))->not->toContain(__('signup.page.progress.back_lead'));

    sbSend('GET', '/dang-ky');
    $session = app('session')->driver();
    $session->put(SignupWebsiteController::MADE, $made + ['proved' => now()->getTimestamp()]);
    $session->save();
    expect(sbText(sbPage()))->not->toContain(__('signup.page.progress.back_lead'));
});

it('counts the half hour of the link from the making of the account, however late the sign-up is answered again', function (): void {
    $token = spProved();
    sbAtWebsite($token);
    sbWebsite()->assertRedirect(route('signup.progress'));
    $first = sbMade();
    spRun(spJob($first['customer']));
    expect(sbPage()->getContent())->toContain('action="'.route('signup.handoff').'"');

    $this->travel(SignupHandoff::ISSUE_MINUTES + 1)->minutes();
    sbAtWebsite($token);
    sbWebsite()->assertRedirect(route('signup.progress'));

    expect(sbMade())->toBe($first)
        ->and(sbPage()->getContent())->not->toContain('action="'.route('signup.handoff').'"');
    sbSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'))
        ->assertSessionHas(SignupWebsiteController::NOTICE, 'handoff_refused');
});

it('answers a finished sign-up with the way in of its making, which a return since has ended', function (): void {
    $email = spEmail();
    $token = spProved($email);
    expect(spComplete($token)->ok())->toBeTrue();
    $this->travel(5)->minutes();
    sbReturn($email)->assertRedirect(route('signup.progress'));

    sbAtWebsite($token);
    sbWebsite()->assertRedirect(route('signup.progress'));

    sbStandsForNobody((string) $GLOBALS['sbSession']);
});

it('offers «Tạo lại website» and the change of name or address after a failed run (4f)', function (): void {
    config(['signup.support_phone' => '1900 6868', 'signup.support_url' => 'https://ho-tro.example.vn']);
    $email = spEmail();
    $customer = sbAccount($email);
    app(SignupProgress::class)->failed($customer, 'error');
    sbReturn($email);
    $page = sbPage();

    expect(sbText($page))->toContain(__('signup.page.progress.back_failed'))
        ->toContain(__('signup.page.progress.back_site', ['name' => 'Cơ khí Tân Phát', 'host' => 'tanphat.platform.test']))
        ->toContain(__('signup.page.progress.back_error'))
        ->toContain(__('signup.page.progress.make_again'))
        ->toContain(__('signup.page.progress.edit_first'))
        ->toContain(__('signup.page.progress.call_support'))
        ->toContain(__('signup.page.progress.support_request'))
        ->toContain($email)
        ->and($page->getContent())->toContain('href="'.e(route('signup.progress', ['website' => 1])).'"');

    sbSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])->assertRedirect(route('signup.progress'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 2);
    expect(sbText(sbPage()))->toContain(__('signup.page.progress.back_lead'));
});

it('changes the name and address before the website is made again, checked as step 3 checks them', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    app(SignupProgress::class)->failed($customer, 'error');
    sbReturn($email);

    $form = (string) sbPage('?website=1')->getContent();
    expect($form)->toContain('action="'.route('signup.retry').'"')
        ->toContain('value="Cơ khí Tân Phát"')->toContain('value="tanphat"')
        ->toContain(e($email));

    // refused: the same form again, with what was typed
    sbSend('POST', '/dang-ky/thu-lai', ['website' => '1', 'name' => 'Tân Phát Mới', 'slug' => 'a', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress', ['website' => 1]))->assertSessionHasErrors('slug');
    expect(sbPage('?website=1')->getContent())->toContain('value="Tân Phát Mới"')->toContain('aria-invalid="true"');

    sbSend('POST', '/dang-ky/thu-lai', ['website' => '1', 'name' => 'Tân Phát Mới', 'slug' => 'tanphatmoi', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress'));
    $job = spJob($customer);
    expect([$job->siteName, $job->hostname])->toBe(['Tân Phát Mới', 'tanphatmoi.platform.test']);
});

it('says there is no website once the run is forgotten, and makes the first one by the same form (4g)', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    $this->travel(SignupProgress::HOURS + 1)->hours();
    expect(spProgress($customer))->toBeNull();

    sbReturn($email)->assertRedirect(route('signup.progress'));
    $page = sbPage();
    expect(sbText($page))->toContain(__('signup.page.progress.none'))
        ->toContain(__('signup.page.progress.none_lead'))
        ->toContain(__('signup.page.progress.make_first'))
        ->toContain($email)
        ->and($page->getContent())->not->toContain('role="alert"');

    expect(sbPage('?website=1')->getContent())->toContain('action="'.route('signup.retry').'"');
    sbSend('POST', '/dang-ky/thu-lai', ['website' => '1', 'name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat2', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress'));
    spRun(spJob($customer));

    expect(spProgress($customer))->toMatchArray(['state' => SignupProgress::READY, 'hostname' => 'tanphat2.platform.test'])
        ->and(sbText(sbPage()))->toContain(__('signup.page.progress.ready'));
});

it('finishes a website left half made under its own name and address, never a second one', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    spRun(spJob($customer));
    $site = Domain::query()->where('hostname', 'tanphat.platform.test')->sole()->site_id;
    DB::connection('pgsql_admin')->table('sites')->where('id', $site)->update(['status' => 'provisioning']);
    app(SignupProgress::class)->forget($customer);

    sbReturn($email)->assertRedirect(route('signup.progress'));
    $page = sbPage();
    expect(sbText($page))->toContain(__('signup.page.progress.back_failed'))
        ->toContain(__('signup.page.progress.back_site', ['name' => 'Cơ khí Tân Phát', 'host' => 'tanphat.platform.test']))
        ->not->toContain(__('signup.page.progress.edit_first'))
        ->and($page->getContent())->not->toContain('name="slug"');
    // nothing to choose: the form is not drawn
    expect(sbPage('?website=1')->getContent())->not->toContain('name="slug"');

    sbSend('POST', '/dang-ky/thu-lai')->assertRedirect(route('signup.progress'));
    $job = spJob($customer);
    expect([$job->siteName, $job->hostname])->toBe(['Cơ khí Tân Phát', 'tanphat.platform.test']);
    spRun($job);
    expect(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::READY)
        ->and(DB::table('sites')->where('tenant_id', Tenant::query()->where('ulid', $customer)->sole()->id)->count())->toBe(1);
});

it('finishes the website again after a second run that failed: nothing is asked for that it has already', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    sbHalfMade($customer);
    app(SignupProgress::class)->forget($customer);
    sbReturn($email)->assertRedirect(route('signup.progress'));
    sbSend('POST', '/dang-ky/thu-lai', sbRetryFields(sbPage()))->assertRedirect(route('signup.progress'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 2);

    foreach (['error' => 3, 'address' => 4] as $reason => $runs) {
        app(SignupProgress::class)->failed($customer, $reason);
        $page = sbPage();
        expect(sbText($page))->toContain(__('signup.page.progress.back_error'))
            ->toContain(__('signup.page.progress.back_site', ['name' => 'Cơ khí Tân Phát', 'host' => 'tanphat.platform.test']))
            ->and(sbRetryFields($page))->toBe([]);
        // a page drawn earlier may still send some: they are neither checked nor used
        sbSend('POST', '/dang-ky/thu-lai', $reason === 'error' ? sbRetryFields($page) : ['name' => 'Khác', 'slug' => 'khac', 'type' => ''])
            ->assertRedirect(route('signup.progress'))->assertSessionHasNoErrors();
        Queue::assertPushed(ProvisionSignupWebsite::class, $runs);
        $job = spJob($customer);
        expect([$job->siteName, $job->hostname])->toBe(['Cơ khí Tân Phát', 'tanphat.platform.test']);
    }

    spRun(spJob($customer));
    expect(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::READY)
        ->and(sbWebsites($customer))->toBe(1);
});

it('goes by the website there is when the run that failed was for another address', function (string $status): void {
    $email = spEmail();
    $customer = sbAccount($email);
    $input = app(SignupProgress::class)->input($customer);
    sbHalfMade($customer);
    sbReturn($email)->assertRedirect(route('signup.progress'));
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->where('hostname', 'tanphat.platform.test')->update(['hostname' => 'tanphat-moi.platform.test']);
    $admin->table('sites')->where('id', '>', 2)->update(['status' => $status]);
    app(SignupProgress::class)->queue($customer, (array) $input);
    app(SignupProgress::class)->failed($customer, 'error');
    expect(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::FAILED);
    // the script is told what the page shows
    sbSend('GET', '/dang-ky/tien-do', json: true)->assertOk()
        ->assertJsonPath('state', $status === 'active' ? SignupProgress::READY : SignupProgress::FAILED)
        ->assertJsonPath('reason', ['provisioning' => 'error', 'active' => null, 'paused' => 'paused'][$status])
        ->assertJsonPath('hostname', $status === 'paused' ? null : 'tanphat-moi.platform.test');
    $page = sbPage();
    // the owner, the websites, the website there is, then (for a new run) it again with its address
    expect(countQueries(fn () => sbPage()))->toBeLessThanOrEqual(5);

    if ($status === 'provisioning') {
        expect(sbText($page))->toContain('tanphat-moi.platform.test')->not->toContain('tanphat.platform.test')
            ->and(sbRetryFields($page))->toBe([]);
        sbSend('POST', '/dang-ky/thu-lai')->assertRedirect(route('signup.progress'));
        expect(spJob($customer)->hostname)->toBe('tanphat-moi.platform.test');
    } else {
        // no button that would be refused; an open one leads to its own sign-in page, without a hand-off
        $page->assertDontSee(route('signup.retry'), false)->assertDontSee(route('signup.handoff'), false);
        $status === 'active'
            ? $page->assertSee('https://tanphat-moi.platform.test/admin/login', false)
            : $page->assertSee(__('signup.page.progress.reason.paused'));
    }
    expect(sbWebsites($customer))->toBe(1);
})->with(['provisioning', 'active', 'paused']);

it('takes a run lost after it made its website, and never doubles one still alive', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    $input = app(SignupProgress::class)->input($customer);
    sbHalfMade($customer);
    app(SignupProgress::class)->queue($customer, (array) $input);
    app(SignupProgress::class)->running($customer);
    sbReturn($email)->assertRedirect(route('signup.progress'));

    // alive: the page waits for it, and a direct post makes no other
    expect(sbPage()->getContent())->toContain('data-su-poll')->not->toContain(route('signup.retry'));
    sbSend('POST', '/dang-ky/thu-lai')->assertRedirect(route('signup.progress'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
    expect(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::RUNNING);

    $this->travel(SignupProgress::STALE_MINUTES + 1)->minutes();
    $page = sbPage();
    expect(sbText($page))->toContain(__('signup.page.progress.make_again'))
        ->and(sbRetryFields($page))->toBe([]);
    sbSend('POST', '/dang-ky/thu-lai')->assertRedirect(route('signup.progress'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 2);
    $job = spJob($customer);
    expect([$job->siteName, $job->hostname])->toBe(['Cơ khí Tân Phát', 'tanphat.platform.test'])
        ->and(app(SignupProgress::class)->input($customer))->toBe($input);

    // the new run is the one alive now
    sbSend('POST', '/dang-ky/thu-lai')->assertRedirect(route('signup.progress'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 2);
    spRun($job);
    expect(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::READY)
        ->and(sbWebsites($customer))->toBe(1);
});

it('makes no other website while one of the customer is in the trash', function (?string $failed): void {
    $email = spEmail();
    $customer = sbAccount($email);
    sbHalfMade($customer);
    app(SignupProgress::class)->forget($customer);
    sbReturn($email)->assertRedirect(route('signup.progress'));
    DB::connection('pgsql_admin')->table('sites')->where('id', '>', 2)->update(['deleted_at' => now()]);
    if ($failed !== null) {
        app(SignupProgress::class)->queue($customer, spWebsite()->input(User::query()->sole()->id, 'vi'));
        app(SignupProgress::class)->failed($customer, $failed);
    }

    foreach ([[], ['name' => 'Tân Phát Mới', 'slug' => 'tanphatmoi', 'type' => 'corporate'], ['website' => '1', 'name' => 'Tân Phát Mới', 'slug' => 'tanphatmoi', 'type' => 'corporate']] as $fields) {
        sbSend('POST', '/dang-ky/thu-lai', $fields)->assertRedirect(route('signup.progress'))
            ->assertSessionHas(SignupWebsiteController::NOTICE, RetrySignupWebsite::REFUSED);
    }
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
    expect(sbWebsites($customer))->toBe(1);

    // and the page offers none
    $page = sbPage();
    expect(sbText($page))->toContain(__('signup.page.progress.reason.account_gone'))
        ->and($page->getContent())->not->toContain(route('signup.retry'));
})->with(['no record of the run' => [null], 'a failed run' => ['error']]);

it('says the trial was used when the email had one elsewhere meanwhile (4d)', function (): void {
    config(['signup.sign_in_url' => 'https://dang-nhap.example.vn']);
    $email = spEmail();
    sbAccount($email);
    $this->travel(SignupProgress::HOURS + 1)->hours();
    DB::transaction(fn () => app(TrialClaims::class)->claim(TrialClaimKind::Email, $email, 1, true));

    sbReturn($email)->assertRedirect(route('signup.progress'));
    $page = sbPage();
    expect(sbText($page))->toContain(__('signup.page.progress.failed_trial'))
        ->toContain(__('signup.page.progress.reason.trial_used'))
        ->toContain(__('signup.page.progress.other_account'))
        ->toContain($email)
        ->and($page->getContent())->not->toContain(route('signup.retry'));
});

it('never shows a website that is not the customer’s (4h)', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    app(SignupProgress::class)->ready($customer, 'SITEA000000000000000000001', 'a.test');
    sbReturn($email);

    $page = sbPage();
    expect(sbText($page))->toContain(__('signup.page.progress.failed_access'))
        ->toContain(__('signup.page.progress.reason.account_gone'))
        ->toContain($email)
        ->and($page->getContent())->not->toContain('a.test')->not->toContain('SITEA');
    $json = sbSend('GET', '/dang-ky/tien-do', json: true)->assertOk();
    expect($json->json('state'))->toBe(SignupProgress::FAILED)
        ->and($json->getContent())->not->toContain('a.test')->not->toContain('SITEA');
});

it('shows the ready website that finished after the return, and signs in once by its link (4b)', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    // long after the account was made: the fresh proof is what counts
    $this->travel(2)->hours();
    sbReturn($email);
    spRun(spJob($customer));

    expect(sbPage()->getContent())->toContain('action="'.route('signup.handoff').'"');
    expect((string) sbSend('POST', '/dang-ky/vao-quan-tri')->assertStatus(303)->headers->get('Location'))
        ->toStartWith('https://tanphat.platform.test/admin/signup/enter?token=');
});

it('refuses that link to an account with a second step, with its one link spent, or half an hour after the proof', function (Closure $given): void {
    $email = spEmail();
    $customer = sbAccount($email);
    sbReturn($email);
    spRun(spJob($customer));
    $given(User::query()->sole());

    sbSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'));
    expect(sbPage()->getContent())->not->toContain('action="'.route('signup.handoff').'"')
        ->toContain('href="https://tanphat.platform.test/admin/login"');
})->with([
    'a second step' => [fn (User $user) => $user->forceFill(['two_factor_confirmed_at' => now()])->save()],
    'spent' => [fn (User $user) => app(SignupHandoff::class)->claim($user)],
    'too late' => [fn () => test()->travel(SignupHandoff::ISSUE_MINUTES + 1)->minutes()],
]);

it('keeps today’s answer for every other account, and leaves it as it was', function (Closure $given): void {
    $email = spEmail();
    $customer = sbAccount($email);
    $user = User::query()->sole();
    $given($customer, $user);
    SocialIdentity::query()->create(['user_id' => $user->id, 'provider' => 'google', 'sub' => 'g-1', 'email' => $email]);
    $device = sbDevice($user->refresh());
    $before = (array) DB::table('users')->where('id', $user->id)->first();

    sbReturn($email)->assertRedirect('https://signup.test/dang-ky');
    expect((array) DB::table('users')->where('id', $user->id)->first())->toBe($before)
        ->and(Auth::validate(['email' => $email, 'password' => SP_PASSWORD]))->toBeTrue()
        ->and(sbSignedIn($user, $device))->toBeTrue()
        ->and(SocialIdentity::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(sbMade())->toBeNull()
        ->and(sbText(sbSend('GET', '/dang-ky')))->toContain(sbTakenText())
        ->and(DB::table('audit_logs')->where('action', ReopenSignup::AUDIT)->count())->toBe(0);
    sbSend('GET', '/dang-ky/tien-do')->assertNotFound();
})->with([
    'its website is open' => [fn (string $customer) => spRun(spJob($customer))],
    'its website is in the trash' => [function (string $customer): void {
        spRun(spJob($customer));
        DB::connection('pgsql_admin')->table('sites')->where('id', '>', 2)->update(['status' => 'provisioning', 'deleted_at' => now()]);
    }],
    'its website was paused after it was open' => [function (string $customer): void {
        spRun(spJob($customer));
        DB::connection('pgsql_admin')->table('sites')->where('id', '>', 2)->update(['status' => 'paused']);
    }],
    'its website was suspended' => [function (string $customer): void {
        spRun(spJob($customer));
        DB::connection('pgsql_admin')->table('sites')->where('id', '>', 2)->update(['status' => 'suspended']);
    }],
    'the customer is suspended' => [fn (string $customer) => DB::connection('pgsql_admin')->table('tenants')->where('ulid', $customer)->update(['status' => 'suspended'])],
    'the customer is removed' => [fn (string $customer) => DB::connection('pgsql_admin')->table('tenants')->where('ulid', $customer)->update(['deleted_at' => now()])],
    'it owns two customers' => [fn (string $customer, User $user) => DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $user->id])],
    'it has two websites' => [function (string $customer): void {
        sbHalfMade($customer);
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)
            ->update(['status' => 'provisioning', 'tenant_id' => Tenant::query()->where('ulid', $customer)->sole()->id]);
    }],
    'it owns none' => [fn (string $customer) => DB::connection('pgsql_admin')->table('tenants')->where('ulid', $customer)->update(['owner_user_id' => null])],
    'it works for the platform' => [fn (string $customer, User $user) => sbRole($user, PermissionRegistry::PLATFORM_TEAM_ID)],
    'it is a member of another website' => [fn (string $customer, User $user) => sbRole($user, 1)],
    'it was not made at sign-up' => [fn (string $customer, User $user) => DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update(['terms_accepted_at' => null, 'terms_version' => null])],
]);

it('opens step 4 for a website its own run closed, with the reason', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    spRun(spJob($customer));
    DB::connection('pgsql_admin')->table('sites')->where('id', '>', 2)->update(['status' => 'paused']);
    spFailedAfterRun($customer, 'unchecked');

    sbReturn($email)->assertRedirect(route('signup.progress'));
    $page = sbPage();
    expect(sbText($page))->toContain(__('signup.page.progress.reason.unchecked'))->toContain($email)
        ->and($page->getContent())->not->toContain(route('signup.retry'));
});

it('lets only the later of two browsers that came back go on, with one website', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    $this->travel(SignupProgress::HOURS + 1)->hours();

    sbReturn($email)->assertRedirect(route('signup.progress'));
    $first = (string) $GLOBALS['sbSession'];
    sbPage();
    $this->travel(PendingSignups::RESEND_SECONDS + 1)->seconds();
    sbReturn($email)->assertRedirect(route('signup.progress'));
    $second = (string) $GLOBALS['sbSession'];

    sbStandsForNobody($first);

    $GLOBALS['sbSession'] = $second;
    foreach (['mot', 'hai'] as $slug) {
        sbSend('POST', '/dang-ky/thu-lai', ['website' => '1', 'name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat-'.$slug, 'type' => 'corporate'])
            ->assertRedirect(route('signup.progress'));
    }
    // the first sign-up's own run, then the one of the later browser: its second press makes no other
    Queue::assertPushed(ProvisionSignupWebsite::class, 2);
    expect(spJob($customer)->hostname)->toBe('tanphat-mot.platform.test')
        ->and(sbText(sbPage()))->toContain('tanphat-mot.platform.test');
});

it('gives the admin of the ready website to the browser of the newest proof alone', function (): void {
    $email = spEmail();
    sbAtWebsite(spProved($email));
    sbWebsite()->assertRedirect(route('signup.progress'));
    $customer = sbMade()['customer'];
    $first = (string) $GLOBALS['sbSession'];
    sbPage();
    $this->travel(PendingSignups::RESEND_SECONDS + 1)->seconds();
    sbReturn($email)->assertRedirect(route('signup.progress'));
    $second = (string) $GLOBALS['sbSession'];
    spRun(spJob($customer));

    sbStandsForNobody($first);

    // and the first one's try has spent nothing of the second one's
    $GLOBALS['sbSession'] = $second;
    sbOpensAdmin(User::query()->sole());
});

it('keeps two browsers of the same first sign-up, and the tab of step 4 after its owner signed in', function (): void {
    $token = spProved();
    $browsers = [];
    foreach ([1, 2] as $n) {
        sbAtWebsite($token);
        sbWebsite()->assertRedirect(route('signup.progress'));
        $browsers[] = (string) $GLOBALS['sbSession'];
    }
    $user = User::query()->sole();
    spRun(spJob(sbMade()['customer']));

    $GLOBALS['sbSession'] = $browsers[0];
    sbOpensAdmin($user);
    // as signing out does
    $user->fresh()?->forceFill(['remember_token' => Str::random(60)])->save();

    foreach ($browsers as $browser) {
        $GLOBALS['sbSession'] = $browser;
        expect(sbText(sbPage()))->toContain(__('signup.page.progress.ready'));
    }
});

it('ends the browser of a sign-up once the password is reset by «Quên mật khẩu»', function (): void {
    fakePwnedVerifier();
    $email = spEmail();
    sbAtWebsite(spProved($email));
    sbWebsite()->assertRedirect(route('signup.progress'));
    $browser = (string) $GLOBALS['sbSession'];
    spRun(spJob(sbMade()['customer']));
    expect(sbPage()->getContent())->toContain('action="'.route('signup.handoff').'"');

    $user = User::query()->sole();
    $link = ['token' => Password::createToken($user), 'email' => $email];
    app(Tenancy::class)->enter(Domain::query()->where('hostname', 'tanphat.platform.test')->sole()->site_id, fn () => Livewire::withQueryParams($link)->test(ResetPassword::class)
        ->set('password', SB_NEW_PASSWORD)->set('password_confirmation', SB_NEW_PASSWORD)
        ->call('resetPassword')->assertHasNoErrors()->assertSet('done', true));

    sbStandsForNobody($browser);
    expect(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeTrue();
});

it('ends the browser of a return once the email is given back to the address before it', function (): void {
    $old = spEmail();
    $customer = sbAccount($old);
    app(SignupProgress::class)->failed($customer, 'error');
    $new = spEmail();
    $user = User::query()->sole();
    $token = DB::transaction(function () use ($user, $old, $new): ?string {
        $user->forceFill(['email' => $new, 'email_verified_at' => now()])->save();

        return app(EmailChangeReversals::class)->issue($user, $old, $new);
    });
    $this->travel(5)->minutes();
    sbReturn($new)->assertRedirect(route('signup.progress'));
    $browser = (string) $GLOBALS['sbSession'];
    expect(sbPage()->getContent())->toContain('action="'.route('signup.retry').'"');

    expect(app(EmailChangeReversals::class)->use((string) $token))->not->toBeNull()
        ->and($user->fresh()?->email)->toBe($old);

    sbStandsForNobody($browser);
});

it('changes nothing for a proof older than the account’s newest one', function (): void {
    $email = spEmail();
    $left = spProved($email);
    $this->travel(PendingSignups::RESEND_SECONDS + 1)->seconds();
    sbAccount($email);
    $user = User::query()->sole();
    $user->forceFill(['password' => SB_NEW_PASSWORD, 'remember_token' => 'before'])->save();
    SocialIdentity::query()->create(['user_id' => $user->id, 'provider' => 'google', 'sub' => 'g-1', 'email' => $email]);
    $device = sbDevice($user->refresh());
    $link = Password::createToken($user);
    $before = (array) DB::table('users')->first();

    sbAtWebsite($left);
    sbWebsite('ten-khac')->assertStatus(303)->assertRedirect(route('signup.start'));

    expect(sbMade())->toBeNull()
        ->and(app('session')->driver()->has(SignupController::VERIFIED))->toBeFalse()
        ->and(sbText(sbSend('GET', '/dang-ky')))->toContain(sbTakenText())
        ->and((array) DB::table('users')->first())->toBe($before)
        ->and(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeTrue()
        ->and(sbSignedIn($user, $device))->toBeTrue()
        ->and(Password::tokenExists($user, $link))->toBeTrue()
        ->and(SocialIdentity::query()->where('user_id', $user->id)->pluck('sub')->all())->toBe(['g-1'])
        ->and(DB::table('audit_logs')->where('action', ReopenSignup::AUDIT)->count())->toBe(0);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('keeps a password reset by «Quên mật khẩu» from a sign-up proved before the reset', function (?string $verified): void {
    fakePwnedVerifier();
    $email = spEmail();
    sbAccount($email);
    $user = User::query()->sole();
    $this->travel(PendingSignups::RESEND_SECONDS + 1)->seconds();
    $left = spProved($email);
    $this->travel(1)->minutes();
    if ($verified === null) {
        $user->forceFill(['email_verified_at' => null])->save();
    }

    $link = ['token' => Password::createToken($user), 'email' => $email];
    $reset = now()->getTimestamp();
    // on the console's page: no website is entered, and the account is no member of another customer's
    Livewire::withQueryParams($link)->test(ResetPassword::class)
        ->set('password', SB_NEW_PASSWORD)->set('password_confirmation', SB_NEW_PASSWORD)
        ->call('resetPassword')->assertHasNoErrors()->assertSet('done', true);
    $dated = $user->refresh()->email_verified_at?->getTimestamp();
    if ($verified === null) {
        expect($dated)->toBeNull();   // a reset says nothing of an email nobody proved

        return;
    }

    expect($dated)->toBeGreaterThanOrEqual($reset);
    sbAtWebsite($left);
    sbWebsite('ten-khac')->assertStatus(303)->assertRedirect(route('signup.start'));
    expect(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeTrue();
})->with(['a proved email' => 'yes', 'an email nobody proved' => null]);

it('dates the proof of a code by its mail: a reset between the mail and the typing is newer', function (): void {
    fakePwnedVerifier();
    $email = spEmail();
    sbAccount($email);
    $user = User::query()->sole();

    $GLOBALS['sbSession'] = null;
    sbSend('GET', '/dang-ky')->assertOk();
    sbSend('POST', '/dang-ky', ['name' => 'Tên Khác', 'email' => $email, 'phone' => '0909 999 999', 'password' => 'Mat-khau-khac-1234', 'terms' => '1'])
        ->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    $token = (string) app('session')->driver()->get(SignupController::TOKEN);
    $this->travel(5)->minutes();

    Livewire::withQueryParams(['token' => Password::createToken($user), 'email' => $email])->test(ResetPassword::class)
        ->set('password', SB_NEW_PASSWORD)->set('password_confirmation', SB_NEW_PASSWORD)
        ->call('resetPassword')->assertHasNoErrors()->assertSet('done', true);
    $this->travel(3)->minutes();

    sbSend('POST', '/dang-ky/xac-minh', ['code' => str_split(sbCode($email)), SignupController::FORM_KEY => SignupController::formKey($token)])
        ->assertSessionHasNoErrors();
    // the code was right: the page says the email has an account, as it does for anyone who proved it
    expect(sbText(sbSend('GET', '/dang-ky')))->toContain(sbTakenText())
        ->and(sbMade())->toBeNull()
        ->and(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', ReopenSignup::AUDIT)->count())->toBe(0);
});

it('starts no run for a browser whose account changed hands while it pressed «Thử lại»', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    sbReturn($email)->assertRedirect(route('signup.progress'));
    app(SignupProgress::class)->failed($customer, 'error');
    $runs = Queue::pushed(ProvisionSignupWebsite::class)->count();

    // committed by someone else just as this press takes the customer's row
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($email, &$done): void {
        if (! $done && str_contains($query->sql, 'for no key update') && str_contains($query->sql, '"owner_user_id"')) {
            $done = true;
            DB::connection('pgsql_admin')->table('users')->where('email', $email)->update(['email_verified_at' => now()->addMinute()]);
        }
    });
    sbSend('POST', '/dang-ky/thu-lai')->assertRedirect(route('signup.progress'));

    expect($done)->toBeTrue()
        ->and(Queue::pushed(ProvisionSignupWebsite::class)->count())->toBe($runs);
});

it('takes a proof of the same second as the newest one or a later one, and dates the account by it', function (): void {
    $email = spEmail();
    sbAccount($email);
    $newest = (int) User::query()->sole()->email_verified_at?->getTimestamp();
    $return = fn (int $provedAt): ?array => app(ReopenSignup::class)->handle($email, ReopenSignup::BY_CODE, $provedAt, SB_NEW_PASSWORD, null);
    $dated = fn (): ?int => User::query()->sole()->email_verified_at?->getTimestamp();

    expect($return($newest - 1))->toBeNull()
        ->and(Auth::validate(['email' => $email, 'password' => SP_PASSWORD]))->toBeTrue()
        ->and($return($newest))->not->toBeNull()
        ->and($dated())->toBe($newest)
        ->and(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeTrue()
        ->and($return($newest + 60))->not->toBeNull()
        ->and($dated())->toBe($newest + 60)
        ->and($return($newest + 59))->toBeNull();
});

it('takes a browser left at step 3 to step 4 when the account was made in another one by an earlier proof', function (): void {
    $email = spEmail();
    $earlier = spProved($email);
    $this->travel(PendingSignups::RESEND_SECONDS + 1)->seconds();
    $left = spProved($email);
    $provedAt = app(PendingSignups::class)->provedAt($left);
    $this->travel(2)->minutes();
    // made after both proofs: what counts is when each email was proved, not when the account was made
    $customer = (string) spComplete($earlier)->customer;
    User::query()->sole()->forceFill(['password' => SB_NEW_PASSWORD])->save();

    sbAtWebsite($left);
    sbWebsite('ten-khac')->assertStatus(303)->assertRedirect(route('signup.progress'));

    expect(sbMade()['customer'] ?? null)->toBe($customer)
        ->and(sbMade()['returned'] ?? null)->toBeTrue()
        ->and(User::query()->sole()->email_verified_at?->getTimestamp())->toBe($provedAt)
        // the password this browser's sign-up was made with
        ->and(Auth::validate(['email' => $email, 'password' => SP_PASSWORD]))->toBeTrue()
        ->and(app('session')->driver()->has(SignupController::VERIFIED))->toBeFalse();
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
    expect(User::query()->count())->toBe(1);

    // the email was proved a few minutes ago: the ready website still opens by its link
    spRun(spJob($customer));
    expect(sbPage()->getContent())->toContain('action="'.route('signup.handoff').'"');
});

it('counts the half hour of that link from the proof of the email, not from the return', function (): void {
    $email = spEmail();
    $earlier = spProved($email);
    $this->travel(PendingSignups::RESEND_SECONDS + 1)->seconds();
    $left = spProved($email);
    $customer = (string) spComplete($earlier)->customer;
    $this->travel(40)->minutes();

    // the proof is 40 minutes old, the sign-up itself still there
    sbAtWebsite($left);
    sbWebsite('ten-khac')->assertRedirect(route('signup.progress'));
    $made = sbMade();
    expect($made['at'])->toBe(now()->getTimestamp())
        ->and($made['at'] - $made['proved'])->toBeGreaterThanOrEqual(40 * 60)
        ->and(app(PendingSignups::class)->provedAt($left))->toBeNull();
    // greeted as someone who came back all the same; the run queued 40 minutes ago was lost on the way
    expect(sbText(sbPage()))->toContain(__('signup.page.progress.back_failed'));

    spRun(spJob($customer));
    expect(sbPage()->getContent())->not->toContain('action="'.route('signup.handoff').'"')
        ->toContain('href="https://tanphat.platform.test/admin/login"');
    sbSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'))
        ->assertSessionHas(SignupWebsiteController::NOTICE, 'handoff_refused');
});

it('undoes a return the store of sessions does not answer, and finishes it on the next press by the same proof', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    $user = User::query()->sole();
    $user->forceFill(['remember_token' => 'before'])->save();
    SocialIdentity::query()->create(['user_id' => $user->id, 'provider' => 'google', 'sub' => 'g-1', 'email' => $email]);
    $device = sbDevice($user->refresh());
    $link = Password::createToken($user);
    $before = (array) DB::table('users')->first();

    $store = app('session.store');
    $real = $store->getHandler();
    // that one session cannot be ended; the browser's own go on
    $store->setHandler(new class($real, $device) implements SessionHandlerInterface
    {
        public function __construct(private SessionHandlerInterface $inner, private string $stuck) {}

        public function close(): bool
        {
            return $this->inner->close();
        }

        public function destroy(string $id): bool
        {
            return $id === $this->stuck ? throw new RuntimeException('the store went away') : $this->inner->destroy($id);
        }

        public function gc(int $max_lifetime): int|false
        {
            return $this->inner->gc($max_lifetime);
        }

        public function open(string $path, string $name): bool
        {
            return $this->inner->open($path, $name);
        }

        public function read(string $id): string|false
        {
            return $this->inner->read($id);
        }

        public function write(string $id, string $data): bool
        {
            return $this->inner->write($id, $data);
        }
    });
    try {
        sbReturn($email)->assertRedirect('https://signup.test/dang-ky')
            ->assertSessionHasErrors(['code' => __('signup.page.error.check_failed')]);
    } finally {
        $store->setHandler($real);
    }
    expect((array) DB::table('users')->first())->toBe($before)
        ->and(Auth::validate(['email' => $email, 'password' => SP_PASSWORD]))->toBeTrue()
        ->and(Password::tokenExists($user, $link))->toBeTrue()
        ->and(SocialIdentity::query()->pluck('sub')->all())->toBe(['g-1'])
        ->and(sbMade())->toBeNull()
        ->and(DB::table('audit_logs')->where('action', ReopenSignup::AUDIT)->count())->toBe(0);

    $token = (string) app('session')->driver()->get(SignupController::TOKEN);
    $provedAt = app(PendingSignups::class)->provedAt($token);
    $this->travel(2)->minutes();
    sbSend('POST', '/dang-ky/xac-minh', ['code' => str_split(sbCode($email)), SignupController::FORM_KEY => SignupController::formKey($token)])
        ->assertRedirect(route('signup.progress'));
    // by the proof of two minutes ago, not by this press
    expect(User::query()->sole()->email_verified_at?->getTimestamp())->toBe($provedAt)
        ->and(sbMade()['customer'] ?? null)->toBe($customer)
        ->and(sbMade()['proved'] ?? null)->toBe($provedAt)
        ->and($provedAt)->toBeLessThanOrEqual(now()->getTimestamp() - 120)
        ->and(Auth::validate(['email' => $email, 'password' => SB_NEW_PASSWORD]))->toBeTrue();
});

it('opens nothing when the account’s email moved on between the look and the lock', function (): void {
    $email = spEmail();
    sbAccount($email);
    $moved = spEmail();
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($email, $moved, &$done): void {
        if (! $done && str_contains($query->sql, 'for no key update') && str_contains($query->sql, '"owner_user_id"')) {
            $done = true;
            DB::connection('pgsql_admin')->table('users')->where('email', $email)->update(['email' => $moved]);
        }
    });

    sbReturn($email)->assertRedirect('https://signup.test/dang-ky');

    expect($done)->toBeTrue()
        ->and(sbMade())->toBeNull()
        ->and(User::query()->sole()->email)->toBe($moved)
        ->and(Auth::validate(['email' => $moved, 'password' => SP_PASSWORD]))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', ReopenSignup::AUDIT)->count())->toBe(0);
});

it('says to wait after many presses, and keeps what was typed', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    app(SignupProgress::class)->failed($customer, 'error');
    sbReturn($email);
    foreach (range(1, RetrySignupWebsite::PER_ACCOUNT) as $n) {
        SignupStore::limiter()->hit('signup:retry:'.$customer, RetrySignupWebsite::WINDOW);
    }

    sbSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])->assertRedirect(route('signup.progress'));
    expect(sbText(sbPage()))->toContain(__('signup.page.progress.notice.throttled'));

    sbSend('POST', '/dang-ky/thu-lai', ['website' => '1', 'name' => 'Tân Phát Mới', 'slug' => 'tanphatmoi', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress', ['website' => 1]));
    $form = sbPage('?website=1');
    expect(sbText($form))->toContain(__('signup.page.progress.notice.throttled'))
        ->and($form->getContent())->toContain('value="Tân Phát Mới"')->toContain('value="tanphatmoi"');

    // the count of all posts of the network refuses it the same way
    config(['signup.posts_per_ip_per_minute' => 1]);
    sbSend('POST', '/dang-ky/thu-lai', ['website' => '1', 'name' => 'Tên thứ ba', 'slug' => 'tenthuba', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress', ['website' => 1]));
    expect(sbPage('?website=1')->getContent())->toContain('value="Tên thứ ba"');
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('forgets the account in this browser only on «Đăng xuất»', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    sbReturn($email);
    $old = $GLOBALS['sbSession'];

    sbSend('POST', '/dang-ky/dang-xuat')->assertStatus(303)->assertRedirect('https://signup.test/dang-ky');

    expect($GLOBALS['sbSession'])->not->toBe($old)
        ->and(sbMade())->toBeNull();
    sbSend('GET', '/dang-ky/tien-do')->assertNotFound();
    // the session it had is gone too
    $GLOBALS['sbSession'] = $old;
    sbSend('GET', '/dang-ky/tien-do')->assertNotFound();
    // the account, its customer and its run stay
    expect(User::query()->where('email', $email)->exists())->toBeTrue()
        ->and(spProgress($customer)['state'] ?? null)->toBe(SignupProgress::QUEUED);
});

it('sets no session cookie on an answer to a script, so one still on its way cannot undo «Đăng xuất»', function (): void {
    $email = spEmail();
    sbAccount($email);
    sbReturn($email);
    $made = sbMade();
    $old = $GLOBALS['sbSession'];
    foreach (['/dang-ky/tien-do', '/dang-ky/kiem-dia-chi?slug=tanphat2'] as $path) {
        expect(sbSend('GET', $path, json: true)->assertOk()->headers->getCookies())->toBe([], $path);
    }
    // the page itself does
    expect(sbPage()->getCookie(SignupHost::SESSION_COOKIE))->not->toBeNull();

    sbSend('POST', '/dang-ky/dang-xuat')->assertStatus(303);
    $new = $GLOBALS['sbSession'];
    expect($new)->not->toBe($old);
    // what an answer on its way leaves behind: the old session, saved once more under its old id
    $GLOBALS['sbSession'] = $old;
    sbSend('GET', '/dang-ky');
    $session = app('session')->driver();
    $session->put(SignupWebsiteController::MADE, $made);
    $session->save();
    $late = sbSend('GET', '/dang-ky/tien-do', json: true)->assertOk();
    expect($late->headers->getCookies())->toBe([]);

    // so the browser goes on with its new session, which stands for nobody
    $GLOBALS['sbSession'] = $new;
    sbSend('GET', '/dang-ky/tien-do')->assertNotFound();
});

it('draws the cards of a return within a small number of queries', function (): void {
    $email = spEmail();
    $customer = sbAccount($email);
    app(SignupProgress::class)->failed($customer, 'error');
    sbReturn($email);
    // the owner, and whether a website exists
    expect(countQueries(fn () => sbPage()))->toBeLessThanOrEqual(2);
    // a key of the trial claims is recorded the first time it is used, once for the platform
    app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, $email);
    // no record left: the owner, the websites, the check of the claim keys, and the claims of the email
    app(SignupProgress::class)->forget($customer);
    expect(countQueries(fn () => sbPage()))->toBeLessThanOrEqual(4);
});
