<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

/**
 * Where «Xem thêm» goes on in a content group: the sort key of the last row shown (its weight, its
 * last edit in microseconds, its ulid), so the next page starts right after it whatever was added or
 * edited meanwhile (a keyset, never an OFFSET). The weight is 0 when the rows were walked newest first.
 * Opaque to the page; it names no numeric id. A cursor whose ulid is not an item of the current site
 * (forged, or of another site) continues nothing.
 */
final readonly class SearchCursor
{
    public function __construct(
        public int $weight,
        public int $us,
        public string $ulid,
    ) {}

    public static function parse(?string $raw): ?self
    {
        if ($raw === null || preg_match('/^([0-9])\.([0-9]{1,18})\.([0-9A-Za-z]{26})$/', $raw, $m) !== 1) {
            return null;
        }

        return new self((int) $m[1], (int) $m[2], $m[3]);
    }

    public function encode(): string
    {
        return $this->weight.'.'.$this->us.'.'.$this->ulid;
    }

    /**
     * SQL: the rows of $alias (columns weight, us, id) that sort after this cursor (weight first, then the
     * newest edit, then the id, both downwards; without the weight when $walk), and only while the
     * cursor's ulid is an item of $table on $site.
     *
     * @param  literal-string  $alias
     * @param  'entries'|'products'  $table
     * @return array{0: string, 1: list<int|string>}
     */
    public function after(string $alias, string $table, int $site, bool $walk): array
    {
        $id = "(select z.id from {$table} z where z.site_id = ? and z.ulid = ?)";
        $later = "({$alias}.us < ? or ({$alias}.us = ? and {$alias}.id < {$id}))";
        $bindings = [$this->us, $this->us, $site, $this->ulid];
        if (! $walk) {
            $later = "({$alias}.weight > ? or ({$alias}.weight = ? and {$later}))";
            $bindings = [$this->weight, $this->weight, ...$bindings];
        }

        return ["{$later} and exists (select 1 from {$table} y where y.site_id = ? and y.ulid = ?)", [...$bindings, $site, $this->ulid]];
    }

    /**
     * SQL: the items of $alias (columns updated_at, id) edited before the cursor's row: where a walk of the
     * newest items goes on (the walk's own index order).
     *
     * @param  literal-string  $alias
     * @param  'entries'|'products'  $table
     * @return array{0: string, 1: list<int|string>}
     */
    public function walkedPast(string $alias, string $table, int $site): array
    {
        $at = "(timestamptz 'epoch' + ?::float8 * interval '1 microsecond')";

        return [
            "({$alias}.updated_at < {$at} or ({$alias}.updated_at = {$at} and {$alias}.id < (select z.id from {$table} z where z.site_id = ? and z.ulid = ?)))",
            [$this->us, $this->us, $site, $this->ulid],
        ];
    }
}
