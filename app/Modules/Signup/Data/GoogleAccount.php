<?php

declare(strict_types=1);

namespace App\Modules\Signup\Data;

use App\Modules\Shared\Support\Cast;

/**
 * The Google account a sign-up came with, in place of a password: what Google answered, read on the
 * server and never from a form.
 */
final readonly class GoogleAccount
{
    public function __construct(
        /** Google's lasting id of the account: what signs its holder in later. */
        public string $sub,
        /** The address Google gave as verified. */
        public string $email,
        /** Google runs that mailbox itself, so holding the account proves it (ProviderMailbox::runs). */
        public bool $vouched,
        /** The person's name at Google, to fill the form in; may be empty. */
        public string $name = '',
    ) {}

    /** @return array{sub: string, email: string, vouched: bool, name: string} */
    public function toArray(): array
    {
        return ['sub' => $this->sub, 'email' => $this->email, 'vouched' => $this->vouched, 'name' => $this->name];
    }

    public static function fromArray(mixed $value): ?self
    {
        $row = Cast::arr($value);
        $sub = Cast::string($row['sub'] ?? null);
        $email = Cast::string($row['email'] ?? null);

        return $sub === '' || $email === '' ? null
            : new self($sub, $email, ($row['vouched'] ?? false) === true, Cast::string($row['name'] ?? null));
    }
}
