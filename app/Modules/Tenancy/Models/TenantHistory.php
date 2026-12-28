<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * GLOBAL table (D6). One thing that happened to a customer, for the platform console only: no
 * website code path writes or reads it. Rows are only ever added, so there is no updated_at.
 * kind is one of the KIND_* constants. meta holds, for a website's change, the website as it was
 * then (`site`: ulid, `site_name`) and, for an override, `feature` and `value` (null: cleared) —
 * never a bigint id.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $kind
 * @property int|null $from_plan_id
 * @property int|null $to_plan_id
 * @property string|null $reason
 * @property int|null $actor_user_id
 * @property array{site?: string, site_name?: string, feature?: string, value?: bool|int|null, awaits_payment?: bool, asked_as_trial?: bool, back_on_customer_plan?: bool}|null $meta
 * @property CarbonImmutable $created_at
 */
final class TenantHistory extends Model
{
    public const string KIND_PLAN_CHANGED = 'plan_changed';

    public const string KIND_CUSTOMER_CREATED = 'customer_created';

    public const string KIND_SITE_CREATED = 'site_created';

    public const string KIND_FEATURE_OVERRIDDEN = 'feature_overridden';

    public const string KIND_SUSPENDED = 'suspended';

    public const string KIND_RESUMED = 'resumed';

    /**
     * In the meta of a `site_created` row: the website was made to be paid for by itself. Read back
     * (Tenancy\Support\SitesMadeToBePaid): such a website, while on the free plan, does not follow its
     * customer's (Shared\Contracts\SitePlanHolder), and its customer's next press knows it again
     * (Provisioning\Support\PaidWebsites), while its latest plan row is no BACK_ON_CUSTOMER_PLAN one.
     */
    public const string AWAITS_PAYMENT = 'awaits_payment';

    /**
     * Beside AWAITS_PAYMENT: its customer asked for it as the free trial, not with a plan. Read back
     * (SitesMadeToBePaid::askedAsTrial()) by a later press for a website left half made, where one that was paid for
     * falls back on the free plan, and where a paused one is to open again. Ends with AWAITS_PAYMENT.
     */
    public const string ASKED_AS_TRIAL = 'asked_as_trial';

    /**
     * In the meta of a website's `plan_changed` row: it was put back on its customer's plan, not a free one
     * (Tenancy\Actions\SetSitePlan::backToCustomer()). Until it gets a plan of its own again, AWAITS_PAYMENT says
     * nothing about it.
     */
    public const string BACK_ON_CUSTOMER_PLAN = 'back_on_customer_plan';

    /** Every kind the table's CHECK takes. */
    public const array KINDS = [
        self::KIND_PLAN_CHANGED, self::KIND_CUSTOMER_CREATED, self::KIND_SITE_CREATED,
        self::KIND_FEATURE_OVERRIDDEN, self::KIND_SUSPENDED, self::KIND_RESUMED,
    ];

    public const UPDATED_AT = null;

    protected $table = 'tenant_history';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}
