<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Controllers;

use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Signup\Actions\CompleteSignup;
use App\Modules\Signup\Actions\RetrySignupWebsite;
use App\Modules\Signup\Data\SignupCompletion;
use App\Modules\Signup\Data\SignupWebsite;
use App\Modules\Signup\Http\Middleware\GuardSignupHost;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupHandoff;
use App\Modules\Signup\Support\SignupMade;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStore;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Steps 3 and 4 of the sign-up on the sign-up host: «Website đầu tiên» (complete), the progress of the
 * website being made, «Thử lại» (retry) and «Mở trang quản trị» (handoff).
 *
 * complete, retry and handoff answer with redirects (post → redirect → get). The progress address
 * draws the page of step 4 for the state the run is in (board 4a «Đang tạo website», 4b «Website đã
 * sẵn sàng», 4c «Chưa tạo xong website»), and answers a script that asks for JSON (signup.js, which
 * asks again until the run ends, then draws the page again) with the state alone. «Địa chỉ xem thử»
 * is checked while the person types (address()), for a session at step 3 or 4 only.
 *
 * - The proved sign-up is read from the session only (SignupController::VERIFIED), never from the
 *   request: a form cannot name another sign-up.
 * - Once the account is made, the session holds only the customer's ulid and the account's id
 *   (MADE), with the time it was made. The progress, the retry and the hand-off trust that pair alone
 *   (and read the ownership again), never a customer named in the request.
 */
