<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Import\Data\ImportBatch;
use App\Modules\Import\Data\ImportedEntry;
use App\Modules\Import\Data\ImportedPicture;
use App\Modules\Import\Data\ImportedRedirect;
use App\Modules\Import\Data\ImportItemResult;
use App\Modules\Import\Data\ImportReport;
use App\Modules\Import\Enums\ImportOutcome;
use App\Modules\Import\Models\ImportRun;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The start and the end of an import call. Starting checks the batch, that the website is open and that
 * the member may do this here, before anything is written; a real import then gets its import_runs row.
 * Ending writes that row's counts and finished_at, and one audit row with the counts and the old
 * website's host (never content), and the connection that sent the call when there is one. A trial has
 * neither.
 */
final readonly class ImportRuns
{
    public const string AUDIT_FINISHED = 'import.run.finished';

    public function __construct(private ImportContext $context) {}

    /**
     * @param  ImportBatch<ImportedEntry|ImportedRedirect|ImportedPicture>  $batch
     * @param  Closure(): void  $authorize  throws AuthorizationException when the member may not
     * @return ImportRun|null null for a trial
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function start(int $siteId, ImportBatch $batch, int $max, User $actor, Closure $authorize): ?ImportRun
    {
        $count = count($batch->items);
        if ($count === 0 || $count > $max) {
            throw ValidationException::withMessages(['items' => __($count === 0 ? 'import.batch_empty' : 'import.batch_too_big', ['max' => $max])]);
        }
        $host = SourceAddress::host($batch->sourceHost);
        if ($host === null) {
            throw ValidationException::withMessages(['source_host' => __('import.host_invalid')]);
        }

        return $this->context->asMember($siteId, $actor, static function () use ($batch, $actor, $authorize, $host): array {
            $authorize();

            return [$batch->trial ? null : ImportRun::query()->create([
                'started_by_id' => $actor->id,
                'source_kind' => $batch->source->value,
                'channel' => $batch->channel->value,
                'source_host' => $host,
            ])];
        })[0];
    }

    /** @param  list<ImportItemResult>  $items */
    public function finish(int $siteId, ?ImportRun $run, User $actor, array $items, ?string $connection = null, int $withoutAlt = 0, ?bool $goesOn = null): ImportReport
    {
        $report = new ImportReport($run === null, $run?->ulid, $items, $withoutAlt, $goesOn);
        if ($run === null) {
            return $report;
        }
        $counts = [
            'created_count' => $report->count(ImportOutcome::Created),
            'skipped_count' => $report->count(ImportOutcome::Skipped),
            'failed_count' => $report->count(ImportOutcome::Failed),
        ];
        try {
            $this->context->write($siteId, static function () use ($run, $actor, $counts, $report, $connection): void {
                ImportRun::query()->whereKey($run->id)->update([...$counts, 'finished_at' => now()]);
                Audit::record(self::AUDIT_FINISHED, [
                    'actor_id' => $actor->id,
                    'actor_label' => $actor->email,
                    'auditable_type' => ImportRun::class,
                    'auditable_id' => $run->id,
                    'meta' => [
                        'run' => $run->ulid,
                        'source' => $run->source_kind,
                        'channel' => $run->channel,
                        'host' => $run->source_host,
                        'created' => $counts['created_count'],
                        'skipped' => $counts['skipped_count'],
                        'failed' => $counts['failed_count'],
                        'not_reached' => $report->count(ImportOutcome::NotReached),
                        ...($connection === null ? [] : ['connection' => $connection]),
                    ],
                ]);
            });
        } catch (Throwable $e) {
            // what was imported stands and is reported; the run only stays without its end
            $this->context->fault($e, ['site_id' => $siteId, 'run' => $run->ulid]);
        }

        return $report;
    }
}
