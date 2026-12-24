<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Staff;

use Carbon\CarbonImmutable;

/** One line of the platform's staff list: a person who works for the platform, or an open invitation. */
final readonly class PlatformStaffEntry
{
    public const string ACTIVE = 'active';

    public const string PENDING = 'pending';

    public const string EXPIRED = 'expired';

    /** An invitation still in time whose link is refused: its sender may no longer manage staff. Sending it again revives it. */
    public const string SENDER_LOST_RIGHT = 'sender_lost_right';

    /**
     * @param  string  $ulid  the person's, or the invitation's when $status is not ACTIVE
     * @param  string  $name  an invitation sent without a name carries the part of the address before the @
     * @param  bool  $hasApp  signs in with an authenticator app (otherwise by a mailed code)
     * @param  CarbonImmutable|null  $lastSignInAt  null: never, or not known (PlatformStaffPage::$signInsKnown)
     */
    public function __construct(
        public string $ulid,
        public string $name,
        public string $email,
        public string $role,
        public string $status,
        public bool $isMe,
        public bool $hasApp,
        public ?CarbonImmutable $sentAt,
        public ?CarbonImmutable $expiresAt,
        public ?CarbonImmutable $lastSignInAt,
    ) {}

    public function isInvitation(): bool
    {
        return $this->status !== self::ACTIVE;
    }
}
