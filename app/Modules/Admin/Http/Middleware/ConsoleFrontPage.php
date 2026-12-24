<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Http\Middleware\AddSecurityHeaders;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The console host's front page has two faces on one address: a visitor gets the public intro (the
 * Google/Facebook app reviews need a public page saying what the app is), and someone signed in goes on
 * through the console's own checks to «Tổng quan».
 *
 * Ordered right before the sign-in check (bootstrap/app.php), after the session and its host are settled.
 * A console link pressed after the session ended (only the console's own pages send X-Livewire-Navigate)
 * goes on to the sign-in check as well, not to the intro.
 *
 * The middleware that usually follow that check in the `web` group never run for the visitor, so the
 * intro is given its language and the security headers here.
 */
final readonly class ConsoleFrontPage
{
    public function __construct(private AddSecurityHeaders $headers, private SetLocale $locale) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check() || $request->header('X-Livewire-Navigate') === '1') {
            return $next($request);
        }

        return $this->headers->handle($request, fn (Request $request): Response => $this->locale->handle(
            $request, fn (): Response => response()->view('admin::platform-intro'),
        ));
    }
}
