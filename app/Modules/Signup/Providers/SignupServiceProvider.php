<?php

declare(strict_types=1);

namespace App\Modules\Signup\Providers;

use App\Modules\Signup\Console\PurgeAbuseReports;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * The customer sign-up pages: their views live under `signup::`. Their form posts are throttled per
 * network address by ThrottleSignupPosts. Also the page that reports a free-trial website, and its deletion
 * by age.
 */
final class SignupServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        View::addNamespace('signup', $this->app->basePath('app/Modules/Signup/resources/views'));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeAbuseReports::class]);
        }
    }
}
