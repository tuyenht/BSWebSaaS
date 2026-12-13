<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use RuntimeException;

/**
 * A customer and the account that owns it, from a self sign-up whose email was proved (the Signup
 * module's CompleteSignup calls it inside its transaction; the website follows, queued, through
 * ProvisionSite). Here because Provisioning is where customers are made: the Signup module reaches
 * tenancy only through such actions, never its models.
 *
 * Writes, in the caller's transaction:
 *  - the account: the password hashed here, the one place it is hashed (the website job reuses the
 *    account); the email verified (its code was proved); the terms version and when they were accepted;
 *    when news by email was asked for;
 *  - the customer: named after the person (person names repeat, so a namesake is no reason to refuse),
 *    owned by the account (owner_user_id), with the phone given, on the free trial plan on sale (read
 *    under a share lock, as ProvisionSite reads a new customer's plan); the account is its member;
 *  - the customer's history row (customer_created, the plan it starts on), naming the account as the one
 *    who did it.
 *
 * Null when the email has an account already. The unique key under users.email still refuses one taken
 * by another transaction at the same moment: the caller handles that.
 */
final readonly class CreateSignupCustomer
{
    /**
     * @return array{user: User, customer: string}|null the account and the customer's ulid
     */
    public function handle(
        string $name,
        string $email,
        string $password,
        ?string $phone,
        string $termsVersion,
        bool $marketingOptIn,
        CarbonImmutable $at,
    ): ?array {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('CreateSignupCustomer runs inside the caller\'s transaction.');
        }

        if (User::query()->where('email', $email)->exists()) {
            return null;
        }

        $plan = Plan::query()->where('is_free', true)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->sharedLock()->value('id');
        if ($plan === null) {
            throw new RuntimeException('No free trial plan is on sale: a signed-up customer has no plan to start on.');
        }

        $user = new User(['name' => $name, 'email' => $email, 'password' => Hash::make($password)]);
        $user->forceFill([
            'email_verified_at' => $at,
            'terms_version' => $termsVersion,
            'terms_accepted_at' => $at,
            'marketing_opt_in_at' => $marketingOptIn ? $at : null,
        ]);
        $user->save();

        $customer = new Tenant(['name' => $name, 'owner_user_id' => $user->id]);
        if ($phone !== null) {
            $customer->contact_phone = $phone;
        }
        // forceFill: plan_id is never mass assigned (Tenant refuses it); a new customer starts on the free plan
        $customer->forceFill(['plan_id' => Cast::int($plan)]);
        $customer->save();

        // from the User side, as ProvisionSite attaches members (Tenancy must not depend on Identity)
        $user->tenants()->syncWithoutDetaching([$customer->id]);

        TenantHistory::query()->create([
            'tenant_id' => $customer->id,
            'kind' => TenantHistory::KIND_CUSTOMER_CREATED,
            'to_plan_id' => $customer->plan_id,
            'actor_user_id' => $user->id,
        ]);

        return ['user' => $user, 'customer' => $customer->ulid];
    }
}
