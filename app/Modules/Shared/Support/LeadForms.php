<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Http\Request;

/**
 * Whether the page being drawn belongs to a website that takes no lead just now (suspended, paused, not
 * ready yet, closed): what a visitor sent would be refused, so its page draws no form at all. Kept on the
 * request itself, so it never outlives the request under Octane.
 */
final class LeadForms
{
    private const string KEY = 'storefront.lead_forms_closed';

    public static function close(Request $request): void
    {
        $request->attributes->set(self::KEY, true);
    }

    public static function closed(): bool
    {
        return request()->attributes->getBoolean(self::KEY);
    }
}
