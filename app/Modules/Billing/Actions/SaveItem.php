<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Create a sales item (a feature, an AI pack, a service or a service's price level) or change one
 * (billing-pricing-spec §2.2 a, §2.3, §13.10). The one writer of billing_items besides the plan sync.
 *
 * What an item IS never changes once created (§13.10 item 4; the database guards it too): its code,
 * kind, plan, book, units, recurrence, validity, scope and parent service. A different one is a new item.
 * What staff may change:
 *
 *  - «Đang bán», «Sắp có», «Báo giá riêng», «Gợi ý chọn», «Miễn phí ở mọi gói», the discount group, the
 *    place in the list; a plan's included AI (words and images a month);
 *  - not a plan's «Đang bán»: it follows plans.is_active (SavePlan), the one source (§2.2 a);
 *  - an item «Sắp có» is not on sale (§12.6), and «Sắp có» never reaches a plan on sale: a plan item
 *    cannot become «Sắp có» while its plan is on sale (coming_soon), nor a feature that is a component
 *    of a plan on sale (in_plans_on_sale, naming the plans);
 *  - «Gợi ý chọn» is held by at most one item of each kind × AI book: setting it clears the others;
 *  - «Miễn phí ở mọi gói» is a feature's;
 *  - the discount group only while the item has no price in force (#1312: a group decides the discount
 *    of the next renewal, and that would change without a dated price row); the database refuses it too.
 *
 * What one unit grants (`grants`: FeatureRegistry key → switch or whole number, billing_item_grants,
 * §2.2 a2) is given whole: keys left out are no longer granted. On a plan item a grant is the plan's
 * fixed value. A number here and a plan's included AI are at most FeatureRegistry::LIMIT_MAX, the most
 * a plan's table takes; an AI pack's units, which become a customer's credit, keep the same maximum.
 * A gift key (FeatureRegistry::isGift: what staff give one website for free beside what it bought) is
 * never granted: staff set it on the website alone, so it is refused (gift_key, `key`). A feature in a plan cannot also become «Miễn phí ở mọi gói» (it would be counted twice).
 * Every composed plan whose table depends on what changed — its own grants or AI, a component's
 * grants, a feature in every plan, or that feature's «Sắp có» (a feature in every plan that is «Sắp
 * có» grants nothing yet) — gets it derived again in the same transaction (PlanComposition),
 * so a plan's table never disagrees with its catalog; a key the registry does not know refuses it.
 * What customers already on a plan have never shrinks here (billing-pricing-spec §12.10 has no rule for
 * it yet): a change that would remove or lower a key of a plan with customers is refused
 * (plan_customers_lose_features), and a plan the catalog did not compose — every plan that existed
 * before it, kept on its hand-set table (#1312 Q1) — is never derived: giving its item grants of its own
 * would compose it, and taking every grant from a plan composed by them alone would leave it out of
 * every derivation, so both are refused while it has customers (plan_has_customers). Its included AI is
 * refused too (plan_not_composed): only a derivation puts it in the plan's table, so the value would be
 * stored and never reach the plan.
 *
 * Locks follow the catalog's one order (Catalog::lockPlans): the plan rows a change can reach first, then
 * the item, with the items whose «Gợi ý chọn» it clears, in id order. A new item needs its Vietnamese source text (SaveItemText rules), gets a
 * customer counter at 0 and no price: it is bought only once a price is scheduled (SchedulePrice). A change
 * to an item raises the catalog version, the last row it locks (on sale, «Sắp có», in every plan, its
 * discount group or a plan's AI each move a quote); a new item has no price or cost yet, so moves none.
 */
final readonly class SaveItem
{
    /** The kinds made here: a plan's item is made with its plan (SavePlan). */
    public const array KINDS = ['feature', 'ai_pack', 'service'];

    /** The code each kind's items start with (`feature.lang`, `ai.words.wm`, `service.move`, `plan.biz`). */
    public const array PREFIX = ['plan' => 'plan.', 'feature' => 'feature.', 'ai_pack' => 'ai.', 'service' => 'service.'];

    /** Columns that say what an item is: fixed at creation. */
    public const array IDENTITY = ['code', 'kind', 'parent', 'book', 'units', 'recurrence', 'valid_months', 'scope'];

    /** Columns staff may change, with their value check. */
    private const array FLAGS = ['is_sold', 'is_coming_soon', 'is_quote_only', 'is_recommended', 'is_included_everywhere'];

    public function __construct(private BillingAccess $access, private SaveItemText $text) {}

    /**
     * @param  array<string, mixed>  $data  for a new item: code, kind, and as it applies parent (a
     *                                      service's code), book, units, recurrence, valid_months, scope,
     *                                      and `text` (name, fit, benefits in Vietnamese); for both: the
     *                                      flags, discount_group, sort_order, ai_words_monthly, ai_images_monthly
     * @return string the item's code
     *
     * @throws AuthorizationException
     * @throws CatalogChangeRejected
     */
    public function create(User $actor, array $data): string
    {
        $this->access->authorize($actor);

        $kind = $data['kind'] ?? null;
        if ($kind === 'plan') {
            throw new CatalogChangeRejected('plan_items_follow_plans');
        }
        if (! in_array($kind, self::KINDS, true)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'kind']);
        }
        $code = $data['code'] ?? null;
        if (! is_string($code) || ! self::validCode($code, $kind)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'code']);
        }

        $row = [
            'code' => $code, 'kind' => $kind,
            'recurrence' => $data['recurrence'] ?? ($kind === 'service' ? 'once' : 'monthly'),
            'scope' => $data['scope'] ?? ($kind === 'ai_pack' ? 'account' : 'site'),
            'book' => $kind === 'ai_pack' ? ($data['book'] ?? null) : null,
            'units' => $kind === 'ai_pack' ? ($data['units'] ?? null) : null,
            'valid_months' => $data['valid_months'] ?? null,
        ];
        if (! in_array($row['recurrence'], ['monthly', 'once'], true) || ! in_array($row['scope'], ['site', 'account'], true)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'recurrence']);
        }
        if ($kind === 'ai_pack') {
            if (! in_array($row['book'], ['words', 'images'], true) || ! is_int($row['units']) || $row['units'] < 1 || $row['units'] > FeatureRegistry::LIMIT_MAX || $row['scope'] !== 'account') {
                throw new CatalogChangeRejected('invalid', ['field' => 'units']);
            }
            $once = $row['recurrence'] === 'once';
            if ($once !== (is_int($row['valid_months']) && $row['valid_months'] >= 1 && $row['valid_months'] <= 36)) {
                throw new CatalogChangeRejected('invalid', ['field' => 'valid_months']);
            }
        } elseif (array_key_exists('book', $data) || array_key_exists('units', $data) || $row['valid_months'] !== null) {
            throw new CatalogChangeRejected('invalid', ['field' => 'units']);
        }

        foreach (['ai_words_monthly', 'ai_images_monthly'] as $column) {
            if (array_key_exists($column, $data)) {
                throw new CatalogChangeRejected('not_a_plan', ['field' => $column]);
            }
        }

        $text = Cast::arr($data['text'] ?? null);

        try {
            return DB::transaction(function () use ($actor, $data, $row, $code, $text): string {
                if ($row['kind'] === 'feature' && ($data['is_included_everywhere'] ?? false) === true) {
                    // a feature in every plan reaches every plan's table
                    Catalog::lockPlans();
                }
                $parent = $data['parent'] ?? null;
                if (($data['is_recommended'] ?? null) === true) {
                    // the items whose «Gợi ý chọn» this clears, with the parent service, in one pass in id order
                    $book = $row['book'];
                    $ids = DB::table('billing_items')->where('kind', $row['kind'])->where('is_recommended', true)
                        ->where(fn (Builder $q): Builder => $book === null ? $q->whereNull('book') : $q->where('book', $book))
                        ->when(is_string($parent), fn (Builder $q): Builder => $q->orWhere('code', $parent))
                        ->pluck('id')->map(fn (mixed $id): int => Cast::int($id))->all();
                    Catalog::lockItemIds(array_values($ids));
                }
                if ($parent !== null) {
                    $parentRow = is_string($parent) ? Catalog::lockItem($parent) : null;
                    if ($parentRow === null || $row['kind'] !== 'service' || $parentRow->kind !== 'service' || $parentRow->parent_item_id !== null) {
                        throw new CatalogChangeRejected('not_a_service', ['field' => 'parent']);
                    }
                    if (DB::table('billing_item_prices')->where('item_id', $parentRow->id)->whereNull('cancelled_at')->exists()) {
                        // a service with levels carries the texts and no price (§13.10 item 2)
                        throw new CatalogChangeRejected('has_levels', ['code' => $parent]);
                    }
                    $row['parent_item_id'] = Cast::int($parentRow->id);
                }

                $id = Cast::int(DB::table('billing_items')->insertGetId([...$row, 'is_sold' => false]));
                DB::table('billing_item_counters')->insert(['item_id' => $id]);
                $fresh = DB::table('billing_items')->where('id', $id)->first();
                if (! $fresh instanceof stdClass) {
                    throw new CatalogChangeRejected('item_not_found', ['code' => $code]);
                }
                $changes = $this->applyEditable($id, $fresh, $data);
                $this->text->write($actor, $code, $text + ['locale' => SaveItemText::SOURCE_LOCALE], audit: false);

                Catalog::audit($actor, 'billing.item.created', ['item' => $code, 'kind' => $row['kind'], 'set' => $changes]);

                return $code;
            });
        } catch (UniqueConstraintViolationException) {
            throw new CatalogChangeRejected('code_taken', ['code' => $code]);
        }
    }

    /**
     * @param  array<string, mixed>  $data  the editable columns to change; an identity column given with
     *                                      a different value is refused (identity_fixed)
     *
     * @throws AuthorizationException
     * @throws CatalogChangeRejected
     */
    public function update(User $actor, string $code, array $data): void
    {
        $this->access->authorize($actor);

        DB::transaction(function () use ($actor, $code, $data): void {
            $item = self::lockForChange($code, $data);
            // the custom plan stays off sale, without grants or AI of its own: what a customer holds is in
            // the set of features their subscription holds
            if ((bool) $item->is_composition) {
                throw new CatalogChangeRejected('composition_plan', ['code' => $item->code]);
            }

            foreach (self::IDENTITY as $column) {
                if (! array_key_exists($column, $data)) {
                    continue;
                }
                $stored = match ($column) {
                    'parent' => $item->parent_item_id === null ? null : DB::table('billing_items')->where('id', $item->parent_item_id)->value('code'),
                    default => $item->{$column},
                };
                if ($data[$column] !== $stored) {
                    throw new CatalogChangeRejected('identity_fixed', ['field' => $column]);
                }
            }

            $changes = $this->applyEditable(Cast::int($item->id), $item, $data);
            if ($changes === []) {
                return;
            }

            Catalog::audit($actor, 'billing.item.updated', ['item' => $item->code, 'set' => $changes]);
            CatalogSettings::bumpVersion();
        });
    }

    /**
     * Locks the item for a change, after the plan rows that change can reach (the catalog's lock order):
     * a plan item's own plan; every plan for a change to what a feature grants or whether it is in every
     * plan or «Sắp có» (the plans it is part of can change until its row is locked, and there are few).
     * Setting «Gợi ý chọn» also locks the items of its kind × AI book that hold it now (it clears them),
     * with the item in one pass in id order, after their plan rows. Kind, plan and book never change, so
     * reading them first, unlocked, is safe.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws CatalogChangeRejected item_not_found
     */
    private static function lockForChange(string $code, array $data): stdClass
    {
        $peek = DB::table('billing_items')->where('code', $code)->first(['id', 'kind', 'plan_id', 'book']);
        if ($peek === null) {
            throw new CatalogChangeRejected('item_not_found', ['code' => $code]);
        }
        $siblings = ($data['is_recommended'] ?? null) === true
            ? DB::table('billing_items')->where('kind', $peek->kind)->where('is_recommended', true)->where('id', '<>', $peek->id)
                ->where(fn (Builder $q): Builder => $peek->book === null ? $q->whereNull('book') : $q->where('book', $peek->book))
                ->get(['id', 'plan_id'])->all()
            : [];
        if ($peek->kind === 'plan') {
            $plans = [Cast::int($peek->plan_id)];
            foreach ($siblings as $sibling) {
                $plans[] = Cast::int($sibling->plan_id);
            }
            $plans = array_values(array_unique($plans));
            sort($plans);
            Catalog::lockPlans($plans);
        } elseif ($peek->kind === 'feature' && array_intersect_key($data, array_flip(['grants', 'is_included_everywhere', 'is_coming_soon'])) !== []) {
            Catalog::lockPlans();
        }
        if ($siblings !== []) {
            Catalog::lockItemIds([Cast::int($peek->id), ...array_map(static fn (stdClass $s): int => Cast::int($s->id), $siblings)]);
        }

        return Catalog::lockItem($code);
    }

    /**
     * Checks and writes the editable columns given in $data; returns what changed (column → new value).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function applyEditable(int $id, stdClass $item, array $data): array
    {
        $set = [];
        foreach (self::FLAGS as $flag) {
            if (array_key_exists($flag, $data)) {
                if (! is_bool($data[$flag])) {
                    throw new CatalogChangeRejected('invalid', ['field' => $flag]);
                }
                if ($data[$flag] !== (bool) $item->{$flag}) {
                    $set[$flag] = $data[$flag];
                }
            }
        }
        if (array_key_exists('sort_order', $data)) {
            if (! is_int($data['sort_order']) || $data['sort_order'] < 0 || $data['sort_order'] > 1_000_000) {
                throw new CatalogChangeRejected('invalid', ['field' => 'sort_order']);
            }
            if ($data['sort_order'] !== Cast::int($item->sort_order ?? 0)) {
                $set['sort_order'] = $data['sort_order'];
            }
        }
        foreach (['ai_words_monthly', 'ai_images_monthly'] as $column) {
            if (! array_key_exists($column, $data)) {
                continue;
            }
            if ($item->kind !== 'plan') {
                throw new CatalogChangeRejected('not_a_plan', ['field' => $column]);
            }
            $value = $data[$column];
            if ($value !== null && (! is_int($value) || $value < 0 || $value > FeatureRegistry::LIMIT_MAX)) {
                throw new CatalogChangeRejected('invalid', ['field' => $column]);
            }
            if ($value !== ($item->{$column} === null ? null : Cast::int($item->{$column}))) {
                $set[$column] = $value;
            }
        }
        $grants = null;
        $hadGrants = false;
        if (array_key_exists('grants', $data)) {
            $grants = self::grants($data['grants']);
            $was = [];
            foreach (DB::table('billing_item_grants')->where('item_id', $id)->pluck('value', 'feature_key') as $key => $value) {
                $was[Cast::string($key)] = json_decode(Cast::string($value), false, 4, JSON_THROW_ON_ERROR);
            }
            ksort($was);
            $hadGrants = $was !== [];
            if ($grants === $was) {
                $grants = null;
            }
        }
        if (array_key_exists('discount_group', $data)) {
            $group = $data['discount_group'];
            if ($group !== null && ! is_string($group)) {
                throw new CatalogChangeRejected('invalid', ['field' => 'discount_group']);
            }
            $stored = $item->discount_group === null ? null : Cast::string($item->discount_group);
            if (($group === null ? null : mb_strtolower($group)) !== ($stored === null ? null : mb_strtolower($stored))) {
                if ($group !== null && ! DB::table('billing_discount_groups')->where('key', $group)->exists()) {
                    throw new CatalogChangeRejected('unknown_group', ['group' => $group]);
                }
                if (Catalog::priceInForce($id) !== null) {
                    throw new CatalogChangeRejected('discount_group_locked', ['item' => $item->code]);
                }
                $set['discount_group'] = $group;
            }
        }

        if ($set === [] && $grants === null) {
            return [];
        }

        if ($item->kind === 'plan' && array_key_exists('is_sold', $set)) {
            throw new CatalogChangeRejected('plan_sale_follows_plan');
        }
        if (($set['is_included_everywhere'] ?? false) === true) {
            if ($item->kind !== 'feature' || $item->parent_item_id !== null) {
                throw new CatalogChangeRejected('not_a_feature', ['field' => 'is_included_everywhere']);
            }
            if (DB::table('billing_plan_items')->where('feature_item_id', $id)->exists()) {
                throw new CatalogChangeRejected('in_plans', ['field' => 'is_included_everywhere']);
            }
        }
        // a plan item is on sale while its plan is (plans.is_active, locked above)
        $sold = $item->kind === 'plan'
            ? (bool) DB::table('plans')->where('id', $item->plan_id)->value('is_active')
            : ($set['is_sold'] ?? (bool) $item->is_sold);
        $soon = $set['is_coming_soon'] ?? (bool) $item->is_coming_soon;
        if ($sold && $soon) {
            throw new CatalogChangeRejected('coming_soon');
        }
        if (($set['is_coming_soon'] ?? false) === true && $item->kind === 'feature') {
            $onSale = DB::table('billing_plan_items as pi')->join('billing_items as p', 'p.id', '=', 'pi.plan_item_id')
                ->join('plans as pl', 'pl.id', '=', 'p.plan_id')
                ->where('pi.feature_item_id', $id)->where('pl.is_active', true)->orderBy('p.code')->pluck('p.code')->all();
            if ($onSale !== []) {
                throw new CatalogChangeRejected('in_plans_on_sale', ['plans' => $onSale]);
            }
        }
        if ($item->kind === 'plan') {
            $components = DB::table('billing_plan_items')->where('plan_item_id', $id)->exists();
            $composed = $components || ($grants === null ? DB::table('billing_item_grants')->where('item_id', $id)->exists() : $grants !== []);
            if ($grants !== null && ($components || $hadGrants) !== $composed && Catalog::hasCustomers($item)) {
                // own grants would compose a plan kept on its hand-set table, and derive it over its customers'
                // table; taking them all from a plan composed by them alone would leave it out of every derivation
                throw new CatalogChangeRejected('plan_has_customers', ['plan' => $item->code]);
            }
            if (! $composed && (array_key_exists('ai_words_monthly', $set) || array_key_exists('ai_images_monthly', $set))) {
                // only a derivation writes the included AI into the plan's table: on a plan kept on its
                // hand-set table it would be stored and never reach the customers
                throw new CatalogChangeRejected('plan_not_composed', ['plan' => $item->code]);
            }
        }

        if (($set['is_recommended'] ?? false) === true) {
            DB::table('billing_items')->where('kind', $item->kind)->where('id', '<>', $id)->where('is_recommended', true)
                ->where(fn (Builder $q): Builder => $item->book === null ? $q->whereNull('book') : $q->where('book', $item->book))
                ->update(['is_recommended' => false, 'updated_at' => now()]);
        }

        if ($set !== []) {
            DB::table('billing_items')->where('id', $id)->update([...$set, 'updated_at' => now()]);
        }
        if ($grants !== null) {
            DB::table('billing_item_grants')->where('item_id', $id)->whereNotIn('feature_key', array_keys($grants))->delete();
            if ($grants !== []) {
                DB::table('billing_item_grants')->upsert(
                    array_map(static fn (string $key, bool|int $value): array => ['item_id' => $id, 'feature_key' => $key, 'value' => json_encode($value, JSON_THROW_ON_ERROR)], array_keys($grants), $grants),
                    ['item_id', 'feature_key'],
                    ['value'],
                );
            }
            $set['grants'] = $grants;
        }

        $everywhere = (bool) $item->is_included_everywhere || ($set['is_included_everywhere'] ?? false);
        // a feature in every plan reaches the plans only while it is not «Sắp có» (PlanComposition::derive)
        $affectsPlans = $grants !== null || array_key_exists('is_included_everywhere', $set)
            || ($everywhere && $item->kind === 'feature' && array_key_exists('is_coming_soon', $set))
            || array_key_exists('ai_words_monthly', $set) || array_key_exists('ai_images_monthly', $set);
        if ($affectsPlans) {
            PlanComposition::rederive($item->kind === 'plan'
                ? [$id]
                : PlanComposition::plansUsing($id, $everywhere));
        }

        return $set;
    }

    /**
     * A grants table as given, checked and sorted by key.
     *
     * @return array<string, bool|int>
     *
     * @throws CatalogChangeRejected invalid · gift_key
     */
    private static function grants(mixed $given): array
    {
        if (! is_array($given) || count($given) > 40) {
            throw new CatalogChangeRejected('invalid', ['field' => 'grants']);
        }
        $grants = [];
        foreach ($given as $key => $value) {
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $key) !== 1 || strlen($key) > 64
                || ! (is_bool($value) || (is_int($value) && $value >= 0 && $value <= FeatureRegistry::LIMIT_MAX))) {
                throw new CatalogChangeRejected('invalid', ['field' => 'grants', 'key' => $key]);
            }
            // a paid plan would write it over what staff gave, and the website would lose what it bought
            if (FeatureRegistry::isGift($key)) {
                throw new CatalogChangeRejected('gift_key', ['key' => $key]);
            }
            $grants[$key] = $value;
        }
        ksort($grants);

        return $grants;
    }

    private static function validCode(string $code, string $kind): bool
    {
        return mb_strlen($code) <= 64
            && preg_match('/^[a-z][a-z0-9_-]*(\.[a-z0-9_-]+){1,3}$/', $code) === 1
            && str_starts_with($code, self::PREFIX[$kind]);
    }
}
