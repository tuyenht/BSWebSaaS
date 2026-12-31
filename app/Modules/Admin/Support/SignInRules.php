<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Three numbers of the whole platform (every website and the console): how long a newly set password is at
 * least (Password::defaults() and the sign-up form), how many tries one email gets from one address
 * before it waits (SignInCeilings), and after how many minutes without use a signed-in session is over
 * (SessionIdle). A password already in use is never checked against the length.
 *
 * platform_settings group `security`, key `sign_in_rules`: {"password_min": int, "tries": int, "idle_minutes": int}.
 * A number that is missing, not a whole number or out of its range reads as its default, and so do all when
 * the row cannot be read: nobody is kept from signing in, or signed out, by a fault here. Read from the row
 * where it is used; only what keeps to a query budget takes its number from a shared copy that every change
 * drops: the public sign-up form and the length the account page names (sharedPasswordMin()), and the admin's
 * pages (idleMinutes()). Only the platform's super admin changes them.
 */
final readonly class SignInRules
{
    public const string GROUP = LoginTurnstile::GROUP;

    public const string KEY = 'sign_in_rules';

    public const string PASSWORD_MIN = 'password_min';

    public const string TRIES = 'tries';

    public const string IDLE_MINUTES = 'idle_minutes';

    /** @var array<string, array{min: int, max: int, default: int}> */
    public const array RANGES = [
        self::PASSWORD_MIN => ['min' => 10, 'max' => 64, 'default' => 10],
        self::TRIES => ['min' => 3, 'max' => 10, 'default' => 5],
        self::IDLE_MINUTES => ['min' => 15, 'max' => 120, 'default' => 120],
    ];

    /** Where the number in force is kept as a page last found it. */
    private const array SHARED_CACHE = [self::PASSWORD_MIN => 'security:password-min', self::IDLE_MINUTES => 'security:idle-minutes'];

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
        return $this->shared(self::PASSWORD_MIN, rescue(static fn (): mixed => Cache::get(self::SHARED_CACHE[self::PASSWORD_MIN])));
    }

    /**
     * The minutes a session may go unused, never more than the session store keeps one. Asked by every page of
     * the admin, so from the shared copy as sharedPasswordMin(), except that a store that fails (reported)
     * leaves the default: a fault there never becomes a read of the table on each page.
     */
    public function idleMinutes(): int
    {
        $key = self::IDLE_MINUTES;
        $minutes = rescue(fn (): int => $this->shared($key, Cache::get(self::SHARED_CACHE[$key])), self::RANGES[$key]['default']);

        return min($minutes, Cast::int(config('session.lifetime')));
    }

    /** $copy when it holds a number the rule may be; else the number of the row, kept as the new copy. */
    private function shared(string $key, mixed $copy): int
    {
        // Valkey gives a stored number back as text
        $copy = filter_var($copy, FILTER_VALIDATE_INT);
        if (is_int($copy) && self::allows($key, $copy)) {
            return $copy;
        }

        try {
            $number = self::inForce($this->read(), $key);
        } catch (Throwable $e) {
            report($e);

            return self::RANGES[$key]['default'];
        }
        rescue(static fn (): bool => Cache::put(self::SHARED_CACHE[$key], $number, self::SHARED_SECONDS));

        return $number;
    }

    public function tries(): int
    {
        return self::inForce($this->stored(), self::TRIES);
    }

    /** @return array{password_min: int, tries: int, idle_minutes: int} as set */
    public function all(): array
    {
        $stored = $this->stored();

        return [
            'password_min' => self::inForce($stored, self::PASSWORD_MIN),
            'tries' => self::inForce($stored, self::TRIES),
            'idle_minutes' => self::inForce($stored, self::IDLE_MINUTES),
        ];
    }

    /**
     * Changes the numbers named in $wanted, on the stored row under its lock; the others stay as stored.
     * Numbers equal to those in force write and record nothing. Answers whether anything changed.
     *
     * @param  array{password_min?: int, tries?: int, idle_minutes?: int}  $wanted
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
        // the change is stored by now: a store that fails here (reported) leaves the copies to their minute
        DB::afterCommit(static fn (): mixed => rescue(static fn (): bool => Cache::deleteMultiple(array_values(self::SHARED_CACHE))));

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
