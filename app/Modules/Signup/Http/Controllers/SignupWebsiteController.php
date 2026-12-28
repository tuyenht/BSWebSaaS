<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Controllers;

use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\SafeLink;
use App\Modules\Signup\Actions\CompleteSignup;
use App\Modules\Signup\Actions\ReopenSignup;
use App\Modules\Signup\Actions\RetrySignupWebsite;
use App\Modules\Signup\Data\SignupCompletion;
use App\Modules\Signup\Data\SignupWebsite;
use App\Modules\Signup\Http\Middleware\GuardSignupHost;
use App\Modules\Signup\Support\GoogleCards;
use App\Modules\Signup\Support\PendingSignup;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupHandoff;
use App\Modules\Signup\Support\SignupMade;
use App\Modules\Signup\Support\SignupProgress;
use App\Modules\Signup\Support\SignupStage;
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
use Throwable;

/**
 * Steps 3 and 4 of the sign-up on the sign-up host: «Website đầu tiên» (complete), the progress of the
 * website being made, «Thử lại» (retry) and «Mở trang quản trị» (handoff).
 *
 * complete, retry and handoff answer with redirects (post → redirect → get). The progress address
 * draws the page of step 4 for the state the run is in (board 4a «Đang tạo website», 4b «Website đã
 * sẵn sàng», 4c «Chưa tạo xong website»; 4e to 4g for a person who came back), and answers a script that
 * asks for JSON (signup.js, which asks again until the run ends, then draws the page again) with the state
 * alone. «Địa chỉ xem thử» is checked while the person types (address()), for a session at step 3 or 4 only.
 *
 * - The proved sign-up is read from the session only (SignupController::VERIFIED), never from the
 *   request: a form cannot name another sign-up.
 * - Once the account is made, or found again for a person who came back (ReopenSignup), the session holds
 *   only the customer's ulid and the account's id (MADE), with their times and how the account was entered
 *   then (SignupMade). The progress, the retry and the hand-off trust that pair alone (and read the ownership
 *   again), never a customer named in the request. Once the account is entered another way the pair stands for
 *   nobody, and every one of them leads to step 1, which drops it.
 */
