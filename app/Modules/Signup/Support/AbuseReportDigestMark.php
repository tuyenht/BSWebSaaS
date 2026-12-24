<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The moment up to which the staff were told of the abuse reports that have no mail of their own, kept in
 * platform_settings (group abuse_reports, key digest). It moves on with the mail that tells of them
 * (Signup\Console\SendAbuseReportDigest) and back when a mail is given up on, so the next run tells of its
 * reports: some may be told twice, none is passed over. One transaction at a time moves it, the very first
 * included, when there is no row to lock yet.
 */
final readonly class AbuseReportDigestMark
{
    public const string LOCK = 'abuse-reports:digest';

    private const string GROUP = 'abuse_reports';

    private const string KEY = 'digest';

    private const string UNTIL = 'told_until';

    public function __construct(private PlatformSettings $settings) {}

    /**
     * Runs $tell with the mark (null = nothing told yet) and moves the mark to the moment it returns, in one
     * transaction; null leaves it. False when somebody else is moving it: $tell did not run.
     *
     * @param  Closure(?CarbonImmutable): ?CarbonImmutable  $tell
     */
    public function move(Closure $tell): bool
    {
        return DB::transaction(function () use ($tell): bool {
            if (! Cast::bool(DB::scalar('select pg_try_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK]))) {
                return false;
            }
            $this->settings->change(self::GROUP, self::KEY, function (?array $told) use ($tell): ?array {
                $until = $tell(self::read($told));

                return $until === null ? null : [self::UNTIL => $until->toIso8601String()];
            });

            return true;
        });
    }

    /** Moves the mark back to $moment (null = before the first report), unless it is there or earlier already. */
    public function putBack(?CarbonImmutable $moment): void
    {
        DB::transaction(function () use ($moment): void {
            // after a run in progress, whose mark is then the one to move
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK]);
            $this->settings->change(self::GROUP, self::KEY, function (?array $told) use ($moment): ?array {
                $mark = self::read($told);

                return $mark === null || ($moment !== null && $mark->lessThanOrEqualTo($moment))
                    ? null
                    : [self::UNTIL => $moment?->toIso8601String()];
            });
        });
    }

    /** @param  array<string, mixed>|null  $told */
    private static function read(?array $told): ?CarbonImmutable
    {
        $until = Cast::string($told[self::UNTIL] ?? null);

        return $until === '' ? null : CarbonImmutable::parse($until)->utc();
    }
}
