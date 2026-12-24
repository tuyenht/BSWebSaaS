<?php

use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Signup\Http\Controllers\SignupController;
use App\Modules\Signup\Http\Controllers\SignupWebsiteController;
use App\Modules\Signup\Jobs\ProvisionSignupWebsite;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupHandoff;
use App\Modules\Signup\Support\SignupMade;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStore;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\SignupHost;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * The pages of steps 3 and 4 on the sign-up host (board c-dang-ky-tao-website, 3b and 4a–4c): the form
 * of the first website for a proved sign-up, then the page for the state of the run that makes it,
 * with «Thử lại» only for a failure a new run may get past and «Mở trang quản trị» only once the
 * website is ready. Server-drawn under the host's strict content policy; signup.js only asks for the
 * state (JSON) and checks the address while typing. Nothing names a database id.
 */

require_once __DIR__.'/SignupProvisionerHelpers.php';

beforeEach(function (): void {
    spSetUp();
    config(['signup.support_phone' => null, 'signup.support_url' => null, 'signup.sign_in_url' => null]);
    $GLOBALS['wpSession'] = null;
});

afterEach(function (): void {
    spReset();
});

/** A request on the sign-up host that keeps its session from one request to the next, as a browser does. */
function wpSend(string $method, string $path, array $data = [], bool $json = false): TestResponse
{
    $test = test();
    app('session')->driver()->flush();
    $test->withServerVariables(['REMOTE_ADDR' => SP_IP]);
    if (is_string($GLOBALS['wpSession'])) {
        $test->withCookie(SignupHost::SESSION_COOKIE, $GLOBALS['wpSession']);
    } else {
        (fn () => $this->defaultCookies = [])->call($test->target);
    }
    $headers = $json ? ['Accept' => 'application/json'] : [];
    $response = $method === 'GET'
        ? $test->get('https://signup.test'.$path, $headers)
        : $test->post('https://signup.test'.$path, $data, $headers);

    $id = $response->getCookie(SignupHost::SESSION_COOKIE)?->getValue();
    if (is_string($id) && $id !== '') {
        $GLOBALS['wpSession'] = $id;
    }

    return $response;
}

function wpSessionPut(string $key, mixed $value): void
{
    if (! is_string($GLOBALS['wpSession'])) {
        wpSend('GET', '/dang-ky')->assertOk();
    }
    $session = app('session')->driver();
    $session->flush();
    $session->setId((string) $GLOBALS['wpSession']);
    $session->start();
    $session->put($key, $value);
    $session->save();
}

function wpProved(): string
{
    $token = spProved();
    wpSessionPut(SignupController::VERIFIED, $token);

    return $token;
}

/** @param  array<string, string>  $overrides */
function wpComplete(array $overrides = []): TestResponse
{
    return wpSend('POST', '/dang-ky/website', $overrides + ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate']);
}

/** The customer made in this browser (its ulid), after a successful step 3. */
function wpCustomer(): string
{
    return (string) app('session')->driver()->get(SignupWebsiteController::MADE)['customer'];
}

/** A browser whose account is made and whose website is waiting in the (faked) queue. */
function wpMade(): string
{
    Queue::fake();
    wpProved();
    wpComplete()->assertStatus(303)->assertRedirect(route('signup.progress'));

    return wpCustomer();
}

function wpPage(): TestResponse
{
    return wpSend('GET', '/dang-ky/tien-do')->assertOk();
}

/** The page as a reader sees it: no tags, entities decoded, spaces folded. */
function wpText(TestResponse $response): string
{
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $response->getContent()))));
}

/** No attribute of the page (a value, a link, a form address, a data- field) names one of these ids. */
function wpNoIds(TestResponse $response, int ...$ids): void
{
    $html = (string) $response->getContent();
    foreach ($ids as $id) {
        expect(preg_match('/\b(?:value|href|action|data-[a-z-]+)="[^"]*(?<![\w.-])'.$id.'(?![\w.-])[^"]*"/', $html))->toBe(0, 'id '.$id);
    }
}

