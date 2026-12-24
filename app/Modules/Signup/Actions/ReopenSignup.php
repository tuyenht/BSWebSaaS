<?php

declare(strict_types=1);

namespace App\Modules\Signup\Actions;

use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Admin\Support\SocialSignup;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Data\GoogleAccount;
use App\Modules\Signup\Support\SignupMade;
use App\Modules\Signup\Support\SignupProgress;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;

/**
 * A person who signed up, whose first website was never opened, signs up again with the same email: step 4
 * opens again for the account they have. Called only once the email is proved (its code, or Google for a
 * mailbox it runs), with that proved email and when it was proved.
 *
 * The newest proof of the email decides. The account keeps the time of its newest one
 * (users.email_verified_at): a proof older than that opens nothing and changes nothing; one as new or newer is
 * taken, and its time is the account's from then on.
 *
 * Whoever proves the mailbox chooses how the account signs in, as with «Quên mật khẩu»: the return leaves it
 * with the way in a new sign-up of the same kind makes (CompleteSignup) and no other. With a password, that
 * password and no linked account; with Google, that Google account and no password. As at a reset, what was
 * there before ends: the remember token is renewed, every session of the account ends, a reset link still out
 * opens nothing, and no passkey replaces the password until it has passed step two again. The second step and
 * the passkeys themselves stay. All of it is written in one transaction, or none of it. Nothing else typed this
 * time is kept (the account keeps its name, phone and accepted terms), and nobody is signed in.
 *
 * Which accounts: one made at sign-up (it accepted the terms), with no platform role and no place on another
 * customer's website, that owns exactly one customer, neither suspended nor removed, whose website was never
 * made, was left half made, or was closed by its own run (SignupProgress says that run failed). Nor does a
 * Google account that signs in to another account open this one. Everyone else gets null, the answer an email
 * with an account always got, and their account stays as it is.
 *
 * Read with the customer's row locked, the lock the run takes to judge and open the website, so the two never
 * cross; the account's row is locked after it. Two returns at once get the same account, the way in of the later
 * proof holds, only the browser that made it goes on (SignupMade), and one website is made (RetrySignupWebsite).
 *
 * Known bound: a sign-in through a provider already under way goes by the account's address and password
 * (User::signInFingerprint()). A return that leaves an account without a password without one changes neither:
 * such a sign-in keeps its own short time limit, and its second step or mailed code.
 *
 * Each return is audited for the platform (signup.account.returned), naming the account by its id only, with
 * how the email was proved, the way in it has now and how many linked accounts went.
 */
