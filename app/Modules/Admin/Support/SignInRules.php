<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Two numbers of the whole platform (every website and the console): how long a newly set password is at
 * least (Password::defaults() and the sign-up form), and how many tries one email gets from one address
 * before it waits (SignInCeilings). A password already in use is never checked against the length.
 *
 * platform_settings group `security`, key `sign_in_rules`: {"password_min": int, "tries": int}. A number that
 * is missing, not a whole number or out of its range reads as its default, and so do both when the row
 * cannot be read: nobody is kept from signing in by this setting. Read from the row where it is used; the
 * public sign-up form and the length the account page names, which keep to their query budgets, take it from
 * a shared copy that every change drops (sharedPasswordMin()). Only the platform's super admin changes them.
 */
final readonly class SignInRules
{
    public const string GROUP = LoginTurnstile::GROUP;

    public const string KEY = 'sign_in_rules';

    public const string PASSWORD_MIN = 'password_min';

    public const string TRIES = 'tries';

    /** @var array<string, array{min: int, max: int, default: int}> */
    public const array RANGES = [
        self::PASSWORD_MIN => ['min' => 10, 'max' => 64, 'default' => 10],
        self::TRIES => ['min' => 3, 'max' => 10, 'default' => 5],
    ];

    /** The length in force, as the sign-up form or the account page last found it. */
    private const string SHARED_CACHE = 'security:password-min';

    /**
     * Seconds an old copy may go on when a change could not drop it, or when a page that had read the row
     * before the change stored its number after it.
     */
    private const int SHARED_SECONDS = 60;

    public function __construct(private PlatformSettings $platform) {}

    public function passwordMin(): int
    {
        return self::inForce($this->stored(), self::PASSWORD_MIN);
    }

    /**
     * passwordMin() without reading a table, for a form anyone may open and send and for a number a page only
     * shows; never what decides on the account page, where passwordMin() is asked again. A copy that holds no number
     * the length may be is read anew, and the default a failed read leaves is never kept as the copy. A store
     * that fails is reported and does without the copy.
     */
    public function sharedPasswordMin(): int
    {
        // Valkey gives a stored number back as text
        $copy = filter_var(rescue(static fn (): mixed => Cache::get(self::SHARED_CACHE)), FILTER_VALIDATE_INT);
        if (is_int($copy) && self::allows(self::PASSWORD_MIN, $copy)) {
            return $copy;
        }

        try {
            $min = self::inForce($this->read(), self::PASSWORD_MIN);
        } catch (Throwable $e) {
            report($e);

            return self::RANGES[self::PASSWORD_MIN]['default'];
        }
        rescue(static fn (): bool => Cache::put(self::SHARED_CACHE, $min, self::SHARED_SECONDS));

        return $min;
    }

    public function tries(): int
    {
        return self::inForce($this->stored(), self::TRIES);
    }

    /** @return array{password_min: int, tries: int} */
    public function both(): array
    {
        $stored = $this->stored();

        return [
            'password_min' => self::inForce($stored, self::PASSWORD_MIN),
            'tries' => self::inForce($stored, self::TRIES),
        ];
    }

    /**
     * Changes the numbers named in $wanted, on the stored row under its lock; the other one stays as stored.
     * Numbers equal to those in force write and record nothing. Answers whether anything changed.
     *
     * @param  array{password_min?: int, tries?: int}  $wanted
     *
     * @throws AuthorizationException for anyone but a super admin of the platform
     */
    public function change(User $actor, array $wanted): bool
    {
        if (! app(PlatformAccess::class)->isSuperAdmin($actor)) {
            throw new AuthorizationException;
        }
        foreach ($wanted as $key => $number) {
            if (! self::allows($key, $number)) {
                throw new InvalidArgumentException('Not a number this sign-in rule may have.');
            }
        }

        $moved = [];
        $written = $this->platform->change(self::GROUP, self::KEY, static function (?array $stored) use ($wanted, &$moved): ?array {
            $value = $stored ?? [];
            foreach ($wanted as $key => $number) {
                $was = self::inForce($stored, $key);
                if ($was !== $number) {
                    $value[$key] = $number;
                    $moved[$key] = ['from' => $was, 'to' => $number];
                }
            }

            return $moved === [] ? null : $value;
        });
        if ($written === null) {
            return false;
        }
        // the change is stored by now: a store that fails here (reported) leaves the copy to its minute
        DB::afterCommit(static fn (): mixed => rescue(static fn (): bool => Cache::forget(self::SHARED_CACHE)));

        Audit::record('platform.security.sign_in_rules', [
            'actor_id' => $actor->getAuthIdentifier(),
            'actor_label' => $actor->email,
            'meta' => $moved,
        ]);

        return true;
    }

    /** @return array<string, mixed>|null the stored row; null when there is none or it cannot be read (reported) */
    private function stored(): ?array
    {
        return rescue(fn (): ?array => $this->read());
    }

    /**
     * Read in a savepoint: a failed read leaves the request's transaction usable for the sign-in itself.
     *
     * @return array<string, mixed>|null
     */
    private function read(): ?array
    {
        return DB::transaction(fn (): ?array => $this->platform->get(self::GROUP, self::KEY));
    }

    private static function allows(string $key, int $number): bool
    {
        return $number >= self::RANGES[$key]['min'] && $number <= self::RANGES[$key]['max'];
    }

    /** @param  array<string, mixed>|null  $stored */
    private static function inForce(?array $stored, string $key): int
    {
        $number = $stored[$key] ?? null;

        return is_int($number) && self::allows($key, $number) ? $number : self::RANGES[$key]['default'];
    }
}
