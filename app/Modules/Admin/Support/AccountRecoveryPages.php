<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Livewire\NotMe;
use App\Modules\Admin\Livewire\ResetPassword;
use Illuminate\Http\Request;

/**
 * The pages on which a person gets their own account back with a link from a mail: «Không phải tôi» and
 * «Đặt mật khẩu mới». This is the one place that says which they are.
 *
 * They change the person's account, which every website shares; the token of the link is the only right
 * they use to change it. The one thing of a website they change is an invitation the account itself sent,
 * which the browser that has just taken the account back may withdraw for a short while (SentInvitations):
 * a right in its session, given by that press, and not the sign-in either. So, unlike every other
 * page of a website's admin, they and their Livewire updates answer
 *  - from every address, whatever «Giới hạn nơi được vào» lists (RestrictAdminAddress): the limit may
 *    have been set by whoever took the account over;
 *  - on a website that is not open (paused, suspended…): their routes have no `site.active`;
 *  - whatever sign-in the browser still holds: one whose password was changed elsewhere
 *    (AuthenticateUpdateSession), one ended from another device (TrackSignedInDevice), staff without the
 *    authenticator app on the console (RequireConsoleAuthenticator), a member without it on a website that
 *    asks for it (RequireWebsiteAuthenticator). Those checks would refuse the very
 *    press that brings the account back, and the pages use nothing of the sign-in.
 *
 * One action asks for no token: «Gửi liên kết mới» under a dead reset link, which only needs the address
 * the link carries. It stays open from every address and on a website that is not open too, on purpose,
 * though the limit and a suspended website refuse «Quên mật khẩu»: a dead link must have a way on, and
 * the mail signs nobody in. It goes only to that address, only when it is a member's, within the hourly
 * caps shared with «Quên mật khẩu», and the page answers the same for any address.
 *
 * The sign-in that follows, and everything behind it, stays under all of them. A page belongs here only
 * if it reads and changes nothing by who is signed in.
 */
final class AccountRecoveryPages
{
    /** @var list<class-string> */
    public const array COMPONENTS = [NotMe::class, ResetPassword::class];

    /** Whether $request is a Livewire update of these pages and of nothing else. */
    public static function updatedBy(Request $request): bool
    {
        return LivewireUpdate::only($request, self::COMPONENTS);
    }
}
