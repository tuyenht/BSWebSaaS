<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use App\Modules\Admin\Support\Export\ConsoleDownload;
use App\Modules\Admin\Support\Export\SpreadsheetText;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Number;

/**
 * «Xuất CSV» of «Nhật ký gọi AI»: the calls the list's search and result select, newest first, with the
 * list's columns (the exact cost, for whoever sees costs). They are read CHUNK at a time, each read under
 * the list's own time limit, and AiCallLog asks before each what the reader may see. A file holds
 * MAX_ROWS calls at most, and says so in its last line when there were more.
 */
final readonly class AiCallCsvExport
{
    public const int CHUNK = 1000;

    public const int MAX_ROWS = 50_000;

    public function __construct(private AiCallLog $log, private AiConsoleAccess $access, private SiteTime $time) {}

    /**
     * Writes the file to $out, counting the calls written in $written as it goes. Returns whether every call
     * asked for is in it: not when there were more than $most, when the time ran out, when the reader may no
     * longer see the costs its first line announces, or when the browser went away.
     *
     * @param  resource  $out
     */
    public function write(User $user, AiCallFilter $filter, CarbonImmutable $from, CarbonImmutable $until, $out, int &$written = 0, int $most = self::MAX_ROWS): bool
    {
        fwrite($out, SpreadsheetText::BOM);
        $seesCost = $this->access->maySeeCost($user);
        SpreadsheetText::put($out, array_map(
            fn (string $key): string => Cast::string(__('admin.aic.'.$key)),
            ['log_at', 'log_site', 'log_job', 'log_model', 'log_result', 'log_units', $seesCost ? 'csv_cost' : 'log_fallback'],
        ));

        $written = 0;
        $deadline = CarbonImmutable::now()->addSeconds(ConsoleDownload::MAX_SECONDS);
        $after = null;
        while (true) {
            // one more than fits tells a file that is full from one that is whole
            $size = min(self::CHUNK, $most - $written + 1);
            $calls = $this->log->chunk($user, $filter, $from, $until, $after, $size);
            foreach ($calls as $call) {
                if ($written === $most) {
                    SpreadsheetText::put($out, [Cast::string(__('admin.aic.csv_most', ['n' => Number::format($most, locale: app()->getLocale())]))]);

                    return false;
                }
                if ($seesCost && $call->cost === null) {
                    // the right to see costs went away while the file was written: no figure is made up for it
                    $this->unfinished($out);

                    return false;
                }
                SpreadsheetText::put($out, [
                    $this->time->forDisplay($call->at)?->format('d/m/Y H:i:s') ?? '',
                    $call->site, $call->job(), $call->model, $call->resultText(), $call->unitsText(),
                    $seesCost ? AiMoney::exact((int) $call->cost) : $call->fallbackText(),
                ]);
                $written++;
                $after = $call->ulid;
            }
            flush();
            if (connection_aborted() === 1) {
                return false;
            }
            if (count($calls) < $size) {
                return true;
            }
            if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                $this->unfinished($out);

                return false;
            }
        }
    }

    /**
     * The last line of a file that could not be finished, so whoever opens it sees it is not whole.
     *
     * @param  resource  $out
     */
    public function unfinished($out): void
    {
        SpreadsheetText::put($out, [Cast::string(__('admin.audit.csv_unfinished'))]);
    }
}
