<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use App\Modules\Audit\AuditService;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Enums\StopReason;
use App\Modules\Mcp\Models\McpGrant;
use Laravel\Passport\Passport;

/**
 * Stops a connection of the website whose context is open, for good: the connection, its application and its
 * tokens end together with the line in the website's log. The next call and the next renewal are refused; to
 * work here again the application registers anew and somebody allows it.
 */
final readonly class StopConnection
{
    public function __construct(private EndTokens $tokens) {}

    /**
     * @param  User|null  $by  who stopped it, when a person did
     * @return bool false when there is no such connection here or it was stopped before: nothing is written
     */
    public function handle(int $grantId, ?User $by, StopReason $reason): bool
    {
        $grant = McpGrant::query()->find($grantId);
        if ($grant === null) {
            return false;
        }

        // Whoever stops it, whose row the update below refers to, then the application: as everywhere in this module.
        if ($by !== null) {
            User::query()->whereKey($by->id)->lock('for key share')->first(['id']);
        }
        $application = Passport::client()->newQuery()->whereKey($grant->oauth_client_id)->lockForUpdate()->first(['id', 'revoked']);
        if ($application === null || $application->getAttribute('revoked') === true) {
            return false;   // a password change or leaving the staff ended it: the website's own row does not say so
        }
        $stopped = McpGrant::query()->whereKey($grant->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_by_id' => $by?->id]);
        if ($stopped === 0) {
            return false;
        }

        Passport::client()->newQuery()->whereKey($grant->oauth_client_id)->update(['revoked' => true]);
        $this->tokens->of([$grant->oauth_client_id]);

        Audit::recordOrFail('mcp.connection.stopped', [
            'site_id' => $grant->site_id,
            AuditService::BY_PLATFORM => true,   // only the platform stops one: its command, or its staff on the console
            ...($by === null ? [] : ['actor_id' => $by->id, 'actor_label' => $by->email]),
            'auditable_type' => McpGrant::class,
            'auditable_id' => $grant->id,
            'meta' => ['connection' => $grant->ulid, 'reason' => $reason->value],
        ]);

        return true;
    }
}
