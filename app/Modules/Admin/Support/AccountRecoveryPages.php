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
 * They change the person's account, which every website shares, and no data of the website whose address
 * they open on; the token of the link is the only right they use. So, unlike every other page of a
 * website's admin, they and their Livewire updates answer
 *  - from every address, whatever «Giới hạn nơi được vào» lists (RestrictAdminAddress): the limit may
 *    have been set by whoever took the account over;
 *  - on a website that is not open (paused, suspended…): their routes have no `site.active`;
 *  - whatever sign-in the browser still holds: one whose password was changed elsewhere
 *    (AuthenticateUpdateSession), one ended from another device (TrackSignedInDevice), staff without the
 *    authenticator app on the console (RequireConsoleAuthenticator). Those checks would refuse the very
 *    press that brings the account back, and the pages use nothing of the sign-in.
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
