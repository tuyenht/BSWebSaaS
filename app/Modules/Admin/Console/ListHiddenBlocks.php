<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\BlockUsageIndex;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Rendering\LayoutSlots;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only: every place that keeps a block hidden from visitors (HiddenBlocks), website by website: the
 * pages and posts (each language, those in the Trash too), their pending changes, the shared blocks, the
 * website's and the categories' own blocks around lists, posts and products, and the menu items whose
 * large panel shows such a shared block. The saved versions holding one are counted, not listed: nobody
 * sees one until it is put back.
 *
 * For a rollback to a release that does not know the key: that release shows every one of these blocks to
 * visitors, and its next save of the place drops the key for good. So it is run before the rollback, by
 * the release still in service. Codes, slugs and counts only: a page's own text stays off the log.
 *
 * Each table is walked by id, one chunk per transaction in the website's tenant context (RLS and the site
 * scope). The database finds the rows, HiddenBlocks decides. Every place is counted; at most --limit are
 * printed. Here in Admin because it reads a site setting (Tenancy's model, which Cms may not use). Finding
 * nothing is a success; a website that cannot be read makes the list incomplete and the command fail.
 *
 * @phpstan-type Place array{kind: string, code: string, locale: string, state: string, hidden: int, shared?: string}
 */
final class ListHiddenBlocks extends Command
{
    private const int CHUNK = 200;

    /** A hidden block at any depth (jsonpath, sent as a binding); hiddenIn() then counts the real ones. */
    private const string ANY_HIDDEN = '$.** ? (@.disabled == true)';

    /** The kinds of place, in the order they are listed. */
    private const array KINDS = ['page', 'post', 'pending change', 'shared block', 'website slot', 'category slot', 'menu panel'];

    #[\Override]
    protected $signature = 'cms:hidden-blocks {--limit=200 : Places printed at most; all of them are counted}';

    #[\Override]
    protected $description = 'List the places that keep a block hidden from visitors, to read before a rollback to a release that would show them (reads only)';

    public function handle(Tenancy $tenancy): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($limit === false) {
            $this->error('--limit must be a whole number, 0 or more.');

            return self::INVALID;
        }

        /** @var array<string, int> $count */
        $count = array_fill_keys(self::KINDS, 0);
        /** @var int $places */
        $places = 0;
        $sites = $holding = $versions = 0;
        /** @var list<string> $unread */
        $unread = [];

        foreach ($tenancy->siteIds() as $siteId) {
            $sites++;
            $before = $places;
            /** @var array<string, int> $shared the shared blocks holding a hidden one: ulid → how many */
            $shared = [];
            $found = function (array $place) use ($siteId, $limit, &$count, &$places, &$shared): void {
                /** @var Place $place */
                $count[$place['kind']]++;
                if (isset($place['shared'])) {
                    $shared[$place['shared']] = max($shared[$place['shared']] ?? 0, $place['hidden']);
                }
                if ($places++ < $limit) {
                    $this->line("Site {$siteId} · {$place['kind']} · {$place['code']} · {$place['locale']} · {$place['state']} · {$place['hidden']} hidden");
                }
            };
            try {
                $this->walk($tenancy, $siteId, $this->bodies(...), $found);
                $this->walk($tenancy, $siteId, $this->changes(...), $found);
                $this->walk($tenancy, $siteId, $this->sharedBlocks(...), $found);
                $this->walk($tenancy, $siteId, $this->websiteSlots(...), $found);
                $this->walk($tenancy, $siteId, $this->categorySlots(...), $found);
                if ($shared !== []) {
                    $this->walk($tenancy, $siteId, fn (int $after): array => $this->panels($after, $shared), $found);
                }
                $versions += $tenancy->enter($siteId, fn (): int => $this->versions($siteId));
            } catch (Throwable $e) {
                // the details go to the log, never to the output (a database error quotes SQL and its values)
                rescue(static fn () => report($e), report: false);
                $unread[] = "Site {$siteId}: could not be read to the end (".$e::class.').';
            }
            $holding += $places > $before ? 1 : 0;
        }

        if ($places > $limit) {
            $this->line('… and '.($places - $limit).' more place(s), counted below (--limit to print them).');
        }
        $parts = implode(', ', array_map(static fn (string $kind, int $n): string => "{$n} {$kind}(s)", array_keys($count), $count));
        $this->info(($unread === [] ? '' : 'INCOMPLETE: ')."Hidden blocks in {$places} place(s) on {$holding} of {$sites} site(s): {$parts}; {$versions} saved version(s) hold one too. Nothing was changed.");
        foreach ($unread as $line) {
            $this->error($line);
        }

        return $unread === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Read one kind of place to its end, a chunk per transaction of the site, handing each place over.
     *
     * @param  Closure(int): array{0: int, 1: int, 2: list<Place>}  $read  after which id → [last id read, rows read, places]
     * @param  Closure(Place): void  $found
     */
    private function walk(Tenancy $tenancy, int $siteId, Closure $read, Closure $found): void
    {
        $after = 0;
        do {
            [$after, $rows, $places] = $tenancy->enter($siteId, fn (): array => $read($after));
            foreach ($places as $place) {
                $found($place);
            }
        } while ($rows === self::CHUNK);
    }

    /** @return array{0: int, 1: int, 2: list<Place>} the pages and posts, one place per language */
    private function bodies(int $after): array
    {
        $rows = EntryTranslation::query()->where('id', '>', $after)->whereRaw('jsonb_path_exists(body, ?::jsonpath)', [self::ANY_HIDDEN])
            ->orderBy('id')->limit(self::CHUNK)->get(['id', 'site_id', 'entry_id', 'locale', 'slug', 'status', 'body']);
        $entries = $this->entries($rows->pluck('entry_id')->all());
        $places = [];
        foreach ($rows as $row) {
            $hidden = self::hiddenIn($row->body);
            $entry = $entries->get($row->entry_id);
            if ($hidden > 0 && $entry instanceof Entry) {
                $live = $entry->status === EntryStatus::Published->value && $row->status === EntryStatus::Published->value;
                $places[] = [
                    'kind' => $entry->type === 'page' ? 'page' : 'post', 'code' => "{$row->slug} ({$entry->ulid})", 'locale' => $row->locale,
                    'state' => $entry->trashed() ? 'in the Trash' : ($live ? 'live' : 'not live'), 'hidden' => $hidden,
                ];
            }
        }

        return [Cast::int($rows->last()?->getKey(), $after), $rows->count(), $places];
    }

    /** @return array{0: int, 1: int, 2: list<Place>} the pending changes, one place per language */
    private function changes(int $after): array
    {
        $rows = EntryDraft::query()->where('id', '>', $after)->whereRaw('jsonb_path_exists(content, ?::jsonpath)', [self::ANY_HIDDEN])
            ->orderBy('id')->limit(self::CHUNK)->get(['id', 'site_id', 'entry_id', 'content']);
        $entries = $this->entries($rows->pluck('entry_id')->all());
        $places = [];
        foreach ($rows as $row) {
            $entry = $entries->get($row->entry_id);
            foreach (Cast::arr($row->content['locales'] ?? null) as $locale => $fields) {
                $fields = Cast::arr($fields);
                $hidden = self::hiddenIn($fields['body'] ?? null);
                if ($hidden > 0 && $entry instanceof Entry) {
                    $slug = Cast::string($fields['slug'] ?? '');
                    $places[] = [
                        'kind' => 'pending change', 'code' => ($slug === '' ? '-' : $slug)." ({$entry->ulid})", 'locale' => (string) $locale,
                        'state' => $entry->trashed() ? 'in the Trash' : 'waiting', 'hidden' => $hidden,
                    ];
                }
            }
        }

        return [Cast::int($rows->last()?->getKey(), $after), $rows->count(), $places];
    }

    /** @return array{0: int, 1: int, 2: list<Place>} the shared blocks, one place per language */
    private function sharedBlocks(int $after): array
    {
        $rows = ContentBlockTranslation::query()->where('id', '>', $after)->whereRaw('jsonb_path_exists(body, ?::jsonpath)', [self::ANY_HIDDEN])
            ->with('block:id,site_id,ulid,key,status')
            ->orderBy('id')->limit(self::CHUNK)->get(['id', 'site_id', 'content_block_id', 'locale', 'body']);
        $places = [];
        foreach ($rows as $row) {
            $hidden = self::hiddenIn($row->body);
            $block = $row->block;
            if ($hidden > 0 && $block !== null) {
                $places[] = ['kind' => 'shared block', 'code' => "{$block->key} ({$block->ulid})", 'locale' => $row->locale, 'state' => $block->status, 'hidden' => $hidden, 'shared' => strtoupper($block->ulid)];
            }
        }

        return [Cast::int($rows->last()?->getKey(), $after), $rows->count(), $places];
    }

    /** @return array{0: int, 1: int, 2: list<Place>} the website's default blocks around lists, posts and products */
    private function websiteSlots(int $after): array
    {
        $rows = SiteSetting::query()->where('id', '>', $after)->where('group_name', LayoutSlots::SETTING_GROUP)->where('key', LayoutSlots::SETTING_KEY)
            ->orderBy('id')->limit(self::CHUNK)->get(['id', 'site_id', 'value']);
        $places = [];
        foreach ($rows as $row) {
            foreach (self::slotLists($row->value) as $list) {
                $places[] = ['kind' => 'website slot', 'code' => $list['slot'], 'locale' => $list['locale'], 'state' => 'live', 'hidden' => $list['hidden']];
            }
        }

        return [Cast::int($rows->last()?->getKey(), $after), $rows->count(), $places];
    }

    /** @return array{0: int, 1: int, 2: list<Place>} the categories' own blocks, one place per slot and language */
    private function categorySlots(int $after): array
    {
        $rows = Taxonomy::query()->where('id', '>', $after)->whereRaw('jsonb_path_exists(meta, ?::jsonpath)', [self::ANY_HIDDEN])
            ->with('translations:id,site_id,taxonomy_id,locale,slug')
            ->orderBy('id')->limit(self::CHUNK)->get(['id', 'site_id', 'ulid', 'meta']);
        $places = [];
        foreach ($rows as $row) {
            foreach (self::slotLists($row->meta[LayoutSlots::META_KEY] ?? null) as $list) {
                $slug = $row->translationFor($list['locale'])->slug ?? '-';
                $places[] = ['kind' => 'category slot', 'code' => "{$slug} ({$row->ulid}) {$list['slot']}", 'locale' => $list['locale'], 'state' => 'live', 'hidden' => $list['hidden']];
            }
        }

        return [Cast::int($rows->last()?->getKey(), $after), $rows->count(), $places];
    }

    /**
     * The menu items whose large panel shows one of the shared blocks holding a hidden one.
     *
     * @param  array<string, int>  $shared  ulid → hidden blocks (the most of its languages)
     * @return array{0: int, 1: int, 2: list<Place>}
     */
    private function panels(int $after, array $shared): array
    {
        $rows = MenuItem::query()->where('id', '>', $after)
            ->whereRaw("upper(meta->'mega'->>'block') = any(?::text[])", ['{'.implode(',', array_keys($shared)).'}'])
            ->orderBy('id')->limit(self::CHUNK)->get(['id', 'site_id', 'ulid', 'meta']);
        $places = [];
        foreach ($rows as $row) {
            $ulid = BlockUsageIndex::panelBlock($row->meta);
            if ($ulid !== null && isset($shared[$ulid])) {
                $places[] = ['kind' => 'menu panel', 'code' => $row->ulid ?? '-', 'locale' => 'every language', 'state' => "shows shared block {$ulid}", 'hidden' => $shared[$ulid]];
            }
        }

        return [Cast::int($rows->last()?->getKey(), $after), $rows->count(), $places];
    }

    /** How many saved versions of the site hold a hidden block, by SQL naming the site (the revision model stays inside Cms). */
    private function versions(int $siteId): int
    {
        return Cast::int(DB::scalar(
            'SELECT count(*) FROM entry_revisions WHERE site_id = ? AND jsonb_path_exists(snapshot, ?::jsonpath)',
            [$siteId, '$.body.blocks[*] ? (@.disabled == true)'],
        ));
    }

    /**
     * The posts and pages of these ids, those in the Trash too, by id.
     *
     * @param  array<array-key, mixed>  $ids
     * @return Collection<int, Entry>
     */
    private function entries(array $ids): Collection
    {
        return $ids === [] ? new Collection : Entry::withTrashed()->whereIn('id', $ids)->get(['id', 'site_id', 'ulid', 'type', 'status', 'deleted_at'])->keyBy('id');
    }

    /** How many blocks of a body ({"blocks": […]}) are hidden. */
    private static function hiddenIn(mixed $body): int
    {
        $blocks = Cast::arr(Cast::arr($body)['blocks'] ?? null);

        return count($blocks) - count(HiddenBlocks::visible($blocks));
    }

    /**
     * The block lists of a stored slot map that hold a hidden block.
     *
     * @return list<array{slot: string, locale: string, hidden: int}>
     */
    private static function slotLists(mixed $slots): array
    {
        $lists = [];
        foreach (LayoutSlots::placedLists($slots) as $list) {
            $hidden = self::hiddenIn($list);
            if ($hidden > 0) {
                $lists[] = ['slot' => $list['slot'], 'locale' => $list['locale'], 'hidden' => $hidden];
            }
        }

        return $lists;
    }
}
