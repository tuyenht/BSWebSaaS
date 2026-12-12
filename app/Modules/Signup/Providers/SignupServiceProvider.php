<?php

declare(strict_types=1);

namespace App\Modules\Signup\Providers;

use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Support\PendingSignups;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * The customer sign-up pages: their views live under `signup::`, and their form posts share one
 * throttle per network address (`throttle:signup`, config signup.posts_per_ip_per_minute), in front
 * of the bot check and the code checks. Over it, the page is drawn again with a plain message.
 */
final class SignupServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        View::addNamespace('signup', $this->app->basePath('app/Modules/Signup/resources/views'));

        RateLimiter::for('signup', static fn (Request $request): Limit => Limit::perMinute(max(1, Cast::int(config('signup.posts_per_ip_per_minute'), 20)))
            ->by('signup-posts|'.app(PendingSignups::class)->network((string) $request->ip()))
            ->response(static fn () => redirect()->route('signup.start')->withErrors(['form' => __('signup.page.error.too_fast')])));
    }
}
