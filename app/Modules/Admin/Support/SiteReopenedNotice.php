<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Http\Middleware\KeepFlashOnNavWarm;
use Illuminate\Http\Request;

/**
 * «Website đã mở lại» waiting for the member whose sign-in opened a paused website again: kept in their
 * session under that website's id until its «Tổng quan» has shown it once, whichever page they came to
 * first. Another website's «Tổng quan» neither shows nor uses it up.
 */
final class SiteReopenedNotice
{
    private const string KEY = 'admin.site_reopened';

    public static function leave(int $siteId): void
    {
        session()->put(self::KEY.'.'.$siteId, true);
    }

    /**
     * Whether the notice waits for website $siteId, used up by the asking. A menu warm-up
     * (KeepFlashOnNavWarm) uses up nothing: its answer is dropped, and the page then opened shows it.
     */
    public static function take(Request $request, int $siteId): bool
    {
        if (session()->get(self::KEY.'.'.$siteId) !== true) {
            return false;
        }
        if ($request->headers->get(KeepFlashOnNavWarm::HEADER) !== '1') {
            session()->forget(self::KEY.'.'.$siteId);
        }

        return true;
    }

    /** Whether the notice waits for website $siteId, nothing used up. */
    public static function waiting(int $siteId): bool
    {
        return session()->get(self::KEY.'.'.$siteId) === true;
    }
}
