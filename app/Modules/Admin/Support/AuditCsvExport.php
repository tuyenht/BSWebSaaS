<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Support\Export\ConsoleDownload;
use App\Modules\Admin\Support\Export\SpreadsheetText;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * «Tải về bảng tính (CSV)» of the operator audit log: the rows an AuditLogFilter selects, in its order,
 * one line each with the columns the board's file has: the time (in the platform's zone, as the list
 * shows it), the action's sentence, what it was done to, who did it (the staff member on a member's
 * behalf during support), whether it was support work, the website, the IP address and the device.
 * Never a database id, and the people and websites by name.
 *
 * The lines are SpreadsheetText's, as the leads file's are.
 * The log can hold millions of rows: they are read CHUNK at a time by keyset on (created_at, id),
 * each read under the list's own time limit (BoundedRead), so one chunk is in memory, never the lot.
 * Only rows written up to the moment the download began are read, its own audit row left out, so an
 * oldest-first file does not chase rows written while it streams. A file takes MAX_SECONDS at most:
 * past it no further chunk is read, and the file ends with its «unfinished» line.
 *
 * A website's own log (a filter made by forSite()) has no Website column. The file is written after the
 * request, so after its transaction has ended: each chunk, with the lines made of it, is read inside a
 * transaction of its own that carries the website's setting (Tenancy::enter), under the same time limit.
 */
final readonly class AuditCsvExport
{
    public const int CHUNK = 1000;

    /** The longest one file is written for (10 minutes); past it the file ends as unfinished. */
    public const int MAX_SECONDS = ConsoleDownload::MAX_SECONDS;

    /** What a line needs, and nothing more. */
    private const array COLUMNS = ['id', 'created_at', 'action', 'actor_id', 'actor_label', 'impersonator_id', 'impersonator_label', 'site_id', 'ip_address', 'user_agent', 'meta'];

    public function __construct(private BoundedRead $bounded, private AuditCatalog $catalog, private SiteTime $time, private Tenancy $tenancy) {}

    /** The file's name with today's date where the log is read ("nhat-ky-he-thong-18-12-2026.csv"; a website's own: "nhat-ky-website-…"). */
    public static function fileName(SiteTime $time, bool $onSite = false): string
    {
        return Cast::string(__($onSite ? 'admin.activity.export_file' : 'admin.audit.export_file', ['date' => $time->now()->format('d-m-Y')])).'.csv';
    }

    /**
     * Write the file to $out, counting the rows written in $written as it goes (so a caller that
     * catches a failure still knows how far it got). Returns false when the browser went away before
     * the end (the rest is not read) or when MAX_SECONDS ran out with rows left to read (the file
     * then ends with its «unfinished» line), true when the file is whole.
     *
     * @param  CarbonImmutable  $until  when the download began: rows written after it are left out
     * @param  string  $own  the ulid of the download's own audit row, left out too
     * @param  resource  $out
     */
    public function write(AuditLogFilter $filter, CarbonImmutable $until, string $own, $out, int &$written = 0): bool
    {
        fwrite($out, SpreadsheetText::BOM);
        SpreadsheetText::put($out, array_map(fn (string $key): string => Cast::string(__('admin.audit.csv_'.$key)), $filter->siteId === null
            ? ['at', 'what', 'target', 'who', 'support', 'site', 'ip', 'device']
            : ['at', 'what', 'target', 'who', 'support', 'ip', 'device']));

        $written = 0;
        $deadline = CarbonImmutable::now()->addSeconds(self::MAX_SECONDS);
        $ascending = $filter->ascending();
        $direction = $ascending ? 'asc' : 'desc';
        $brand = app(PlatformBrand::class)->name();
        $cursor = null;
        while (true) {
            $read = function () use ($filter, $until, $own, $cursor, $ascending, $direction, $brand): array {
                $rows = $filter->query($this->catalog)->where('created_at', '<=', $until->utc()->format('Y-m-d H:i:s.uP'))
                    ->where('ulid', '<>', $own)
                    ->when($cursor !== null, fn ($w) => AuditLogFilter::past($w, $cursor[0] ?? '', $cursor[1] ?? 0, $ascending))
                    ->orderBy('created_at', $direction)->orderBy('id', $direction)->limit(self::CHUNK)
                    ->get(self::COLUMNS);

                $entries = new AuditEntryView($this->names($rows, console: $filter->siteId === null), $brand);
                $siteNames = $filter->siteId === null ? $this->siteNames($rows) : null;

                return [$rows, array_values($rows->map(fn (AuditLog $row): array => $this->line($row, $entries, $siteNames))->all())];
            };
            /** @var array{0: Collection<int, AuditLog>, 1: list<list<string>>} $chunk */
            $chunk = $filter->siteId === null
                ? $this->bounded->run($read)
                : $this->tenancy->enter($filter->siteId, fn (): array => $this->bounded->within($read));
            [$rows, $lines] = $chunk;
            foreach ($lines as $line) {
                SpreadsheetText::put($out, $line);
                $written++;
            }
            flush();
            if (connection_aborted() === 1) {
                return false;
            }
            $last = $rows->last();
            if ($rows->count() < self::CHUNK || $last === null) {
                break;
            }
            if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                $this->unfinished($out);

                return false;
            }
            $cursor = [Cast::string($last->getRawOriginal('created_at')), Cast::int($last->getKey())];
        }

        return true;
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

    /**
     * The names of the members and staff on these rows. The console's file calls an account with no name by
     * its email, as its screen does; a website's file never holds one that its rows do not.
     *
     * @param  Collection<int, AuditLog>  $rows
     * @return array<int, string>
     */
    private function names(Collection $rows, bool $console): array
    {
        $ids = [];
        foreach ($rows as $row) {
            foreach (['actor_id', 'impersonator_id'] as $column) {
                if ($row->getAttribute($column) !== null) {
                    $ids[Cast::int($row->getAttribute($column))] = true;
                }
            }
        }
        $names = [];
        if ($ids !== []) {
            foreach (User::query()->whereIn('id', array_keys($ids))->get($console ? ['id', 'name', 'email'] : ['id', 'name']) as $user) {
                $name = Cast::string($user->getAttribute('name'));
                $names[Cast::int($user->getKey())] = $console && trim($name) === '' ? Cast::string($user->getAttribute('email')) : $name;
            }
        }

        return $names;
    }

    /**
     * @param  Collection<int, AuditLog>  $rows
     * @return array<int, string>
     */
    private function siteNames(Collection $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row->site_id !== null) {
                $ids[$row->site_id] = true;
            }
        }
        $names = [];
        if ($ids !== []) {
            foreach (Site::query()->whereIn('id', array_keys($ids))->get(['id', 'name']) as $site) {
                $names[Cast::int($site->getKey())] = Cast::string($site->getAttribute('name'));
            }
        }

        return $names;
    }

    /**
     * @param  array<int, string>|null  $siteNames  null on a website's own log, which has no Website column
     * @return list<string>
     */
    private function line(AuditLog $row, AuditEntryView $entries, ?array $siteNames): array
    {
        return [
            $this->time->forDisplay($row->created_at)?->format('d/m/Y H:i') ?? '',
            $this->catalog->label($row->action, $siteNames === null),
            $entries->target($row),
            $entries->who($row),
            Cast::string(__($entries->isSupport($row) ? 'admin.audit.csv_yes' : 'admin.audit.csv_no')),
            ...($siteNames === null ? [] : [$row->site_id === null ? Cast::string(__('admin.audit.no_site')) : ($siteNames[$row->site_id] ?? '—')]),
            $entries->ip($row) ?? '',
            $entries->device($row),
        ];
    }
}
