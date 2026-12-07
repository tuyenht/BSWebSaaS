<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Modules\Shared\Concerns\HasUlidColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Global (D6 — no site_id, no RLS): one passkey of a member, valid on one host only (`rp_id`).
 * Written and read only through PasskeyService; `credential` is the WebAuthn library's record
 * (public key, sign counter, transports) as JSON, never shown.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property string $rp_id
 * @property string $credential_id
 * @property array<string, mixed> $credential
 * @property string|null $name
 * @property Carbon|null $last_used_at
 */
class Passkey extends Model
{
    use HasUlidColumn;

    #[\Override]
    protected $table = 'user_passkeys';

    /** @var list<string> */
    #[\Override]
    protected $fillable = ['user_id', 'rp_id', 'credential_id', 'credential', 'name', 'last_used_at'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'credential' => 'array',
            'last_used_at' => 'datetime',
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
