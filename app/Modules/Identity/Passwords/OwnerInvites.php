<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passwords;

use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * The password broker of website owner invitations (config `auth.owner_invites`): the set-password
 * link mailed to the owner account «Tạo website» makes. It lives longer than a reset link (a new owner
 * may open the mail days later) and its tokens are hashed apart from reset tokens (OwnerInviteTokens).
 * The website's reset page uses it for a link marked as an invitation, the ordinary broker otherwise.
 *
 * Built here rather than listed under `auth.passwords`: the framework's broker manager would build
 * that entry with its plain token repository, which would accept a reset token for this broker's
 * whole life.
 */
final readonly class OwnerInvites
{
    public function __construct(
        private Repository $config,
        private AuthManager $auth,
        private DatabaseManager $db,
        private Hasher $hasher,
        private Dispatcher $events,
    ) {}

    public function broker(): PasswordBroker
    {
        $provider = $this->auth->createUserProvider(Cast::string($this->config->get('auth.owner_invites.provider'), 'users'))
            ?? throw new RuntimeException('The owner invitation broker has no user provider.');

        return new PasswordBroker(
            new OwnerInviteTokens(
                $this->db->connection(),
                $this->hasher,
                Cast::string($this->config->get('auth.owner_invites.table'), 'password_reset_tokens'),
                $this->hashKey(),
                $this->minutes() * 60,
                0, // one invitation per new owner, made by staff: nothing to throttle
            ),
            $provider,
            $this->events,
            timeboxDuration: Cast::int($this->config->get('auth.timebox_duration'), 200000),
        );
    }

    /** How long an invitation link is valid, in minutes. */
    public function minutes(): int
    {
        return max(1, Cast::int($this->config->get('auth.owner_invites.expire'), 60 * 24 * 7));
    }

    /** When a link made now stops working. */
    public function expiresAt(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes($this->minutes());
    }

    /** The application key the tokens are made with, as the framework's broker manager reads it. */
    private function hashKey(): string
    {
        $key = Cast::string($this->config->get('app.key'));

        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7), true) : $key;
    }
}
