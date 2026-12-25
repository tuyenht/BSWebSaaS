<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Billing\Support\AiTopupStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * GLOBAL table (D6): a customer's request for more AI words or images for one website (migration
 * 2200_01_01_000000 explains the columns). It has a site_id and no row-level security, so it is named in the
 * Billing module alone: the customer's side reads it through AiTopupRequests, the staff through AiTopupDesk,
 * both asking for the right first, and the three actions write it with the query builder. Nothing is mass-assignable.
 *
 * @property int $id
 * @property string $ulid
 * @property string $code
 * @property int $site_id
 * @property int $tenant_id
 * @property int|null $requested_by
 * @property AiTopupKind $kind
 * @property string|null $message
 * @property int|null $left_when_sent
 * @property AiTopupStatus $status
 * @property int|null $handled_by
 * @property CarbonImmutable|null $handled_at
 * @property CarbonImmutable|null $closed_at
 * @property string|null $result
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Site|null $site
 * @property-read Tenant|null $tenant
 * @property-read User|null $requester
 * @property-read User|null $handler
 */
final class AiTopupRequest extends Model
{
    #[\Override]
    protected $table = 'ai_topup_requests';

    /** @var list<string> */
    #[\Override]
    protected $guarded = ['*'];

    /**
     * What a page sent as a request's ulid, as the column holds it (capitals); null when it is no ulid: then it
     * names no request and must not reach the database, which refuses some text with an error.
     */
    public static function key(string $typed): ?string
    {
        return Str::isUlid($typed) ? strtoupper($typed) : null;
    }

    /** @return BelongsTo<Site, $this> a website in the trash keeps its name on the staff's list */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class)->withTrashed();
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'site_id' => 'integer',
            'tenant_id' => 'integer',
            'requested_by' => 'integer',
            'kind' => AiTopupKind::class,
            'left_when_sent' => 'integer',
            'status' => AiTopupStatus::class,
            'handled_by' => 'integer',
            'handled_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
