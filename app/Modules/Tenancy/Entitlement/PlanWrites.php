<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Entitlement;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\DB;

/**
 * What the current website's plan lets it write: whether its products may be added or changed
 * (`module.catalog`), and how many pages of its own it may hold (`site.pages_max`). Asked by the actions
 * that write (Catalog's ProductsReadOnlyException, Cms's PageCap), so one rule holds however a write is
 * reached and whoever makes it: a member, a support session, a super_admin. What the plan stops is kept
 * and stays readable; only the write is refused. Which screens open and what a role may hold are not
 * decided here (Entitlement::entitledModuleKeys()).
 *
 * enforced() is config('tenancy.writes_by_plan'), off as shipped: off, nothing is asked and every
 * website writes as before.
 *
 * The answer is Entitlement's (the website's own value, else its plan's, else the default). A SCOPED
 * binding: both values are read in one statement, once per website for one request or job, and
 * forgotten with it under Octane. No website → the defaults (no products, one page).
 */
final class PlanWrites
{
    public const string PRODUCTS = 'module.catalog';

    public const string PAGES = 'site.pages_max';

    /** @var array<int, array{products: bool, pages: int}> per website id, for this request only */
    private array $values = [];

    public function __construct(private readonly Entitlement $entitlement, private readonly CurrentSite $current) {}

    /** Whether the plans decide these writes yet; off, every website writes as before. */
    public static function enforced(): bool
    {
        return config('tenancy.writes_by_plan') === true;
    }

    /** Whether products may be added, changed or brought back from the Trash. */
    public function productsWritable(): bool
    {
        return ! self::enforced() || $this->values()['products'];
    }

    /** How many pages of its own the website may hold (PageCap says which count); null for no limit. */
    public function pagesMax(): ?int
    {
        if (! self::enforced()) {
            return null;
        }
        $max = $this->values()['pages'];

        return $max >= FeatureRegistry::LIMIT_MAX ? null : $max;
    }

    /** @return array{products: bool, pages: int} */
    private function values(): array
    {
        if (! $this->current->hasId()) {
            return ['products' => (bool) FeatureRegistry::default(self::PRODUCTS), 'pages' => Cast::int(FeatureRegistry::default(self::PAGES))];
        }

        return $this->values[$this->current->id()] ??= $this->read();
    }

    /** @return array{products: bool, pages: int} */
    private function read(): array
    {
        [$products, $productsBindings] = $this->entitlement->featureValueExpression(self::PRODUCTS);
        [$pages, $pagesBindings] = $this->entitlement->featureValueExpression(self::PAGES);
        $row = (array) DB::selectOne("select {$products} as products, {$pages} as pages", [...$productsBindings, ...$pagesBindings]);

        return [
            'products' => (bool) $this->entitlement->valueFrom($row['products'] ?? null, self::PRODUCTS),
            'pages' => Cast::int($this->entitlement->valueFrom($row['pages'] ?? null, self::PAGES)),
        ];
    }
}
