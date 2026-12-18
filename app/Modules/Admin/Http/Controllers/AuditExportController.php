<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\AuditCsvExport;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The download behind «Tải về bảng tính (CSV)» on the operator audit log: the rows the screen's
 * search and filters select, in its order (the same AuditLogFilter, read from the link's query
 * string, cleaned the same way), streamed as AuditCsvExport writes them.
 *
 * Asked here, whatever the screen showed: the reader may read the log (platform.audit.view, or the
 * super-admin), and this is not a support session (staff never take a file on a member's behalf).
 * The audit row (who, which filters, never the search text) is written before the first byte, as
 * the leads file's is: when it cannot be written, no file goes out and the member gets the admin's
 * plain error page. A second row, once the file is written, says how many rows it held and whether
 * the file is whole; that one is best effort, as the leads file's closing row is.
 */
final class AuditExportController
{
    public const string EXPORTED = 'audit.exported';

    public const string FINISHED = 'audit.export_finished';

    public function __invoke(Request $request, SupportSession $support, SiteTime $time, AuditCsvExport $export): StreamedResponse
    {
        abort_unless(AuditLogFilter::mayRead(Auth::user()), 403);
        $support->forbid();

        $filter = AuditLogFilter::fromRequest($request);
        // the file holds the rows written up to this moment, its own audit row left out
        $until = CarbonImmutable::now();
        // no audit row, no file: a failed insert stops here, before any byte goes out
        $own = Audit::recordOrFail(self::EXPORTED, ['meta' => [
            'groups' => $filter->groups,
            'sites' => count($filter->sites),
            'people' => count($filter->people),
            'when' => $filter->when,
            'from' => $filter->from,
            'to' => $filter->to,
            'support' => $filter->support,
            'session' => $filter->session !== '',
            'search' => trim($filter->q) !== '',
            'sort' => $filter->sort,
        ]]);

        return new StreamedResponse(function () use ($export, $filter, $until, $own): void {
            // A big log takes longer than a page: no time limit while this file is written (the
            // worker's own limit is put back afterwards, since an Octane worker sets it once when it
            // starts), and the writer is not stopped when the browser goes away, so it can see that
            // and say so in the closing audit row.
            $limit = (int) ini_get('max_execution_time');
            set_time_limit(0);
            $ignored = ignore_user_abort(true);
            $out = fopen('php://output', 'wb');
            $written = 0;
            $complete = false;
            try {
                if ($out === false) {
                    return;
                }
                try {
                    $complete = $export->write($filter, $until, $own, $out, $written);
                } catch (Throwable $e) {
                    // a search no index serves gives up at the list's time limit, as on the screen
                    if (! ($e instanceof QueryException && BoundedRead::timedOut($e))) {
                        report($e);
                    }
                    // the browser already holds part of the file: its last line says it is not whole
                    $export->unfinished($out);
                }
            } finally {
                if ($out !== false) {
                    fclose($out);
                }
                Audit::record(self::FINISHED, ['meta' => ['rows' => $written, 'complete' => $complete]]);
                ignore_user_abort((bool) $ignored);
                set_time_limit($limit);
            }
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-16LE',
            'Content-Disposition' => 'attachment; filename="'.AuditCsvExport::fileName($time).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