it('draws step 3 for a proved sign-up as board 3b has it, under the strict content policy', function (): void {
    wpProved();
    $page = wpSend('GET', '/dang-ky')->assertOk();
    $html = (string) $page->getContent();

    expect($html)->toContain(__('signup.page.step.of', ['step' => 3, 'total' => 3]))
        ->toContain('<h1 class="su-h">'.__('signup.page.website.title').'</h1>')
        ->toContain(__('signup.page.website.lead'))
        ->toContain('action="'.route('signup.website').'"')
        ->toContain('name="name"')->toContain(e(__('signup.page.website.name_hint')))
        ->toContain('<select id="su-type" name="type"')->toContain('<option value="corporate" selected>')
        ->toContain('name="slug"')->toContain('.platform.test</span>')
        ->toContain('data-check="'.route('signup.address').'"')
        ->toContain(e(__('signup.page.website.address_hint')))
        ->toContain(__('signup.page.website.submit'))
        ->not->toContain('name="code[]"')
        ->and(preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $html))->toBe(0)
        ->and($page->headers->get('Content-Security-Policy'))->toBe(StorefrontCsp::header());
});

it('draws step 3 again with what was typed and the error under its field', function (): void {
    wpProved();
    wpComplete(['slug' => 'Tân Phát'])->assertRedirect(route('signup.start'));
    $page = wpSend('GET', '/dang-ky')->assertOk();

    expect($page->getContent())->toContain('value="Cơ khí Tân Phát"')->toContain('value="Tân Phát"')
        ->toContain('aria-invalid="true"')
        ->and(wpText($page))->toContain(__('admin.psites.wz_err_sub_chars'));

    // an address another website holds: the board's words
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Công ty khác', siteName: 'Khác', hostname: 'khac.platform.test', ownerEmail: 'khac@example.test', ownerName: 'Người khác',
    ));
    wpComplete(['slug' => 'khac']);
    expect(wpText(wpSend('GET', '/dang-ky')))->toContain(__('signup.page.error.address_taken'));
    // the other website's owner only: step 3 made no account
    expect(User::query()->count())->toBe(1);
});

it('runs steps 3 and 4: the account and website made, 4a while it runs, 4b once ready, then the admin', function (): void {
    Queue::fake();
    wpProved();
    wpComplete()->assertStatus(303)->assertRedirect(route('signup.progress'));
    $customer = wpCustomer();

    // 4a: asks for the state until it changes; no step bar, no «Đã có tài khoản?» in the header
    $running = wpPage();
    expect($running->getContent())->toContain(e(__('signup.page.progress.making', ['name' => 'Cơ khí Tân Phát'])))
        ->toContain(__('signup.page.progress.lead'))
        ->toContain('role="progressbar"')
        ->toContain(e(__('signup.page.progress.preparing', ['host' => 'tanphat.platform.test'])))
        ->toContain('data-su-poll="'.route('signup.progress').'" data-state="queued"')
        ->not->toContain('su-stp')->not->toContain(__('signup.page.have_account'))
        ->not->toContain(route('signup.handoff'))->not->toContain(route('signup.retry'));
    // and the step-1 address leads here
    wpSend('GET', '/dang-ky')->assertStatus(303)->assertRedirect(route('signup.progress'));

    // the run ends: 4b
    app()->call([spJob($customer), 'handle']);
    $ready = wpPage();
    $user = User::query()->sole();
    expect($ready->getContent())->toContain('<h1 class="su-h">'.__('signup.page.progress.ready').'</h1>')
        ->toContain('href="https://tanphat.platform.test" target="_blank" rel="noopener">tanphat.platform.test</a>')
        ->toContain(e($user->email))
        ->toContain(e(__('signup.page.progress.first_steps')))
        ->toContain('action="'.route('signup.handoff').'"')
        ->not->toContain('data-su-poll');
    $tenant = Tenant::query()->where('owner_user_id', $user->id)->sole();
    wpNoIds($ready, $user->id, (int) $tenant->id, (int) Site::query()->where('tenant_id', $tenant->id)->sole()->id);

    // the browser follows the form's redirect only to an origin the page's policy names
    expect((string) $ready->headers->get('Content-Security-Policy'))->toContain("form-action 'self' https://tanphat.platform.test");

    $away = wpSend('POST', '/dang-ky/vao-quan-tri')->assertStatus(303);
    expect((string) $away->headers->get('Location'))->toStartWith('https://tanphat.platform.test/admin/signup/enter?token=');
});

