<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductDescriptionUsage;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Make the "in use" rows of the pictures products' descriptions show (ProductDescriptionUsage) agree
 * with the stored descriptions: the rows of descriptions saved before these rows existed are added, the
 * ones a write past the models left are dropped. A dry run by default: it only reads and prints; --apply
 * writes. Safe to re-run: a second run finds nothing to add or drop.
 *
 * Site by site in each site's tenant context, the products of a site (the Trash too) by id, a batch in
 * a transaction of its own; with --apply a batch locks its product rows first, in id order (the lock a
 * save takes), waits at most LOCK_TIMEOUT for them, and reads the descriptions after. Products and their
 * languages are never written, so no edit time changes. Nothing but the database is asked.
 *
 * Prints for each site: products read, pictures found (a picture counts once for each product), rows to
 * add and to drop, addresses on the website's own hosts that no file of it answers to, and addresses of
 * another website (their number only). A site that fails is logged and named with the product to go on
 * after (--site with --after; --from-site for the sites after it), the next sites still run, and the
 * command ends with an error.
 */
final class ReconcileDescriptionUsage extends Command
{
    /** How long a batch waits for a product row that a save holds before it gives up. */
    private const string LOCK_TIMEOUT = '5s';

    #[\Override]
    protected $signature = 'catalog:description-usage
        {--apply : Write the rows (without it: only count and print)}
        {--site= : Only this site (its id); default every site}
        {--from-site= : Only this site (its id) and the ones after it}
        {--after= : With --site: only the products after this id}
        {--chunk=100 : Products read per transaction}';

    #[\Override]
    protected $description = 'Compare the "in use" rows of pictures in product descriptions with the descriptions, and write the differences with --apply (safe to re-run)';

    /** @var array<string, bool> first folder => whether it is another website's, for the site being read */
    private array $folders = [];

    public function handle(Tenancy $tenancy): int
    {
        $apply = $this->option('apply') === true;
        $chunk = max(1, Cast::int($this->option('chunk'), 100));
        $only = $this->option('site');
        if ($only === null && $this->option('after') !== null) {
            $this->error('--after goes with --site.');

            return self::FAILURE;
        }
        $from = Cast::int($this->option('from-site'), 0);
        $siteIds = $only !== null ? [Cast::int($only)] : $tenancy->siteIds()->filter(static fn (int $id): bool => $id >= $from);

        $this->info($apply ? 'Writing the differences.' : 'Dry run: nothing is written (use --apply to write).');
        $failed = 0;
        foreach ($siteIds as $siteId) {
            $after = Cast::int($this->option('after'), 0);
            $total = ['products' => 0, 'pictures' => 0, 'add' => 0, 'drop' => 0, 'missing' => 0, 'elsewhere' => 0];
            $this->folders = [];
            try {
                do {
                    $batch = $tenancy->enter($siteId, fn (): array => $this->batch($siteId, $after, $chunk, $apply));
                    $after = $batch['last'];
                    foreach ($total as $what => $n) {
                        $total[$what] = $n + $batch[$what];
                    }
                } while ($batch['products'] === $chunk);
            } catch (Throwable $e) {
                $failed++;
                Log::error('Product description usage check failed for a site', ['site_id' => $siteId, 'after' => $after, 'exception' => $e]);
                $this->error("Site {$siteId}: stopped after product {$after} ({$e->getMessage()}); go on with --site={$siteId} --after={$after}.");
            }
            $this->line("Site {$siteId}: {$total['products']} product(s) read, {$total['pictures']} picture(s) found, {$total['add']} row(s) to add, {$total['drop']} row(s) to remove, "
                ."{$total['missing']} address(es) not found, {$total['elsewhere']} address(es) of another site.");
        }

        if ($failed > 0) {
            $this->error("Failed on {$failed} site(s); see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The current site's next products, in the caller's transaction.
     *
     * @return array{last: int, products: int, pictures: int, add: int, drop: int, missing: int, elsewhere: int}
     */
    private function batch(int $siteId, int $after, int $chunk, bool $apply): array
    {
        if ($apply) {
            DB::statement("set local lock_timeout = '".self::LOCK_TIMEOUT."'");
        }
        $query = Product::withTrashed()->where('products.id', '>', $after)->orderBy('products.id')->limit($chunk);
        if ($apply) {
            $query->lock('for no key update');
        }
        $ids = array_map(Cast::int(...), array_values($query->pluck('products.id')->all()));
        if ($ids === []) {
            return ['last' => $after, 'products' => 0, 'pictures' => 0, 'add' => 0, 'drop' => 0, 'missing' => 0, 'elsewhere' => 0];
        }

        $changes = ProductDescriptionUsage::changes($siteId, $ids);
        if ($apply) {
            ProductDescriptionUsage::write($siteId, $changes);
        }
        $elsewhere = count(array_filter($changes['missing'], $this->isElsewhere(...)));

        return [
            'last' => max($ids),
            'products' => count($ids),
            'pictures' => $changes['pictures'],
            'add' => count($changes['add']),
            'drop' => count($changes['drop']),
            'missing' => count($changes['missing']) - $elsewhere,
            'elsewhere' => count($changes['elsewhere']) + $elsewhere,
        ];
    }

    /** Whether a key no file of this website has stands under another website's folder. */
    private function isElsewhere(string $key): bool
    {
        $folder = explode('/', $key, 2)[0];
        $sites = app(SiteDirectory::class);
        $current = app(CurrentSite::class);

        return $this->folders[$folder] ??= $sites->isCodeOfAnotherSite($current, $folder) || $sites->isOldFolderOfAnotherSite($current, $folder);
    }
}
