<?php

declare(strict_types=1);

namespace App\Modules\Monitoring\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SitesFailed;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Websites whose newest LEADS are all spam: the last LAST leads (not in the Trash) of a website are
 * every one of them judged «spam» and the newest of those was filed since $since. A real visitor wrongly
 * filed as spam sends no mail, so this is the only way the operator hears of it. Held
 * leads (past the hourly ceiling: in spam, but not judged so) are left out of the count. A website that went
 * quiet long ago is not repeated: its newest lead must be inside the day asked about.
 *
 * Read site by site as the application's own role, each inside its own Tenancy::enter, so RLS and
 * the explicit `site_id = ?` pick that website's rows only (no privileged connection). Per site one
 * statement reads the newest rows until it has LAST that are not held, off form_submissions_kept_created_idx
 * (site_id, created_at DESC, ulid DESC) WHERE deleted_at IS NULL: no count over the table.
 *
 * A website that could not be read is missing from the answer and its fault is in the log: the operator
 * still hears of the others.
 */
final readonly class AllSpamSites
{
    /** How many of a website's newest leads must all be spam. */
    public const int LAST = 10;

    public function __construct(private Tenancy $tenancy) {}

    /**
     * @return list<array{site: int, label: string, newest: CarbonImmutable}> in site id order; label
     *                                                                        is the primary host, else the website's name
     */
    public function since(CarbonImmutable $since): array
    {
        $found = [];

        try {
            $this->tenancy->eachSite(
                fn (int $siteId): ?array => $this->read($siteId, $since),
                kept: static function (?array $entry) use (&$found): void {
                    if ($entry !== null) {
                        $found[] = $entry;
                    }
                },
            );
        } catch (SitesFailed) {
            // each fault is reported already
        }

        return $found;
    }

    /** @return array{site: int, label: string, newest: CarbonImmutable}|null */
    private function read(int $siteId, CarbonImmutable $since): ?array
    {
        $rows = DB::table('form_submissions')
            ->where('site_id', $siteId)
            ->whereNull('deleted_at')
            ->where('is_held', false)
            ->orderByDesc('created_at')
            ->orderByDesc('ulid')
            ->limit(self::LAST)
            ->get(['status', 'created_at']);

        if ($rows->count() < self::LAST || $rows->contains(fn (object $row): bool => $row->status !== 'spam')) {
            return null;
        }

        $newest = CarbonImmutable::parse(Cast::string($rows->first()->created_at ?? null));

        if ($newest->lessThan($since)) {
            return null;
        }

        $host = DB::table('domains')->where('site_id', $siteId)->where('is_primary', true)->value('hostname');
        $label = is_string($host) && $host !== '' ? $host : Cast::string(DB::table('sites')->where('id', $siteId)->value('name'));

        return ['site' => $siteId, 'label' => $label, 'newest' => $newest];
    }
}
