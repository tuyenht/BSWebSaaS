<?php

declare(strict_types=1);

namespace App\Modules\Signup\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Support\SignupProgress;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A person who signed up, whose first website was never opened, signs up again with the same email: step 4
 * opens again for the account they have. Called only once the email is proved (its code, or Google for a
 * mailbox it runs), with that proved email.
 *
 * Only the account and customer to go on with are given back. Nothing typed this time is kept: the account
 * keeps its password, name, phone and accepted terms, and nobody is signed in.
 *
 * Which accounts: one made at sign-up (it accepted the terms), with no platform role and no place on another
 * customer's website, that owns exactly one customer, neither suspended nor removed, whose website was never
 * made, was left half made, or was closed by its own run (SignupProgress says that run failed). Everyone
 * else gets null, and the answer an email with an account always got.
 *
 * Read with the customer's row locked, the lock the run takes to judge and open the website, so the two never
 * cross. Two returns at once get the same account; one website is made (RetrySignupWebsite).
 *
 * Each return is audited for the platform (signup.account.returned), naming the account by its id only.
 */
final readonly class ReopenSignup
{
    public const string AUDIT = 'signup.account.returned';

    public const string BY_CODE = 'code';

    public const string BY_GOOGLE = 'google';

    public function __construct(private SignupProgress $progress) {}

    /**
     * @param  string  $email  proved just now, normalised
     * @param  self::BY_*  $proof  how it was proved, for the audit
     * @return array{customer: string, user: int}|null the customer's ulid and the account's id
     */
    public function handle(string $email, string $proof): ?array
    {
        $account = DB::transaction(function () use ($email): ?array {
            $user = User::query()->where('email', $email)->whereNotNull('terms_accepted_at')->value('id');
            if ($user === null) {
                return null;
            }
            $userId = Cast::int($user);

            $customers = DB::table('tenants')->where('owner_user_id', $userId)->orderBy('id')->limit(2)
                ->lock('for no key update')->get(['id', 'ulid', 'status', 'deleted_at']);
            $customer = $customers->first();
            if ($customer === null || $customers->count() !== 1 || $customer->status !== 'active' || $customer->deleted_at !== null) {
                return null;
            }
            $ulid = Cast::string($customer->ulid);

            return $this->unopened(Cast::int($customer->id), $ulid) && ! $this->holdsPlaceElsewhere($userId, Cast::int($customer->id))
                ? ['customer' => $ulid, 'user' => $userId]
                : null;
        });

        if ($account !== null) {
            Audit::record(self::AUDIT, ['site_id' => null, 'actor_id' => $account['user'], 'meta' => ['proof' => $proof]]);
        }

        return $account;
    }

    /** Whether the customer's website was never opened, or was closed by its own run. Trashed ones count. */
    private function unopened(int $customerId, string $customer): bool
    {
        $sites = DB::table('sites')->where('tenant_id', $customerId)->orderBy('id')->limit(2)->get(['status', 'deleted_at']);
        $site = $sites->first();
        if ($site === null) {
            return true;
        }
        if ($sites->count() !== 1 || $site->deleted_at !== null) {
            return false;
        }

        // a website paused for any other reason was open once: signing in to it opens it again
        return $site->status === 'provisioning'
            || ($site->status === 'paused' && ($this->progress->get($customer)['state'] ?? null) === SignupProgress::FAILED);
    }

    /** Whether the account has a role on the platform, or on a website (not in the trash) of another customer. */
    private function holdsPlaceElsewhere(int $userId, int $customerId): bool
    {
        return DB::table('model_has_roles as m')
            ->leftJoin('sites as s', 's.id', '=', 'm.site_id')
            ->where('m.model_type', (new User)->getMorphClass())
            ->where('m.model_id', $userId)
            ->where(fn (Builder $place): Builder => $place
                ->where('m.site_id', PermissionRegistry::PLATFORM_TEAM_ID)
                ->orWhere(fn (Builder $site): Builder => $site->where('s.tenant_id', '<>', $customerId)->whereNull('s.deleted_at')))
            ->exists();
    }
}
