<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a stored object from being deleted while a row that will name it is being written.
 *
 * Whoever stores an object (or finds one already stored) for a row it is about to write claims the
 * object's key first; the claim lasts until that transaction ends. No query can see such a row before
 * its commit, so a look at the rows is not enough: whoever deletes an object takes its key first, and
 * leaves the object alone when somebody holds a claim on it. With the key taken, a look at the rows is
 * final, as a new writer waits until the deleter's transaction has ended and then stores its own copy.
 *
 * Both are PostgreSQL advisory locks of the transaction (safe behind PgBouncer), shared for a claim
 * and exclusive for a delete, over BUCKETS locks per website, so a transaction that claims thousands
 * of keys holds a bounded number of them. Two keys that share a bucket only make a delete wait for
 * its next try. A delete never waits for a lock, so the two can not end in a deadlock.
 */
final class ObjectClaims
{
    private const int BUCKETS = 256;

    /** Claims $key for the row the open transaction of the current website is about to write. */
    public static function claim(string $key): void
    {
        DB::select('select pg_advisory_xact_lock_shared(hashtext(?), hashtext(?) & '.(self::BUCKETS - 1).')', [self::space(), $key]);
    }

    /**
     * Takes the keys to delete, in the open transaction of the current website; those somebody holds a
     * claim on are left out.
     *
     * @param  list<string>  $keys
     * @return array<string, true>
     */
    public static function take(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $values = implode(', ', array_fill(0, count($keys), '(?::text)'));
        $rows = DB::select(
            'select k.key, pg_try_advisory_xact_lock(hashtext(?), hashtext(k.key) & '.(self::BUCKETS - 1).") as taken from (values {$values}) as k(key)",
            [self::space(), ...$keys],
        );

        $taken = [];
        foreach ($rows as $row) {
            if (is_object($row) && property_exists($row, 'key') && property_exists($row, 'taken') && $row->taken === true) {
                $taken[Cast::string($row->key)] = true;
            }
        }

        return $taken;
    }

    private static function space(): string
    {
        return 'media-object:'.app(CurrentSite::class)->id();
    }
}
