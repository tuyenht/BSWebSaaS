<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Exceptions;

use DomainException;

/**
 * A change to what a website or a plan is granted, refused for a BUSINESS reason the caller should
 * explain in plain words. Its own type so no broad `catch (RuntimeException)` swallows it. The
 * message IS the reason key, one of: unknown_feature · wrong_kind · customer_wide · unknown_plan (the plan
 * is gone) · plan_composed (the plan's table is derived from its sales components, never edited by hand) ·
 * reason_required (a website's own value given without a reason) · reason_too_long (over
 * OverrideSiteFeature::REASON_MAX characters) · bought_only (a person or an operator command writing a key
 * that holds only what the customer pays for, FeatureRegistry::bought: a gift goes to its `*.gift` key) ·
 * bought_foreign (SyncSiteFeatures found a value of such a key that the paid plan did not write: nothing
 * is written until staff move it, see Billing's billing:move-gift-languages) · setter_gone (putting a value back
 * names who had set it, and that account is no longer there).
 */
final class FeatureChangeRejectedException extends DomainException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
