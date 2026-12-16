<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Controllers;

use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Actions\CompleteSignup;
use App\Modules\Signup\Actions\RetrySignupWebsite;
use App\Modules\Signup\Data\SignupCompletion;
use App\Modules\Signup\Data\SignupWebsite;
use App\Modules\Signup\Support\SignupHandoff;
use App\Modules\Signup\Support\SignupProgress;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Steps 3 and 4 of the sign-up on the sign-up host: «Website đầu tiên» (complete), the progress of the
 * website being made, «Thử lại» (retry) and «Mở trang quản trị» (handoff).
 *
 * Their pages (4a, 4b, 4c) are drawn by a later change, from the owner's board: until then complete,
 * retry and handoff answer with redirects, and the progress with JSON, where those pages will go.
 *
 * - The proved sign-up is read from the session only (SignupController::VERIFIED), never from the
 *   request: a form cannot name another sign-up.
 * - Once the account is made, the session holds only the customer's ulid and the account's id
 *   (MADE), with the time it was made. The progress, the retry and the hand-off trust that pair alone
 *   (and read the ownership again), never a customer named in the request.
 */
final readonly class SignupWebsiteController
{
    /** The customer (ulid) and account (id) made in this session, and when: array{customer: string, user: int, at: int}. */
    public const string MADE = 'signup.made';

    /** What a retry or a refused hand-off came to, for the progress page (flashed). */
    public const string NOTICE = 'signup.notice';

    private const int MAX_NAME = 120;

    public function __construct(
        private CompleteSignup $complete,
        private RetrySignupWebsite $retry,
        private SignupProgress $progress,
        private SignupHandoff $handoff,
        private SiteWizard $wizard,
    ) {}

    public function complete(Request $request): RedirectResponse
    {
        $session = $request->session();
        $token = $session->get(SignupController::VERIFIED);
        if (! is_string($token)) {
            return self::made($session) !== null
                ? redirect()->route('signup.progress', status: 303)
                : redirect()->route('signup.start', status: 303)->withErrors(['form' => __('signup.page.error.gone')]);
        }

        $validator = $this->websiteValidator($request);
        if ($validator->fails()) {
            return redirect()->route('signup.start')->withInput(self::typed($request))->withErrors($validator);
        }

        $result = $this->complete->handle($token, self::website($request), (string) $request->ip());

        if ($result->ok()) {
            $session->forget(SignupController::VERIFIED);
            $session->put(self::MADE, ['customer' => $result->customer, 'user' => $result->user, 'at' => now()->getTimestamp()]);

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

    /** The progress of the website being made, as JSON until the step 4 pages exist. */
    public function progress(Request $request): JsonResponse
    {
        $made = self::made($request->session());
        if ($made === null || ! $this->owns($made)) {
            return response()->json(['state' => 'unknown'], 404);
        }

        $record = $this->progress->get($made['customer']);
        $input = $this->progress->input($made['customer']);

        return response()->json([
            'state' => $record['state'] ?? 'unknown',
            'reason' => $record['reason'] ?? null,
            'site' => $record['site'] ?? null,
            'hostname' => $record['hostname'] ?? null,
            // what step 3 asked for: the retry form starts from it
            'input' => $input === null ? null : array_intersect_key($input, array_flip(['name', 'slug', 'type', 'template'])),
            'notice' => $request->session()->get(self::NOTICE),
        ]);
    }

    /**
     * «Thử lại»: step 3's fields again (the page fills them from the record), checked as step 3 checks
     * them, except that the address the customer's own run already holds is not "taken" from it.
     */
    public function retry(Request $request): RedirectResponse
    {
        $session = $request->session();
        $made = self::made($session);
        if ($made === null) {
            return redirect()->route('signup.start', status: 303);
        }

        // the address the run kept is the customer's own only while a website of theirs holds it: one
        // another customer took meanwhile is "taken" again, so the form says so
        $kept = $this->progress->input($made['customer'])['hostname'] ?? null;
        $own = $kept !== null && $this->retry->holds($made['customer'], $kept) ? $kept : null;
        $validator = $this->websiteValidator($request, $own);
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
     * made less than SignupHandoff::ISSUE_MINUTES ago (later, the customer signs in with their password).
     */
    public function handoff(Request $request): RedirectResponse
    {
        $session = $request->session();
        $made = self::made($session);
        if ($made === null) {
            return redirect()->route('signup.start', status: 303);
        }

        $record = $this->progress->get($made['customer']);
        $fresh = $made['at'] !== null && $made['at'] > now()->subMinutes(SignupHandoff::ISSUE_MINUTES)->getTimestamp();
        $customer = $fresh ? $this->customerOf($made) : null;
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

    /** @return array{customer: string, user: int, at: int|null}|null */
    private static function made(Session $session): ?array
    {
        $made = $session->get(self::MADE);

        return is_array($made) && is_string($made['customer'] ?? null) && is_int($made['user'] ?? null)
            ? ['customer' => $made['customer'], 'user' => $made['user'], 'at' => is_int($made['at'] ?? null) ? $made['at'] : null]
            : null;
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
        return array_filter($request->only(['name', 'slug', 'type', 'template']), is_string(...));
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

    /** @param  array{customer: string, user: int, at: int|null}  $made */
    private function owns(array $made): bool
    {
        return $this->customerOf($made) !== null;
    }

    /**
     * The id of the customer the pair names, when the pair's account still owns it.
     *
     * @param  array{customer: string, user: int, at: int|null}  $made
     */
    private function customerOf(array $made): ?int
    {
        $id = DB::table('tenants')->where('ulid', $made['customer'])->where('owner_user_id', $made['user'])->whereNull('deleted_at')->value('id');

        return $id === null ? null : Cast::int($id);
    }

    private function slug(?string $own): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($own): void {
            $error = $this->wizard->subError(Cast::string($value));
            $ownAddress = $error !== null && $error[0] === 'admin.psites.wz_err_sub_taken' && $own !== null
                && SignupWebsite::hostnameOf(Cast::string($value)) === $own;
            if ($error !== null && ! $ownAddress) {
                $fail(__($error[0], $error[1]));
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
