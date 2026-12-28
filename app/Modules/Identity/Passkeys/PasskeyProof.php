<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passkeys;

use App\Modules\Identity\Models\User;

/** What PasskeyService::verifyPrimary() made of an answer: the member it proves, only when Passed. */
final readonly class PasskeyProof
{
    /**
     * @param  bool  $deviceBound  the passkey cannot be copied to another device, by the flag in this signed answer
     * @param  bool  $firstFactor  the passkey may replace the password: it could before this answer, which
     *                             does not change that (PasskeyService::verifyPrimary())
     */
    public function __construct(
        public PasskeyCheck $check,
        public ?User $user = null,
        public bool $deviceBound = false,
        public bool $firstFactor = false,
    ) {}
}
