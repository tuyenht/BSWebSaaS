<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\TrialRules;
use Illuminate\Support\Facades\DB;

/**
 * How many products the current website may hold (`trial.products_max`, TrialRules): the free trial's
 * 30, no cap on any other plan. Every row counts, its Trash included (as EntryCap counts entries):
 * restoring one never passes the cap, and deleting one for good frees its place. Asked by the
 * product editor's first save, in the transaction that writes the row; what a website already holds
 * beyond the cap is kept, it only takes no new one.
 */
final readonly class ProductCap
{
    public function __construct(private TrialRules $trial) {}

    /** Why one more product may not be written (the cap reached), or null when it fits. Takes the cap's lock on a capped website (TrialRules::hasRoom()). */
    public function refusal(): ?string
    {
        $room = $this->trial->hasRoom(TrialRules::PRODUCTS, $this->held(...));

        return $room ? null : Cast::string(__('catalog.err_cap_full', ['max' => $this->trial->productsMax()]));
    }

    /** The rows that count against the cap, the Trash included, never counted past $cap. No lock: refusal() takes it first. */
    public function held(int $cap): int
    {
        return DB::query()->fromSub(Product::withTrashed()->select('id')->limit($cap), 'held')->count();
    }
}