it('says why the website is not made yet for every reason a run fails, and offers «Thử lại» only when a new run may get past it', function (string $reason, bool $retry): void {
    $customer = wpMade();
    app(SignupProgress::class)->failed($customer, $reason);

    $page = wpPage();
    $html = (string) $page->getContent();
    $why = match ($reason) {
        'address' => __('signup.page.progress.reason.address', ['host' => 'tanphat.platform.test']),
        default => __('signup.page.progress.reason.'.$reason),
    };

    $title = match ($reason) {
        'trial_used' => __('signup.page.progress.failed_trial'),
        'account_gone' => __('signup.page.progress.failed_access'),
        default => __('signup.page.progress.failed'),
    };
    $user = User::query()->sole();

    expect($html)->toContain('<h1 class="su-h">'.$title.'</h1>')
        // the account's email in the header of those two cards only
        ->and(str_contains($html, '<span class="su-hd__t">'.e($user->email).'</span>'))->toBe(in_array($reason, ['trial_used', 'account_gone'], true))
        ->and($html)
        ->toContain('role="alert"')
        ->and(wpText($page))->toContain($why)
        ->and(str_contains($html, 'action="'.route('signup.retry').'"'))->toBe($retry)
        ->and(str_contains($html, __('signup.page.progress.retry')))->toBe($retry)
        ->and($html)->not->toContain(route('signup.handoff'))
        ->and($html)->not->toContain('data-su-poll')
        // the address field only when the address must change
        ->and(str_contains($html, 'id="su-slug"'))->toBe($reason === 'address');
    if ($retry) {
        expect($html)->toContain('name="name" value="Cơ khí Tân Phát"')->toContain('value="tanphat"')->toContain('name="type" value="corporate"');
    }
    wpNoIds($page, $user->id, (int) Tenant::query()->where('owner_user_id', $user->id)->sole()->id);
})->with([
    'error' => ['error', true],
    'address' => ['address', true],
    'over_limit' => ['over_limit', false],
    'trial_used' => ['trial_used', false],
    'unchecked' => ['unchecked', false],
    'paused' => ['paused', false],
    'account_gone' => ['account_gone', false],
]);

it('shows the support links of 4c when they are set', function (): void {
    config(['signup.support_phone' => '1900 6868', 'signup.support_url' => 'https://ho-tro.example.vn']);
    $customer = wpMade();
    app(SignupProgress::class)->failed($customer, 'paused');

    expect(wpPage()->getContent())->toContain('href="tel:19006868">'.__('signup.page.progress.call_support').'</a>')
        ->toContain('href="https://ho-tro.example.vn">'.__('signup.page.progress.support_request').'</a>');
});

it('offers another account to an email that had its trial, where the sign-in page is set', function (): void {
    config(['signup.sign_in_url' => 'https://dang-nhap.example.vn']);
    app(SignupProgress::class)->failed(wpMade(), 'trial_used');

    // the button leaves this account first, then goes to that page
    $page = wpPage();
    expect($page->getContent())->toContain('<button type="submit" class="su-btn su-btn--o">'.__('signup.page.progress.other_account').'</button>')
        ->and((string) $page->headers->get('Content-Security-Policy'))->toContain("form-action 'self' https://dang-nhap.example.vn");
    wpSend('POST', '/dang-ky/dang-xuat', [SignupWebsiteController::OTHER_ACCOUNT => '1'])->assertStatus(303)->assertRedirect('https://dang-nhap.example.vn');
    wpSend('GET', '/dang-ky/tien-do')->assertNotFound();
});

