<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use Illuminate\Support\Facades\Crypt;

/**
 * A sign-up waiting for its email code, as PendingSignups returns it. Nothing of it is in the
 * database: the user is created only once the code is verified. The password is held encrypted
 * (Crypt, the application key) and hashed only after verification, so no password hash is computed
 * for an address nobody has proved.
 */
final readonly class PendingSignup
{
    public function __construct(
        public string $token,
        public string $name,
        /** The address mail goes to and the account keeps (EmailAddress::normalize). */
        public string $email,
        /** The person behind it, for the one-trial rule and the limits (EmailAddress::identity). */
        public string $emailIdentity,
        /** E.164 (+84901234567), or null when none was given. */
        public ?string $phone,
        private string $encryptedPassword,
        public ?string $plan,
        public ?string $cycle,
        public string $termsVersion,
        public bool $marketingOptIn,
    ) {}

    public function password(): string
    {
        return Crypt::decryptString($this->encryptedPassword);
    }
}
