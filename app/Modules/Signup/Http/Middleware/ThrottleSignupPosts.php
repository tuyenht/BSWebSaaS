<?php

declare(strict_types=1);

namespace App\Modules\Signup\Http\Middleware;

use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupMade;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sign-up form posts of one network address, counted per minute (PendingSignups::mayPost(),
 * config signup.posts_per_ip_per_minute) in the sign-up store, like every other sign-up limit, before
 * the bot check and the code checks run. Over it, the page is drawn again with a plain message: step 4
 * once this browser made its account («Thử lại», «Mở trang quản trị»), else the step the person is on.
 */
final readonly class ThrottleSignupPosts
{
    public function __construct(private PendingSignups $signups) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->signups->mayPost((string) $request->ip())) {
            $page = SignupMade::read($request->session()) === null ? 'signup.start' : 'signup.progress';

            return redirect()->route($page, status: 303)->withErrors(['form' => __('signup.page.error.too_fast')]);
        }

        return $next($request);
    }
}
