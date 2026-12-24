<?php

declare(strict_types=1);

namespace App\Modules\Signup\Console;

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Models\AbuseReport;
use App\Modules\Signup\Notifications\AbuseReportDigestNotification;
use App\Modules\Signup\Support\AbuseReports;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * One mail to the platform's staff about the abuse reports no mail told of (abuse_reports.is_mailed): per
 * website how many of each kind and its newest texts. Nothing to tell, no mail.
 *
 * It tells of whole calendar days of the staff (AbuseReports::startOfToday()), from where the last mail
 * stopped to the end of yesterday. Where it stopped is kept in platform_settings and moves in the same
 * transaction that queues the mail, so a run that is late or was missed leaves no day out, a second run on
 * the same day tells nothing again, and a run that fails (or has no address to write to) is made up for by
 * the next one.
 */
final class SendAbuseReportDigest extends Command
{
    /** The websites the mail names, those with the most reports first; the others are counted in one line. */
    public const int WEBSITES = 20;

    /** The newest texts shown per website; the other reports are counted in one line. */
    public const int TEXTS = 3;

    private const string SETTING = 'abuse_reports';

    #[\Override]
    protected $signature = 'abuse-reports:digest';

    #[\Override]
    protected $description = 'Mail the staff one summary of the abuse reports that had no mail of their own (only when there are any)';

    public function handle(PlatformSettings $settings): int
    {
        $until = AbuseReports::startOfToday();

        $settings->change(self::SETTING, 'digest', function (?array $told) use ($until): ?array {
            $stopped = Cast::string($told['told_until'] ?? null);
            $from = $stopped === '' ? null : CarbonImmutable::parse($stopped)->utc();
            if ($from !== null && $from->greaterThanOrEqualTo($until)) {
                $this->info('Told already.');

                return null;
            }

            $digest = $this->digest($from, $until);
            if ($digest !== null) {
                $to = AbuseReports::mailbox();
                if ($to === null) {
                    Log::warning('The summary of the abuse reports was not mailed: no support address is set.', ['reports' => $digest->reports]);

                    return null;
                }
                Notification::route('mail', $to)->notify($digest->locale(Cast::string(config('monitoring.locale')) ?: 'vi'));
            }
            $this->info('Told of '.($digest->reports ?? 0).' abuse report(s).');

            return ['told_until' => $until->toIso8601String()];
        });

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

        return new AbuseReportDigestNotification($websites, count($totals), array_sum($totals), $until);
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
