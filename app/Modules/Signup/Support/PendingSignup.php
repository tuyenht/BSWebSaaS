<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Signup\Data\GoogleAccount;
use Illuminate\Support\Facades\Crypt;

/**
 * A sign-up waiting for its email code, as PendingSignups returns it. Nothing of it is in the
 * database: the user is created only once the code is verified. The password is held encrypted
 * (Crypt, the application key) and hashed only after verification, so no password hash is computed
 * for an address nobody has proved. A sign-up made with Google has no password: it holds that Google
 * account instead.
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
        private ?string $encryptedPassword,
        public ?string $plan,
        public ?string $cycle,
        public string $termsVersion,
        public bool $marketingOptIn,
        /** The Google account it was made with; null for one with a password. */
        public ?GoogleAccount $google = null,
    ) {}

    /** The password as it was typed; null when none was given (a sign-up made with Google). */
    public function password(): ?string
    {
        return $this->encryptedPassword === null ? null : Crypt::decryptString($this->encryptedPassword);
    }
}