final readonly class SignupWebsiteController
{
    /** The customer (ulid) and account (id) this session stands for, and since when (SignupMade). */
    public const string MADE = SignupMade::KEY;

    /** What a retry or a refused hand-off came to, for the progress page (flashed). */
    public const string NOTICE = 'signup.notice';

    /**
     * On step 4's address: draw step 3's form for the account there is («Tạo website đầu tiên», «Sửa tên hoặc
     * địa chỉ trước khi tạo»); on that form's post: come back to it when something is refused.
     */
    public const string EDITING = 'website';

    /** On the post of leave(): the person asked for another account, not only to leave this one. */
    public const string OTHER_ACCOUNT = 'other';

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
        private SignupStage $stage,
        private ReopenSignup $reopen,
        private GoogleCards $cards,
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

            $made = SignupMade::read($session);

            return $made !== null && SignupMade::customerOf($made) !== null
                ? redirect()->route('signup.progress', status: 303)
                : redirect()->route('signup.start', status: 303)->withErrors(['form' => __('signup.page.error.gone')]);
        }

        $validator = $this->websiteValidator($request);
        if ($validator->fails()) {
            return redirect()->route('signup.start')->withInput(self::typed($request))->withErrors($validator);
        }

        // read before: a refusal forgets it
        $proved = $this->signups->proved($token);
        $provedAt = $this->signups->provedAt($token) ?? 0;
        $result = $this->complete->handle($token, self::website($request), (string) $request->ip());

        if ($result->ok()) {
            return $this->keepMade($session, $result);
        }

        // the proved email got its account meanwhile (another browser of the same person)
        $account = $result->refusal === SignupCompletion::EMAIL_TAKEN && $proved !== null ? $this->reopened($proved, $provedAt) : null;
        if ($account !== null) {
            $session->forget(SignupController::VERIFIED);
            // the proof may be much older than this press: the hand-off's time counts from it
            SignupMade::keepReturned($session, $account, $provedAt);

            return redirect()->route('signup.progress', status: 303);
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
        SignupMade::keep($session, (string) $result->customer, (int) $result->user, (string) $result->stamp, (int) $result->at);

        return redirect()->route('signup.progress', status: 303);
    }

    /** @return array{customer: string, user: int, stamp: string}|null the account to go on with; null when there is none, or it cannot be read now */
    private function reopened(PendingSignup $proved, int $provedAt): ?array
    {
        $byGoogle = $proved->google !== null && $proved->google->vouched && $proved->google->email === $proved->email;
        try {
            return $this->reopen->handle($proved->email, $byGoogle ? ReopenSignup::BY_GOOGLE : ReopenSignup::BY_CODE, $provedAt, $proved->password(), $proved->google);
        } catch (Throwable $e) {
            // «email này đã có tài khoản» stays true: signing up again finds the account
            report($e);

            return null;
        }
    }

    /**
     * Step 4: the page for the state the run is in, or, for a script that asks for JSON, the state
     * alone. Not found when the session stands for no account; one whose pair no longer holds
     * (SignupMade::held()) is sent to step 1, and its script told "not found", which draws the page again.
     * With EDITING, step 3's form instead, while there is still a name and an address to choose.
     *
     * One address gives both, chosen by the Accept header: every answer says so (Vary: Accept), so a
     * cache never hands the page to the script or the JSON to the browser, and the JSON is never kept.
     */
    public function progress(Request $request): JsonResponse|RedirectResponse|Response
    {
        $session = $request->session();
        $made = SignupMade::read($session);
        $owner = $made === null ? null : SignupMade::owner($made);
        if ($made === null || $owner === null) {
            if ($request->wantsJson()) {
                return self::json(['state' => 'unknown'], 404);
            }
            if ($made !== null) {
                return redirect()->route('signup.start', status: 303)->setVary('Accept', false);
            }
            abort(404, '', ['Vary' => 'Accept']);
        }

        $stage = $this->stage->read($made['customer'], $owner['customer'], $made['user'], $owner['email']);
        // a run queued or running this long was lost on the way: «Thử lại» takes it (RetrySignupWebsite)
        $lost = $this->progress->stale($made['customer']);
        $reason = $lost ? 'error' : $stage['reason'];
        $retryable = ($lost || $stage['state'] === SignupProgress::FAILED) && in_array($reason, SignupProgress::RETRYABLE, true);
        // with no record, only a website left half made reads as such a failure
        $websites = match (true) {
            ! $retryable => SignupStage::NO_WEBSITE,
            $stage['recorded'] => SignupStage::websites($owner['customer'], $stage['input']['hostname'] ?? ''),
            default => SignupStage::MADE,
        };
        if ($websites === SignupStage::ELSEWHERE) {
            // the run that failed was for another address: the website there is speaks for itself, and
            // RetrySignupWebsite finishes that one or none
            $stage = $this->stage->ofWebsites($owner['customer'], $made['user'], $owner['email']);
            [$lost, $reason, $retryable] = [false, $stage['reason'], $stage['input'] !== null];
        } elseif ($websites === SignupStage::TRASHED) {
            // no run makes another one (RetrySignupWebsite), so none is offered
            [$reason, $retryable] = ['account_gone', false];
        } elseif ($websites === SignupStage::MADE) {
            // it keeps its own address, so there is none to choose
            $reason = 'error';
        }
        $input = $stage['input'];
        $notice = $session->get(self::NOTICE);

        if ($request->wantsJson()) {
            return self::json([
                'state' => $stage['state'],
                'reason' => $stage['state'] === SignupProgress::FAILED ? $reason : $stage['reason'],
                'site' => $stage['site'],
                'hostname' => $stage['hostname'],
                // what step 3 asked for: the retry form starts from it
                'input' => $input === null ? null : array_intersect_key($input, array_flip(['name', 'slug', 'type', 'template'])),
                'notice' => $notice,
                // queued or running for SignupProgress::STALE_MINUTES: lost on the way, «Thử lại» takes it
                'stale' => $lost,
            ]);
        }

        $state = $lost ? SignupProgress::FAILED : $stage['state'];
        $hostname = $stage['hostname'];
        $none = $state === SignupStage::NONE;
        // the cards of a person who came back; with no record left they are the only ones that fit
        $back = $owner['returned'] || ! $stage['recorded'];
        $editing = $request->query->has(self::EDITING);
        $editable = ($back || $editing) && SignupStage::editable($stage, $websites);
        if ($editing && $editable) {
            return $this->page('website', [
                'again' => true,
                'given' => $input,
                'types' => $this->wizard->types(),
                'accountEmail' => $owner['email'],
            ]);
        }

        $ready = $state === SignupProgress::READY && is_string($hostname);
        $handoff = $ready && $stage['recorded'] && SignupMade::fresh($made) && $notice !== 'handoff_refused';
        if ($handoff) {
            // the form of «Mở trang quản trị» is answered by a redirect to the new website
            $request->attributes->set(GuardSignupHost::FORM_TARGETS, ['https://'.$hostname]);
        }
        $signInUrl = $state === SignupProgress::FAILED && $reason === 'trial_used' ? SignupController::url('signup.sign_in_url') : null;
        if ($signInUrl !== null) {
            // «Đăng nhập tài khoản khác» leaves this account, then goes to the sign-in page (leave())
            $request->attributes->set(GuardSignupHost::FORM_TARGETS, [self::origin($signInUrl)]);
        }
        $prefix = trim(Cast::string(config('admin.prefix', 'admin')), '/');
        // 4d to 4h name the account in the header; 4b names its email in the text
        $named = ! $ready && ($back || ($state === SignupProgress::FAILED && in_array($reason, ['trial_used', 'account_gone'], true)));

        return $this->page('progress', [
            'state' => $state,
            'reason' => $reason,
            'none' => $none,
            'back' => $back,
            'retryable' => $retryable && $input !== null,
            'editable' => $editable,
            // the website there is keeps its own name and address: the page sends none
            // (nor when the kind of website is not known, as for one finished once: the run needs none then)
            'fields' => $websites === SignupStage::NO_WEBSITE && ($input['type'] ?? '') !== '',
            'input' => $input,
            'hostname' => $hostname,
            'email' => $ready ? $owner['email'] : null,
            'accountEmail' => $named ? $owner['email'] : null,
            // «Mở trang quản trị» signs in by a one-time link while one may still be issued; after that
            // (or once it was refused) it leads to the website's own sign-in page
            'handoff' => $handoff,
            // 4k: refused, for an account that has no password now (made with Google, or come back to with
            // it): sign in with Google instead
            'unopened' => $ready && $notice === 'handoff_refused' && $owner['passwordless'],
            'signInAt' => $ready ? 'https://'.$hostname.'/'.$prefix.'/login' : null,
            'notice' => is_string($notice) ? $notice : null,
            // a tel: link only when the number has digits, a web link only when it is http(s)
            'supportTel' => SafeLink::tel(config('signup.support_phone')),
            'supportUrl' => SignupController::url('signup.support_url'),
            'otherAccount' => $signInUrl !== null,
        ])->setVary('Accept', false);
    }

    /**
     * A page of step 4. It shows the account's email and its website's address, so no browser or cache
     * keeps it.
     *
     * @param  'progress'|'website'  $view
     * @param  array<string, mixed>  $values
     */
    private function page(string $view, array $values): Response
    {
        $page = response()->view('signup::'.$view, $values + [
            'base' => SiteWizard::base(),
            'brand' => app(PlatformBrand::class)->name(),
            'brandTokens' => AdminBrandColor::cssVariables(app(PlatformBrand::class)->color()),
            // the header of step 4 has no «Đã có tài khoản? Đăng nhập»
            'signInUrl' => null,
            'turnstileKey' => null,
        ]);
        $page->headers->set('Cache-Control', 'no-store, private');

        return $page;
    }

    /**
     * «Đăng xuất» and «Đăng nhập tài khoản khác» on step 4: this browser forgets the account it stands for and
     * whatever sign-up it was in the middle of; the account and its website stay as they are. The browser gets
     * a new session id and the old session is destroyed. A script's request still running may save the old
     * one again, but its answer sets no cookie (GuardSignupHost), so the browser stays on the new id. Step 1
     * follows, or the sign-in page of the platform for the second button while one is set.
     */
    public function leave(Request $request): RedirectResponse
    {
        $session = $request->session();
        $this->cards->drop($session);
        $session->forget([self::MADE, SignupController::TOKEN, SignupController::VERIFIED, SignupController::UNSENT]);
        $session->regenerate(true);

        $signInUrl = $request->has(self::OTHER_ACCOUNT) ? SignupController::url('signup.sign_in_url') : null;

        return $signInUrl !== null ? redirect()->away($signInUrl, 303) : redirect()->route('signup.start', status: 303);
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
        if ($made !== null && SignupMade::customerOf($made) === null) {
            $made = null;
        }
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
     * «Thử lại», «Tạo lại website», and step 3's form drawn again for a person who came back (EDITING): step
     * 3's fields (the page fills them from the record), checked as step 3 checks them, except that the address
     * the customer's own run already holds is not "taken" from it. With no field at all, the run goes on with
     * what it was first asked for (RetrySignupWebsite), or is refused when nobody knows that. Once the
     * customer has a website, its name and address are its own: fields sent then (a page drawn earlier) are
     * neither checked nor used.
     */
    public function retry(Request $request): RedirectResponse
    {
        $session = $request->session();
        $made = SignupMade::read($session);
        $customer = $made === null ? null : SignupMade::customerOf($made);
        if ($made === null || $customer === null) {
            return redirect()->route('signup.start', status: 303);
        }

        $editing = $request->has(self::EDITING);
        $asks = SignupStage::websites($customer) === SignupStage::NO_WEBSITE;
        $website = null;
        if ($asks && ($editing || $request->hasAny(['name', 'slug', 'type', 'template']))) {
            $validator = $this->websiteValidator($request, $this->ownAddress($made));
            if ($validator->fails()) {
                return ($editing ? self::backToForm($request) : redirect()->route('signup.progress', status: 303)->withInput(self::typed($request)))->withErrors($validator);
            }
            $website = self::website($request);
        }

        $outcome = $this->retry->handle($made['customer'], $made['user'], (string) $request->ip(), $website, $made['stamp']);
        if ($editing && $outcome === RetrySignupWebsite::THROTTLED) {
            return self::backToForm($request)->withErrors(['form' => __('signup.page.progress.notice.throttled')]);
        }
        $session->flash(self::NOTICE, $outcome);

        return redirect()->route('signup.progress', status: 303);
    }

    /**
     * «Mở trang quản trị»: sends the browser to its new website with a one-time sign-in link (a GET on the
     * website's host, which the link leaves at once), bound to this browser. Refused unless the website is
     * ready and is the customer's, the account is the session's own and may be handed off, and the time for
     * it is not over (SignupMade::fresh(); later, the customer signs in the way they signed up).
     */
    public function handoff(Request $request): RedirectResponse
    {
        $session = $request->session();
        $made = SignupMade::read($session);
        $held = $made === null ? null : SignupMade::held($made);
        if ($made === null || $held === null) {
            return redirect()->route('signup.start', status: 303);
        }

        $record = $this->progress->get($made['customer']);
        $site = ! SignupMade::fresh($made) || ($record['state'] ?? null) !== SignupProgress::READY || ! is_string($record['site'] ?? null)
            ? null
            : DB::table('sites')->where('ulid', $record['site'])->where('tenant_id', $held['customer'])->where('status', 'active')->whereNull('deleted_at')->value('id');
        // the account as the check above read it: the link is good for no later way in
        $token = $site !== null && is_string($record['hostname'] ?? null) ? $this->handoff->issue($held['account'], Cast::int($site), (string) $request->userAgent()) : null;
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

    /** Step 3's form on step 4's address again, with what was typed. */
    public static function backToForm(Request $request): RedirectResponse
    {
        return redirect()->route('signup.progress', [self::EDITING => 1], 303)->withInput(self::typed($request));
    }

    /** The origin of a web address (SafeLink::web gave it: it has a scheme and a host). */
    private static function origin(string $url): string
    {
        $parts = (array) parse_url($url);

        return Cast::string($parts['scheme'] ?? '').'://'.Cast::string($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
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
     * @param  array{customer: string, user: int, stamp: string|null, at: int|null, proved: int|null, returned: bool}  $made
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
