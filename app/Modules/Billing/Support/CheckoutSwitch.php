<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use Illuminate\Support\Facades\DB;

/**
 * The platform switch `billing.checkout_enabled` (platform_settings, group `billing`, a JSON boolean):
 * while it is off, which it is until staff turn it on, customers cannot open a checkout themselves
 * (billing-pricing-spec §8, the way back); staff still can. Only a stored `true` turns it on.
 */
final class CheckoutSwitch
{
    public const string KEY = 'checkout_enabled';

    public static function enabled(): bool
    {
        $value = DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', self::KEY)->value('value');

        return is_string($value) && json_decode($value) === true;
    }
}
