<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Passkeys\PasskeyProviders;
use App\Modules\Shared\Concerns\HasUlidColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Global (D6 — no site_id, no RLS): one passkey of a member, valid on one host only (`rp_id`).
 * Written and read only through PasskeyService; `credential` is the WebAuthn library's record
 * (public key, sign counter, transports, AAGUID, backup flags) as JSON, never shown whole; the
 * provider, its icon and whether the passkey syncs are read from it on the loaded row, so a list
 * needs no query per passkey.
 *
 * `is_first_factor` says whether it may replace the password (PasskeyService::requirePasswordFirst()). It
 * is not mass assignable: only PasskeyService sets it.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property string $rp_id
 * @property string $credential_id
 * @property array<string, mixed> $credential
 * @property string|null $name
 * @property Carbon|null $last_used_at
 * @property bool $is_first_factor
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
            'is_first_factor' => 'boolean',
        ];
    }

    /** The authenticator's AAGUID, or null when it sent none or the all-zero one (provider unknown). */
    public function aaguid(): ?string
    {
        $aaguid = $this->credential['aaguid'] ?? null;
        if (! is_string($aaguid) || trim($aaguid, '0-') === '') {
            return null;
        }

        return strtolower($aaguid);
    }

    /** Who keeps this passkey (Google Password Manager …), or null when that is not known. */
    public function providerName(): ?string
    {
        return PasskeyProviders::name($this->aaguid());
    }

    /** The provider's icon key (Remix Icon), a fingerprint when the provider is not known. */
    public function providerIcon(): string
    {
        return PasskeyProviders::icon($this->aaguid());
    }

    /** Whether the provider may copy this passkey to the member's other devices (backup eligible). */
    public function synced(): bool
    {
        return ($this->credential['backupEligible'] ?? null) === true;
    }

    /** Whether the device asked the person (fingerprint, face or PIN) when the passkey was made; a USB key without a PIN does not. */
    public function askedThePerson(): bool
    {
        return ($this->credential['uvInitialized'] ?? null) === true;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