final readonly class SignupWebsiteController
{
    /** The customer (ulid) and account (id) made in this session, and when (SignupMade). */
    public const string MADE = SignupMade::KEY;

    /** What a retry or a refused hand-off came to, for the progress page (flashed). */
    public const string NOTICE = 'signup.notice';

    private const int MAX_NAME = 120;

    /** How many times a minute one network may check an address while typing («Địa chỉ xem thử»). */
    public const int ADDRESS_CHECKS_PER_MINUTE = 40;

    public function __construct(
        private CompleteSignup $complete,
        private RetrySignupWebsite $retry,
        private SignupProgress $progress,
        private SignupHandoff $handoff,
        private SiteWizard $wizard,
        private PendingSignups $signups,
    ) {}

    public function complete(Request $request): RedirectResponse
    {
        $session = $request->session();
        $token = $session->get(SignupController::VERIFIED);
        // a proof that expired is no proof: nothing is checked or made for it, as show() draws no
        // step 3 for it
        if (! is_string($token) || $this->signups->find($token) === null) {
            // unless a press of the same session made the account and then forgot the sign-up, after this
            // press read the session: the account made is this one's answer too
            $made = is_string($token) ? $this->complete->made($token) : null;
            if ($made !== null) {
                return $this->keepMade($session, $made);
            }
            $session->forget(SignupController::VERIFIED);

            return SignupMade::read($session) !== null
                ? redirect()->route('signup.progress', status: 303)
                : redirect()->route('signup.start', status: 303)->withErrors(['form' => __('signup.page.error.gone')]);
        }

        $validator = $this->websiteValidator($request);
        if ($validator->fails()) {
            return redirect()->route('signup.start')->withInput(self::typed($request))->withErrors($validator);
        }

        $result = $this->complete->handle($token, self::website($request), (string) $request->ip());

        if ($result->ok()) {
            return $this->keepMade($session, $result);
        }

        $back = redirect()->route('signup.start', status: 303);

        return match ($result->refusal) {
            SignupCompletion::EMAIL_TAKEN => tap($back, function () use ($session): void {
                $session->forget(SignupController::VERIFIED);
                $session->flash(SignupController::EMAIL_TAKEN, true);
            }),
            SignupCompletion::BUSY => $back->withErrors(['form' => __('signup.page.error.busy')]),
            SignupCompletion::IP_LIMIT => $back->withErrors(['form' => __('signup.page.error.ip_limit')]),
            default => tap($back, fn () => $session->forget(SignupController::VERIFIED))->withErrors(['form' => __('signup.page.error.gone')]),
        };
    }

    /** The account is made: the session holds it (and no longer the proof), and step 4 follows. */
    private function keepMade(Session $session, SignupCompletion $result): RedirectResponse
    {
        $session->forget(SignupController::VERIFIED);
        $session->put(self::MADE, ['customer' => $result->customer, 'user' => $result->user, 'at' => now()->getTimestamp()]);

        return redirect()->route('signup.progress', status: 303);
    }

    /**
     * Step 4: the page for the state the run is in, or, for a script that asks for JSON, the state
     * alone. Not found unless the session made the account and the account still owns the customer.
     *
     * One address gives both, chosen by the Accept header: every answer says so (Vary: Accept), so a
     * cache never hands the page to the script or the JSON to the browser, and the JSON is never kept.
     */
    public function progress(Request $request): JsonResponse|Response
    {
        $session = $request->session();
        $made = SignupMade::read($session);
        if ($made === null || SignupMade::customerOf($made) === null) {
            if ($request->wantsJson()) {
                return self::json(['state' => 'unknown'], 404);
            }
            abort(404, '', ['Vary' => 'Accept']);
        }

        $record = $this->progress->get($made['customer']);
        $input = $this->progress->input($made['customer']);
        $notice = $session->get(self::NOTICE);

        if ($request->wantsJson()) {
            return self::json([
                'state' => $record['state'] ?? 'unknown',
                'reason' => $record['reason'] ?? null,
                'site' => $record['site'] ?? null,
                'hostname' => $record['hostname'] ?? null,
                // what step 3 asked for: the retry form starts from it
                'input' => $input === null ? null : array_intersect_key($input, array_flip(['name', 'slug', 'type', 'template'])),
                'notice' => $notice,
                // queued or running for SignupProgress::STALE_MINUTES: lost on the way, «Thử lại» takes it
                'stale' => $this->progress->stale($made['customer']),
            ]);
        }

        $state = $record['state'] ?? 'unknown';
        $reason = $record['reason'] ?? null;
        // a run queued or running this long was lost on the way: «Thử lại» takes it (RetrySignupWebsite)
        if (in_array($state, [SignupProgress::QUEUED, SignupProgress::RUNNING], true) && $this->progress->stale($made['customer'])) {
            [$state, $reason] = [SignupProgress::FAILED, 'error'];
        }
        $hostname = $record['hostname'] ?? null;
        $ready = $state === SignupProgress::READY && is_string($hostname);
        $fresh = $made['at'] !== null && $made['at'] > now()->subMinutes(SignupHandoff::ISSUE_MINUTES)->getTimestamp();
        $handoff = $ready && $fresh && $notice !== 'handoff_refused';
        if ($handoff) {
            // the form of «Mở trang quản trị» is answered by a redirect to the new website
            $request->attributes->set(GuardSignupHost::FORM_TARGETS, ['https://'.$hostname]);
        }
        $prefix = trim(Cast::string(config('admin.prefix', 'admin')), '/');
        // 4b names the account's email in its text, 4d and 4h in the header
        $named = $state === SignupProgress::FAILED && in_array($reason, ['trial_used', 'account_gone'], true);
        $user = $ready || $named ? User::query()->whereKey($made['user'])->first(['id', 'email', 'password']) : null;
        $email = $ready || $named ? Cast::string($user?->email) : null;

        // the page shows the account's email and its website's address: never kept by a browser or a cache
        $page = response()->view('signup::progress', [
            'state' => $ready || in_array($state, [SignupProgress::QUEUED, SignupProgress::RUNNING, SignupProgress::FAILED], true) ? $state : 'unknown',
            'reason' => $reason,
            'retryable' => $state === SignupProgress::FAILED && in_array($reason, SignupProgress::RETRYABLE, true) && $input !== null,
            'input' => $input,
            'hostname' => $hostname,
            'email' => $ready ? $email : null,
            'accountEmail' => $named && $email !== '' ? $email : null,
            // «Mở trang quản trị» signs in by a one-time link while one may still be issued; after that
            // (or once it was refused) it leads to the website's own sign-in page
            'handoff' => $handoff,
            // 4k: refused, for an account made with Google (it has no password): sign in with Google instead
            'unopened' => $ready && $notice === 'handoff_refused' && $user?->getAuthPassword() === '',
            'signInAt' => $ready ? 'https://'.$hostname.'/'.$prefix.'/login' : null,
            'notice' => is_string($notice) ? $notice : null,
            'base' => SiteWizard::base(),
            // a tel: link only when the number has digits, a web link only when it is http(s)
            'supportTel' => SafeLink::tel(config('signup.support_phone')),
            'supportUrl' => SignupController::url('signup.support_url'),
            'accountSignInUrl' => SignupController::url('signup.sign_in_url'),
            'brand' => app(PlatformBrand::class)->name(),
            'brandTokens' => AdminBrandColor::cssVariables(config('admin.brand.color')),
            // the header of step 4 has no «Đã có tài khoản? Đăng nhập» (board 4a–4c)
            'signInUrl' => null,
            'turnstileKey' => null,
        ])->setVary('Accept', false);
        $page->headers->set('Cache-Control', 'no-store, private');

        return $page;
    }

    /**
     * «Địa chỉ xem thử» while the person types: whether the address name may be taken, and the message
     * the form would give. Only for a session at step 3 (a proved sign-up) or step 4 (an account made
     * here); counted per network.
     */
    public function address(Request $request): JsonResponse
    {
        $session = $request->session();
        $made = SignupMade::read($session);
        $verified = $session->get(SignupController::VERIFIED);
        // a proof that expired (or a session at step 2) checks nothing, as show() draws no step 3 for it
        if ($made === null && (! is_string($verified) || $this->signups->find($verified) === null)) {
            return response()->json(['ok' => false], 404);
        }
        if (SignupStore::limiter()->hit('signup:address:'.$this->signups->network((string) $request->ip()), 60) > self::ADDRESS_CHECKS_PER_MINUTE) {
            return response()->json(['ok' => null, 'message' => __('signup.page.error.too_fast')], 429);
        }

        $error = $this->slugError(Cast::string($request->query('slug')), $made === null ? null : $this->ownAddress($made));

        return response()->json(['ok' => $error === null, 'message' => $error ?? __('signup.page.website.address_ok')]);
    }

    /**
     * «Thử lại»: step 3's fields again (the page fills them from the record), checked as step 3 checks
     * them, except that the address the customer's own run already holds is not "taken" from it.
     */
    public function retry(Request $request): RedirectResponse
    {
        $session = $request->session();
        $made = SignupMade::read($session);
        if ($made === null) {
            return redirect()->route('signup.start', status: 303);
        }

        $validator = $this->websiteValidator($request, $this->ownAddress($made));
        if ($validator->fails()) {
            return redirect()->route('signup.progress', status: 303)->withInput(self::typed($request))->withErrors($validator);
        }

        $session->flash(self::NOTICE, $this->retry->handle($made['customer'], $made['user'], (string) $request->ip(), self::website($request)));

        return redirect()->route('signup.progress', status: 303);
    }

    /**
     * «Mở trang quản trị»: sends the browser to its new website with a one-time sign-in link (a GET on the
     * website's host, which the link leaves at once), bound to this browser. Refused unless the website is
     * ready and is the customer's, the account is the session's own and may be handed off, and it was
     * made less than SignupHandoff::ISSUE_MINUTES ago (later, the customer signs in the way they signed up).
     */
    public function handoff(Request $request): RedirectResponse
    {
        $session = $request->session();
        $made = SignupMade::read($session);
        if ($made === null) {
            return redirect()->route('signup.start', status: 303);
        }

        $record = $this->progress->get($made['customer']);
        $fresh = $made['at'] !== null && $made['at'] > now()->subMinutes(SignupHandoff::ISSUE_MINUTES)->getTimestamp();
        $customer = $fresh ? SignupMade::customerOf($made) : null;
        $site = $customer === null || ($record['state'] ?? null) !== SignupProgress::READY || ! is_string($record['site'] ?? null)
            ? null
            : DB::table('sites')->where('ulid', $record['site'])->where('tenant_id', $customer)->where('status', 'active')->whereNull('deleted_at')->value('id');
        $user = $site === null ? null : User::query()->find($made['user']);
        $token = $user instanceof User && is_string($record['hostname'] ?? null) ? $this->handoff->issue($user, Cast::int($site), (string) $request->userAgent()) : null;
        if ($token === null || ! is_string($record['hostname'] ?? null)) {
            $session->flash(self::NOTICE, 'handoff_refused');

            return redirect()->route('signup.progress', status: 303);
        }

        $prefix = trim(Cast::string(config('admin.prefix', 'admin')), '/');

        return redirect()->away('https://'.$record['hostname'].'/'.$prefix.'/signup/enter?token='.$token, 303);
    }

    /** Step 3's fields, as the form sent them. */
    private static function website(Request $request): SignupWebsite
    {
        return new SignupWebsite(
            name: Cast::string($request->input('name')),
            slug: Cast::string($request->input('slug')),
            siteType: Cast::string($request->input('type')),
            template: is_string($request->input('template')) ? $request->input('template') : null,
        );
    }

    /** @return array<string> what was typed, to fill the form again */
    private static function typed(Request $request): array
    {
        return SignupController::kept($request, ['name', 'slug', 'type', 'template']);
    }

    /** Step 3's checks; $own: the address the customer's run already holds, which is not "taken" from it. */
    private function websiteValidator(Request $request, ?string $own = null): ValidatorContract
    {
        return Validator::make($request->all(), [
            'name' => ['bail', 'required', 'string', 'max:'.self::MAX_NAME],
            'slug' => ['bail', 'required', 'string', 'max:64', $this->slug($own)],
            'type' => ['bail', 'required', 'string', 'max:64', $this->siteType()],
            'template' => ['nullable', 'string', 'max:64'],
        ], [
            'name.required' => __('signup.page.error.site_name', ['max' => self::MAX_NAME]),
            'name.string' => __('signup.page.error.site_name', ['max' => self::MAX_NAME]),
            'name.max' => __('signup.page.error.site_name', ['max' => self::MAX_NAME]),
            'slug.required' => __('admin.psites.wz_err_sub_empty'),
            'slug.string' => __('admin.psites.wz_err_sub_chars'),
            'slug.max' => __('admin.psites.wz_err_sub_length'),
            'type.*' => __('signup.page.error.site_type'),
            'template.*' => __('signup.page.error.site_type'),
        ]);
    }

    /**
     * The address the customer's run already holds, which is not "taken" from it: only while a website
     * of theirs holds it (one another customer took meanwhile is taken again, and the form says so).
     *
     * @param  array{customer: string, user: int, at: int|null}  $made
     */
    private function ownAddress(array $made): ?string
    {
        $kept = $this->progress->input($made['customer'])['hostname'] ?? null;

        return $kept !== null && $this->retry->holds($made['customer'], $kept) ? $kept : null;
    }

    /** Why an address name cannot be taken, as the form says it, or null when it can. $own: see ownAddress(). */
    private function slugError(string $slug, ?string $own): ?string
    {
        $error = $this->wizard->subError($slug);
        if ($error === null) {
            return null;
        }
        if ($error[0] !== 'admin.psites.wz_err_sub_taken') {
            return Cast::string(__($error[0], $error[1]));
        }

        return $own !== null && SignupWebsite::hostnameOf($slug) === $own ? null : Cast::string(__('signup.page.error.address_taken'));
    }

    /**
     * The progress JSON: never kept by a browser or a cache, and marked as one of two answers of its address.
     *
     * @param  array<string, mixed>  $data
     */
    private static function json(array $data, int $status = 200): JsonResponse
    {
        $response = response()->json($data, $status)->setVary('Accept', false);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function slug(?string $own): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($own): void {
            $error = $this->slugError(Cast::string($value), $own);
            if ($error !== null) {
                $fail($error);
            }
        };
    }

    private function siteType(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! DB::table('site_types')->where('key', Cast::string($value))->exists()) {
                $fail(__('signup.page.error.site_type'));
            }
        };
    }
}
