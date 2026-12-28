<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * Recounts what the website's leads and their files take (LeadBytes) for `counters:reconcile`: one
 * total for the whole website, so apart from LeadCountsReconciler, which recounts days. count() and
 * recount() are the same one statement: form_submissions has no index that walks one website's rows by
 * id. It is read once, through an index that leads with site_id.
 */
final readonly class LeadBytesReconciler implements CounterReconciler
{
    public function __construct(private LeadBytes $leads) {}

    public function metrics(): array
    {
        return [LeadBytes::METRIC];
    }

    public function count(int $chunk, int $subject = 0): array
    {
        [$sql, $bindings] = $this->recount($subject);

        return [LeadBytes::METRIC => Cast::int(DB::scalar($sql, $bindings))];
    }

    public function recount(int $subject = 0): array
    {
        [$sql, $bindings] = $this->leads->total();

        return ["SELECT {$sql} AS m0", $bindings];
    }
}
