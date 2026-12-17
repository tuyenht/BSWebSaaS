<?php

declare(strict_types=1);

namespace App\Modules\Signup\Data;

/**
 * What finishing a proved sign-up came to (CompleteSignup): the customer (its ulid) and the account
 * (its id) it made, or why nothing was made.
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
        public ?string $refusal,
    ) {}

    public static function made(string $customer, int $user): self
    {
        return new self($customer, $user, null);
    }

    public static function refused(string $reason): self
    {
        return new self(null, null, $reason);
    }

    public function ok(): bool
    {
        return $this->refusal === null && $this->customer !== null && $this->user !== null;
    }

    /** @return array{customer: string|null, user: int|null, refusal: string|null} */
    public function toArray(): array
    {
        return ['customer' => $this->customer, 'user' => $this->user, 'refusal' => $this->refusal];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value)) {
            return null;
        }
        $customer = $value['customer'] ?? null;
        $user = $value['user'] ?? null;
        $refusal = $value['refusal'] ?? null;
        if (is_string($customer) && is_int($user)) {
            return self::made($customer, $user);
        }

        return is_string($refusal) ? self::refused($refusal) : null;
    }
}
