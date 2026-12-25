<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * GLOBAL table (D6): one of the platform's own promotions on what it sells (migration 2140_01_01_000000
 * explains the columns, the states and what the database itself holds). A shop's coupons are another
 * thing (Coupon).
 *
 * Read only here: the Billing Actions write the row with the query builder, so a time keeps its
 * microseconds and nothing is mass-assignable. «Running», «ended» and «used up» are worked out from the
 * dates and the counters with the database's clock, never stored.
 *
 * @property int $id
 * @property string $ulid
 * @property string $name
 * @property string $status
 * @property string $audience
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property int|null $max_uses
 * @property int $per_account_limit
 * @property int|null $budget_vnd
 * @property int $used_count
 * @property int $used_vnd
 * @property bool $needs_approval
 * @property bool $over_ceiling
 * @property string|null $legal_basis
 * @property string|null $decision_note
 * @property int|null $created_by
 * @property int|null $terms_by who last saved the terms
 * @property int|null $submitted_by
 * @property CarbonImmutable|null $submitted_at
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property int|null $stopped_by
 * @property CarbonImmutable|null $stopped_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class Promotion extends Model
{
    public const string DRAFT = 'draft';

    /** Submitted, waiting for a super admin's decision. */
    public const string PENDING = 'pending';

    public const string APPROVED = 'approved';

    public const string REJECTED = 'rejected';

    /** Ended by hand, for good. */
    public const string STOPPED = 'stopped';

    /** Any customer who has the code. */
    public const string EVERYONE = 'everyone';

    /** Only the customers on the programme's list. */
    public const string ACCOUNTS = 'accounts';

    #[\Override]
    protected $table = 'billing_promotions';

    /** @var list<string> */
    #[\Override]
    protected $guarded = ['*'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'max_uses' => 'integer',
            'per_account_limit' => 'integer',
            'budget_vnd' => 'integer',
            'used_count' => 'integer',
            'used_vnd' => 'integer',
            'needs_approval' => 'boolean',
            'over_ceiling' => 'boolean',
            'created_by' => 'integer',
            'terms_by' => 'integer',
            'submitted_by' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'decided_by' => 'integer',
            'decided_at' => 'immutable_datetime',
            'stopped_by' => 'integer',
            'stopped_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
