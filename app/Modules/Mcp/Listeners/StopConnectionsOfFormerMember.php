<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Listeners;

use App\Modules\Mcp\Actions\StopConnection;
use App\Modules\Mcp\Enums\StopReason;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Rbac\Events\SiteMembershipChanged;
use App\Modules\Tenancy\Context\CurrentSite;

/**
 * The connections a person allowed on a website stop for good when their last role there is taken, in the same
 * transaction: invited back later, they allow an application again. Only a change on the current website is
 * handled, where the roles and the connections can be read; any other leaves the connections without a member
 * behind them, and every call of those is refused. Taken in the order of the applications, as a password change
 * takes them, so the two cannot block each other.
 */
final readonly class StopConnectionsOfFormerMember
{
    public function __construct(private CurrentSite $site, private StopConnection $stop) {}

    public function handle(SiteMembershipChanged $event): void
    {
        if (! $this->site->hasId() || $this->site->id() !== $event->siteId || $event->member->roles()->exists()) {
            return;
        }

        $live = McpGrant::query()->where('user_id', $event->member->id)->whereNull('revoked_at')->orderBy('oauth_client_id')->get(['id']);
        foreach ($live as $grant) {
            $this->stop->handle($grant->id, null, StopReason::MemberLeft);
        }
    }
}
