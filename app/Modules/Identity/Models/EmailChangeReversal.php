<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Global (D6 — no site_id, no RLS): the right of the address an account had before a sign-in email
 * change to take the account back, until `expires_at` and once. Written and read only through
 * Admin\Support\EmailChangeReversals; the token it is found by and the secret of the authenticator app
 * the account had at the change (null: none, or one too recent then to be trusted) are stored as hashes alone.
 *
 * @property int $id
 * @property int $user_id
 * @property string $old_email
 * @property string $new_email
 * @property string $token_hash
 * @property string|null $authenticator_hash
 * @property Carbon $changed_at
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 */
class EmailChangeReversal extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    #[\Override]
    protected $fillable = ['user_id', 'old_email', 'new_email', 'token_hash', 'authenticator_hash', 'changed_at', 'expires_at'];

    /** @var list<string> */
    #[\Override]
    protected $hidden = ['token_hash', 'authenticator_hash', 'old_email', 'new_email'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'changed_at' => 'datetime',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
