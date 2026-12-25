<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Notifications\Registry\PlatformNotificationKinds;
use App\Modules\Rbac\Support\PlatformAccess;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Sends notices to the platform's staff, the one way into the console's bell. Never notifies the people
 * left out ($except, by id: whoever did it, and whoever may not act on it although they hold the right),
 * nor anyone who could not read the kind (its own right is asked here
 * too, PlatformNotificationKinds).
 *
 * The rows are written inside the caller's transaction, one insert for every receiver: what is rolled back
 * takes its notices with it. The sending runs behind a savepoint of its own, so a notice that cannot be
 * written is reported and dropped while the caller's work goes on and is saved. (Catching the error alone
 * would not do: PostgreSQL refuses everything after a failed statement, and the final COMMIT then quietly
 * rolls the business action back.)
 *
 * $data holds the facts the sentence is built from when it is read, never the sentence: for a promotion
 * `promotion` (its public id), `name`, `actor` (a display name), `starts_at` (ISO 8601) and `note` (why it
 * was rejected); for a customer's request for more AI words or images `request` (its public id), `code` and
 * `customer` (a name).
 */
final readonly class PlatformNotify
{
    public function __construct(private PlatformAccess $access) {}

    /**
     * Every member of staff who holds $right (a platform permission or PlatformAccess::SUPER_ADMIN; a
     * right that does not exist has no holders). Returns how many were told.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int|null>  $except  people left out, by id (null, nobody known, is skipped)
     */
    public function holdersOf(string $right, string $kind, array $data, array $except = []): int
    {
        return $this->send(fn (): array => $this->access->holderIds($right), $kind, $data, $except);
    }

    /**
     * One member of staff, by id (whoever created the thing, say). Returns how many were told.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int|null>  $except  people left out, by id (null, nobody known, is skipped)
     */
    public function user(?int $userId, string $kind, array $data, array $except = []): int
    {
        return $userId === null ? 0 : $this->send(static fn (): array => [$userId], $kind, $data, $except);
    }

    /**
     * Whether person $userId was sent a notice of $kind whose fact $fact is $value, at $since or later: for a page
     * that says so. Read through the index of that person's own notices.
     */
    public function wasTold(int $userId, string $kind, string $fact, string $value, DateTimeInterface $since): bool
    {
        return PlatformNotification::query()->where('user_id', $userId)->where('kind', $kind)
            ->where('created_at', '>=', $since)->where("data->{$fact}", $value)->exists();
    }

    /**
     * @param  Closure(): list<int>  $receivers
     * @param  array<string, mixed>  $data
     * @param  list<int|null>  $except  people left out, by id (null, nobody known, is skipped)
     */
    private function send(Closure $receivers, string $kind, array $data, array $except): int
    {
        $level = null;
        try {
            DB::beginTransaction(); // inside the caller's transaction: a savepoint
            $level = DB::transactionLevel();
            $right = PlatformNotificationKinds::rightOf($kind)
                ?? throw new InvalidArgumentException("Unknown platform notice kind [{$kind}].");
            $ids = array_diff(array_intersect($receivers(), $this->access->holderIds($right)), array_filter($except, static fn (?int $id): bool => $id !== null));

            $facts = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $now = now();
            $rows = array_map(static fn (int $id): array => [
                'ulid' => (string) Str::ulid(), 'user_id' => $id, 'kind' => $kind, 'data' => $facts, 'created_at' => $now,
            ], array_values($ids));
            if ($rows !== []) {
                PlatformNotification::query()->insert($rows);
            }
            DB::commit();

            return count($rows);
        } catch (Throwable $e) {
            report($e);
            if ($level !== null && DB::transactionLevel() >= $level) { // a closed savepoint leaves only the caller's transaction, which stays
                try {
                    DB::rollBack();
                } catch (Throwable $undo) {
                    if ($level > 1) {
                        throw $undo; // the caller's transaction is lost with it, and the caller must know
                    }
                    report($undo);
                }
            }

            return 0;
        }
    }
}
