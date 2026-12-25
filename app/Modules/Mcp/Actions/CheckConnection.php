<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Mcp\Support\StaffAccess;

/**
 * Whether an application is connected to the website whose context is open, right now: the connection is not
 * stopped, it is this person's, they may still work in the website (StaffAccess) and they still have the
 * authenticator app the console asked of them when they allowed it. Without one of the last two it is refused
 * and nothing ends: it works again once that is back. A connection of another website is not found here (row
 * security). The application itself being stopped is the caller's to check.
 */
final readonly class CheckConnection
{
    public function __construct(private StaffAccess $staff) {}

    public function live(string $clientId, int $userId): ?Connection
    {
        $grant = McpGrant::query()->where('oauth_client_id', $clientId)->where('user_id', $userId)->whereNull('revoked_at')->first();
        $user = $grant === null ? null : User::query()->find($userId);

        return $grant !== null && $user !== null && $user->hasAuthenticatorApp() && $this->staff->allows($user)
            ? new Connection($grant, $user, $grant->scopes)
            : null;
    }
}
