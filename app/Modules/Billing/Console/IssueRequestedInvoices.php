<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Jobs\IssueEInvoiceJob;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The sweep behind the issuing job: asks the issuer again (IssueEInvoiceJob, queued) for every original
 * invoice still `requested`, oldest first, read in pages along the staff queue's index (2123:
 * status, created_at, id). The CheckoutPaid listener is after-commit work and can be lost; this is what
 * makes sure no requested invoice is forgotten. Safe to re-run and to overlap with the listener: the job
 * writes an answer only to an invoice still requested. In phase 1 the manual issuer answers Requested and
 * nothing changes: the invoices wait for staff.
 */
final class IssueRequestedInvoices extends Command
{
    private const int PAGE = 200;

    #[\Override]
    protected $signature = 'billing:issue-invoices';

    #[\Override]
    protected $description = 'Ask the e-invoice issuer again for every original invoice still requested (safe to re-run)';

    public function handle(): int
    {
        $after = ['1970-01-01 00:00:00+00', 0];
        $asked = 0;
        do {
            $rows = DB::select(<<<'SQL'
                select ulid, created_at, id from einvoices
                where status = 'requested' and kind = 'original' and (created_at, id) > (?::timestamptz, ?)
                order by created_at, id
                limit ?
                SQL, [...$after, self::PAGE]);
            foreach ($rows as $row) {
                if (! $row instanceof stdClass) {
                    continue;
                }
                IssueEInvoiceJob::dispatch(Cast::string($row->ulid));
                $asked++;
                $after = [Cast::string($row->created_at), Cast::int($row->id)];
            }
        } while (count($rows) === self::PAGE);

        $this->info("Asked the issuer for {$asked} requested invoice(s).");

        return self::SUCCESS;
    }
}
