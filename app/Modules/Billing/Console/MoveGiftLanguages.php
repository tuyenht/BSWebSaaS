<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Move the languages staff gave websites by hand from `locales.extra` to `locales.gift`,
 * once `locales.extra` holds only what the customer pays for. Before this, staff and the `site:feature`
 * command wrote their gifts to `locales.extra`; a paid plan writing the same key (SiteComposition) would
 * then fail (SyncSiteFeatures, bought_foreign). The language limit is the same before and after the move:
 * every reader adds the two keys (Entitlement::localeLimitOf), so it runs after the reload of the release
 * that brings `locales.gift`.
 *
 * Every website (trashed ones too), in batches of 1,000 ids, one short transaction each in its own tenant
 * context: a `locales.extra` value that the paid plan did not write (anything but no person and
 * SiteComposition::REASON) moves to `locales.gift` with its value, reason, who and when
 * (OverrideSiteFeature::moveHandValue); where the website already holds a gift, the two add up there. One
 * history row per website in its customer's history, with REASON and no person.
 *
 * Safe to re-run: a second run finds nothing to move. `--dry-run` writes nothing and ends with one line:
 * the number of websites a real run would move (what the release step compares; 0 after a real run). A
 * real run ends with the number it moved.
 * The release check of the release that first applies paid plans counts the same rows in SQL and needs 0.
 */
final class MoveGiftLanguages extends Command
{
    private const int BATCH = 1000;

    /** The customer's history row says why the website's own language value changed key. */
    public const string REASON = 'Chuyển ngôn ngữ nhân viên tặng sang khóa «Ngôn ngữ tặng thêm»';

    #[\Override]
    protected $signature = 'billing:move-gift-languages
        {--dry-run : Count the websites whose given languages would move and write nothing}';

    #[\Override]
    protected $description = 'Move languages staff gave by hand from locales.extra to locales.gift (safe to re-run)';

    public function handle(Tenancy $tenancy, OverrideSiteFeature $override): int
    {
        $dry = (bool) $this->option('dry-run');

        $moved = 0;
        $after = 0;
        do {
            // sites is platform-wide (D6): every website, trashed ones too, so a restore keeps its gift
            $ids = array_values(array_map(static fn (mixed $id): int => Cast::int($id),
                DB::table('sites')->where('id', '>', $after)->orderBy('id')->limit(self::BATCH)->pluck('id')->all()));

            foreach ($ids as $siteId) {
                $moved += $tenancy->enter($siteId, static fn (): bool => $override->moveHandValue(
                    Entitlement::LOCALES_EXTRA, Entitlement::LOCALES_GIFT, SiteComposition::REASON, self::REASON, $dry,
                )) === true ? 1 : 0;
                $after = $siteId;
            }
        } while (count($ids) === self::BATCH);

        $this->line(sprintf('%s the given languages of %d website(s) from locales.extra to locales.gift.', $dry ? 'Would move' : 'Moved', $moved));
        $this->line((string) $moved);

        return self::SUCCESS;
    }
}
