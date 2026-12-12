<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/**
 * One version of the rule that turns a typed email or phone into the value a trial claim hashes
 * (TrialClaims::NORMALISERS lists the live versions). A version never changes once claims were
 * written under it: a changed rule is a new class under the next version.
 */
interface TrialClaimNormaliser
{
    /**
     * The value as this version writes it, or null when $value is no $kind. Normalising a value this
     * returned gives it back unchanged.
     */
    public function normalise(TrialClaimKind $kind, string $value): ?string;
}
