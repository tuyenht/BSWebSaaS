<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Whether signing in with a passkey instead of the password is open (PasskeyFirstSignIn): one switch
 * per website and one for the console, both off until somebody turns them on. Only a stored `true` is on.
 *
 *  - website: site_settings group `admin_access` (how the website's admin may be entered, beside the
 *    address limit), key `passkey_first`: {"enabled": bool}. Only the website's owner (or the platform's
 *    super admin, SiteOwner) turns it, never staff signed in for support.
 *  - console: platform_settings group `security`, key `passkey_first`, the same shape. Only the
 *    platform's super admin turns it.
 */
final readonly class PasskeyFirstSwitch
{
    public const string SITE_GROUP = AdminAddressLimit::GROUP;

    public const string CONSOLE_GROUP = LoginTurnstile::GROUP;

    public const string KEY = 'passkey_first';

    public function __construct(
        private SettingsRepository $site,
        private PlatformSettings $platform,
        private CurrentSite $current,
        private SupportSession $support,
    ) {}

    /** The switch of the plane this request is on; off where there is neither the console nor a website. */
    public function on(): bool
    {
        if (AdminPlane::isPlatform()) {
            return $this->onConsole();
        }

        return $this->current->hasId() && $this->onWebsite();
    }

    /** The current website's switch. */
    public function onWebsite(): bool
    {
        return self::enabledIn($this->site->get(self::SITE_GROUP, self::KEY));
    }

    public function onConsole(): bool
    {
        return self::enabledIn($this->platform->get(self::CONSOLE_GROUP, self::KEY));
    }

    /**
     * Turns the current website's switch; a value equal to the saved one writes and records nothing.
     * Answers whether it changed.
     *
     * @throws AuthorizationException inside a support session, or for anyone but the owner
     */
    public function setWebsite(User $actor, bool $enabled): bool
    {
        $this->support->forbid();
        if (! SiteOwner::is($actor)) {
            throw new AuthorizationException;
        }

        // only the sign-in reads it: no page a visitor sees changes, so nothing is purged at the edge
        $written = app(EdgeCachePause::class)->during(
            fn (): ?array => $this->site->change(self::SITE_GROUP, self::KEY, self::turn($enabled)),
        );
        if ($written === null) {
            return false;
        }

        Audit::record('settings.passkey_first.changed', [
            'actor_id' => $actor->getAuthIdentifier(),
            'actor_label' => $actor->email,
            'meta' => ['enabled' => $enabled, 'was' => ! $enabled],
        ]);

        return true;
    }

    /**
     * Turns the console's switch, as setWebsite() does for a website.
     *
     * @throws AuthorizationException for anyone but a super admin of the platform
     */
    public function setConsole(User $actor, bool $enabled): bool
    {
        if (! app(PlatformAccess::class)->isSuperAdmin($actor)) {
            throw new AuthorizationException;
        }
        if ($this->platform->change(self::CONSOLE_GROUP, self::KEY, self::turn($enabled)) === null) {
            return false;
        }

        Audit::record('platform.security.passkey_first', [
            'actor_id' => $actor->getAuthIdentifier(),
            'actor_label' => $actor->email,
            'meta' => ['enabled' => $enabled, 'was' => ! $enabled],
        ]);

        return true;
    }

    /** @return callable(array<string, mixed>|null): (array<string, mixed>|null) */
    private static function turn(bool $enabled): callable
    {
        return static fn (?array $value): ?array => self::enabledIn($value) === $enabled ? null : ['enabled' => $enabled];
    }

    /** @param  array<mixed>|null  $value */
    private static function enabledIn(?array $value): bool
    {
        return ($value['enabled'] ?? null) === true;
    }
}
