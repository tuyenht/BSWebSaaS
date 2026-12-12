<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/** What a trial claim holds: the values trial_claims_kind_check takes. */
enum TrialClaimKind: string
{
    case Email = 'email';
    case Phone = 'phone';
}
