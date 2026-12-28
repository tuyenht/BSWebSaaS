<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Staff;

use App\Modules\Admin\Notifications\PlatformStaffInvitationNotification;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\IssuedPlatformInvitation;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Support\Facades\Notification;
use SensitiveParameter;

/** Mails an invitation to the platform's staff; the one place its link is built. */
final readonly class PlatformStaffInvitationMail
{
    /** The console's accept page: a route on the platform host taking {token}. */
    public const string ROUTE = 'platform.staff.accept';

    public static function url(#[SensitiveParameter] string $token): string
    {
        return route(self::ROUTE, ['token' => $token]);
    }

    /** Call after the invitation is committed. $locale: the language of the mail; the person has none yet. */
    public function send(IssuedPlatformInvitation $issued, User $inviter, ?string $locale = null): void
    {
        $invitation = $issued->invitation;

        Notification::route('mail', $invitation->email)->notify((new PlatformStaffInvitationNotification(
            $invitation->id,
            $invitation->email,
            $inviter->name,
            $invitation->role,
            self::url($issued->token),
            app(SiteTime::class)->forDisplay($invitation->expires_at)?->format('d/m/Y H:i') ?? '',
        ))->locale($locale ?? app()->getLocale()));
    }
}
