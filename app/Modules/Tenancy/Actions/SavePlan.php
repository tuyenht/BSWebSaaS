<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Tenancy\Events\PlanSaved;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Create a plan, or change the name of one and whether it is still sold (design.md §15.2). `plans`
 * is a GLOBAL catalog (D6): no tenant context.
 *
 *  - a plan has a name;
 *  - its key is made from the name once, at creation, and never changes — customers and the trail
 *    refer to it. A taken key gets a short random suffix; a key is at most 64 characters with its
 *    suffix (the console's address for a plan takes no more), and never a word the console's own
 *    addresses use (`/plans/new`);
 *  - a new plan goes last in the list;
 *  - a plan that is no longer sold keeps its customers: it only cannot be given to a new one;
 *  - a plan put on sale once is marked so for good (`meta.sold_once`): "no longer sold" is then told
 *    apart from "not sold yet". Plans taken off sale before the mark existed read "not sold yet";
 *  - the save and PlanSaved are one transaction: what keeps step with the plan (its sales item) is
 *    written with it, and a listener that refuses the save (a plan whose catalog says it may not be
 *    sold yet) leaves nothing behind.
 *
 * Who may edit the catalog is the caller's check.
 */
final readonly class SavePlan
{
    /** The longest key, the suffix of a taken one included (`/plans/{key}` takes no more). */
    public const int KEY_MAX = 64;

    /**
     * Keys a staff plan never takes: `new`, a word the console's plan addresses use after `/plans/` (a plan
     * named so would be unreachable), and `custom`, the plan row of the custom plan, which the sales
     * catalog makes itself (its seeder and billing:fill-catalog-defaults) and finds by that key.
     */
    public const array RESERVED_KEYS = ['new', 'custom'];

    /** "-" and four letters, added to a key already taken. */
    private const int SUFFIX = 5;

    /**
     * @throws PlanChangeRejectedException name_required, plan_changed when another staffer took the same key at that moment, or
     *                                     plan_not_ready when its sales catalog says it may not go on sale yet
     */
    public function handle(?Plan $plan, string $name, bool $isActive): Plan
    {
        $name = trim($name);

        if ($name === '') {
            throw new PlanChangeRejectedException('name_required');
        }

        if ($plan === null) {
            $plan = new Plan(['key' => $this->freeKey($name), 'sort_order' => Cast::int(Plan::query()->max('sort_order')) + 1]);
        }

        $plan->forceFill(['name' => $name, 'is_active' => $isActive]);
        if ($isActive) {
            $plan->forceFill(['meta' => ['sold_once' => true] + Cast::arr($plan->meta)]);
        }
        $created = ! $plan->exists;
        try {
            DB::transaction(function () use ($plan, $created): void {
                $plan->save();
                event(new PlanSaved($plan->id, $plan->key, $plan->name, $plan->is_active, Cast::int($plan->sort_order), $created));
            });
        } catch (UniqueConstraintViolationException) {
            // Another staffer took the same free key between the check and this insert.
            throw new PlanChangeRejectedException('plan_changed');
        }

        return $plan;
    }

    private function freeKey(string $name): string
    {
        $base = Slugger::make($name, null, self::KEY_MAX - self::SUFFIX);
        $base = $base === '' ? 'plan' : $base;

        $key = $base;
        while (in_array($key, self::RESERVED_KEYS, true) || Plan::query()->where('key', $key)->exists()) {
            $key = $base.'-'.Str::lower(Str::random(4));
        }

        return $key;
    }
}
