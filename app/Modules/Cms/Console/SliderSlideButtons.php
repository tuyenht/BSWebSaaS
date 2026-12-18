<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\SlideButtons;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Give each slide of every «Băng chuyển ảnh» (hero_slider) block saved with one pair of buttons for the
 * whole band its own copy of them, and drop the band's (SlideButtons::move): the page shows the same
 * buttons, and from then on each slide's buttons are its own. Covers page and post bodies
 * (entry_translations.body), pending changes (each language's body in entry_drafts.content) and
 * reusable blocks (content_block_translations.body). Revisions are history and stay as they were (the
 * page still draws the older shape, and one opened in the editor is moved there). Blocks placed in a
 * category's or the site's slots are moved the next time they are saved in the editor.
 *
 * Site by site, inside each site's tenant context (RLS and the site scope), as cms:block-category-keys
 * does:
 *
 * - Pass 1, no lock and no write: the next chunk of rows (by id) that hold a slider with band buttons,
 *   counted. A dry run stops there.
 * - Pass 2, one row in its own transaction: re-read under a row lock and moved from the value it holds
 *   now, so an editor's save made in between is never overwritten. At most one row lock is held at a
 *   time and entries is never locked, so this cannot deadlock with an editor.
 *
 * A move is not an edit: updated_at is left as it was and no model event runs (what the page shows
 * does not change); the body still goes through its sanitizing cast. Running it again moves 0.
 */
final class SliderSlideButtons extends Command
{
    private const int CHUNK = 200;

    /** @var list<string> the tables moved, in this order */
    private const array TABLES = ['entry_translations', 'entry_drafts', 'content_block_translations'];

    /** The rows that hold a slider with a band button (jsonpath, sent as a binding): blocks kept as a list, or as an object keyed by place. */
    private const string SLIDER_WITH_BAND = '(@.type == "hero_slider" && (exists(@.props.cta_label) || exists(@.props.cta_url) || exists(@.props.cta_url_do) || exists(@.props.cta2_label) || exists(@.props.cta2_url) || exists(@.props.cta2_url_do)))';

    private const string BODY_PATH = '$.blocks[*] ? '.self::SLIDER_WITH_BAND;

    private const string BODY_OBJECT_PATH = '$.blocks.* ? '.self::SLIDER_WITH_BAND;

    private const string DRAFT_PATH = '$.locales.*.body.blocks[*] ? '.self::SLIDER_WITH_BAND;

    private const string DRAFT_OBJECT_PATH = '$.locales.*.body.blocks.* ? '.self::SLIDER_WITH_BAND;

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
                    $chunk = $tenancy->enter($siteId, fn (): array => $this->find($table, $after));
                    [$after, $read, $found] = $chunk;

                    if ($dry) {
                        $moved += array_sum($found);
                        $rowsChanged += count($found);

                        continue;
                    }
                    foreach (array_keys($found) as $id) {
                        try {
                            $blocks = Cast::int($tenancy->enter($siteId, fn (): int => $this->moveRow($table, $id)));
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
    private function find(string $table, int $after): array
    {
        $rows = $this->query($table)
            ->where('id', '>', $after)
            ->whereRaw(
                $table === 'entry_drafts'
                    ? '(jsonb_path_exists(content::jsonb, ?::jsonpath) or jsonb_path_exists(content::jsonb, ?::jsonpath))'
                    : '(jsonb_path_exists(body::jsonb, ?::jsonpath) or jsonb_path_exists(body::jsonb, ?::jsonpath))',
                $table === 'entry_drafts' ? [self::DRAFT_PATH, self::DRAFT_OBJECT_PATH] : [self::BODY_PATH, self::BODY_OBJECT_PATH],
            )
            ->orderBy('id')
            ->limit(self::CHUNK)
            ->get($table === 'entry_drafts' ? ['id', 'content'] : ['id', 'locale', 'body']);

        $found = [];
        foreach ($rows as $row) {
            $count = $this->move($row);
            if ($count > 0) {
                $found[Cast::int($row->getKey())] = $count;
            }
        }

        $last = $rows->last();

        return [$last === null ? $after : Cast::int($last->getKey()), $rows->count(), $found];
    }

    /** Pass 2, one row in its own transaction: re-read it under a row lock, move and save. Returns the sliders moved. */
    private function moveRow(string $table, int $id): int
    {
        // Only the id, the language and the body: the quiet save writes the body alone (SiteSearchWordsChokepointTest).
        $row = $this->query($table)->whereKey($id)->lockForUpdate()->first($table === 'entry_drafts' ? ['id', 'content'] : ['id', 'locale', 'body']);
        if ($row === null) {
            return 0;
        }
        $moved = $this->move($row);
        if ($moved === 0) {
            return 0;
        }

        // no updated_at here, and none on the reusable block a translation belongs to ($touches)
        $row->timestamps = false;
        $row->saveQuietly(['touch' => false]);

        return $moved;
    }

    /** Move the row's sliders (assigned back through the model's cast, not saved). Returns how many moved. */
    private function move(EntryTranslation|EntryDraft|ContentBlockTranslation $row): int
    {
        $moved = 0;
        /** @return array<array-key, mixed>|null */
        $one = static function (mixed $body) use (&$moved): ?array {
            $body = Cast::arr($body);
            $result = SlideButtons::moveAll(Cast::arr($body['blocks'] ?? null));
            if ($result['moved'] === 0) {
                return null;
            }
            $moved += $result['moved'];
            $body['blocks'] = $result['blocks'];

            return $body;
        };

        if ($row instanceof EntryDraft) {
            $content = Cast::arr($row->getAttribute('content'));
            $locales = Cast::arr($content['locales'] ?? null);
            $changed = false;
            foreach ($locales as $locale => $fields) {
                $fields = Cast::arr($fields);
                $body = $one($fields['body'] ?? null);
                if ($body !== null) {
                    $fields['body'] = $body;
                    $locales[$locale] = $fields;
                    $changed = true;
                }
            }
            if ($changed) {
                $content['locales'] = $locales;
                $row->setAttribute('content', $content);
            }
        } else {
            $body = $one($row->getAttribute('body'));
            if ($body !== null) {
                $row->setAttribute('body', $body);
            }
        }

        return $moved;
    }

    /** @return Builder<EntryTranslation>|Builder<EntryDraft>|Builder<ContentBlockTranslation> */
    private function query(string $table): Builder
    {
        return match ($table) {
            'entry_translations' => EntryTranslation::query(),
            'entry_drafts' => EntryDraft::query(),
            default => ContentBlockTranslation::query(),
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
