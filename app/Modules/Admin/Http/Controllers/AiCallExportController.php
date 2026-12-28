<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\Ai\Console\AiCallCsvExport;
use App\Modules\Admin\Support\Ai\Console\AiCallFilter;
use App\Modules\Admin\Support\Ai\Console\AiCallLog;
use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Admin\Support\Export\ConsoleDownload;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The download behind «Xuất CSV» on «Nhật ký gọi AI». It follows the audit log's file
 * (AuditExportController): asked of whoever may read the calls, never in a support session, only from the
 * console's own page, one at a time per person. An audit row (who, which result, never the search words,
 * and whether the file has costs) is written before the first byte, or no file goes out; a second one says
 * how many calls it held and whether it was whole.
 */
final class AiCallExportController
{
    public const string EXPORTED = 'platform.ai.log_exported';

    public const string FINISHED = 'platform.ai.log_export_finished';

    /** The lock's name: the member's ulid, never their database id. */
    public static function lockKey(User $user): string
    {
        return 'ai-call-export:'.$user->ulid;
    }

    public function __invoke(Request $request, SupportSession $support, SiteTime $time, AiConsoleAccess $access, AiCallLog $log, AiCallCsvExport $export): StreamedResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $access->maySeeLog($user), 403);
        $support->forbid();
        ConsoleDownload::askedFromPage($request);
        $lock = ConsoleDownload::lock(self::lockKey($user), 'admin.aic.export_busy');

        try {
            $filter = AiCallFilter::from(Cast::string($request->query('q')), Cast::string($request->query('res')));
            [$from, $until] = $log->range();
            // no audit row, no file: a failed insert stops here, before any byte goes out
            $own = Audit::recordOrFail(self::EXPORTED, ['meta' => [
                'result' => $filter->result,
                'search' => trim($filter->q) !== '',
                'costs' => $access->maySeeCost($user),
            ]]);
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }

        return ConsoleDownload::stream(
            $lock,
            Cast::string(__('admin.aic.export_file', ['date' => $time->now()->format('d-m-Y')])).'.csv',
            function ($out, int &$written) use ($export, $user, $filter, $from, $until): bool {
                return $export->write($user, $filter, $from, $until, $out, $written);
            },
            $export->unfinished(...),
            fn (int $written, bool $complete) => Audit::record(self::FINISHED, ['meta' => ['rows' => $written, 'complete' => $complete, 'export' => $own]]),
        );
    }
}
