<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Admin\Jobs\MakeSiteExport;
use App\Modules\Admin\Models\SiteExport;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * «Tạo bản xuất»: one export asked for by a member of the website, in the request's own transaction.
 *
 * Refused without the rights to what it holds (SiteExportAccess) and in a support session: staff never take a website's
 * content out on a member's behalf. One a website a calendar day in its own time zone, a failed one not
 * counted: the unique index decides, so two presses at once make one row. After MAX_FAILED failed ones of a day the
 * next waits for tomorrow, since each may hold the platform's one place for minutes. Without its audit row there is
 * no export. The job is queued once all that is committed; a queue that refuses it fails the export at
 * once, so the member may press again.
 */
final readonly class StartSiteExport
{
    /** Failed exports a website may have in one calendar day before it waits for the next. */
    public const int MAX_FAILED = 3;

    public function __construct(
        private CurrentSite $current,
        private SiteTime $time,
        private SiteLocale $locale,
        private SiteExportAccess $access,
        private SupportSession $support,
        private SiteExportOutcome $outcome,
    ) {}

    /**
     * @param  string|null  $screenUrl  the settings screen at this website's address, for the mail
     * @param  string  $scope  what goes out (SiteExport::SCOPES); only the content can be tables alone
     * @return bool false: today's export was asked for already, or its tries are used up
     *
     * @throws AuthorizationException
     */
    public function start(User $user, string $format, ?string $screenUrl = null, string $scope = SiteExport::CONTENT): bool
    {
        if (! in_array($scope, SiteExport::SCOPES, true)) {
            throw new InvalidArgumentException('An export holds the content, the library or both.');
        }
        if (! $this->access->allows($user, $scope)) {
            throw new AuthorizationException;
        }
        $this->support->forbid();
        if (! in_array($format, [SiteExport::ARCHIVE, SiteExport::CSV], true)) {
            throw new InvalidArgumentException('An export is an archive or tables.');
        }
        if ($format === SiteExport::CSV && $scope !== SiteExport::CONTENT) {
            throw new InvalidArgumentException('Pictures only go out in an archive.');
        }

        $siteId = $this->current->id();
        $id = DB::transaction(function () use ($siteId, $user, $format, $scope): ?int {
            if ($this->isOutOfTries()) {
                return null;
            }
            $ulid = (string) Str::ulid();
            $now = now();
            $made = DB::table('site_exports')->insertOrIgnore([
                'site_id' => $siteId,
                'ulid' => $ulid,
                'scope' => $scope,
                'format' => $format,
                'status' => SiteExport::QUEUED,
                'requested_by' => $user->id,
                'locale' => $this->locale->default(),
                'day' => $this->time->now()->toDateString(),
                'requested_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($made === 0) {
                return null;
            }
            $export = SiteExport::query()->where('ulid', $ulid)->firstOrFail(['id', 'site_id']);
            Audit::recordOrFail('settings.content_export.created', [
                'auditable_type' => SiteExport::class,
                'auditable_id' => $export->id,
                'meta' => ['format' => $format, 'scope' => $scope],
            ]);

            return $export->id;
        });
        if ($id === null) {
            return false;
        }

        DB::afterCommit(function () use ($siteId, $id, $screenUrl): void {
            try {
                dispatch(new MakeSiteExport($siteId, $id, now()->getTimestamp(), $screenUrl));
            } catch (Throwable $e) {
                report($e);
                $this->outcome->failed($siteId, $id, SiteExportOutcome::FAULT, $screenUrl);
            }
        });

        return true;
    }

    /** Whether the website's exports of today (its own zone) failed as often as they may. */
    public function isOutOfTries(): bool
    {
        return SiteExport::query()->where('day', $this->time->now()->toDateString())->where('status', SiteExport::FAILED)->count() >= self::MAX_FAILED;
    }
}
