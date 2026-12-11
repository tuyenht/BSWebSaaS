<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SavePlan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

/**
 * The one catalog item that stands for every custom plan: the `plan` item flagged is_composition (at most
 * one, the database's partial UNIQUE). It has no price, components, grants or AI of its own, and stays off
 * sale; its plans row stays off sale too, with no plan_features. What a custom website holds and pays is
 * the set of features its subscription holds (subscription_item_sets), and the website's own features.
 *
 * Its code, plans key and names come from the catalog data file (`composition_plan` in
 * database/seeders/data/billing-catalog.json): nothing of a brand in code. The seeder adds it on a new
 * install and billing:fill-catalog-defaults on one seeded before; both insert the rows directly, so no
 * PlanSaved listener runs. Its key is one SavePlan never gives a staff plan.
 */
final readonly class CustomPlan
{
    /** The language catalog names are written in (the catalog's source texts). */
    public const string SOURCE_LOCALE = 'vi';

    /** @param  array<string, string>  $names  locale → name, the source locale first */
    private function __construct(
        public string $code,
        public string $key,
        public int $sort,
        private array $names,
    ) {}

    /**
     * The file's entry, checked: a plan code `plan.<key>`, a key SavePlan keeps for it, a Vietnamese name.
     *
     * @throws RuntimeException when the entry is malformed
     */
    public static function fromArray(mixed $spec): self
    {
        $spec = is_array($spec) ? $spec : [];
        $key = is_string($spec['key'] ?? null) ? $spec['key'] : '';
        $code = is_string($spec['code'] ?? null) ? $spec['code'] : '';
        $sort = $spec['sort'] ?? null;
        $names = [];
        foreach (is_array($spec['text'] ?? null) ? $spec['text'] : [] as $locale => $text) {
            $name = is_array($text) ? ($text['name'] ?? null) : null;
            if (is_string($locale) && is_string($name) && $name !== '' && mb_strlen($name) <= 80) {
                $names[$locale] = $name;
            }
        }

        if ($code !== 'plan.'.$key || ! in_array($key, SavePlan::RESERVED_KEYS, true) || ! is_int($sort) || $sort < 0
            || ! isset($names[self::SOURCE_LOCALE])) {
            throw new RuntimeException('billing-catalog.json: composition_plan needs code plan.<key>, a key SavePlan reserves, a sort and a Vietnamese name');
        }

        return new self($code, $key, $sort, [self::SOURCE_LOCALE => $names[self::SOURCE_LOCALE], ...$names]);
    }

    /** The custom plan's catalog item (id, code), or null while the catalog holds none. */
    public static function item(): ?stdClass
    {
        $row = DB::table('billing_items')->where('is_composition', true)->first(['id', 'code']);

        return $row instanceof stdClass ? $row : null;
    }

    /** Whether the catalog holds the custom plan already. */
    public static function exists(?string $connection = null): bool
    {
        return DB::connection($connection)->table('billing_items')->where('is_composition', true)->exists();
    }

    /**
     * Adds the custom plan when the catalog holds none: its plans row and its item, with the names and a
     * customer counter. Whether it wrote. A key or code another row holds stops it (staff's plan is never
     * taken over). A plan's key is set once, when the plan is created (SavePlan), so renaming that plan
     * never frees it: the operator discards (deletes) that plan when it was never sold, or asks the
     * platform team.
     *
     * @throws RuntimeException when the key or the code is taken
     */
    public function addIfMissing(?string $connection = null): bool
    {
        $db = DB::connection($connection);
        if (self::exists($connection)) {
            return false;
        }
        if ($db->table('plans')->where('key', $this->key)->exists() || $db->table('billing_items')->where('code', $this->code)->exists()) {
            throw new RuntimeException("The custom plan's key {$this->key} or code {$this->code} is taken by another plan. Renaming that plan does not free its key: discard (delete) that plan if it was never sold, or contact the platform team.");
        }

        $planId = Cast::int($db->table('plans')->insertGetId([
            'key' => $this->key, 'name' => $this->names[self::SOURCE_LOCALE], 'is_active' => false, 'is_free' => false,
            'sort_order' => $this->sort, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $itemId = Cast::int($db->table('billing_items')->insertGetId([
            'code' => $this->code, 'kind' => 'plan', 'plan_id' => $planId, 'recurrence' => 'monthly', 'scope' => 'site',
            'is_sold' => false, 'is_composition' => true, 'sort_order' => $this->sort,
        ]));
        foreach ($this->names as $locale => $name) {
            $source = $locale === self::SOURCE_LOCALE;
            $db->table('billing_item_translations')->insert([
                'item_id' => $itemId, 'locale' => $locale, 'name' => $name,
                'status' => $source ? 'source' : 'approved', 'approved_at' => $source ? null : now(),
            ]);
        }
        $db->table('billing_item_counters')->insertOrIgnore(['item_id' => $itemId]);

        return true;
    }
}
