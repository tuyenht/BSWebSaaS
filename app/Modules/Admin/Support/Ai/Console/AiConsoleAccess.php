<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;

/**
 * Who sees what on the console's «Điều phối AI» screen. The platform administrators
 * (platform.ai.manage) open every tab. platform.ai.view alone opens the overview only for the staff who
 * also run billing (platform.billing.manage), because every figure there is what the AI costs us;
 * anyone else who holds it may read calls without their cost, never a cost.
 *
 * The AI catalog and rollups are platform-wide tables with no row-level security: every reader asks
 * here first. A permission the database does not hold yet (a release that has not synced its
 * permissions) counts as not given.
 */
final readonly class AiConsoleAccess
{
    public const string OVERVIEW = 'overview';

    public const string PROVIDERS = 'providers';

    public const string MODELS = 'models';

    public const string ROUTES = 'routes';

    /**
     * Customers' requests for more AI words or images. The screen has no such tab yet, so tabs() names it for
     * nobody. Once tabs() does, the bell's notice of a new request leads there (NotificationLink), for the
     * readers it names it for.
     */
    public const string REQUESTS = 'requests';

    public function __construct(private PlatformAccess $platform) {}

    public function mayManage(User $user): bool
    {
        return $this->has($user, 'platform.ai.manage');
    }

    /** Whether $user may read what the AI costs the platform. */
    public function maySeeCost(User $user): bool
    {
        return $this->mayManage($user)
            || ($this->has($user, 'platform.ai.view') && $this->has($user, 'platform.billing.manage'));
    }

    /** @return list<string> the tabs $user may open, in the screen's order; empty: no access */
    public function tabs(User $user): array
    {
        return match (true) {
            $this->mayManage($user) => [self::OVERVIEW, self::PROVIDERS, self::MODELS, self::ROUTES],
            $this->maySeeCost($user) => [self::OVERVIEW],
            default => [],
        };
    }

    private function has(User $user, string $permission): bool
    {
        return $this->platform->isSuperAdmin($user)
            || $this->platform->onPlatform(static fn (): bool => $user->checkPermissionTo($permission));
    }
}
