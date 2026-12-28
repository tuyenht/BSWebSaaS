<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Billing\Support\AiTopupAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;

/**
 * Who sees what on the console's «Điều phối AI» screen. The platform administrators
 * (platform.ai.manage) open every tab. platform.ai.view alone opens the overview only for the staff who
 * also run billing (platform.billing.manage), because its figures are what the AI costs us. The log of
 * the calls is for all of them; whoever may not see a cost reads it without.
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

    /** «Nhật ký»: the calls of every website. */
    public const string LOG = 'logs';

    /**
     * Customers' requests for more AI words or images, for whoever handles them (AiTopupAccess), whose bell
     * leads here (NotificationLink). That right opens this tab alone.
     */
    public const string REQUESTS = 'requests';

    public function __construct(private PlatformAccess $platform, private AiTopupAccess $topup) {}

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

    /** Whether $user may read the calls of every website; what they cost is maySeeCost(). */
    public function maySeeLog(User $user): bool
    {
        return $this->mayManage($user) || $this->has($user, 'platform.ai.view');
    }

    /** @return list<string> the tabs $user may open, in the screen's order; empty: no access */
    public function tabs(User $user): array
    {
        $tabs = match (true) {
            $this->mayManage($user) => [self::OVERVIEW, self::PROVIDERS, self::MODELS, self::ROUTES, self::LOG],
            $this->maySeeCost($user) => [self::OVERVIEW, self::LOG],
            $this->maySeeLog($user) => [self::LOG],
            default => [],
        };

        return $this->topup->allows($user) ? [...$tabs, self::REQUESTS] : $tabs;
    }

    private function has(User $user, string $permission): bool
    {
        return $this->platform->isSuperAdmin($user)
            || $this->platform->onPlatform(static fn (): bool => $user->checkPermissionTo($permission));
    }
}
