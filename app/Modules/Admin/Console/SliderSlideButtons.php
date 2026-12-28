<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\SlideButtons;
use App\Modules\Theme\Rendering\LayoutSlots;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Give each slide of every «Băng chuyển ảnh» (hero_slider) block saved with one pair of buttons for the
 * whole band its own copy of them, and drop the band's (SlideButtons::move). The page draws only a
 * slide's own buttons, so a row not moved yet shows none of the band's until this has run. Covers every place a block list is kept:
 * page and post bodies (entry_translations.body), pending changes (each language's body in
 * entry_drafts.content), reusable blocks (content_block_translations.body), the saved versions of a
 * page or post (the body in entry_revisions.snapshot, so a version put back brings no band buttons),
 * the site's own blocks for the slots around its posts and lists (each slot's language lists in the
 * `storefront.layout_blocks` setting) and a category's own choice of them
 * (`taxonomies.meta.layout_blocks`, LayoutSlots). Here in Admin, as media:refs-by-id, because it
 * writes a site setting (Tenancy's model, which Cms may not use); a saved version is read and written
 * by SQL naming its site, as there, since the revision model stays inside Cms.
 *
 * Site by site, inside each site's tenant context (RLS and the site scope), as cms:block-category-keys
 * does:
 *
 * - Pass 1, no lock and no write: the next chunk of rows (by id) that hold a slider with band buttons,
 *   counted. A dry run stops there.
 * - Pass 2, one row in its own transaction: re-read under a row lock and moved from the value it holds
 *   now, so an editor's save made in between is never overwritten. A category is read under the
 *   category tree's lock first, as every category writer takes it (they read its meta under that lock,
 *   not under a row lock). At most one row lock is held at a time and entries is never locked, so this
 *   cannot deadlock with an editor.
 *
 * A move is not an edit: updated_at (and who saved a setting last) is left as it was and no model event
 * runs, so no cached page is purged: after moving rows that are on the website, purge the cache for the
 * buttons to appear. A body still goes through its sanitizing cast. A
 * category's `meta` is written at its `layout_blocks` key alone, as SetCategoryLayoutBlocks writes it,
 * so its other keys stay exactly as stored. Running it again moves 0.
 *
 * Each table is walked by id after the last one read, the site's rows only. That reads a table once
 * per site, which is fine for a one-off run once on a few websites; a large platform would walk an
 * index that leads with site_id instead.
 */
final class SliderSlideButtons extends Command
{
    private const int CHUNK = 200;

    /** @var list<string> the tables moved, in this order */
    private const array TABLES = ['entry_translations', 'entry_drafts', 'content_block_translations', 'entry_revisions', 'site_settings', 'taxonomies'];

    /** The rows that hold a slider with a band button (jsonpath, sent as a binding): blocks kept as a list, or as an object keyed by place. */
    private const string SLIDER_WITH_BAND = '(@.type == "hero_slider" && (exists(@.props.cta_label) || exists(@.props.cta_url) || exists(@.props.cta_url_do) || exists(@.props.cta2_label) || exists(@.props.cta2_url) || exists(@.props.cta2_url_do)))';

    private const string BODY_PATH = '$.blocks[*] ? '.self::SLIDER_WITH_BAND;

    private const string BODY_OBJECT_PATH = '$.blocks.* ? '.self::SLIDER_WITH_BAND;

    private const string DRAFT_PATH = '$.locales.*.body.blocks[*] ? '.self::SLIDER_WITH_BAND;

    private const string DRAFT_OBJECT_PATH = '$.locales.*.body.blocks.* ? '.self::SLIDER_WITH_BAND;

    private const string REVISION_PATH = '$.body.blocks[*] ? '.self::SLIDER_WITH_BAND;

    private const string REVISION_OBJECT_PATH = '$.body.blocks.* ? '.self::SLIDER_WITH_BAND;

    /** A slot map: slot → language → {"blocks": […]} (a category's slot may be "none", which matches nothing). */
    private const string SLOTS_PATH = '$.*.*.blocks[*] ? '.self::SLIDER_WITH_BAND;

    private const string SLOTS_OBJECT_PATH = '$.*.*.blocks.* ? '.self::SLIDER_WITH_BAND;

