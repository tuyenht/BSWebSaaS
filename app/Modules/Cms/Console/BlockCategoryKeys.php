<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Give every «Danh sách bài viết» (entry_grid) block saved with only its category's slug the category's
 * key (`taxonomy_key`, its ulid) and drop the slug, so the block keeps its posts when its body is copied
 * to another language or the category's slug changes (GridCategoryKey). Covers page and post bodies
 * (entry_translations.body), pending changes (each language's body in entry_drafts.content) and
 * reusable blocks (content_block_translations.body). Revisions are history and stay as they were (the
 * page still reads an old block by its slug).
 *
 * The slug is read in the row's own language. A slug that names no category there is left as it is and
 * reported (site, row, language, slug); so is one whose category has no key yet (run cms:fill-ulids
 * first). Site by site, inside each site's tenant context (RLS and the site scope), as
 * cms:resanitize-page-bodies does:
 *
 * - Pass 1, no lock and no write: the next chunk of rows (by id) that hold an article grid named by
 *   slug, read and reported. A dry run stops there.
 * - Pass 2, one row in its own transaction: re-read under a row lock and converted from the value it
 *   holds now, so an editor's save made in between is never overwritten. At most one row lock is held
 *   at a time and entries is never locked, so this cannot deadlock with an editor.
 *
 * A key fill is not an edit: updated_at is left as it was and no model event runs (what the page shows
 * does not change); the body still goes through its sanitizing cast. Running it again converts 0.
 */
final class BlockCategoryKeys extends Command
{
    private const int CHUNK = 200;

    /** @var list<string> the tables converted, in this order */
    private const array TABLES = ['entry_translations', 'entry_drafts', 'content_block_translations'];

    /** The rows that hold an article grid named by slug (jsonpath, sent as a binding). */
    private const string BODY_PATH = '$.blocks[*] ? (@.type == "entry_grid" && exists(@.props.taxonomy_slug))';

    private const string DRAFT_PATH = '$.locales.*.body.blocks[*] ? (@.type == "entry_grid" && exists(@.props.taxonomy_slug))';

    #[\Override]
    protected $signature = 'cms:block-category-keys {--dry-run : Report what would change, write nothing}';

    #[\Override]
    protected $description = 'Give the article grid blocks saved with a category slug the category key (safe to re-run)';

    public function handle(Tenancy $tenancy, GridCategoryKey $keys): int
    {
        $dry = (bool) $this->option('dry-run');
        $sites = 0;
        $converted = 0;
        $rowsChanged = 0;
        $left = 0;
        $failed = 0;

        foreach ($tenancy->siteIds() as $siteId) {
            $sites++;

            foreach (self::TABLES as $table) {
                $after = 0;

                do {
                    /** @var array{0: int, 1: int, 2: array<int, int>, 3: int} $chunk */
                    $chunk = $tenancy->enter($siteId, fn (): array => $this->find($keys, $table, $after, $siteId));
                    [$after, $read, $found, $unconverted] = $chunk;
                    $left += $unconverted;

                    if ($dry) {
                        $converted += array_sum($found);
                        $rowsChanged += count($found);

                        continue;
                    }
                    foreach (array_keys($found) as $id) {
                        try {
                            $blocks = Cast::int($tenancy->enter($siteId, fn (): int => $this->convertRow($keys, $table, $id)));
                            $converted += $blocks;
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

        $verb = $dry ? 'would have converted' : 'converted';
        $this->info("Checked {$sites} site(s); {$verb} {$converted} block(s) in {$rowsChanged} row(s); {$left} block(s) left as they are.");
        if ($failed > 0) {
            $this->error("{$failed} row(s) could not be converted (listed above); the others were.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Pass 1: the current site's next chunk of rows of $table after id $after that hold an article grid
     * named by slug, each with how many of its blocks would get their key; what cannot is reported.
     *
     * @return array{0: int, 1: int, 2: array<int, int>, 3: int} [last id read, rows read, id => blocks to convert, blocks left]
     */
    private function find(GridCategoryKey $keys, string $table, int $after, int $siteId): array
    {
        $rows = $this->query($table)
            ->where('id', '>', $after)
            ->whereRaw($table === 'entry_drafts' ? 'jsonb_path_exists(content::jsonb, ?::jsonpath)' : 'jsonb_path_exists(body::jsonb, ?::jsonpath)', [$table === 'entry_drafts' ? self::DRAFT_PATH : self::BODY_PATH])
            ->orderBy('id')
            ->limit(self::CHUNK)
            ->get();

        $found = [];
        $left = 0;
        foreach ($rows as $row) {
            $id = Cast::int($row->getKey());
            $result = $this->convert($keys, $row);
            foreach ($result['left'] as [$locale, $slug, $unkeyed]) {
                $left++;
                $this->warn($unkeyed
                    ? "Site {$siteId} · {$table} #{$id}: «{$slug}» ({$locale}) names a category with no key yet — run cms:fill-ulids first."
                    : "Site {$siteId} · {$table} #{$id}: «{$slug}» ({$locale}) names no category in that language — left as it is.");
            }
            if ($result['converted'] > 0) {
                $found[$id] = $result['converted'];
            }
        }

        $last = $rows->last();

        return [$last === null ? $after : Cast::int($last->getKey()), $rows->count(), $found, $left];
    }

    /** Pass 2, one row in its own transaction: re-read it under a row lock, convert and save. Returns the blocks converted. */
    private function convertRow(GridCategoryKey $keys, string $table, int $id): int
    {
        // Only the id, the language and the body: the quiet save writes the body alone (SiteSearchWordsChokepointTest).
        $row = $this->query($table)->whereKey($id)->lockForUpdate()->first($table === 'entry_drafts' ? ['id', 'content'] : ['id', 'locale', 'body']);
        if ($row === null) {
            return 0;
        }
        $converted = $this->convert($keys, $row)['converted'];
        if ($converted === 0) {
            return 0;
        }

        $row->timestamps = false;
        $row->saveQuietly();

        return $converted;
    }

    /**
     * Give the row's article grids named by slug their keys, each language's body by its own language
     * (assigned back through the model's cast, not saved). What could not be given a key is listed.
     *
     * @return array{converted: int, left: list<array{0: string, 1: string, 2: bool}>}
     */
    private function convert(GridCategoryKey $keys, EntryTranslation|EntryDraft|ContentBlockTranslation $row): array
    {
        $converted = 0;
        $left = [];
        /** @return array<array-key, mixed>|null */
        $one = static function (mixed $body, string $locale) use ($keys, &$converted, &$left): ?array {
            $body = Cast::arr($body);
            $result = $keys->upgrade(Cast::arr($body['blocks'] ?? null), $locale);
            foreach ($result['missing'] as $slug) {
                $left[] = [$locale, $slug, false];
            }
            foreach ($result['unkeyed'] as $slug) {
                $left[] = [$locale, $slug, true];
            }
            if ($result['converted'] === 0) {
                return null;
            }
            $converted += $result['converted'];
            $body['blocks'] = $result['blocks'];

            return $body;
        };

        if ($row instanceof EntryDraft) {
            $content = Cast::arr($row->getAttribute('content'));
            $locales = Cast::arr($content['locales'] ?? null);
            $changed = false;
            foreach ($locales as $locale => $fields) {
                $fields = Cast::arr($fields);
                $body = $one($fields['body'] ?? null, (string) $locale);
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
            $body = $one($row->getAttribute('body'), $row->locale);
            if ($body !== null) {
                $row->setAttribute('body', $body);
            }
        }

        return ['converted' => $converted, 'left' => $left];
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

        $this->error("Site {$siteId}: {$table} row {$id} could not be converted: {$reason}");
    }
}
