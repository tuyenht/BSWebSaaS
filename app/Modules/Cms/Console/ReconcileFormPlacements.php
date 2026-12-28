<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\EntryFormPlacements;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormPlacement;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\RollingCursor;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Support\SiteTurns;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Check `form_placements` (which pages show which form) against the «Biểu mẫu» blocks of every page
 * language, and write again the ones that differ; rows of a language that no longer exists go. Every
 * save keeps the rows (EntryTranslation's model events), so this covers what never passed through a
 * save: the fill after the deploy that adds the table, a form created after a page already named its
 * key, or a drift. Safe to re-run: a page language whose rows are right is not written, so a second
 * run corrects 0.
 *
 * Site by site in each site's tenant context, --chunk page languages at a time by id (keyset), each
 * chunk in a transaction of its own; the Trash and drafts too (what is live is decided when reading).
 * A site that fails is logged and skipped, and the command exits non-zero. A site with no form at all
 * has no rows to check or to drop (a row goes with its form), so its pages are not read.
 *
 * - With --rolling=N: per site, only the next N page languages after where the previous run stopped
 *   (RollingCursor), so successive runs check them all; rows of languages that are gone still go.
 * - With --minutes: the run stops on time and the next one goes on with the sites that were left
 *   (SiteTurns). --site ignores the turn.
 */
final class ReconcileFormPlacements extends Command
{
    #[\Override]
    protected $signature = 'forms:placements
        {--site= : Only this site (its id); default every site}
        {--chunk=500 : Page languages read per step}
        {--rolling= : Only the next N page languages of each site after where the last run stopped}
        {--minutes= : Stop after this many minutes and go on from there the next run; default no limit}';

    #[\Override]
    protected $description = 'Check which pages show which form against the page bodies, and write again the ones that differ (safe to re-run)';

    public function handle(Tenancy $tenancy): int
    {
        $chunk = max(1, Cast::int($this->option('chunk'), 500));
        $rolling = $this->option('rolling');
        if ($rolling !== null) {
            $rolling = filter_var($rolling, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($rolling === false) {
                $this->error('--rolling must be a whole number of page languages, 1 or more.');

                return self::INVALID;
            }
        }
        $minutes = SiteTurns::minutes($this->option('minutes'));
        if ($minutes === false) {
            $this->error('--minutes must be a whole number of minutes, 1 or more.');

            return self::INVALID;
        }
        $only = $this->option('site');
        $turns = new SiteTurns($tenancy, 'forms:placements', $only === null ? $minutes : null);
        $siteIds = $turns->walk();
        if ($only !== null) {
            // a typo must never read as "checked, nothing to correct"
            $raw = (string) $only;   // an int when called from code (Artisan::call)
            $id = ctype_digit($raw) ? (int) $raw : 0;
            if ($id === 0 || ! DB::table('sites')->where('id', $id)->exists()) {
                $this->error("No site with the id {$raw}.");

                return self::INVALID;
            }
            $siteIds = [$id];
        }
        $sites = $checked = $corrected = $failed = 0;

        foreach ($siteIds as $siteId) {
            $sites++;
            try {
                if (! $tenancy->enter($siteId, fn (): bool => DB::table('forms')->where('site_id', $siteId)->exists())) {
                    continue;
                }
                $step = function (int $after, int $limit) use ($tenancy, $siteId, &$checked, &$corrected): array {
                    [$read, $last, $fixed] = $tenancy->enter($siteId, fn (): array => $this->step($siteId, $after, $limit));
                    $checked += $read;
                    $corrected += $fixed;

                    return [$read, $last];
                };

                if ($rolling === null) {
                    $after = 0;
                    do {
                        [$read, $after] = $step($after, $chunk);
                    } while ($read === $chunk);
                } else {
                    RollingCursor::roll(self::cursorKey($siteId), $rolling, $chunk, $step);
                }

                $corrected += $tenancy->enter($siteId, fn (): int => EntryFormPlacements::dropOrphans());
            } catch (Throwable $e) {
                $failed++;
                Log::error('Form placements check failed for a site', ['site_id' => $siteId, 'exception' => $e]);
                $this->error("Site {$siteId}: {$e->getMessage()}");
            }
        }

        $this->info("Checked {$checked} page language(s) on {$sites} site(s); corrected {$corrected}.".$turns->note());
        if ($failed > 0) {
            $this->error("Failed on {$failed} site(s); see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Where the rolling check of a site stopped: the last page language id it read (0: the start). */
    public static function cursorKey(int $siteId): string
    {
        return "forms:placements:rolling:{$siteId}";
    }

    /**
     * One chunk of the current site's page languages after id $after: each one whose rows differ from
     * its body is written again.
     *
     * @return array{0: int, 1: int, 2: int} [read, last id read, corrected]
     */
    private function step(int $siteId, int $after, int $chunk): array
    {
        $rows = EntryTranslation::query()->where('id', '>', $after)->orderBy('id')->limit($chunk)
            ->get(['id', 'site_id', 'entry_id', 'locale', 'body']);
        if ($rows->isEmpty()) {
            return [0, $after, 0];
        }

        // the rows these languages have now, as sorted form-id lists per "entry|locale"
        $have = [];
        foreach (FormPlacement::query()->whereIn('entry_id', $rows->pluck('entry_id')->unique()->values()->all())
            ->orderBy('form_id')->get(['entry_id', 'locale', 'form_id']) as $placement) {
            $have[$placement->entry_id.'|'.$placement->locale][] = Cast::int($placement->form_id);
        }

        // the site's forms by key (a handful: FormDraft::MAX_FORMS)
        $formIds = [];
        foreach (Form::query()->get(['id', 'key']) as $form) {
            $formIds[$form->key] = Cast::int($form->id);
        }

        $fixed = 0;
        foreach ($rows as $row) {
            $keys = EntryFormPlacements::keysIn($row->body);
            $want = array_values(array_filter(array_map(fn (string $key): ?int => $formIds[$key] ?? null, $keys), fn (?int $id): bool => $id !== null));
            sort($want);
            $rowsNow = $have[$row->entry_id.'|'.$row->locale] ?? [];
            if ($want !== $rowsNow && EntryFormPlacements::write($siteId, $row->entry_id, $row->locale, $want, $rowsNow)) {
                $fixed++;
            }
        }

        return [$rows->count(), Cast::int($rows->last()->id), $fixed];
    }
}
