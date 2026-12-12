<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * GLOBAL table (D6): one value (an email, a phone) that started a free trial, stored only as an HMAC
 * (migration 2131_01_01_000000). Written and read only through Billing\Support\TrialClaims: it
 * normalises and keys the value, checks every live key and normalisation version and runs inside the
 * caller's transaction. Nothing is mass-assignable; rows are never deleted by the application and have
 * no updated_at.
 *
 * value_hmac is bytea (PDO hands it back as a stream), so it stays hidden; compare it in SQL.
 *
 * @property int $id
 * @property string $kind
 * @property int $key_version
 * @property int $norm_version
 * @property int|null $site_id
 * @property bool $verified
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable $created_at
 */
final class TrialClaim extends Model
{
    public const UPDATED_AT = null;

    #[\Override]
    protected $table = 'trial_claims';

    /** @var list<string> */
    #[\Override]
    protected $guarded = ['*'];

    /** @var list<string> */
    #[\Override]
    protected $hidden = ['value_hmac'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'key_version' => 'integer',
            'norm_version' => 'integer',
            'site_id' => 'integer',
            'verified' => 'boolean',
            'verified_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
