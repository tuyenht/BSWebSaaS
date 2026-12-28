<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Console;

use App\Modules\Rbac\Models\PlatformInvitation;
use Illuminate\Console\Command;

/**
 * Retention of the invitations to the platform's staff: each holds a name and an address, kept KEEP_DAYS
 * after it was accepted, withdrawn or ran out. Who invited whom stays in the audit log. An invitation
 * mailed again meanwhile has a new expiry, so the delete, which reads the row again, leaves it alone.
 * Scheduled daily (routes/console.php).
 */
final class PrunePlatformInvitations extends Command
{
    public const int KEEP_DAYS = 90;

    #[\Override]
    protected $signature = 'staff:prune-invitations';

    #[\Override]
    protected $description = 'Remove invitations to the platform staff that were answered, withdrawn or ran out more than 90 days ago.';

    public function handle(): int
    {
        $removed = PlatformInvitation::query()
            ->whereRaw('coalesce(accepted_at, revoked_at, expires_at) < ?', [now()->subDays(self::KEEP_DAYS)])
            ->delete();
        $this->info('Removed '.(is_int($removed) ? $removed : 0).' old staff invitation(s).');

        return self::SUCCESS;
    }
}
