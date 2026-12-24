<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Rbac\Support\PlatformAccess;

/**
 * Whether an application is connected to the website whose context is open, right now: the connection is not
 * stopped, it is this person's, and they are still platform staff with a role on the website and an
 * authenticator app, which the console asked of them when they allowed it. Without the app it is refused and
 * nothing ends: it works again once the app is on. A connection of another website is not found here (row
 * security). The application itself being stopped is the caller's to check.
 */
final readonly class CheckConnection
{
    public function __construct(private PlatformAccess $platform) {}

    public function live(string $clientId, int $userId): ?Connection
    {
        $grant = McpGrant::query()->where('oauth_client_id', $clientId)->where('user_id', $userId)->whereNull('revoked_at')->first();
        $user = $grant === null ? null : User::query()->find($userId);

        return $grant !== null && $user !== null && $user->hasAuthenticatorApp() && $this->platform->isOperator($user) && $user->roles()->exists()
            ? new Connection($grant, $user, $grant->scopes)
            : null;
    }
}
