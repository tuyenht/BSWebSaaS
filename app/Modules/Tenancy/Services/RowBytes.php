<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Services;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\StoredBytes;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a module's running total of the bytes its content takes (Shared\Support\ContentBytes) in step
 * with the writes of its models, for the observers of Cms, Catalog and Forms. Each names the columns
 * it counts, table by table ("parts": table => [the column that names the owner, counted columns]).
 *
 *  - created(), updating(), deleting(): one row's change, new minus old, from the attributes the model
 *    holds (StoredBytes measures them as SQL does). A write that changes no counted column asks
 *    nothing and records nothing. A model read without one of the columns has it read by one statement
 *    before the write: a missing column is never taken for an empty one.
 *  - measure(): before owners are deleted for good, the bytes of each with everything the database
 *    deletes along (ON DELETE CASCADE, no model event), one statement for all of them, no content loaded.
 *  - total(): the recount of the current website, for counters:reconcile.
 *
 * Changes go through SiteCounterBatch: written when the outermost transaction commits, dropped with a
 * savepoint that rolls back. Only the current website's rows are counted; a write with no website
 * entered is left to the nightly recount, as are two saves of one row at the same time that both read
 * the old text.
 *
 * It holds the request's website and SiteCounterBatch (both scoped): take it from the current
 * container where it is used, never keep one in an object that outlives the request or that Laravel
 * builds from the booted application (an observer or listener under Octane).
 *
 * @phpstan-type Parts array<string, array{0: string, 1: array<string, string>}>
 */
final readonly class RowBytes
{
    /** Where measure() leaves an owner's bytes, on the model about to be deleted (never saved). */
    private const string MEASURED = 'stored_bytes';

    public function __construct(private SiteCounterBatch $batch, private CurrentSite $current) {}

    /**
     * A row was inserted. A jsonb column it was not given holds the column's default, `{}`.
     *
     * @param  array<string, string>  $columns
     */
    public function created(string $metric, Model $row, array $columns): void
    {
        $values = $row->getAttributes();
        $bytes = 0;
        foreach ($columns as $column => $kind) {
            $bytes += StoredBytes::of($kind, array_key_exists($column, $values) || $kind !== StoredBytes::JSONB ? $values[$column] ?? null : '{}');
        }
        $this->add($metric, $row, $bytes);
    }

    /**
     * A row is about to be updated: the difference its changed columns make.
     *
     * @param  array<string, string>  $columns
     */
    public function updating(string $metric, Model $row, array $columns): void
    {
        $changed = array_intersect_key($columns, $row->getDirty());
        if ($changed === [] || $this->siteOf($row) === null) {
            return;
        }
        $values = $row->getAttributes();
        $bytes = 0;
        foreach ($changed as $column => $kind) {
            $bytes += StoredBytes::of($kind, $values[$column] ?? null);
        }
        $this->add($metric, $row, $bytes - $this->stored($row, $changed));
    }

    /**
     * A row is about to be deleted for good, alone (measure() is for one that takes others along).
     *
     * @param  array<string, string>  $columns
     */
    public function deleting(string $metric, Model $row, array $columns): void
    {
        if ($this->siteOf($row) !== null) {
            $this->add($metric, $row, -$this->stored($row, $columns));
        }
    }

    /**
     * An owner is about to be deleted for good with all its rows: what measure() found, else measured now.
     *
     * @param  Parts  $parts
     */
    public function deletingOwner(string $metric, Model $owner, array $parts): void
    {
        if ($this->siteOf($owner) === null) {
            return;
        }
        if (! array_key_exists(self::MEASURED, $owner->getAttributes())) {
            $this->measure([$owner], $parts);
        }
        $this->add($metric, $owner, -Cast::int($owner->getAttributes()[self::MEASURED] ?? 0));
    }

    /**
     * Read what each of these owners takes, all in one statement, and leave it on the model for
     * deletingOwner(): called right before they are deleted for good, in the same transaction.
     *
     * @param  iterable<Model>  $owners
     * @param  Parts  $parts
     */
    public function measure(iterable $owners, array $parts): void
    {
        $byId = [];
        foreach ($owners as $owner) {
            if ($this->siteOf($owner) !== null) {
                $byId[Cast::int($owner->getKey())] = $owner;
            }
        }
        if ($byId === []) {
            return;
        }

        $ids = '{'.implode(',', array_keys($byId)).'}';
        $selects = [];
        $bindings = [];
        foreach ($parts as $table => [$key, $columns]) {
            $selects[] = "SELECT {$table}.{$key} AS owner, ".StoredBytes::sql($table, $columns)." AS n FROM {$table} WHERE {$table}.site_id = ? AND {$table}.{$key} = ANY (?::bigint[])";
            array_push($bindings, $this->current->id(), $ids);
        }
        $found = [];
        foreach (DB::select('SELECT owner, sum(n) AS n FROM ('.implode(' UNION ALL ', $selects).') AS r GROUP BY owner', $bindings) as $row) {
            $row = (array) $row;
            $found[Cast::int($row['owner'] ?? 0)] = Cast::int($row['n'] ?? 0);
        }
        foreach ($byId as $id => $owner) {
            $owner->setAttribute(self::MEASURED, $found[$id] ?? 0);
            $owner->syncOriginalAttribute(self::MEASURED);
        }
    }

    /**
     * Everything the current website stores in these tables, as one scalar SQL expression. Each table
     * is read once, through an index that leads with site_id.
     *
     * @param  Parts  $parts
     * @return array{0: string, 1: list<int|string>} the SQL and its bindings
     */
    public function total(array $parts): array
    {
        $sums = [];
        foreach ($parts as $table => [, $columns]) {
            $sums[] = '(SELECT coalesce(sum('.StoredBytes::sql($table, $columns)."), 0) FROM {$table} WHERE {$table}.site_id = ?)";
        }

        return [implode(' + ', $sums), array_fill(0, count($sums), $this->current->id())];
    }

    /** $row changed its module's total by $bytes; nothing for a row of another website. */
    public function add(string $metric, Model $row, int $bytes): void
    {
        $site = $this->siteOf($row);
        if ($site !== null) {
            $this->batch->add($site, [$metric => $bytes]);
        }
    }

    /**
     * What these columns of a stored row take now: from the values the model read, else (a model read
     * without some of them, or just created without them) from the row.
     *
     * @param  array<string, string>  $columns
     */
    private function stored(Model $row, array $columns): int
    {
        $values = $row->getRawOriginal();
        $bytes = 0;
        foreach (array_intersect_key($columns, $values) as $column => $kind) {
            $bytes += StoredBytes::of($kind, $values[$column]);
        }
        $unread = array_diff_key($columns, $values);
        if ($unread !== []) {
            $table = $row->getTable();
            $bytes += Cast::int(DB::scalar(
                'SELECT '.StoredBytes::sql($table, $unread)." FROM {$table} WHERE {$table}.site_id = ? AND {$table}.{$row->getKeyName()} = ?",
                [$this->current->id(), Cast::int($row->getRawOriginal($row->getKeyName()) ?? $row->getKey())],
            ));
        }

        return $bytes;
    }

    /**
     * The current website when $row is one of its rows, else null. A model read without its site_id is
     * the current website's: the scope and RLS let no other through.
     */
    private function siteOf(Model $row): ?int
    {
        if (! $this->current->hasId()) {
            return null;
        }
        $site = $this->current->id();
        $values = $row->getAttributes();

        return ! array_key_exists('site_id', $values) || Cast::int($values['site_id']) === $site ? $site : null;
    }
}
