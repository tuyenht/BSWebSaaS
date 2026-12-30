<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/**
 * Whether each feature included in every plan already runs. The catalog cannot tell: it includes the data export
 * in every plan and does not mark it as coming. The one list the pricing board of staff and the public price list
 * read, so both say «sắp có» of the same features; it changes nothing of what a plan grants or costs.
 */
final class IncludedFeatureStates
{
    /**
     * Lower-case item code → whether it runs. The change that ships a feature sets its line here. «AI kèm gói» has
     * no state.
     */
    private const array RUNS = [
        'feature.float' => true,
        'feature.form' => true,
        'feature.track' => true,
        'feature.seo' => true,
        'feature.search' => true,
        'feature.mail' => true,
        'feature.secure' => true,
        'feature.export' => false,
    ];

    /** Whether a feature included in every plan runs; null when nothing says so, and a page then shows no state. */
    public static function runs(string $code): ?bool
    {
        return self::RUNS[mb_strtolower($code)] ?? null;
    }
}
