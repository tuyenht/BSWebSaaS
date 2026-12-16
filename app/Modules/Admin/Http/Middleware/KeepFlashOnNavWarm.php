<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The side menu's hover warm-up (resources/js/admin-nav-warm.js) asks for a page before the click, and
 * its answer may never be used. A message flashed for the next page (a «Đã lưu» notice after a save
 * that redirects) is kept by Laravel for exactly one more request: the session holds its key under
 * `_flash.old`, and saving the session at the end of that request forgets it. A warm-up would be that
 * request, and the page the user then opens would show no message. So a warm-up (header X-Bs-Nav-Warm)
 * that finds such a message keeps it for the next request (reflash) and marks its answer
 * «X-Bs-Nav-Warm: skip»: the browser never hands that answer to Livewire (it carries the message, which
 * the next request shows again), and the page the user opens shows the message once.
 * A warm-up with nothing flashed, and every other request, pass through unchanged.
 */
final class KeepFlashOnNavWarm
{
    public const HEADER = 'X-Bs-Nav-Warm';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $keep = $request->isMethodSafe()
            && $request->headers->get(self::HEADER) === '1'
            && $request->hasSession()
            && $request->session()->get('_flash.old', []) !== [];

        if ($keep) {
            $request->session()->reflash();
        }

        $response = $next($request);

        if ($keep) {
            $response->headers->set(self::HEADER, 'skip');
        }

        return $response;
    }
}
