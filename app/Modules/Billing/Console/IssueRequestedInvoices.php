<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Jobs\IssueEInvoiceJob;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use App\Modules\Shared\Contracts\ManualEInvoiceIssuer;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The sweep behind the issuing job: asks the issuer again (IssueEInvoiceJob, queued) for every invoice
 * still `requested` (originals, replacements and adjustments), oldest first, read in pages along the staff queue's index (2123:
 * status, created_at, id). The CheckoutPaid listener is after-commit work and can be lost; this is what
 * makes sure no requested invoice is forgotten. Safe to re-run and to overlap with the listener: the job
 * writes an answer only to an invoice still requested, and asks for an adjustment only in its turn (the
 * order's earlier adjustments answered first, AdjustmentTurn), whatever order the queued jobs run in.
 *
 * An issuer whose invoices staff issue by hand (ManualEInvoiceIssuer, phase 1) is asked nothing: it would
 * answer Requested and nothing would change, so the invoices simply wait for staff in their queue.
 */
final class IssueRequestedInvoices extends Command
{
    /** How many invoices are read at a time, unless --page says otherwise. */
    public const int PAGE = 200;

    #[\Override]
    protected $signature = 'billing:issue-invoices {--page='.self::PAGE.' : How many invoices are read at a time}';

    #[\Override]
    protected $description = 'Ask the e-invoice issuer again for every invoice still requested (safe to re-run)';

    public function handle(EInvoiceIssuer $issuer): int
    {
        if ($issuer instanceof ManualEInvoiceIssuer) {
            $this->info('The e-invoice issuer is staff issuing by hand: nothing to ask again.');

            return self::SUCCESS;
        }
        $page = filter_var($this->option('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($page === false) {
            $this->error('--page must be a whole number of 1 or more.');

            return self::INVALID;
        }

        $after = ['1970-01-01 00:00:00+00', 0];
        $asked = 0;
        do {
            $rows = DB::select(<<<'SQL'
                select ulid, created_at, id from einvoices
                where status = 'requested' and (created_at, id) > (?::timestamptz, ?)
                order by created_at, id
                limit ?
                SQL, [...$after, $page]);
            foreach ($rows as $row) {
                if (! $row instanceof stdClass) {
                    continue;
                }
                IssueEInvoiceJob::dispatch(Cast::string($row->ulid));
                $asked++;
                $after = [Cast::string($row->created_at), Cast::int($row->id)];
            }
        } while (count($rows) === $page);

        $this->info("Asked the issuer for {$asked} requested invoice(s).");

        return self::SUCCESS;
    }
}
