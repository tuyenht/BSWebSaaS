<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Notifications\SiteExportNotification;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;

/**
 * How an export ends: its row, the audit row and the mail to whoever asked, in one short transaction of the
 * website's context. Whoever finds the export ended already changes nothing, so a job handed out twice, the
 * job's own failed() and the hourly sweep never end one twice.
 */
final readonly class SiteExportOutcome
{
    /** Codes of `error_code` beside those of SiteExportStopped. */
    public const string FAULT = 'fault';

    public const string BUSY = 'busy';

    public const string RIGHT = 'right';

    /** @var list<string> every code the screen and the mail have a sentence for (`site_export.error.*`) */
    public const array CODES = [
        SiteExportStopped::DISK, SiteExportStopped::SIZE, SiteExportStopped::TIME, SiteExportStopped::STORAGE,
        SiteExportStopped::READING, SiteExportStopped::TOO_MANY,
        self::FAULT, self::BUSY, self::RIGHT,
    ];

    public function __construct(private Tenancy $tenancy) {}

    /** Why an export of $scope failed, in words; only one of the content may be told of its lighter format. */
    public static function sentence(string $code, string $scope): string
    {
        $own = $scope !== SiteExport::CONTENT && in_array($code, [SiteExportStopped::SIZE, SiteExportStopped::TIME], true);

        return __('site_export.error.'.$code.($own ? '_library' : ''));
    }

    /**
     * Its file is in the private store and offered from now on; with $files, all its files are.
     *
     * @param  array<string, int>  $counts
     * @param  list<array{bytes: int, pictures: int}>|null  $files
     * @param  array{file: int, attempt: int}|null  $run  only while the export stands at this try of this file
     * @return bool false: the export ended otherwise meanwhile, or is made by another run
     */
    public function ready(int $siteId, int $exportId, int $bytes, array $counts, ?string $screenUrl, ?array $files = null, ?array $run = null): bool
    {
        return $this->end($siteId, $exportId, [SiteExport::RUNNING], [
            'status' => SiteExport::READY,
            'bytes' => $bytes,
            'counts' => $counts,
            'files' => $files,
            'expires_at' => now()->addHours(SiteExportStorage::KEEP_HOURS),
        ], 'settings.content_export.finished', ['bytes' => $bytes, ...$counts], $screenUrl, $run);
    }

    /**
     * @param  list<string>  $from  only when it still stands at one of these
     * @param  array{file: int, attempt: int}|null  $run  only while it stands at this try of this file
     */
    public function failed(int $siteId, int $exportId, string $code, ?string $screenUrl, array $from = [SiteExport::QUEUED, SiteExport::RUNNING], ?array $run = null): bool
    {
        return $this->end($siteId, $exportId, $from, [
            'status' => SiteExport::FAILED,
            'error_code' => $code,
        ], 'settings.content_export.failed', ['reason' => $code], $screenUrl, $run);
    }

    /**
     * @param  list<string>  $from
     * @param  array<string, mixed>  $change
     * @param  array<string, int|string>  $meta
     * @param  array{file: int, attempt: int}|null  $run
     */
    private function end(int $siteId, int $exportId, array $from, array $change, string $action, array $meta, ?string $screenUrl, ?array $run): bool
    {
        return $this->tenancy->enter($siteId, static function () use ($siteId, $exportId, $from, $change, $action, $meta, $screenUrl, $run): bool {
            $export = SiteExport::query()->whereKey($exportId)->lockForUpdate()->first();
            if ($export === null || ! in_array($export->status, $from, true) || ($run !== null && ! $export->isAt(...$run))) {
                return false;
            }
            $export->update([...$change, 'finished_at' => now()]);
            Audit::record($action, ['auditable_type' => SiteExport::class, 'auditable_id' => $export->id, 'meta' => ['scope' => $export->scope, ...$meta]]);

            $asker = $export->requested_by === null ? null : User::query()->find($export->requested_by);
            if ($asker !== null && ! $asker->hasNoAddress()) {
                (new SiteExportNotification($siteId, $export->error_code, $export->expires_at?->toIso8601String(), $screenUrl, $export->scope, $export->counts['pictures_unread'] ?? 0))
                    ->locale($asker->preferredLocale() ?? $export->locale)
                    ->tellAfterCommit($asker);
            }

            return true;
        });
    }
}
