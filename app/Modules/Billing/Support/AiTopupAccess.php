<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Who among the platform's staff reads, takes and closes customers' requests for more AI words or images:
 * one permission for all three. The table has no row-level security, so every staff action and reader asks
 * here first. A permission the database does not hold yet counts as not given.
 */
final readonly class AiTopupAccess
{
    public const string PERMISSION = 'platform.ai.requests';

    public function __construct(private PlatformAccess $platform) {}

    public function allows(User $staff): bool
    {
        return $this->platform->holds($staff, self::PERMISSION);
    }

    /** @throws AuthorizationException */
    public function authorize(User $staff): void
    {
        if (! $this->allows($staff)) {
            throw new AuthorizationException;
        }
    }
}
