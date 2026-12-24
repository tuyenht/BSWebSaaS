<?php

declare(strict_types=1);

namespace App\Modules\Signup\Console;

use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Models\AbuseReport;
use App\Modules\Signup\Notifications\AbuseReportDigestNotification;
use App\Modules\Signup\Support\AbuseReportDigestMark;
use App\Modules\Signup\Support\AbuseReports;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * One mail to the platform's staff about the abuse reports with no mail of their own (is_mailed false, see
 * AbuseReports): per website how many of each kind and its newest texts; what does not fit is told as a
 * number. Nothing to tell, no mail.
 *
 * It tells of what is stored up to the end of yesterday on the staff's calendar (AbuseReports::startOfToday()),
 * from where the last mail stopped (AbuseReportDigestMark). The mark moves in the same transaction that queues
 * the mail, so a run that is late or was missed leaves no day out and a second run on the same day tells
 * nothing again. The next run makes up for one that finds another at work, has no address or outbox to write
 * with, or cannot queue its mail, and for a mail that failed all its tries.
 */
final class SendAbuseReportDigest extends Command
{
    /** The websites the mail names, those with the most reports first; the others are counted in one line. */
    public const int WEBSITES = 20;

    /** The newest texts shown per website; the other reports are counted in one line. */
    public const int TEXTS = 3;

    #[\Override]
    protected $signature = 'abuse-reports:digest';

    #[\Override]
    protected $description = 'Mail the staff one summary of the abuse reports that had no mail of their own (only when there are any)';

    public function handle(AbuseReports $reports, AbuseReportDigestMark $mark): int
    {
        $ran = $mark->move(function (?CarbonImmutable $from) use ($reports): ?CarbonImmutable {
            $until = AbuseReports::startOfToday();
            if ($from !== null && $from->greaterThanOrEqualTo($until)) {
                $this->info('Told already.');

                return null;
            }

            $digest = $this->digest($from, $until);
            if ($digest !== null) {
                $to = $reports->mailbox();
                if ($to === null) {
                    Log::warning('The summary of the abuse reports was not mailed: the platform has no support address or no outbox set up.', ['reports' => $digest->reports]);

                    return null;
                }
                Notification::route('mail', $to)->notify($digest->locale(Cast::string(config('monitoring.locale')) ?: 'vi'));
            }
            $this->info('Told of '.($digest->reports ?? 0).' abuse report(s).');

            return $until;
        });
        if (! $ran) {
            $this->info('Another run is at work.');
        }

        return self::SUCCESS;
    }

    private function digest(?CarbonImmutable $from, CarbonImmutable $until): ?AbuseReportDigestNotification
    {
        $unmailed = static fn (): Builder => AbuseReport::query()
            ->where('is_mailed', false)
            ->where('created_at', '<', $until)
            ->when($from !== null, fn ($query) => $query->where('created_at', '>=', $from))
            ->toBase();

        $kinds = [];
        $totals = [];
        foreach ($unmailed()->selectRaw('website_host, kind, count(*) as total')->groupBy('website_host', 'kind')->orderBy('website_host')->get() as $row) {
            $website = Cast::string($row->website_host);
            $kinds[$website][Cast::string($row->kind)] = Cast::int($row->total);
            $totals[$website] = ($totals[$website] ?? 0) + Cast::int($row->total);
        }
        if ($totals === []) {
            return null;
        }
        arsort($totals); // stable: equal ones stay in the order of their names
        $shown = array_map(strval(...), array_keys(array_slice($totals, 0, self::WEBSITES, true)));

        $texts = $this->newestTexts($unmailed(), $shown);
        $websites = array_map(fn (string $website): array => [
            'website' => $website,
            'kinds' => $kinds[$website],
            'texts' => $texts[$website] ?? [],
        ], $shown);

        return new AbuseReportDigestNotification($websites, count($totals), array_sum($totals), $until, $from);
    }

    /**
     * @param  list<string>  $websites
     * @return array<string, list<array{code: string, kind: string, sent_at: string, text: string}>>
     */
    private function newestTexts(Builder $unmailed, array $websites): array
    {
        $ranked = $unmailed
            ->whereIn('website_host', $websites)
            ->whereNotNull('description')
            ->select(['ulid', 'website_host', 'kind', 'description', 'created_at'])
            ->selectRaw('row_number() over (partition by website_host order by created_at desc, id desc) as place');

        $texts = [];
        foreach (DB::query()->fromSub($ranked, 'ranked')->where('place', '<=', self::TEXTS)->orderBy('website_host')->orderBy('place')->get() as $row) {
            $texts[Cast::string($row->website_host)][] = [
                'code' => Cast::string($row->ulid),
                'kind' => Cast::string($row->kind),
                'sent_at' => CarbonImmutable::parse(Cast::string($row->created_at))->toIso8601String(),
                'text' => Cast::string($row->description),
            ];
        }

        return $texts;
    }
}
