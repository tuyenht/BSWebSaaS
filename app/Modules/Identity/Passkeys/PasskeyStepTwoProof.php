<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passkeys;

use App\Modules\Identity\Models\Passkey;

/** What PasskeyService::verify() made of an answer at step two. */
final readonly class PasskeyStepTwoProof
{
    /**
     * @param  Passkey|null  $raised  the passkey, when this very answer was its first with a fingerprint, face or PIN
     *                                after step one, and none was asked when it was made, so that it may replace the password from now on; the caller
     *                                tells the member. Null for every other answer, passed or not.
     */
    public function __construct(
        public PasskeyCheck $check,
        public ?Passkey $raised = null,
    ) {}
}
