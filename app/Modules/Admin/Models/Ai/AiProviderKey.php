<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An API key of an AI provider, as the app may see it: never the key, never its ciphertext. app_user
 * holds no SELECT on `secret_encrypted` (a `select *` is refused by the database), so every query of
 * this model names the readable columns (READABLE, added when the query names none), including the
 * queries Eloquent builds without global scopes (fresh(), refresh(), restoring a model in a queued
 * job or a Livewire component). The key is written, replaced and read only through
 * Admin\Support\Ai\AiKeyVault.
 *
 * @property int $id
 * @property string $ulid
 * @property int $provider_id
 * @property string $label
 * @property string $scope workspace|project
 * @property string $purpose interactive|batch|any
 * @property int $cipher_version
 * @property string $fingerprint
 * @property string $last4
 * @property string $status active|off
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_verified_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiProviderKey extends Model
{
    /** Every column app_user may read: all but secret_encrypted. */
    public const array READABLE = [
        'id', 'ulid', 'provider_id', 'label', 'scope', 'purpose', 'cipher_version', 'fingerprint', 'last4', 'status',
        'expires_at', 'last_verified_at', 'revoked_at', 'created_at', 'updated_at',
    ];

    #[\Override]
    protected $table = 'ai_provider_keys';

    /** The key material is never mass-assigned: AiKeyVault writes it. */
    #[\Override]
    protected $guarded = ['id', 'ulid', 'provider_id', 'secret_encrypted', 'cipher_version', 'fingerprint', 'last4'];

    #[\Override]
    protected $hidden = ['secret_encrypted', 'fingerprint'];

    #[\Override]
    protected static function booted(): void
    {
        self::addGlobalScope('readable_columns', static function (Builder $builder): void {
            self::readable($builder);
        });
    }

    /**
     * fresh(), refresh() and model restoration query without global scopes: they name the readable
     * columns too, or the database refuses the `select *` (42501).
     *
     * @return Builder<static>
     */
    #[\Override]
    public function newQueryWithoutScopes(): Builder
    {
        /** @var Builder<self> $builder */
        $builder = parent::newQueryWithoutScopes();
        self::readable($builder);

        return $builder;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $builder
     */
    private static function readable(Builder $builder): void
    {
        if ($builder->getQuery()->columns === null) {
            $table = $builder->getModel()->getTable();
            $builder->select(array_map(fn (string $column): string => "{$table}.{$column}", self::READABLE));
        }
    }

    /**
     * @return BelongsTo<AiProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'provider_id');
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'cipher_version' => 'integer',
            'expires_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
