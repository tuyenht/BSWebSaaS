<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Console;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductDescriptionUsage;
use App\Modules\Media\Support\MediaAddresses;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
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
 * languages are never written, so no edit time changes. Nothing but the database is asked. No page
 * shows these rows, so writing them empties no cache (EdgeCachePause). The old keys of a site's moved
 * files are read once, before its first batch.
 *
 * Prints for each site: products read, pictures found (a picture counts once for each product), rows to
 * add and to drop, addresses on the website's own hosts that no file of it answers to, addresses of
 * another website (their number only) and products that show more pictures than are read (logged; no
 * row of theirs is dropped). A site that fails is logged and named with the product to go on after
 * (--site with --after; --from-site for the sites after it), the next sites still run, and the command
 * ends with an error. An option that makes no sense ends it at once, with exit code 2.
 *
 * When it must be run again: ProductDescriptionUsage.
 */
final class ReconcileDescriptionUsage extends Command
{
    /** How long a batch waits for a product row that a save holds before it gives up. */
    private const string LOCK_TIMEOUT = '5s';

    private const int CHUNK_MAX = 1000;

    /** How many first folders are remembered while a site is read. */
    private const int FOLDERS_KEPT = 1000;

    #[\Override]
    protected $signature = 'catalog:description-usage
        {--apply : Write the rows (without it: only count and print)}
        {--site= : Only this site (its id); default every site}
        {--from-site= : Only this site (its id) and the ones after it}
        {--after= : With --site: only the products after this id}
        {--chunk=100 : Products read per transaction, 1 to 1000}';

    #[\Override]
    protected $description = 'Compare the "in use" rows of pictures in product descriptions with the descriptions, and write the differences with --apply (safe to re-run)';

    /** @var array<array-key, bool> first folder => whether it is another website's, for the site being read */
    private array $folders = [];

    public function handle(Tenancy $tenancy, EdgeCachePause $pause, SiteDirectory $sites): int
    {
        $apply = $this->option('apply') === true;
        $refused = $this->refuseOptions();
        if ($refused !== null) {
            $this->error($refused);

            return self::INVALID;
        }
        $chunk = Cast::int($this->option('chunk'));
        $only = $this->option('site');
        $from = Cast::int($this->option('from-site'), 0);
        $siteIds = $only !== null ? [Cast::int($only)] : $tenancy->siteIds()->filter(static fn (int $id): bool => $id >= $from);

        $this->info($apply ? 'Writing the differences.' : 'Dry run: nothing is written (use --apply to write).');
        $failed = 0;
        foreach ($siteIds as $siteId) {
            $after = Cast::int($this->option('after'), 0);
            $total = ['products' => 0, 'pictures' => 0, 'add' => 0, 'drop' => 0, 'missing' => 0, 'elsewhere' => 0, 'cut' => 0];
            $this->folders = [];
            try {
                $moved = $tenancy->enter($siteId, static fn (): array => MediaAddresses::movedKeys($siteId));
                do {
                    $batch = $pause->during(fn (): array => $tenancy->enter($siteId, fn (): array => $this->batch($siteId, $after, $chunk, $apply, $moved)));
                    $after = $batch['last'];
                    $total['missing'] += array_sum($batch['folders']);
                    foreach (['products', 'pictures', 'add', 'drop', 'elsewhere', 'cut'] as $what) {
                        $total[$what] += $batch[$what];
                    }
                    $elsewhere = $this->ofOtherSites($sites, $siteId, $batch['folders']);
                    $total['missing'] -= $elsewhere;
                    $total['elsewhere'] += $elsewhere;
                } while ($batch['products'] === $chunk);
            } catch (Throwable $e) {
                $failed++;
                Log::error('Product description usage check failed for a site', ['site_id' => $siteId, 'after' => $after, 'exception' => $e]);
                // the message of a database error holds what was asked: only its class and code are printed
                $what = $e::class.($e instanceof QueryException ? ', SQLSTATE '.Cast::string($e->getCode()) : '');
                $this->error("Site {$siteId}: stopped after product {$after} ({$what}); go on with --site={$siteId} --after={$after}.");
            }
            $this->line("Site {$siteId}: {$total['products']} product(s) read, {$total['pictures']} picture(s) found, {$total['add']} row(s) to add, {$total['drop']} row(s) to remove, "
                ."{$total['missing']} address(es) not found, {$total['elsewhere']} address(es) of another site, {$total['cut']} product(s) with too many pictures.");
        }

        if ($failed > 0) {
            $this->error("Failed on {$failed} site(s); see the log.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Why the options cannot be followed, in plain words; null when they can. */
    private function refuseOptions(): ?string
    {
        foreach (['site', 'from-site', 'after', 'chunk'] as $name) {
            $value = $this->option($name);
            // 18 digits always fit the id column (a caller in code may give a number)
            if ($value !== null && preg_match('/^\d{1,18}$/D', "{$value}") !== 1) {
                return "--{$name} must be a whole number.";
            }
        }
        $chunk = Cast::int($this->option('chunk'));
        $site = $this->option('site');

        return match (true) {
            $chunk < 1 || $chunk > self::CHUNK_MAX => '--chunk must be from 1 to '.self::CHUNK_MAX.'.',
            $site === null && $this->option('after') !== null => '--after goes with --site.',
            $site !== null && $this->option('from-site') !== null => '--site and --from-site do not go together.',
            $site !== null && ! DB::table('sites')->where('id', Cast::int($site))->exists() => 'There is no site '.Cast::int($site).'.',
            default => null,
        };
    }

    /**
     * The current site's next products, in the caller's transaction.
     *
     * @param  array<array-key, int>  $moved
     * @return array{last: int, products: int, pictures: int, add: int, drop: int, folders: array<array-key, int>, elsewhere: int, cut: int} folders: the first folder of the keys no file has => their number
     */
    private function batch(int $siteId, int $after, int $chunk, bool $apply, array $moved): array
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
            return ['last' => $after, 'products' => 0, 'pictures' => 0, 'add' => 0, 'drop' => 0, 'folders' => [], 'elsewhere' => 0, 'cut' => 0];
        }

        $changes = ProductDescriptionUsage::changes($siteId, $ids, $moved);
        if ($apply) {
            ProductDescriptionUsage::write($siteId, $changes);
        }

        return [
            'last' => max($ids),
            'products' => count($ids),
            'pictures' => $changes['pictures'],
            'add' => count($changes['add']),
            'drop' => count($changes['drop']),
            'folders' => array_count_values(array_map(static fn (string $key): string => explode('/', $key, 2)[0], $changes['missing'])),
            'elsewhere' => count($changes['elsewhere']),
            'cut' => count($changes['cut']),
        ];
    }

    /**
     * How many keys of a batch stand under another website's folder: one statement for the folders not
     * asked about yet, outside the batch's transaction.
     *
     * @param  array<array-key, int>  $folders  first folder => number of keys
     */
    private function ofOtherSites(SiteDirectory $sites, int $siteId, array $folders): int
    {
        $new = array_map(strval(...), array_keys(array_diff_key($folders, $this->folders)));
        if ($new !== []) {
            $this->folders = array_fill_keys($sites->foldersOfOtherSites($siteId, $new), true) + array_fill_keys($new, false) + $this->folders;
        }
        $count = array_sum(array_intersect_key($folders, array_filter($this->folders)));
        if (count($this->folders) > self::FOLDERS_KEPT) {
            $this->folders = [];
        }

        return $count;
    }
}
