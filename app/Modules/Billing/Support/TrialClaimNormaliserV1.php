<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Tenancy\Support\ContactPhone;
use App\Modules\Tenancy\Support\EmailAddress;

/**
 * Normalisation version 1 of a trial claim: the person behind a value, so one person gets one trial.
 *
 *  - email: Tenancy\Support\EmailAddress::identity(), the one rule the sign-up counts people by too
 *    (trimmed, lower case, the domain in ASCII, a `+tag` dropped with the dots before it, Gmail's
 *    dots dropped and googlemail.com written gmail.com; a quoted or otherwise unusual name part is
 *    refused). Null when it is no valid address.
 *  - phone: E.164 (Tenancy\Support\ContactPhone::normalize; a number typed in its national form
 *    reads the home country from config/customers.php, so changing that on a running platform is
 *    a new version).
 *
 * The email rule is EmailAddress's, not a copy: two copies would drift, and a claim written under one
 * would be missed under the other. So a change to EmailAddress::identity() that changes what an
 * address it already took returns is a change of this version: keep the old rule here (as a copy
 * from then on) and add the new one as the next version (TrialClaims::NORMALISERS).
 */
final class TrialClaimNormaliserV1 implements TrialClaimNormaliser
{
    public function normalise(TrialClaimKind $kind, string $value): ?string
    {
        return match ($kind) {
            TrialClaimKind::Email => EmailAddress::identity($value),
            TrialClaimKind::Phone => ContactPhone::normalize($value),
        };
    }
}
