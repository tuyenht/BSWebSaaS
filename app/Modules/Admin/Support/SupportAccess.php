<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Contracts\SupportStaffRule;
use App\Modules\Shared\Support\EdgeCachePause;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * The website owner's switch "allow support staff to sign in as a member" (design.md v2.34), on by
 * default. Read and written in the current site's context. Only the website's owner (or a platform
 * operator, SiteOwner) may flip it — not every holder of settings.manage — and staff signed in for
 * support never can: they would be switching their own access back on. The calls of an application a staff
 * member connected to the website keep to it too (Shared\Contracts\SupportStaffRule).
 */
final readonly class SupportAccess implements SupportStaffRule
{
    public const string GROUP = 'support_access';

    public const string KEY = 'config';

    public function __construct(
        private SettingsRepository $settings,
        private SupportSession $support,
    ) {}

    #[\Override]
    public function allowed(): bool
    {
        return self::enabledIn($this->settings->get(self::GROUP, self::KEY));
    }

    /** The switch as a saved row's value holds it (no row, or no value: on). */
    public static function enabledIn(mixed $value): bool
    {
        return (bool) ((is_array($value) ? $value : [])['enabled'] ?? true);
    }

    /**
     * Switches it, reading and writing the row under its lock; a value equal to the saved one writes
     * and records nothing. The audit row names what it was. Answers whether it changed.
     *
     * @throws AuthorizationException inside a support session, or for anyone but the owner
     */
    public function set(User $actor, bool $enabled): bool
    {
        $this->support->forbid();
        if (! SiteOwner::is($actor)) {
            throw new AuthorizationException;
        }

        $was = true;
        $change = function (?array $value) use ($enabled, &$was): ?array {
            $was = self::enabledIn($value);
            /** @var array<string, mixed> $kept */
            $kept = $value ?? [];
            $kept['enabled'] = $enabled;

            return $was === $enabled ? null : $kept;
        };
        // only the admin reads it: no page a visitor sees changes, so nothing is purged at the edge
        $written = app(EdgeCachePause::class)->during(fn (): ?array => $this->settings->change(self::GROUP, self::KEY, $change));
        if ($written === null) {
            return false;
        }

        Audit::record('settings.support_access.changed', ['meta' => ['enabled' => $enabled, 'was' => $was]]);

        return true;
    }
}
