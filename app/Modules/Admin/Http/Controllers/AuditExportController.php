<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\AuditCsvExport;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Admin\Support\Export\ConsoleDownload;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The download behind «Tải về bảng tính (CSV)» on the operator audit log, and (site()) on a website's
 * own «Nhật ký hoạt động»: the rows the screen's
 * search and filters select, in its order (the same AuditLogFilter, read from the link's query
 * string, cleaned the same way), streamed as AuditCsvExport writes them.
 *
 * Asked here, whatever the screen showed: the reader may read the log (platform.audit.view, or the
 * super-admin), and this is not a support session (staff never take a file on a member's behalf).
 * The audit row (who, which filters, never the search text) is written before the first byte, as
 * the leads file's is: when it cannot be written, no file goes out and the member gets the admin's
 * plain error page. A second row, once the file is written, says how many rows it held, whether
 * the file is whole and which download it closes (the first row's ulid, so the two can be paired);
 * that one is best effort, as the leads file's closing row is.
 *
 * Only the console's own page may ask for the file (ConsoleDownload::askedFromPage).
 *
 * One download at a time per person: a lock named by the member's ulid, taken before the audit row
 * and let go when the file ends (or when its audit row cannot be written). A second ask while one
 * runs gets the plain «wait» page (429) with one sentence saying why, and writes nothing. The lock
 * lasts AuditCsvExport::MAX_SECONDS plus a minute at most, so a stream that never ran cannot keep
 * it; the file itself stops at MAX_SECONDS with its «unfinished» line.
 *
 * A website's file follows the same rules, asked of a member with activity.view: the website is the
 * request's own (AuditLogFilter::forSite()), its two audit rows have their own codes and carry the
 * website, so its log shows them, and what is written after the request (the chunks, the closing row)
 * enters the website again, since the request's transaction has ended by then.
 */
final class AuditExportController
{
    public const string EXPORTED = 'audit.exported';

    public const string FINISHED = 'audit.export_finished';

    /** The same two rows for a website's own log. */
    public const string SITE_EXPORTED = 'activity.exported';

    public const string SITE_FINISHED = 'activity.export_finished';

    /** How long the one-at-a-time lock lasts at most: the file's own time cap and a minute more. */
    public const int LOCK_SECONDS = ConsoleDownload::LOCK_SECONDS;

    /** The lock's name: the member's ulid, never their database id. */
    public static function lockKey(User $user): string
    {
        return 'audit-export:'.$user->ulid;
    }

    public function __invoke(Request $request, SupportSession $support, SiteTime $time, AuditCsvExport $export, Tenancy $tenancy): StreamedResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && AuditLogFilter::mayRead($user), 403);

        return $this->file($request, $user, null, $support, $time, $export, $tenancy);
    }

    /** The file of the website this request is for. */
    public function site(Request $request, CurrentSite $current, SupportSession $support, SiteTime $time, AuditCsvExport $export, Tenancy $tenancy): StreamedResponse
    {
        abort_unless($current->hasId(), 404);
        $user = Auth::user();
        abort_unless($user instanceof User && AuditLogFilter::mayReadSite($user), 403);

        return $this->file($request, $user, $current->id(), $support, $time, $export, $tenancy);
    }

    /** The services come with the request (never kept by the controller, which outlives it in a worker). */
    private function file(Request $request, User $user, ?int $siteId, SupportSession $support, SiteTime $time, AuditCsvExport $export, Tenancy $tenancy): StreamedResponse
    {
        $support->forbid();
        // asked from anywhere but the console's own page: refused before anything is written
        ConsoleDownload::askedFromPage($request);
        $lock = ConsoleDownload::lock(self::lockKey($user), $siteId === null ? 'admin.audit.export_busy' : 'admin.activity.export_busy');

        $filter = AuditLogFilter::fromRequest($request);
        if ($siteId !== null) {
            $filter = $filter->forSite($siteId);
        }
        // the file holds the rows written up to this moment, its own audit row left out
        $until = CarbonImmutable::now();
        try {
            // no audit row, no file: a failed insert stops here, before any byte goes out
            $own = Audit::recordOrFail($siteId === null ? self::EXPORTED : self::SITE_EXPORTED, ['meta' => [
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
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }

        return ConsoleDownload::stream(
            $lock,
            AuditCsvExport::fileName($time, $siteId !== null),
            function ($out, int &$written) use ($export, $filter, $until, $own): bool {
                return $export->write($filter, $until, $own, $out, $written);
            },
            $export->unfinished(...),
            function (int $written, bool $complete) use ($tenancy, $siteId, $own): void {
                $meta = ['meta' => ['rows' => $written, 'complete' => $complete, 'export' => $own]];
                if ($siteId === null) {
                    Audit::record(self::FINISHED, $meta);
                } else {
                    $tenancy->enter($siteId, fn () => Audit::record(self::SITE_FINISHED, $meta));
                }
            },
        );
    }
}