final readonly class ReopenSignup
{
    public const string AUDIT = 'signup.account.returned';

    public const string BY_CODE = 'code';

    public const string BY_GOOGLE = 'google';

    private const string WITH_PASSWORD = 'password';

    private const string WITH_GOOGLE = 'google';

    public function __construct(
        private SignupProgress $progress,
        private PasskeyService $passkeys,
        private SignedInDevices $devices,
    ) {}

    /**
     * @param  string  $email  proved just now, normalised
     * @param  self::BY_*  $proof  how it was proved, for the audit
     * @param  int  $provedAt  when it was proved (a timestamp); 0 when nobody knows any more
     * @param  string|null  $password  as typed this time; null for a sign-up made with Google
     * @param  GoogleAccount|null  $google  the Google account this sign-up was made with; null for one with a password
     * @return array{customer: string, user: int, stamp: string}|null the customer's ulid, the account's id and
     *                                                                how it is entered now (SignupMade)
     */
    public function handle(string $email, string $proof, int $provedAt, #[SensitiveParameter] ?string $password, ?GoogleAccount $google): ?array
    {
        // hashed before any lock: it is slow on purpose
        $hash = $password === null || $password === '' ? '' : Hash::make($password);
        if (($hash === '') === ($google === null)) {
            throw new LogicException('A return comes with a password or a Google account, one of them.');
        }

        try {
            $account = DB::transaction(fn (): ?array => $this->reopen($email, $provedAt, $hash, $google));
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'social_identities_provider_sub_unique')) {
                throw $e;
            }
            // the Google account was linked to another account at this very moment: nothing was changed
            $account = null;
        }
        if ($account === null) {
            return null;
        }

        Audit::record(self::AUDIT, ['site_id' => null, 'actor_id' => $account['user'], 'meta' => [
            'proof' => $proof,
            'way_in' => $google === null ? self::WITH_PASSWORD : self::WITH_GOOGLE,
            'social_links_removed' => $account['unlinked'],
        ]]);

        return ['customer' => $account['customer'], 'user' => $account['user'], 'stamp' => $account['stamp']];
    }

    /**
     * Finds the account under its customer's lock and, when it may return, gives it its new way in.
     *
     * @param  string  $hash  of the new password; '' for none
     * @return array{customer: string, user: int, stamp: string, unlinked: int}|null
     */
    private function reopen(string $email, int $provedAt, #[SensitiveParameter] string $hash, ?GoogleAccount $google): ?array
    {
        $found = User::query()->where('email', $email)->whereNotNull('terms_accepted_at')->value('id');
        if ($found === null) {
            return null;
        }
        $userId = Cast::int($found);

        $customers = DB::table('tenants')->where('owner_user_id', $userId)->orderBy('id')->limit(2)
            ->lock('for no key update')->get(['id', 'ulid', 'status', 'deleted_at']);
        $customer = $customers->first();
        if ($customer === null || $customers->count() !== 1 || $customer->status !== 'active' || $customer->deleted_at !== null) {
            return null;
        }
        $customerId = Cast::int($customer->id);
        $ulid = Cast::string($customer->ulid);
        if (! $this->unopened($customerId, $ulid) || $this->holdsPlaceElsewhere($userId, $customerId)
            || ($google !== null && $this->signsInToAnother($google, $userId))) {
            return null;
        }

        // read again under its own lock: the email may have moved on since the first look
        $user = User::query()->whereKey($userId)->where('email', $email)->lockForUpdate()->first();
        // and only now is its newest proof known: another return may have ended while this one waited
        if (! $user instanceof User || SignupMade::newestProof($user) > $provedAt) {
            return null;
        }
        $unlinked = $this->giveWayIn($user, $provedAt, $hash, $google);

        return ['customer' => $ulid, 'user' => $userId, 'stamp' => SignupMade::stampOf($user), 'unlinked' => $unlinked];
    }

    /**
     * Leaves the account the one way in of this return, dates its email's newest proof by it, and ends what the
     * ones before it opened. Runs in the transaction that holds the account's row.
     *
     * @return int how many linked accounts (Google, Facebook…) went
     */
    private function giveWayIn(User $user, int $provedAt, #[SensitiveParameter] string $hash, ?GoogleAccount $google): int
    {
        // past the model's cast, which would hash the empty string into a password like any other
        $user->setRawAttributes(['password' => $hash] + $user->getAttributes());
        $user->setRememberToken(Str::random(60));
        // whole seconds, as the column keeps them
        $user->forceFill(['email_verified_at' => now()->setTimestamp($provedAt)]);
        $user->save();
        $this->passkeys->requirePasswordFirst($user);
        Password::deleteToken($user);

        $others = SocialIdentity::query()->where('user_id', $user->id);
        if ($google !== null) {
            $others->where(static fn (EloquentBuilder $link): EloquentBuilder => $link
                ->where('provider', '<>', SocialSignup::PROVIDER)->orWhere('sub', '<>', $google->sub));
        }
        $unlinked = Cast::int($others->delete());
        if ($google !== null) {
            SocialIdentity::query()->firstOrCreate(
                ['user_id' => $user->id, 'provider' => SocialSignup::PROVIDER, 'sub' => $google->sub],
                ['email' => $google->email],
            );
        }

        // by the index of devices, not left to the change of password: a session of an account without a
        // password is never compared with one. A store that does not answer undoes the return
        $this->devices->signOutOthers($user, '');   // no session is spared

        return $unlinked;
    }

    /** Whether that Google account is linked to another account: it opens that one, and no second one. */
    private function signsInToAnother(GoogleAccount $google, int $userId): bool
    {
        return SocialIdentity::query()->where('provider', SocialSignup::PROVIDER)->where('sub', $google->sub)
            ->where('user_id', '<>', $userId)->exists();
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

        // A website paused for any other reason was open once. One closed by its own run reads the same once the
        // record of that run is gone (SignupProgress::HOURS): then the answer is that the email has an account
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
