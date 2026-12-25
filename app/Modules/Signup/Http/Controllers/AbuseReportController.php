<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Controllers;

use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Signup\Support\AbuseReportKind;
use App\Modules\Signup\Support\AbuseReportResult;
use App\Modules\Signup\Support\AbuseReports;
use App\Modules\Signup\Support\ReportedWebsite;
use App\Modules\Signup\Support\SignupTurnstile;
use App\Modules\Tenancy\Support\EmailAddress;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * «Báo lạm dụng» on the sign-up host (sign-up board, section 6): the page a free-trial website's footer
 * line leads to, where anyone can report that website, while sign-up is open or closed (when the page and
 * that link are there: Tenancy\Support\AbuseReportPage). A plain form, post → redirect → get, that works
 * with no script apart from the bot check. The website and the page's language are in the address
 * (?website=host&lang=code) and nowhere else; the host is looked up on every request, and any that has no
 * such link of its own is answered "not found".
 *
 * A send counts against the form posts of its network a minute (ThrottleSignupPosts), then its reports an
 * hour, then passes the bot check (SignupTurnstile, failing closed), before anything is stored or mailed.
 * What was typed stays on the page through every refusal.
 */
final readonly class AbuseReportController
{
    /** Flashed: what the next page shows (one of the five below); without it, the form. */
    private const string STATE = 'signup.report.state';

    private const string SENT = 'sent';

    private const string FAILED = 'failed';

    private const string LIMIT = 'limit';

    private const string WEBSITE_LIMIT = 'website_limit';

    public const string TOO_FAST = 'too_fast';

    public function __construct(
        private AbuseReports $reports,
        private SignupTurnstile $turnstile,
    ) {}

    public function show(Request $request): Response
    {
        if (! $this->reports->mayLookUp((string) $request->ip())) {
            self::speak($request);

            return response(__('signup.page.error.too_fast'), 429, ['Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => '60', 'Cache-Control' => 'no-store, private']);
        }
        $website = $this->website($request);
        $state = $request->session()->get(self::STATE);

        $page = response()->view('signup::report', [
            'website' => $website,
            'state' => in_array($state, [self::SENT, self::FAILED, self::LIMIT, self::WEBSITE_LIMIT, self::TOO_FAST], true) ? $state : null,
            'action' => route('signup.report.send', self::address($request)),
            'kinds' => AbuseReportKind::cases(),
            'brand' => app(PlatformBrand::class)->name(),
            'brandTokens' => AdminBrandColor::cssVariables(app(PlatformBrand::class)->color()),
            'turnstileKey' => $state !== self::SENT && $this->turnstile->active() ? Cast::string(config('services.turnstile.site_key')) : null,
            'signInUrl' => null,
        ]);
        // it may show what was typed; and a page per website is nothing for a search engine to list
        $page->headers->set('Cache-Control', 'no-store, private');
        $page->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $page;
    }

    public function send(Request $request): RedirectResponse
    {
        $website = $this->website($request);

        $typed = [
            'kind' => $request->input('kind'),
            'description' => self::clean($request->input('description')),
            'email' => self::clean($request->input('email')),
        ];
        $validator = Validator::make($typed, [
            'kind' => ['bail', 'required', 'string', Rule::in(array_column(AbuseReportKind::cases(), 'value'))],
            'description' => ['nullable', 'string', 'max:'.AbuseReports::MAX_DESCRIPTION],
            'email' => ['bail', 'nullable', 'string', 'max:254', self::email()],
        ], [
            'kind.required' => __('signup.report.error.kind'),
            'kind.string' => __('signup.report.error.kind'),
            'kind.in' => __('signup.report.error.kind'),
            'description.max' => __('signup.report.error.description', ['max' => AbuseReports::MAX_DESCRIPTION]),
            'email.max' => __('signup.page.error.email'),
        ]);
        $kind = is_string($typed['kind']) ? AbuseReportKind::tryFrom($typed['kind']) : null;
        if ($validator->fails() || $kind === null) {
            return self::back($request)->withErrors($validator);
        }

        $ip = (string) $request->ip();
        // a network over its hourly share is told so before Cloudflare is asked anything
        if (! $this->reports->networkMaySend($ip)) {
            return self::again($request, self::LIMIT);
        }
        $token = $request->input('cf-turnstile-response');
        if (! $this->turnstile->passes(is_string($token) ? $token : '', $ip)) {
            return self::again($request, self::FAILED);
        }

        try {
            $result = $this->reports->send(
                $website,
                $kind,
                $typed['description'],
                $typed['email'] === null ? null : EmailAddress::normalize($typed['email']),
                app()->getLocale(),
                $ip,
                $request->session()->getId(),
            );
        } catch (Throwable $e) {
            report($e);

            return self::again($request, self::FAILED);
        }

        return match ($result) {
            AbuseReportResult::Kept => redirect()->route('signup.report', self::address($request), 303)->with(self::STATE, self::SENT),
            AbuseReportResult::NetworkLimit => self::again($request, self::LIMIT),
            AbuseReportResult::WebsiteLimit => self::again($request, self::WEBSITE_LIMIT),
        };
    }

    /** Back to the page, which says why the report was not sent ($state) and still holds what was typed. */
    public static function again(Request $request, string $state): RedirectResponse
    {
        return self::back($request)->with(self::STATE, $state);
    }

    private static function back(Request $request): RedirectResponse
    {
        return redirect()->route('signup.report', self::address($request), 303)
            ->withInput(SignupController::kept($request, ['kind', 'description', 'email'], 2 * AbuseReports::MAX_DESCRIPTION));
    }

    /** The website in the address, and the page set to the language there; "not found" for any other website. */
    private function website(Request $request): ReportedWebsite
    {
        self::speak($request);

        return $this->reports->website(self::address($request)['website']) ?? abort(404);
    }

    /** The page in the language its address names, when it names one of ours. */
    private static function speak(Request $request): void
    {
        $lang = self::address($request)['lang'] ?? null;
        if ($lang !== null) {
            app()->setLocale($lang);
        }
    }

    /** @return array{website: string, lang?: string} */
    private static function address(Request $request): array
    {
        $website = $request->query('website');
        $lang = $request->query('lang');

        return ['website' => is_string($website) ? $website : '']
            + (is_string($lang) && in_array($lang, Locales::codes(), true) ? ['lang' => $lang] : []);
    }

    /** Typed text without control characters (line breaks stay) or broken bytes, one kind of line break; null when blank. */
    private static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($value, 'UTF-8'));
        $text = trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', $text));

        return $text === '' ? null : $text;
    }

    private static function email(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (EmailAddress::normalize(Cast::string($value)) === null) {
                $fail(__('signup.page.error.email'));
            }
        };
    }
}
