<?php

declare(strict_types=1);

namespace App\Modules\Signup\Data;

/**
 * What finishing a proved sign-up came to (CompleteSignup): the customer (its ulid) and the account
 * (its id) it made, how that account was entered then (SignupMade::stampOf()) and when it was made, or why
 * nothing was made. Kept as it is for a later press: the stamp and the time stay those of the making.
 */
final readonly class SignupCompletion
{
    /** The proved sign-up is gone: its hour ran out, it was never proved, or it was finished elsewhere. */
    public const string GONE = 'gone';

    /** The email has an account by now. */
    public const string EMAIL_TAKEN = 'email_taken';

    /** Another press is finishing this sign-up and has not answered in time. */
    public const string BUSY = 'busy';

    /** The network has finished as many sign-ups this hour as it may start. */
    public const string IP_LIMIT = 'ip_limit';

    private function __construct(
        public ?string $customer,
        public ?int $user,
        public ?string $stamp,
        public ?int $at,
        public ?string $refusal,
    ) {}

    public static function made(string $customer, int $user, string $stamp, int $at): self
    {
        return new self($customer, $user, $stamp, $at, null);
    }

    public static function refused(string $reason): self
    {
        return new self(null, null, null, null, $reason);
    }

    public function ok(): bool
    {
        return $this->refusal === null && $this->customer !== null && $this->user !== null;
    }

    /** @return array{customer: string|null, user: int|null, stamp: string|null, at: int|null, refusal: string|null} */
    public function toArray(): array
    {
        return ['customer' => $this->customer, 'user' => $this->user, 'stamp' => $this->stamp, 'at' => $this->at, 'refusal' => $this->refusal];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value)) {
            return null;
        }
        $customer = $value['customer'] ?? null;
        $user = $value['user'] ?? null;
        $stamp = $value['stamp'] ?? null;
        $at = $value['at'] ?? null;
        $refusal = $value['refusal'] ?? null;
        if (is_string($customer) && is_int($user) && is_string($stamp) && is_int($at)) {
            return self::made($customer, $user, $stamp, $at);
        }

        return is_string($refusal) ? self::refused($refusal) : null;
    }
}
