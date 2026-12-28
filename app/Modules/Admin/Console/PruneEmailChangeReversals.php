<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Support\EmailChangeReversals;
use Illuminate\Console\Command;

/**
 * Retention of the requests to undo a sign-in email change: each holds two email addresses, so it
 * goes a few days after it expired (EmailChangeReversals::KEEP_DAYS), used or not. A rerun is a
 * no-op. Scheduled daily (routes/console.php).
 */
final class PruneEmailChangeReversals extends Command
{
    #[\Override]
    protected $signature = 'email-reversals:prune';

    #[\Override]
    protected $description = 'Remove the expired requests to undo a sign-in email change.';

    public function handle(EmailChangeReversals $reversals): int
    {
        $this->info('Removed '.$reversals->purge().' expired email change reversal(s).');

        return self::SUCCESS;
    }
}