it('hides a support or sign-in link that is not a web address, and a phone with no digits', function (string $url): void {
    config(['signup.support_phone' => 'gọi tổng đài', 'signup.support_url' => $url, 'signup.sign_in_url' => $url]);
    $customer = wpMade();
    app(SignupProgress::class)->failed($customer, 'paused');
    $html = (string) wpPage()->getContent();

    expect($html)->not->toContain('tel:')
        ->not->toContain(e($url))
        ->not->toContain(__('signup.page.progress.call_support'))
        ->not->toContain(__('signup.page.progress.support_request'));

    // «Đăng nhập tài khoản khác» (4d): no address, no button
    app(SignupProgress::class)->failed($customer, 'trial_used');
    expect((string) wpPage()->getContent())->not->toContain(e($url))
        ->not->toContain(__('signup.page.progress.other_account'));
})->with([
    'javascript:' => ['javascript:alert(1)'],
    'no scheme' => ['ho-tro.example.vn/yeu-cau'],
    'a path' => ['/ho-tro'],
    'another scheme' => ['data:text/html,hi'],
]);

it('hides the sign-in and reset links of steps 1 and 2 when they are not web addresses', function (): void {
    config(['signup.sign_in_url' => 'javascript:alert(1)', 'signup.password_reset_url' => 'dang-nhap.example.vn']);
    $html = (string) wpSend('GET', '/dang-ky')->assertOk()->getContent();

    expect($html)->not->toContain('javascript:')
        ->not->toContain('dang-nhap.example.vn')
        ->not->toContain(__('signup.page.have_account'));

    config(['signup.sign_in_url' => 'https://dang-nhap.example.vn']);
    $GLOBALS['wpSession'] = null;
    expect((string) wpSend('GET', '/dang-ky')->getContent())->toContain('href="https://dang-nhap.example.vn"');
});

it('treats a run lost on the way as failed, so «Thử lại» takes it', function (): void {
    wpMade();
    $this->travel(SignupProgress::STALE_MINUTES + 1)->minutes();

    $page = wpPage();
    expect($page->getContent())->toContain(route('signup.retry'))
        ->and(wpText($page))->toContain(__('signup.page.progress.reason.error'));
    expect(wpSend('GET', '/dang-ky/tien-do', json: true)->json('stale'))->toBeTrue();

    wpSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])->assertRedirect(route('signup.progress'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 2);
    expect(wpPage()->getContent())->toContain('data-state="queued"');
});

it('asks for another address on 4c when the one asked for was taken, and says so under it', function (): void {
    $customer = wpMade();
    app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'Công ty khác', siteName: 'Tân Phát khác', hostname: 'tanphat.platform.test', ownerEmail: 'khac@example.test', ownerName: 'Người khác',
    ));
    app(SignupProgress::class)->failed($customer, 'address');

    wpSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress'))->assertSessionHasErrors('slug');
    $page = wpPage();
    expect($page->getContent())->toContain('id="su-slug"')->toContain('value="tanphat"')
        ->and(wpText($page))->toContain(__('signup.page.error.address_taken'));

    wpSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat-hcm', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress'))->assertSessionHasNoErrors();
    Queue::assertPushed(ProvisionSignupWebsite::class, 2);
    expect(wpPage()->getContent())->toContain('data-state="queued"');
});

it('says what a retry came to: too many, or not possible now', function (string $notice): void {
    $customer = wpMade();
    app(SignupProgress::class)->failed($customer, 'error');
    wpSessionPut(SignupWebsiteController::NOTICE, $notice);
    $session = app('session')->driver();
    $session->flash(SignupWebsiteController::NOTICE, $notice);
    $session->save();

    expect(wpText(wpPage()))->toContain(__('signup.page.progress.notice.'.$notice));
})->with(['throttled', 'refused']);

