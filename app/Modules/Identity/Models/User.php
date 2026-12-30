<?php

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\Tenant;
use Database\Factories\UserFactory;
use Illuminate\Auth\MustVerifyEmail as MustVerifyEmailTrait;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spatie\Permission\Traits\HasRoles;

/**
 * Global identity (D6 — no site_id, no RLS). A single account spans the platform;
 * membership in a tenant is recorded in tenant_users, while per-site authority is
 * granted through RBAC (spatie teams = site_id), not on this model.
 *
 * @property int $id
 * @property string $ulid
 * @property string $name
 * @property string $email
 * @property string|null $job_title
 * @property string|null $phone stored as E.164 ("+84901234567"); personal data, never on a storefront
 * @property string|null $two_factor_secret
 * @property list<string>|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at when two-step sign-in was turned on; a move to another phone leaves it
 * @property Carbon|null $two_factor_secret_set_at when the secret in use was put in place (NULL: before this was kept, or no app)
 * @property array<string, mixed> $preferences
 * @property string|null $terms_version the terms and privacy version accepted at sign-up (NULL: none, staff-made or invited)
 * @property Carbon|null $terms_accepted_at
 * @property Carbon|null $marketing_opt_in_at
 */
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use HasUlidColumn;
    use MustVerifyEmailTrait;
    use Notifiable;

    /**
     * preferences (per-user UI chrome, later rendered into class/data-* attributes)
     * stays out of mass assignment so it is written only through an explicit,
     * allow-list-validated setter — never a request-data spread. job_title and phone likewise:
     * the member's own profile (Account) checks and normalises them, then writes them by name.
     * The terms version, when they were accepted and the marketing opt-in record what the person
     * agreed to at sign-up: written by name by the sign-up, never from a form's data.
     */
    #[\Override]
    protected $guarded = ['preferences', 'job_title', 'phone', 'terms_version', 'terms_accepted_at', 'marketing_opt_in_at'];

    /** The end of an address no mail can reach: .invalid is reserved and never resolves (RFC 2606). */
    private const string UNREACHABLE = '@account.invalid';

    /** @var list<string> */
    #[\Override]
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_secret_set_at',
        // personal data: shown on purpose by the screens allowed to, never in a serialised user
        'phone',
    ];

    /**
     * The language a notice to this person is written in when its sender names none: the one they
     * picked (the top bar's switcher, «Tài khoản của tôi»), else the website's default ('vi' with no
     * website), as their own admin opens (SetLocale). A mail is written by a worker, whose own language says nothing about its reader.
     * A notice about what the person just did themselves names the language on their screen instead.
     */
    public function preferredLocale(): ?string
    {
        $written = static fn (mixed $code): bool => is_string($code)
            && preg_match('/^[A-Za-z_-]{2,12}$/', $code) === 1 && is_file(lang_path($code.'.json'));

        $saved = $this->preferences['locale'] ?? null;
        if (is_string($saved) && $written($saved)) {
            return $saved;
        }
        $default = app(SiteLocale::class)->default();

        return $written($default) ? $default : null;
    }

    /** The verification link, in the language of the screen that asked for it. */
    #[\Override]
    public function sendEmailVerificationNotification(): void
    {
        $this->notify((new VerifyEmail)->locale(app()->getLocale()));
    }

    /**
     * @return BelongsToMany<Tenant, $this>
     */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_users');
    }

    /**
     * @return HasMany<SocialIdentity, $this>
     */
    public function socialIdentities(): HasMany
    {
        return $this->hasMany(SocialIdentity::class);
    }

    /**
     * @return HasMany<Passkey, $this>
     */
    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkey::class);
    }

    /**
     * The member's unused recovery codes: the one way to read the column. A stored set that no
     * longer decrypts (the app key changed without the old one kept) or is not a list reads as
     * empty: none of its codes can be checked, so none is ever accepted and a new set is due.
     *
     * @return list<string>
     */
    public function recoveryCodes(): array
    {
        try {
            return Cast::strings($this->two_factor_recovery_codes);
        } catch (DecryptException) {
            $this->reportUnreadable('two_factor_recovery_codes');

            return [];
        }
    }

    /**
     * The authenticator app's secret to check a code against: '' when the account has none, null
     * when it has one that no longer decrypts. Either way no code can be right.
     */
    public function authenticatorSecret(): ?string
    {
        try {
            return Cast::string($this->two_factor_secret);
        } catch (DecryptException) {
            $this->reportUnreadable('two_factor_secret');

            return null;
        }
    }

    /**
     * Whether an authenticator app is turned on and confirmed: what the console asks of platform staff, what a
     * website may ask of its members, and what an application they connected to a website works under.
     */
    public function hasAuthenticatorApp(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /**
     * When the authenticator app in use was put in place: turned on, or moved to another phone since.
     * An app from before that time was kept counts from when two-step sign-in was turned on.
     */
    public function authenticatorSetAt(): ?Carbon
    {
        return $this->two_factor_secret_set_at ?? $this->two_factor_confirmed_at;
    }

    /**
     * A keyed hash of who this account is and what it signs in with (its address and password hash):
     * lets a sign-in step begun earlier check, when it ends, that none of that changed meanwhile,
     * without carrying any of it.
     */
    public function signInFingerprint(): string
    {
        return hash_hmac(
            'sha256',
            implode("\n", ['sign-in-state', (string) $this->id, $this->email, $this->getAuthPassword()]),
            Cast::string(config('app.key')),
        );
    }

    /** Whether $fingerprint is this account's signInFingerprint() now; an empty one never is. */
    public function signsInAs(string $fingerprint): bool
    {
        return hash_equals($this->signInFingerprint(), $fingerprint);
    }

    /**
     * This account's row as stored now, locked until the caller's transaction ends, and only while it
     * still has the password this object was loaded with. A step behind a password check writes under
     * it: whatever replaced the password after the check (a reset, an email change taken back) either
     * comes first and is seen here, or waits for the step and then finds what it wrote.
     *
     * @throws PasswordReplaced the account has another password now, or is gone
     */
    public function lockUnderSamePassword(): self
    {
        return $this->underSamePassword($this->newQuery()->lockForUpdate());
    }

    /**
     * lockUnderSamePassword() for a step that writes nothing on this account: the lock is shared, so such
     * steps do not wait for one another, only for whoever changes the account.
     *
     * @throws PasswordReplaced the account has another password now, or is gone
     */
    public function shareUnderSamePassword(): self
    {
        return $this->underSamePassword($this->newQuery()->sharedLock());
    }

    /**
     * @param  Builder<static>  $locking  takes the lock it reads this account's row with
     *
     * @throws PasswordReplaced
     */
    private function underSamePassword(Builder $locking): self
    {
        $stored = $locking->whereKey($this->getKey())->first();

        return $stored instanceof self && hash_equals(Cast::string($this->getAuthPassword()), Cast::string($stored->getAuthPassword()))
            ? $stored
            : throw new PasswordReplaced;
    }

    /** A new address of its own for an account that may keep none it had: no mail can reach it. */
    public static function unreachableEmail(): string
    {
        return 'locked-'.Str::lower((string) Str::ulid()).self::UNREACHABLE;
    }

    /**
     * Where a notification to this account is mailed (asked by the framework when it sends): null,
     * so nothing is sent, while the account's address is one no mail can reach.
     */
    public function routeNotificationForMail(): ?string
    {
        return $this->hasNoAddress() ? null : $this->email;
    }

    /** Whether the account was left without an address of its own (unreachableEmail()). */
    public function hasNoAddress(): bool
    {
        return self::isUnreachable($this->email);
    }

    /** Whether $email is an address no mail can reach, as unreachableEmail() makes. */
    public static function isUnreachable(string $email): bool
    {
        return str_ends_with(Str::lower($email), self::UNREACHABLE);
    }

    /**
     * The accounts left without an address of their own.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeWithoutAddress(Builder $query): Builder
    {
        return $query->where('email', 'like', '%'.self::UNREACHABLE);
    }

    /**
     * Tells the operator, at most once an hour per column, that stored values no longer decrypt: the
     * members only see a wrong-code line, and a lost app key would otherwise go unnoticed.
     */
    private function reportUnreadable(string $column): void
    {
        if (Cache::add('users.unreadable:'.$column, true, now()->addHour())) {
            Log::warning('A stored '.$column.' could not be decrypted; its codes are refused. Check APP_KEY and APP_PREVIOUS_KEYS.');
        }
    }

    /**
     * Saving compares an encrypted column with what was loaded by decrypting both. A loaded value
     * that no longer decrypts differs from any new one, so writing a new value over it goes through.
     *
     * @param  string  $key
     */
    #[\Override]
    public function originalIsEquivalent($key): bool
    {
        try {
            return parent::originalIsEquivalent($key);
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * Users who hold any of $permissions on the current team (site): granted directly, or through
     * a role of that site or a role every site shares (site_id NULL). The same people as spatie's
     * permission() scope, asked by NAME through the same team-scoped relations: spatie's scope
     * first binds the id of every role on every site holding the permission — one parameter per
     * site, past PostgreSQL's 65,535 limit at scale — while this one binds a fixed handful. No team
     * set: nobody (fail closed). A name that does not exist: nobody, where spatie's scope throws.
     *
     * @param  Builder<self>  $query
     * @param  string|list<string>  $permissions
     */
    public function scopeHoldingPermission(Builder $query, string|array $permissions): void
    {
        if (getPermissionsTeamId() === null) {
            $query->whereRaw('false');

            return;
        }

        $guard = $this->getDefaultGuardName();
        $named = static fn (Builder $permission): Builder => $permission
            ->whereIn($permission->qualifyColumn('name'), (array) $permissions)
            ->where($permission->qualifyColumn('guard_name'), $guard);

        $query->where(static fn (Builder $holder): Builder => $holder
            ->whereHas('permissions', $named)
            ->orWhereHas('roles', static fn (Builder $role): Builder => $role->whereHas('permissions', $named)));
    }

    /**
     * The account an email-verification link names. A link carries the account's ulid, never the
     * raw id; a link signed before that carried the numeric id and still opens until it expires.
     * Anything else names no account (and never reaches the database as a bad bigint).
     */
    public static function fromVerifyLink(string $key): ?self
    {
        if (Str::isUlid($key)) {
            return static::query()->where('ulid', $key)->first();
        }

        return preg_match('/\A[1-9][0-9]{0,17}\z/', $key) === 1 ? static::query()->find((int) $key) : null;
    }

    /**
     * The User lives in a module namespace, so the factory can't be resolved by
     * Laravel's default convention — bind it explicitly.
     */
    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_secret_set_at' => 'datetime',
            'preferences' => 'array',
            'terms_accepted_at' => 'datetime',
            'marketing_opt_in_at' => 'datetime',
        ];
    }
}
