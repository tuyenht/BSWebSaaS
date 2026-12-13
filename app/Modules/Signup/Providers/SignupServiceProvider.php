<?php

declare(strict_types=1);

namespace App\Modules\Signup\Providers;

use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * The customer sign-up pages: their views live under `signup::`. Their form posts are throttled per
 * network address by ThrottleSignupPosts.
 */
final class SignupServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        View::addNamespace('signup', $this->app->basePath('app/Modules/Signup/resources/views'));
    }
}