    private const string CATEGORY_SLOTS_PATH = '$.'.LayoutSlots::META_KEY.'.*.*.blocks[*] ? '.self::SLIDER_WITH_BAND;

    private const string CATEGORY_SLOTS_OBJECT_PATH = '$.'.LayoutSlots::META_KEY.'.*.*.blocks.* ? '.self::SLIDER_WITH_BAND;

    #[\Override]
    protected $signature = 'cms:slider-slide-buttons {--dry-run : Report what would change, write nothing}';

    #[\Override]
    protected $description = 'Give each slide of the sliders saved with band-wide buttons its own copy of them (safe to re-run)';

    public function handle(Tenancy $tenancy): int
    {
        $dry = (bool) $this->option('dry-run');
        $sites = 0;
        $moved = 0;
        $rowsChanged = 0;
        $failed = 0;

        foreach ($tenancy->siteIds() as $siteId) {
            $sites++;

            foreach (self::TABLES as $table) {
                $after = 0;

                do {
                    /** @var array{0: int, 1: int, 2: array<int, int>} $chunk */
                    $chunk = $tenancy->enter($siteId, fn (): array => $this->find($siteId, $table, $after));
                    [$after, $read, $found] = $chunk;

                    if ($dry) {
                        $moved += array_sum($found);
                        $rowsChanged += count($found);

                        continue;
                    }
                    foreach (array_keys($found) as $id) {
                        try {
                            $blocks = Cast::int($tenancy->enter($siteId, fn (): int => $this->moveRow($siteId, $table, $id)));
                            $moved += $blocks;
                            $rowsChanged += $blocks > 0 ? 1 : 0;
                        } catch (Throwable $e) {
                            // Caught outside the row's transaction, so it has rolled back and the next row starts clean.
                            $this->reportRow($siteId, $table, $id, $e);
                            $failed++;
                        }
                    }
                } while ($read === self::CHUNK);
            }
        }

        $verb = $dry ? 'would have moved' : 'moved';
        $this->info("Checked {$sites} site(s); {$verb} the buttons of {$moved} slider(s) in {$rowsChanged} row(s).");
        if ($failed > 0) {
            $this->error("{$failed} row(s) could not be moved (listed above); the others were.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Pass 1: the current site's next chunk of rows of $table after id $after that hold a slider with
     * band buttons, each with how many of its sliders would be moved.
     *
     * @return array{0: int, 1: int, 2: array<int, int>} [last id read, rows read, id => sliders to move]
     */
    private function find(int $siteId, string $table, int $after): array
    {
        if ($table === 'entry_revisions') {
            return $this->findRevisions($siteId, $after);
        }

        $column = self::column($table);
        $rows = $this->query($table)
            ->where('id', '>', $after)
            ->whereRaw("(jsonb_path_exists({$column}::jsonb, ?::jsonpath) or jsonb_path_exists({$column}::jsonb, ?::jsonpath))", self::paths($table))
            ->orderBy('id')
            ->limit(self::CHUNK)
            ->get(self::columns($table));

        $found = [];
        foreach ($rows as $row) {
            $count = $this->move($table, $row);
            if ($count > 0) {
                $found[Cast::int($row->getKey())] = $count;
            }
        }

        $last = $rows->last();

        return [$last === null ? $after : Cast::int($last->getKey()), $rows->count(), $found];
    }

    /**
     * Pass 1 for the saved versions, by SQL naming the site (the revision model stays inside Cms).
     *
     * @return array{0: int, 1: int, 2: array<int, int>} [last id read, rows read, id => sliders to move]
     */
    private function findRevisions(int $siteId, int $after): array
    {
        /** @var list<object{id: int, doc: string}> $rows */
        $rows = DB::select(
            'SELECT id, snapshot::text AS doc FROM entry_revisions WHERE site_id = ? AND id > ? '
            .'AND (jsonb_path_exists(snapshot, ?::jsonpath) OR jsonb_path_exists(snapshot, ?::jsonpath)) ORDER BY id LIMIT '.self::CHUNK,
            [$siteId, $after, ...self::paths('entry_revisions')],
        );

        $found = [];
        $last = $after;
        foreach ($rows as $row) {
            $last = Cast::int($row->id);
            $moved = 0;
            if (self::movedSnapshot($row->doc, $moved) !== null) {
                $found[$last] = $moved;
            }
        }

        return [$last, count($rows), $found];
    }

    /** Pass 2 for a saved version: re-read under a row lock, move and write it back. Returns the sliders moved. */
    private function moveRevision(int $siteId, int $id): int
    {
        /** @var object{doc: string}|null $row */
        $row = DB::selectOne('SELECT snapshot::text AS doc FROM entry_revisions WHERE site_id = ? AND id = ? FOR UPDATE', [$siteId, $id]);
        $moved = 0;
        $snapshot = $row === null ? null : self::movedSnapshot($row->doc, $moved);
        if ($snapshot === null) {
            return 0;
        }
        DB::update('UPDATE entry_revisions SET snapshot = ?::jsonb WHERE site_id = ? AND id = ?', [json_encode($snapshot, JSON_THROW_ON_ERROR), $siteId, $id]);

        return $moved;
    }

    /**
     * A saved version (its JSON) with the sliders of its body moved, or null when none moved; adds to $moved.
     *
     * @return array<array-key, mixed>|null
     */
    private static function movedSnapshot(string $json, int &$moved): ?array
    {
        $snapshot = Cast::arr(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        $body = self::movedBody($snapshot['body'] ?? null, $moved);
        if ($body === null) {
            return null;
        }
        $snapshot['body'] = $body;

        return $snapshot;
    }

    /** Pass 2, one row in its own transaction: re-read it under a row lock, move and save. Returns the sliders moved. */
    private function moveRow(int $siteId, string $table, int $id): int
    {
        if ($table === 'entry_revisions') {
            return $this->moveRevision($siteId, $id);
        }
        if ($table === 'taxonomies') {
            // the lock every category writer reads `meta` under (SetCategoryLayoutBlocks, the content pack)
            TaxonomyTree::lock($siteId);
        }
        // Only the id, the language and the value moved: the quiet save writes that value alone (SiteSearchWordsChokepointTest).
        $row = $this->query($table)->whereKey($id)->lock('for no key update')->first(self::columns($table));
        if ($row === null) {
            return 0;
        }
        $moved = $this->move($table, $row);
        if ($moved === 0) {
            return 0;
        }

        if ($row instanceof Taxonomy) {
            // only meta.layout_blocks (a JSON path update): the other keys of meta stay as stored
            Taxonomy::withoutTimestamps(fn (): int => Taxonomy::query()->whereKey($id)->update([
                'meta->'.LayoutSlots::META_KEY => Cast::arr($row->meta)[LayoutSlots::META_KEY] ?? null,
            ]));

            return $moved;
        }

        // no updated_at here, and none on the reusable block a translation belongs to ($touches)
        $row->timestamps = false;
        $row->saveQuietly(['touch' => false]);

        return $moved;
    }

    /** Move the row's sliders (assigned back through the model's cast, not saved). Returns how many moved. */
    private function move(string $table, Model $row): int
    {
        $moved = 0;

        switch ($table) {
            case 'entry_drafts':
                $content = Cast::arr($row->getAttribute('content'));
                $locales = Cast::arr($content['locales'] ?? null);
                $changed = false;
                foreach ($locales as $locale => $fields) {
                    $fields = Cast::arr($fields);
                    $text = self::movedBody($fields['body'] ?? null, $moved);
                    if ($text !== null) {
                        $fields['body'] = $text;
                        $locales[$locale] = $fields;
                        $changed = true;
                    }
                }
                if ($changed) {
                    $content['locales'] = $locales;
                    $row->setAttribute('content', $content);
                }
                break;
            case 'site_settings':
                $value = self::movedSlots($row->getAttribute('value'), $moved);
                if ($value !== null) {
                    $row->setAttribute('value', $value);
                }
                break;
            case 'taxonomies':
                $meta = Cast::arr($row->getAttribute('meta'));
                $layout = self::movedSlots($meta[LayoutSlots::META_KEY] ?? null, $moved);
                if ($layout !== null) {
                    $meta[LayoutSlots::META_KEY] = $layout;
                    $row->setAttribute('meta', $meta);
                }
                break;
            default:
                $text = self::movedBody($row->getAttribute('body'), $moved);
                if ($text !== null) {
                    $row->setAttribute('body', $text);
                }
        }

        return $moved;
    }

    /**
     * A body `{"blocks": […]}` with its sliders moved, or null when none moved; adds to $moved.
     *
     * @return array<array-key, mixed>|null
     */
    private static function movedBody(mixed $body, int &$moved): ?array
    {
        $body = Cast::arr($body);
        $result = SlideButtons::moveAll(Cast::arr($body['blocks'] ?? null));
        if ($result['moved'] === 0) {
            return null;
        }
        $moved += $result['moved'];
        $body['blocks'] = $result['blocks'];

        return $body;
    }

    /**
     * A slot map (slot → language → body, or "none") with its sliders moved, or null when none moved; adds to $moved.
     *
     * @return array<array-key, mixed>|null
     */
    private static function movedSlots(mixed $slots, int &$moved): ?array
    {
        $slots = Cast::arr($slots);
        $changed = false;
        foreach ($slots as $slot => $languages) {
            if (! is_array($languages)) {
                continue;
            }
            foreach ($languages as $locale => $text) {
                $text = self::movedBody($text, $moved);
                if ($text !== null) {
                    $languages[$locale] = $text;
                    $changed = true;
                }
            }
            $slots[$slot] = $languages;
        }

        return $changed ? $slots : null;
    }

    /**
     * The rows of $table this command reads, in the current site (the site scope and RLS): of the
     * settings, only the one that holds the site's slots.
     *
     * @return Builder<EntryTranslation>|Builder<EntryDraft>|Builder<ContentBlockTranslation>|Builder<SiteSetting>|Builder<Taxonomy>
     */
    private function query(string $table): Builder
    {
        return match ($table) {
            'entry_translations' => EntryTranslation::query(),
            'entry_drafts' => EntryDraft::query(),
            'content_block_translations' => ContentBlockTranslation::query(),
            'site_settings' => SiteSetting::query()->where('group_name', LayoutSlots::SETTING_GROUP)->where('key', LayoutSlots::SETTING_KEY),
            'taxonomies' => Taxonomy::query(),
            default => throw new \LogicException("No model reads {$table}."),
        };
    }

    /**
     * The JSON column of $table that holds the block lists.
     *
     * @return literal-string
     */
    private static function column(string $table): string
    {
        return match ($table) {
            'entry_drafts' => 'content',
            'entry_revisions' => 'snapshot',
            'site_settings' => 'value',
            'taxonomies' => 'meta',
            default => 'body',
        };
    }

    /**
     * The two jsonpaths (blocks kept as a list, and as an object keyed by place) that find a slider with band buttons in $table's column.
     *
     * @return array{0: string, 1: string}
     */
    private static function paths(string $table): array
    {
        return match ($table) {
            'entry_drafts' => [self::DRAFT_PATH, self::DRAFT_OBJECT_PATH],
            'entry_revisions' => [self::REVISION_PATH, self::REVISION_OBJECT_PATH],
            'site_settings' => [self::SLOTS_PATH, self::SLOTS_OBJECT_PATH],
            'taxonomies' => [self::CATEGORY_SLOTS_PATH, self::CATEGORY_SLOTS_OBJECT_PATH],
            default => [self::BODY_PATH, self::BODY_OBJECT_PATH],
        };
    }

    /**
     * The columns read: the id, the value moved and, for a translation, its language.
     *
     * @return list<string>
     */
    private static function columns(string $table): array
    {
        return match ($table) {
            'entry_translations', 'content_block_translations' => ['id', 'locale', 'body'],
            default => ['id', self::column($table)],
        };
    }

    /** Names the row and the kind of failure only: a database error's message can carry the body it tried to write. */
    private function reportRow(int $siteId, string $table, int $id, Throwable $e): void
    {
        $reason = $e instanceof QueryException
            ? 'database error (SQLSTATE '.$e->getCode().')'
            : class_basename($e).': '.Str::limit(Str::squish($e->getMessage()), 160);

        $this->error("Site {$siteId}: {$table} row {$id} could not be moved: {$reason}");
    }
}
