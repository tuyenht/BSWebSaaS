<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;

/**
 * «Tài khoản của tôi» asked for the member's password (ConfirmIdentity) before linking a sign-in
 * account: a one-time grant in the session, for that member, that provider and that host, which the
 * start of the link (OAuthController) spends. Without it no link starts, whatever address is opened.
 */
final class SocialLinkGrant
{
    public const string KEY = 'account.social_link';

    /** The page goes on to the start at once: the grant only has to last that one step. */
    private const int SECONDS = 120;

    public static function put(User $user, string $provider): void
    {
        session()->put(self::KEY, [
            'user' => $user->id,
            'provider' => $provider,
            'host' => request()->getHost(),
            'until' => now()->getTimestamp() + self::SECONDS,
        ]);
    }

    /** Whether the member may start this link now. The grant is gone afterwards, whatever the answer. */
    public static function take(User $user, string $provider): bool
    {
        $grant = session()->pull(self::KEY);

        return is_array($grant)
            && ($grant['user'] ?? null) === $user->id
            && ($grant['provider'] ?? null) === $provider
            && ($grant['host'] ?? null) === request()->getHost()
            && Cast::int($grant['until'] ?? null) >= now()->getTimestamp();
    }
}
