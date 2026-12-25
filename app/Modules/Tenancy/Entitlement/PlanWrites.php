<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Entitlement;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * What the current website's plan lets it write: whether its products may be added or changed
 * (`module.catalog`), how many pages of its own it may hold (`site.pages_max`), and in which content
 * sections posts may be added or changed (SECTIONS). Asked by the actions that write (Catalog's
 * ProductsReadOnlyException, Cms's PageCap and SectionWrites), so one rule holds however a write is
 * reached and whoever makes it: a member, a support session, a super_admin. What the plan stops is kept
 * and stays readable; only the write is refused. Which screens open and what a role may hold are not
 * decided here (Entitlement::entitledModuleKeys()).
 *
 * The same answer decides what the website shows: without products no product and no product category,
 * without a section none of its posts or categories, on any public address (productsShown(), Cms's
 * HiddenSections). Pages are always shown.
 *
 * enforced() is config('tenancy.writes_by_plan'), off as shipped: off, nothing is asked and every
 * website writes and shows as before. Turning it on changes public pages without any write a purge hears:
 * every website's page cache is emptied then.
 *
 * The answer is Entitlement's (the website's own value, else its plan's, else the default). A SCOPED
 * binding: every value is read in one statement, once per website for one request or job, and
 * forgotten with it under Octane. No website → the defaults (no products, one page, none of SECTIONS).
 */
final class PlanWrites
{
    public const string PRODUCTS = 'module.catalog';

    public const string PAGES = 'site.pages_max';

    /**
     * The feature that decides each content section, by the section's key (content_sections.key). The key
     * is given when the section is made (provisioning, a content pack, staff) and no screen changes it, so
     * renaming a section or giving it another address changes nothing here. A section whose key is not in
     * this list (one made by hand, «Văn bản») is not decided by the plan's sections.
     */
    public const array SECTIONS = [
        'posts' => 'sections.news',
        'news' => 'sections.news',
        'services' => 'sections.services',
        'projects' => 'sections.projects',
        'careers' => 'sections.jobs',
        'jobs' => 'sections.jobs',
        'documents' => 'sections.documents',
    ];

    /** How long after its move to the Trash an item the plan would no longer take may still come back. */
    public const int UNDO_MINUTES = 10;

    /** @var array<int, array{products: bool, pages: int, closed: list<string>}> per website id, for this request only */
    private array $values = [];

    public function __construct(private readonly Entitlement $entitlement, private readonly CurrentSite $current) {}

    /** Whether the plans decide these writes yet; off, every website writes as before. */
    public static function enforced(): bool
    {
        return config('tenancy.writes_by_plan') === true;
    }

    /**
     * Whether an item went to the Trash a moment ago (UNDO_MINUTES): taking a slip back adds nothing the
     * website did not have, so it is allowed whatever the plan gives. Later the plan decides.
     */
    public static function justTrashed(?DateTimeInterface $trashedAt): bool
    {
        return $trashedAt !== null && $trashedAt >= now()->subMinutes(self::UNDO_MINUTES);
    }

    /** Whether products may be added, changed or, past UNDO_MINUTES, brought back from the Trash. */
    public function productsWritable(): bool
    {
        return ! self::enforced() || $this->values()['products'];
    }

    /**
     * Whether the website shows its products (and their categories) to visitors: the same answer as
     * productsWritable(), in the words of the readers. What is not shown is kept, and shown again when the
     * plan gives products back. The sections not shown are closedSections() (Cms's HiddenSections).
     */
    public function productsShown(): bool
    {
        return $this->productsWritable();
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

    /**
     * The keys of the content sections whose posts and categories may only be read, taken offline and
     * deleted: those of SECTIONS the plan does not give. Empty, and nothing asked, while enforced() is off.
     *
     * @return list<string>
     */
    public function closedSections(): array
    {
        return self::enforced() ? $this->values()['closed'] : [];
    }

    /** @return array{products: bool, pages: int, closed: list<string>} */
    private function values(): array
    {
        if (! $this->current->hasId()) {
            return $this->told([]);
        }

        return $this->values[$this->current->id()] ??= $this->read();
    }

    /** @return array{products: bool, pages: int, closed: list<string>} */
    private function read(): array
    {
        $columns = [];
        $bindings = [];
        foreach ([self::PRODUCTS, self::PAGES, ...array_unique(array_values(self::SECTIONS))] as $feature) {
            [$expression, $its] = $this->entitlement->featureValueExpression($feature);
            $columns[] = "{$expression} as \"{$feature}\"";
            $bindings = [...$bindings, ...$its];
        }

        return $this->told((array) DB::selectOne('select '.implode(', ', $columns), $bindings));
    }

    /**
     * @param  array<array-key, mixed>  $row  the stored value of each feature; one it does not name has its default
     * @return array{products: bool, pages: int, closed: list<string>}
     */
    private function told(array $row): array
    {
        $value = fn (string $feature): mixed => $this->entitlement->valueFrom($row[$feature] ?? null, $feature);

        return [
            'products' => (bool) $value(self::PRODUCTS),
            'pages' => Cast::int($value(self::PAGES)),
            'closed' => array_keys(array_filter(self::SECTIONS, static fn (string $feature): bool => ! $value($feature))),
        ];
    }
}
