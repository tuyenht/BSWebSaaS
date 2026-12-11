<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use DomainException;

/**
 * A write to the sales catalog refused for a BUSINESS reason the caller should explain in plain words.
 * Its own type so no broad `catch (RuntimeException)` swallows it. The message IS the reason key;
 * `$details` names what it is about (the feature keys not known yet, the floor, the earliest date…).
 *
 * Reasons: item_not_found · invalid (a value of the wrong shape) · code_taken · identity_fixed ·
 * plan_items_follow_plans · plan_sale_follows_plan · coming_soon · discount_group_locked · unknown_group ·
 * not_a_service · name_required · name_too_long · fit_too_long · benefits_count · past · schedule_pending ·
 * no_schedule · has_levels · yearly_plan_only · below_floor · not_below_retail · components_unpriced ·
 * notice · cost_exists · in_plans · not_a_plan · not_a_feature · unknown_feature · wrong_kind ·
 * plan_has_customers (a plan customers are on cannot become composed, or stop being composed: `plan`) ·
 * plan_customers_lose_features (the change would lower what a key gives the customers of a plan, a key
 * left out counting as the registry's default: `plans`, `keys`) ·
 * plan_not_composed (a plan's included AI on a plan the catalog did not compose: `plan`) ·
 * component_coming_soon (a «Sắp có» component for a plan on sale: `codes`) · in_plans_on_sale (a
 * component of a plan on sale cannot become «Sắp có»: `plans`) ·
 * one_base (a plan's features hold exactly one website base: one page or many pages) ·
 * composition_plan (the custom plan is priced from its features: it takes no price, cost, features or
 * text of its own: `code`) ·
 * same_moment (another row of the item or step starts at that very instant, written earlier in the
 * same transaction: never a schedule waiting, which is schedule_pending) ·
 * price_held_by_subscription, price_held_by_checkout (a scheduled price a subscription or a checkout holds
 * is not cancelled: `code`) ·
 * below_tier (a feature's new price, saved without tiers, is below a tier it would keep: `from`, `tier_vnd`) ·
 * gift_key (a grant of what staff give one website for free beside what it bought: `key`).
 */
final class CatalogChangeRejected extends DomainException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(public readonly string $reason, public readonly array $details = [])
    {
        parent::__construct($reason);
    }
}
