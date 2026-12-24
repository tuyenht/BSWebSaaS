<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Import\Models\ImportItem;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The import_items rows of the current website: one per old page, post or address and language, whatever
 * the number of imports. claim() takes the row (made when it is the first time) and holds it to the end
 * of the transaction, so two imports of the same item come one after the other and the second finds
 * what the first did; settle() writes what came of it. Both work on many rows in the same number of
 * statements. Holds no state.
 */
final readonly class ImportLedger
{
    public function __construct(private CurrentSite $site) {}

    /**
     * Take the row of each address: insert the ones that are new (status `failed` until settle(), which
     * the same transaction always calls), then lock and read them all. Locked in one order, so two
     * imports of the same addresses never wait for each other.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{locale: string, address: SourceAddress, publishedAt?: DateTimeInterface|null}>  $wanted  by any key
     * @return array<TKey, ImportItem> by the same keys
     */
    public function claim(string $kind, ?int $runId, array $wanted): array
    {
        uasort($wanted, static fn (array $a, array $b): int => [$a['locale'], $a['address']->key] <=> [$b['locale'], $b['address']->key]);
        $rows = [];
        foreach ($wanted as $item) {
            $rows[] = [
                'ulid' => (string) Str::ulid(),
                'site_id' => $this->site->id(),
                'item_kind' => $kind,
                'locale' => $item['locale'],
                'source_key' => self::bytes($item['address']->key),
                'source_url' => $item['address']->url,
                'source_published_at' => self::moment($item['publishedAt'] ?? null),
                'first_run_id' => $runId,
                'last_run_id' => $runId,
                'status' => 'failed',
            ];
        }
        DB::table('import_items')->insertOrIgnore($rows);

        $held = [];
        $locales = array_values(array_unique(array_column($wanted, 'locale')));
        $keys = array_map(static fn (array $item): string => self::bytes($item['address']->key), array_values($wanted));
        $found = ImportItem::query()->where('item_kind', $kind)->whereIn('locale', $locales)->whereIn('source_key', $keys)
            ->orderBy('locale')->orderBy('source_key')->lockForUpdate()
            ->select(['id', 'ulid', 'locale', 'source_url', 'entry_id', 'media_id', 'last_run_id', 'status'])
            ->selectRaw("encode(source_key, 'hex') as key_hex, encode(source_text_hash, 'hex') as text_hex")
            ->get();
        foreach ($found as $row) {
            $held[$row->locale.' '.Cast::string($row->getAttribute('key_hex'))] = $row;
        }

        return array_map(static fn (array $item): ImportItem => $held[$item['locale'].' '.$item['address']->key]
            ?? throw new RuntimeException('An imported item could not be claimed.'), $wanted);
    }

    /** The imported page at this address, in this language; null when none was brought in. */
    public function importedPage(string $locale, SourceAddress $address): ?ImportItem
    {
        return ImportItem::query()->where('item_kind', 'page')->where('locale', $locale)->where('source_key', self::bytes($address->key))
            ->where('status', 'created')->first(['id', 'entry_id']);
    }

    /**
     * The page or post imported from this address in any of $locales, one that is still here first; null
     * when none was brought in. The languages are named so that the unique index finds the row.
     *
     * @param  list<string>  $locales
     */
    public function importedItem(string $kind, array $locales, SourceAddress $address): ?ImportItem
    {
        return ImportItem::query()->where('item_kind', $kind)->whereIn('locale', $locales)->where('source_key', self::bytes($address->key))
            ->where('status', 'created')->orderByRaw('entry_id is null')->orderBy('locale')->first(['id', 'entry_id']);
    }

    /**
     * The rows of the pictures brought in from any of these addresses, by key, whatever became of their
     * files since; held to the end of the transaction, in claim()'s order.
     *
     * @param  list<string>  $keys  SourceAddress keys
     * @return array<string, ImportItem>
     */
    public function importedPictures(array $keys): array
    {
        $rows = $this->pictures($keys)->where('status', 'created')->orderBy('source_key')->lockForUpdate()
            ->select(['id', 'ulid', 'media_id', 'status'])->selectRaw("encode(source_key, 'hex') as key_hex")
            ->get();
        $found = [];
        foreach ($rows as $row) {
            $found[Cast::string($row->getAttribute('key_hex'))] = $row;
        }

        return $found;
    }

    /**
     * The addresses among these that the last import of them could not bring a picture in from, each with
     * its place, from 1: the one tried longest ago first. Among them a picture brought in once and deleted
     * for good since, when it failed after that. Nothing is held.
     *
     * @param  list<string>  $keys  SourceAddress keys
     * @return array<string, int>
     */
    public function failedPictures(array $keys): array
    {
        $places = [];
        $failed = $this->pictures($keys)->where(static fn (Builder $row): Builder => $row->where('status', 'failed')
            ->orWhere(static fn (Builder $gone): Builder => $gone->where('status', 'created')->whereNull('media_id')->whereNotNull('problem')));
        foreach ($failed->orderBy('updated_at')->orderBy('id')->selectRaw("encode(source_key, 'hex') as key_hex")->toBase()->get() as $row) {
            $places[Cast::string($row->key_hex)] = count($places) + 1;
        }

        return $places;
    }

    /**
     * The picture these addresses stand for came in from another one: a failure written down at them is no
     * longer true, so their rows become `skipped`, without a reason. The next import may try them again. A
     * row another call holds is left to that call: this one holds a row itself, and two would wait for each other.
     *
     * @param  list<string>  $keys  SourceAddress keys
     */
    public function passOver(int $runId, array $keys): void
    {
        if ($keys !== []) {
            $free = $this->pictures($keys)->where('status', 'failed')->select('id')->lock('for update skip locked');
            ImportItem::query()->whereIn('id', $free)->update(['status' => 'skipped', 'problem' => null, 'last_run_id' => $runId]);
        }
    }

    /**
     * @param  list<string>  $keys
     * @return Builder<ImportItem>
     */
    private function pictures(array $keys): Builder
    {
        return ImportItem::query()->where('item_kind', 'media')->where('locale', '')->whereIn('source_key', array_map(self::bytes(...), $keys));
    }

    /** Whether the old text is still the one that was imported. */
    public static function sameText(ImportItem $row, string $hash): bool
    {
        return hash_equals(Cast::string($row->getAttribute('text_hex')), $hash);
    }

    /**
     * Write what came of claimed rows, in one statement. A row whose item was imported before stays
     * `created`, with the reason this import left it alone; a picture has a reason beside `created` only when
     * its file is gone and could not be brought in again. `entryId`, `mediaId` and `hash` are given only
     * for an item written now; what a row already holds is kept otherwise.
     *
     * @param  list<array{id: int, status: 'created'|'skipped'|'failed', problem: string|null, entryId?: int, mediaId?: int, hash?: string, address?: SourceAddress, publishedAt?: DateTimeInterface|null}>  $rows
     */
    public function settle(?int $runId, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $json = json_encode(array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'status' => $row['status'],
            'problem' => $row['problem'],
            'entry_id' => $row['entryId'] ?? null,
            'media_id' => $row['mediaId'] ?? null,
            'hash' => $row['hash'] ?? null,
            'url' => ($row['address'] ?? null)?->url,
            'published_at' => self::moment($row['publishedAt'] ?? null),
        ], $rows), JSON_THROW_ON_ERROR);
        $site = $this->site->id();
        $settled = DB::affectingStatement(<<<'SQL'
            update import_items i set
                status = n.status, problem = n.problem, last_run_id = ?, updated_at = now(),
                entry_id = coalesce(n.entry_id, i.entry_id),
                media_id = coalesce(n.media_id, i.media_id),
                source_text_hash = coalesce(decode(n.hash, 'hex'), i.source_text_hash),
                source_url = coalesce(n.url, i.source_url),
                source_published_at = coalesce(n.published_at, i.source_published_at)
            from json_to_recordset(?::json) as n(id bigint, status text, problem text, entry_id bigint, media_id bigint, hash text, url text, published_at timestamptz)
            where i.id = n.id and i.site_id = ?
            SQL, [$runId, $json, $site]);
        if ($settled !== count($rows)) {
            throw new RuntimeException('What came of an imported item could not be written.');
        }
    }

    /**
     * The old website's date as the column takes it, in UTC. One outside the years 1 to 9999 (WordPress
     * writes 0000-00-00 for a text never published) says nothing, so none is kept.
     */
    private static function moment(?DateTimeInterface $at): ?string
    {
        if ($at === null) {
            return null;
        }
        $utc = DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'));
        $year = (int) $utc->format('Y');

        return $year >= 1 && $year <= 9999 ? $utc->format('Y-m-d H:i:sP') : null;
    }

    /** A key as PostgreSQL reads a bytea value: `\x` and the hex digits. */
    public static function bytes(string $hex): string
    {
        return '\x'.$hex;
    }
}