it('offers the one-time sign-in only on 4b, and the website’s own sign-in page once it may not be issued', function (): void {
    $customer = wpMade();

    // 4a and 4c: no «Mở trang quản trị»
    expect(wpPage()->getContent())->not->toContain(__('signup.page.progress.open_admin'));
    app(SignupProgress::class)->failed($customer, 'error');
    expect(wpPage()->getContent())->not->toContain(__('signup.page.progress.open_admin'));

    // 4b, then refused (the account's one link was used elsewhere): the message, and a plain link
    app(SignupProgress::class)->queue($customer, spWebsite()->input(User::query()->sole()->id, 'vi'));
    spRun(spJob($customer));
    app(SignupHandoff::class)->claim(User::query()->sole());
    expect(wpPage()->getContent())->toContain('action="'.route('signup.handoff').'"');
    wpSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'));
    $refused = wpPage();
    expect(wpText($refused))->toContain(__('signup.handoff.invalid'))
        ->and($refused->getContent())->not->toContain('action="'.route('signup.handoff').'"')
        ->toContain('href="https://tanphat.platform.test/admin/login">'.__('signup.page.progress.open_admin').'</a>');

    // half an hour after the account was made: the link from the start
    $this->travel(SignupHandoff::ISSUE_MINUTES + 1)->minutes();
    expect((string) wpPage()->headers->get('Content-Security-Policy'))->toContain("form-action 'self'")->not->toContain('platform.test');
    expect(wpPage()->getContent())->not->toContain('action="'.route('signup.handoff').'"')
        ->toContain('href="https://tanphat.platform.test/admin/login"');
});

it('shows step 4 only to the browser that made the account, and sends one naming another account’s customer to step 1', function (): void {
    wpMade();
    $mine = $GLOBALS['wpSession'];
    $made = app('session')->driver()->get(SignupWebsiteController::MADE);

    $GLOBALS['wpSession'] = null;
    wpSend('GET', '/dang-ky/tien-do')->assertNotFound();
    wpSend('GET', '/dang-ky/tien-do', json: true)->assertNotFound()->assertExactJson(['state' => 'unknown']);

    $other = User::factory()->create();
    $GLOBALS['wpSession'] = $mine;
    wpSessionPut(SignupWebsiteController::MADE, ['user' => $other->id, 'stamp' => SignupMade::stampOf($other)] + $made);
    wpSend('GET', '/dang-ky/tien-do')->assertStatus(303)->assertRedirect(route('signup.start'));
    wpSend('GET', '/dang-ky/tien-do', json: true)->assertNotFound();

    // the step-1 address drops a pair its account does not own and starts again
    wpSend('GET', '/dang-ky')->assertOk()->assertSee(__('signup.page.account.title'));
    expect(app('session')->driver()->has(SignupWebsiteController::MADE))->toBeFalse();
});

it('names no database id in the progress JSON', function (): void {
    $customer = wpMade();
    $json = wpSend('GET', '/dang-ky/tien-do', json: true)->assertOk()->json();

    expect(array_keys($json))->toBe(['state', 'reason', 'site', 'hostname', 'input', 'notice', 'stale'])
        ->and(array_keys($json['input']))->toBe(['name', 'slug', 'type', 'template'])
        ->and($json['state'])->toBe('queued');

    app()->call([spJob($customer), 'handle']);
    $json = wpSend('GET', '/dang-ky/tien-do', json: true)->json();
    $site = Site::query()->where('ulid', $json['site'])->sole();
    expect($json['site'])->toBe($site->ulid)
        ->and(json_encode($json))->not->toMatch('/:\s*'.$site->id.'\b/')
        ->and(json_encode($json))->not->toMatch('/:\s*'.User::query()->sole()->id.'\b/');
});

it('checks «Địa chỉ xem thử» while typing, only at step 3 or 4, and counts the checks per network', function (): void {
    $check = fn (string $slug): TestResponse => wpSend('GET', '/dang-ky/kiem-dia-chi?slug='.rawurlencode($slug), json: true);

    // no sign-up in this browser
    $check('tanphat')->assertNotFound();

    wpProved();
    $check('tanphat')->assertOk()->assertExactJson(['ok' => true, 'message' => __('signup.page.website.address_ok')]);
    $check('Tân Phát')->assertOk()->assertExactJson(['ok' => false, 'message' => __('admin.psites.wz_err_sub_chars')]);
    $check('www')->assertOk()->assertExactJson(['ok' => false, 'message' => __('signup.page.error.address_taken')]);

    SignupStore::limiter()->clear('signup:address:'.app(PendingSignups::class)->network(SP_IP));
    for ($i = 0; $i < SignupWebsiteController::ADDRESS_CHECKS_PER_MINUTE; $i++) {
        $check('tanphat')->assertOk();
    }
    $check('tanphat')->assertStatus(429)->assertJson(['ok' => null, 'message' => __('signup.page.error.too_fast')]);
    $this->travel(61)->seconds();
    $check('tanphat')->assertOk();
});

