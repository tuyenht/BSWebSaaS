<?php

declare(strict_types=1);

namespace App\Modules\Admin\Errors;

use Illuminate\Http\Request;

/**
 * Why a paused website stayed paused for the signed-in member who came to its admin: ResumePausedSite
 * writes it on the request, AdminErrorPages draws the page for it (design board 02 «Tổng quan», the
 * «Tạm dừng» states). A refusal with none (platform staff, a support session) keeps the plain page.
 */
enum PausedRefusal
{
    /** The customer's owner: their other unpaid websites take every place of the limit. */
    case OwnerOverLimit;

    /** The customer's owner: their trial went to another website, or this one is the trial and another of theirs is open. */
    case OwnerTrialUsed;

    /** Any other owner or admin of the website, for either reason: which one is the customer's owner's alone to read. */
    case Admin;

    /** The owner or an admin: opening it failed, or could not be judged. */
    case NotReopened;

    /** A member whose role does not open it. */
    case Member;

    public function writeTo(Request $request): void
    {
        $request->attributes->set(self::class, $this);
    }

    public static function of(Request $request): ?self
    {
        $refusal = $request->attributes->get(self::class);

        return $refusal instanceof self ? $refusal : null;
    }
}
