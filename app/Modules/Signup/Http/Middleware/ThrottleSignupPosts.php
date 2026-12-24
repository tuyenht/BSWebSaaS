<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Middleware;

use App\Modules\Signup\Http\Controllers\AbuseReportController;
use App\Modules\Signup\Http\Controllers\SignupController;
use App\Modules\Signup\Http\Controllers\SignupWebsiteController;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupMade;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sign-up form posts of one network address, counted per minute (PendingSignups::mayPost(),
 * config signup.posts_per_ip_per_minute) in the sign-up store, like every other sign-up limit, before
 * the bot check and the code checks run. Over it, the page is drawn again with a plain message: step 4
 * once this browser made its account («Thử lại», «Mở trang quản trị»), else the step the person is on,
 * with the «Đổi email» card still open and the email typed there kept; a report about a website goes back
 * to its own page, which keeps what was typed.
 */
final readonly class ThrottleSignupPosts
{
    public function __construct(private PendingSignups $signups) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->signups->mayPost((string) $request->ip())) {
            if ($request->routeIs('signup.report.send')) {
                return AbuseReportController::again($request, AbuseReportController::TOO_FAST);
            }

            // step 4 only for a pair that still holds (SignupMade::held(); step 1 drops any other)
            $made = SignupMade::read($request->session());
            $page = $made !== null && SignupMade::customerOf($made) !== null ? 'signup.progress' : 'signup.start';

            $back = match (true) {
                $page === 'signup.start' && $request->routeIs('signup.change-email') => redirect()->route($page, [SignupController::CHANGING => 1], 303)->withInput(SignupController::kept($request, ['email'])),
                $page === 'signup.progress' && $request->has(SignupWebsiteController::EDITING) => SignupWebsiteController::backToForm($request),
                default => redirect()->route($page, status: 303),
            };

            return $back->withErrors(['form' => __('signup.page.error.too_fast')]);
        }

        return $next($request);
    }
}