it('checks no address for a proof that expired, nor for a session at step 2', function (): void {
    $check = fn (): TestResponse => wpSend('GET', '/dang-ky/kiem-dia-chi?slug=tanphat', json: true);

    // step 2: the sign-up started, its code not proved
    wpSessionPut(SignupController::TOKEN, spProved());
    $check()->assertNotFound()->assertExactJson(['ok' => false]);

    // step 3, then the proof expires
    $GLOBALS['wpSession'] = null;
    wpProved();
    $check()->assertOk();
    $this->travel(PendingSignups::PENDING_MINUTES + 1)->minutes();
    $check()->assertNotFound()->assertExactJson(['ok' => false]);
});

it('marks the progress page and its JSON as two answers of one address, and never keeps the JSON', function (): void {
    wpMade();

    $page = wpPage();
    expect($page->headers->get('Vary'))->toContain('Accept')
        ->and($page->headers->get('Content-Type'))->toContain('text/html');

    $json = wpSend('GET', '/dang-ky/tien-do', json: true)->assertOk();
    expect($json->headers->get('Vary'))->toContain('Accept')
        ->and($json->headers->get('Cache-Control'))->toContain('no-store');

    // not found, too
    $GLOBALS['wpSession'] = null;
    $gone = wpSend('GET', '/dang-ky/tien-do', json: true)->assertNotFound();
    expect($gone->headers->get('Vary'))->toContain('Accept')
        ->and($gone->headers->get('Cache-Control'))->toContain('no-store')
        ->and(wpSend('GET', '/dang-ky/tien-do')->assertNotFound()->headers->get('Vary'))->toContain('Accept');
});

it('does not call the address its own website holds taken, when the run is tried again', function (): void {
    wpProved();
    wpComplete()->assertStatus(303);
    $customer = wpCustomer();
    spFailedAfterRun($customer, 'error');

    wpSend('GET', '/dang-ky/kiem-dia-chi?slug=tanphat', json: true)->assertOk()->assertJson(['ok' => true]);
});

it('refuses the step 3 and 4 form posts without the session’s CSRF token', function (string $path): void {
    // the test runner skips the CSRF check; this binding puts it back for this test
    app()->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
    Queue::fake();
    wpProved();

    wpSend('POST', $path, ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])->assertStatus(419);
    expect(User::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['/dang-ky/website', '/dang-ky/thu-lai', '/dang-ky/vao-quan-tri']);

it('throttles the step 4 posts of one network, and says so on step 4', function (): void {
    $customer = wpMade();
    app(SignupProgress::class)->failed($customer, 'error');
    config(['signup.posts_per_ip_per_minute' => 1]);
    SignupStore::limiter()->clear('signup:posts:'.app(PendingSignups::class)->network(SP_IP));

    wpSend('POST', '/dang-ky/vao-quan-tri')->assertRedirect(route('signup.progress'));
    wpSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])
        ->assertRedirect(route('signup.progress'))->assertSessionHasErrors(['form' => __('signup.page.error.too_fast')]);
    expect(wpText(wpPage()))->toContain(__('signup.page.error.too_fast'));
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});

