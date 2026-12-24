<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Concerns\HasUlidColumn;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An invitation to the platform's own staff, with one platform role. Platform-wide (list D6: no
 * site_id, no RLS), so it is read and written only behind `platform.users.manage`, or by the holder
 * of its mailed token. Only the SHA-256 of that token is stored.
 *
 * @property int $id
 * @property string $ulid
 * @property string $email
 * @property string|null $name
 * @property string $role
 * @property string $token_hash
 * @property int|null $invited_by
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable $sent_at
 * @property CarbonImmutable|null $accepted_at
 * @property int|null $accepted_user_id
 * @property CarbonImmutable|null $revoked_at
 */
class PlatformInvitation extends Model
{
    use HasUlidColumn;

    #[\Override]
    protected $guarded = [];

    /** @var list<string> */
    #[\Override]
    protected $hidden = ['token_hash'];

    /** Hash the mailed token the way it is stored. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Neither accepted nor withdrawn; it may have expired. */
    public function isOpen(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null;
    }

    /** The link stops working at `expires_at` itself. */
    public function isExpired(): bool
    {
        return $this->isOpen() && ! $this->expires_at->isFuture();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}