it('keeps steps 3 and 4 within their query budgets', function (): void {
    Queue::fake();
    wpProved();
    // step 3: the kinds of website
    expect(countQueries(fn () => wpSend('GET', '/dang-ky')->assertOk()))->toBeLessThanOrEqual(1);
    // the address check: whether a website holds the address
    expect(countQueries(fn () => wpSend('GET', '/dang-ky/kiem-dia-chi?slug=tanphat', json: true)->assertOk()))->toBeLessThanOrEqual(2);

    wpComplete()->assertStatus(303);
    $customer = wpCustomer();
    // 4a, page and JSON: the ownership of the customer
    expect(countQueries(fn () => wpPage()))->toBeLessThanOrEqual(1);
    expect(countQueries(fn () => wpSend('GET', '/dang-ky/tien-do', json: true)->assertOk()))->toBeLessThanOrEqual(1);
    // 4b: and that the website is the customer's and open
    spRun(spJob($customer));
    expect(countQueries(fn () => wpPage()))->toBeLessThanOrEqual(2);
    // 4c: the ownership, and whether a website exists (then no name or address is asked for)
    app(SignupProgress::class)->forget($customer);
    app(SignupProgress::class)->queue($customer, spWebsite()->input(User::query()->sole()->id, 'vi'));
    app(SignupProgress::class)->failed($customer, 'error');
    expect(countQueries(fn () => wpPage()))->toBeLessThanOrEqual(2);
});

it('never lets a browser or a cache keep the progress page, which shows the account’s email and website address', function (): void {
    $customer = wpMade();
    expect(wpPage()->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    app()->call([spJob($customer), 'handle']);
    $ready = wpPage();
    expect($ready->getContent())->toContain(e(User::query()->sole()->email))
        ->and($ready->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('checks and makes nothing at step 3 for a proof that expired, and starts the sign-up again', function (): void {
    Queue::fake();
    wpProved();
    $this->travel(PendingSignups::PENDING_MINUTES + 1)->minutes();

    // fields that would fail their checks: the expired proof is what is answered, not the fields
    wpComplete(['slug' => '', 'type' => 'khong-co'])
        ->assertStatus(303)->assertRedirect(route('signup.start'))
        ->assertSessionHasErrors(['form' => __('signup.page.error.gone')])
        ->assertSessionDoesntHaveErrors(['slug', 'type']);
    expect(app('session')->driver()->has(SignupController::VERIFIED))->toBeFalse()
        ->and(User::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('answers a second press of step 3 that read the session before the first one made the account with step 4, not step 1', function (): void {
    Queue::fake();
    wpProved();
    $id = (string) $GLOBALS['wpSession'];
    $handler = app('session')->driver()->getHandler();
    $before = $handler->read($id);

    wpComplete()->assertStatus(303)->assertRedirect(route('signup.progress'));
    $customer = wpCustomer();

    // the second press read the session before the first saved it (the proof still in it, no account
    // yet), and the first one has forgotten the proved sign-up since: the account it made is the answer
    $handler->write($id, $before);
    wpComplete()->assertStatus(303)->assertRedirect(route('signup.progress'))->assertSessionHasNoErrors();
    $session = app('session')->driver();
    expect($session->get(SignupWebsiteController::MADE)['customer'] ?? null)->toBe($customer)
        ->and($session->has(SignupController::VERIFIED))->toBeFalse()
        ->and(User::query()->count())->toBe(1);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
    wpPage();
});

it('sends a post over the limit to step 1, not step 4, when the session’s account no longer owns its customer', function (): void {
    $customer = wpMade();
    $other = User::factory()->create();
    wpSessionPut(SignupWebsiteController::MADE, ['customer' => $customer, 'user' => $other->id, 'stamp' => SignupMade::stampOf($other), 'at' => now()->getTimestamp()]);
    config(['signup.posts_per_ip_per_minute' => 1]);
    $limiter = SignupStore::limiter();
    $key = 'signup:posts:'.app(PendingSignups::class)->network(SP_IP);
    $limiter->clear($key);
    $limiter->hit($key, 60);

    wpSend('POST', '/dang-ky/thu-lai', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate'])
        ->assertStatus(303)->assertRedirect(route('signup.start'))
        ->assertSessionHasErrors(['form' => __('signup.page.error.too_fast')]);
    Queue::assertPushed(ProvisionSignupWebsite::class, 1);
});
