<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\ContentBlockTranslation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Support\BlockLayoutTranslation;
use App\Modules\Cms\Support\EntryProseBody;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Reads a website's own content and writes it into the export's files: one table a kind (pages, posts,
 * products, categories), the addresses of the pictures used, and, in an archive, the long text of every
 * language version as an HTML file.
 *
 *  - Batches of BATCH items in id order, each read in one short transaction of the website's context (RLS
 *    and the site scope); their long texts in chunks of at most CHUNK_BYTES, each a short transaction too.
 *    No transaction is open while a file is written. The number of queries of a batch does not depend on
 *    how many items it holds.
 *  - Everything not in the Trash, drafts included and marked with their state, in every language.
 *  - The text of a body is every text its blocks hold (BlockLayoutTranslation::segments: written text and
 *    layouts alike, a block hidden from visitors too, since it is still the website's own). A shared block
 *    is written once, in a folder of its own; the page that shows it does not repeat it.
 *  - Nothing internal leaves: no database id, no email, no member but the author's display name.
 */
final class SiteExportContent
{
    private const int BATCH = 50;

    /** Long texts read at once: a body holds at most ValidPageJson::MAX_BYTES, so a chunk holds one at least. */
    private const int CHUNK_BYTES = 2_097_152;

    public function __construct(
        private readonly Tenancy $tenancy,
        private readonly BlockLayoutTranslation $layouts,
        private readonly EntryProseBody $prose,
        private readonly MediaUrlResolver $urls,
        private readonly SiteTime $time,
    ) {}

    /**
     * @return array<string, int> items by kind
     */
    public function write(int $siteId, string $format, string $locale, SiteExportFile $file): array
    {
        $texts = $format === SiteExport::ARCHIVE;
        $counts = [];
        $file->row($this->table('pictures', $locale), $this->head('pictures', $locale));
        foreach (['pages', 'posts', 'products'] as $kind) {
            $file->row($this->table($kind, $locale), $this->head($kind, $locale));
            $counts[$kind] = $this->items($siteId, $kind, $locale, $texts, $file);
        }
        $file->row($this->table('categories', $locale), $this->head('categories', $locale));
        $counts['categories'] = $this->categories($siteId, $locale, $file);
        if ($texts) {
            $this->sharedBlocks($siteId, $locale, $file);
        }
        $file->text(self::word('readme_name', $locale).'.txt', "\u{FEFF}".$this->readme($siteId, $locale, $texts, $counts));

        return $counts;
    }

    private function items(int $siteId, string $kind, string $locale, bool $texts, SiteExportFile $file): int
    {
        $count = 0;
        $after = 0;
        do {
            $file->check();
            $batch = $this->tenancy->enter($siteId, fn (): array => $this->batch($siteId, $kind, $after));
            $count += count($batch['items']);
            $names = [];
            $sizes = [];
            foreach ($batch['versions'] as $id => $version) {
                $item = $batch['items'][Cast::int($version->item_id)];
                $names[$id] = $texts ? $file->name(self::word('texts', $locale).'/'.self::word('file_'.$kind, $locale).'/'.self::folder($version->locale), Cast::string($version->slug), 'html') : '';
                $sizes[$id] = Cast::int($version->size);
                $file->row($this->table($kind, $locale), $this->line($kind, $locale, $item, $version, $names[$id], $batch));
            }
            foreach ($batch['pictures'] as [$itemId, $address]) {
                $slug = $batch['slugs'][$itemId] ?? '';
                $file->row($this->table('pictures', $locale), [self::word('file_'.$kind, $locale), $slug, $address]);
            }
            foreach ($texts ? self::chunks($sizes) : [] as $ids) {
                $file->check();
                $bodies = $this->tenancy->enter($siteId, fn (): array => $this->bodies($siteId, $kind, $ids));
                foreach ($bodies as $id => $html) {
                    $version = $batch['versions'][$id];
                    $file->text($names[$id], self::page(Cast::string($version->locale), Cast::string($version->title), $html));
                }
            }
            $after = $batch['items'] === [] ? $after : (int) array_key_last($batch['items']);
        } while (count($batch['items']) === self::BATCH);

        return $count;
    }

    /**
     * One batch, without its long texts.
     *
     * @return array{items: array<int, stdClass>, versions: array<int, stdClass>, terms: array<int, array<string, array<string, list<string>>>>, authors: array<int, string>, pictures: list<array{0: int, 1: string}>, covers: array<int, string>, slugs: array<int, string>, zone: string}
     */
    private function batch(int $siteId, string $kind, int $after): array
    {
        $product = $kind === 'products';
        $query = $product
            ? Product::query()->select(['id', 'status', 'published_at', 'sku', 'price', 'sale_price', 'stock'])
            : Entry::query()->where('type', $kind === 'pages' ? 'page' : 'post')->select(['id', 'status', 'published_at', 'author_id', 'cover_media_id']);
        $items = self::byId($query->where('site_id', $siteId)->where('id', '>', $after)->orderBy('id')->limit(self::BATCH));
        $ids = array_keys($items);
        $empty = ['items' => $items, 'versions' => [], 'terms' => [], 'authors' => [], 'pictures' => [], 'covers' => [], 'slugs' => [], 'zone' => $this->time->zone()];
        if ($ids === []) {
            return $empty;
        }

        $versions = self::byId($product
            ? ProductTranslation::query()->where('site_id', $siteId)->whereIn('product_id', $ids)->orderBy('product_id')->orderBy('locale')
                ->selectRaw('id, product_id as item_id, locale, name as title, slug, summary as excerpt, seo_title, seo_description, null as author_name, coalesce(octet_length(description), 0) as size')
            : EntryTranslation::query()->where('site_id', $siteId)->whereIn('entry_id', $ids)->orderBy('entry_id')->orderBy('locale')
                ->selectRaw('id, entry_id as item_id, locale, title, slug, excerpt, seo_title, seo_description, author_name, octet_length(body::text) as size'));
        $slugs = [];
        foreach ($versions as $version) {
            $slugs[Cast::int($version->item_id)] ??= Cast::string($version->slug);
        }

        $pivot = $product ? 'product_taxonomies' : 'entry_taxonomies';
        $owner = $product ? 'product_id' : 'entry_id';
        $terms = [];
        $rows = DB::table($pivot)
            ->join('taxonomies', 'taxonomies.id', '=', $pivot.'.taxonomy_id')
            ->join('taxonomy_translations', 'taxonomy_translations.taxonomy_id', '=', 'taxonomies.id')
            ->where($pivot.'.site_id', $siteId)->where('taxonomies.site_id', $siteId)->where('taxonomy_translations.site_id', $siteId)
            ->whereIn($pivot.'.'.$owner, $ids)
            ->orderBy($pivot.'.position')->orderBy('taxonomies.id')
            ->get([$pivot.'.'.$owner.' as item_id', 'taxonomies.vocabulary', 'taxonomy_translations.locale', 'taxonomy_translations.name']);
        foreach ($rows as $row) {
            $terms[Cast::int($row->item_id)][Cast::string($row->locale)][$row->vocabulary === Taxonomy::TAG ? 'tags' : 'categories'][] = Cast::string($row->name);
        }

        $used = [];
        $covers = [];
        if ($product) {
            foreach (DB::table('product_images')->where('site_id', $siteId)->whereIn('product_id', $ids)->orderBy('position')->orderBy('id')->get(['product_id', 'media_id']) as $row) {
                $used[Cast::int($row->product_id)][] = Cast::int($row->media_id);
                $covers[Cast::int($row->product_id)] ??= Cast::int($row->media_id);
            }
        } else {
            foreach ($items as $id => $item) {
                if ($item->cover_media_id !== null) {
                    $used[$id][] = $covers[$id] = Cast::int($item->cover_media_id);
                }
            }
        }
        foreach (DB::table('mediables')->where('site_id', $siteId)->where('mediable_type', $product ? 'product' : 'entry')->whereIn('mediable_id', $ids)->orderBy('id')->get(['mediable_id', 'media_id']) as $row) {
            $used[Cast::int($row->mediable_id)][] = Cast::int($row->media_id);
        }
        $address = [];
        $wanted = array_values(array_unique(array_merge([], ...array_values($used))));
        foreach (Media::query()->where('site_id', $siteId)->whereIn('id', $wanted)->toBase()->get(['id', 'storage_key']) as $media) {
            $address[Cast::int($media->id)] = $this->urls->fileUrl(Cast::string($media->storage_key));
        }
        $pictures = [];
        foreach ($used as $id => $mediaIds) {
            foreach (array_unique($mediaIds) as $mediaId) {
                if (isset($address[$mediaId])) {
                    $pictures[] = [$id, $address[$mediaId]];
                }
            }
        }

        $authors = [];
        $authorIds = $product ? [] : array_values(array_unique(array_filter(array_map(static fn (stdClass $item): int => Cast::int($item->author_id), $items))));
        foreach ($authorIds === [] ? [] : User::query()->whereIn('id', $authorIds)->toBase()->get(['id', 'name']) as $user) {
            $authors[Cast::int($user->id)] = Cast::string($user->name);
        }

        return [...$empty, 'versions' => $versions, 'terms' => $terms, 'authors' => $authors, 'pictures' => $pictures, 'covers' => array_intersect_key(array_map(static fn (int $id): string => $address[$id] ?? '', $covers), $items), 'slugs' => $slugs];
    }

    /**
     * The long texts of these versions as HTML, pictures at their address.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function bodies(int $siteId, string $kind, array $ids): array
    {
        $rows = $kind === 'products'
            ? ProductTranslation::query()->where('site_id', $siteId)->whereIn('id', $ids)->toBase()->pluck('description', 'id')->all()
            : EntryTranslation::query()->where('site_id', $siteId)->whereIn('id', $ids)->toBase()->pluck('body', 'id')->all();

        return $this->addressed(array_map(fn (mixed $stored): string => $kind === 'products' ? Cast::string($stored) : $this->html($stored), $rows));
    }

    /** The texts of a body's blocks in their order, as HTML; formatted text as it is stored. */
    private function html(mixed $body): string
    {
        $blocks = is_string($body) ? json_decode($body, true) : null;
        $html = '';
        foreach (is_array($blocks) ? $this->layouts->segments($blocks) : [] as $segment) {
            $html .= ($segment['type'] === 'html' ? $segment['text'] : '<p>'.nl2br(e($segment['text'])).'</p>')."\n";
        }

        return $html;
    }

    /**
     * Library pictures named by id → their address, for all the texts in one lookup; the ids go.
     *
     * @param  array<array-key, string>  $htmls
     * @return array<int, string>
     */
    private function addressed(array $htmls): array
    {
        $out = [];
        foreach ($this->prose->allForEditor($htmls) as $id => $html) {
            $out[(int) $id] = (string) preg_replace('/\sdata-media-id=("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        }

        return $out;
    }

    private function categories(int $siteId, string $locale, SiteExportFile $file): int
    {
        $count = 0;
        $after = 0;
        do {
            $file->check();
            [$terms, $names, $versions] = $this->tenancy->enter($siteId, function () use ($siteId, $after): array {
                $terms = self::byId(Taxonomy::query()->where('site_id', $siteId)->where('id', '>', $after)->orderBy('id')->limit(self::BATCH)->select(['id', 'vocabulary', 'parent_id']));
                $parents = array_values(array_unique(array_filter(array_map(static fn (stdClass $term): int => Cast::int($term->parent_id), $terms))));
                $names = [];
                foreach (TaxonomyTranslation::query()->where('site_id', $siteId)->whereIn('taxonomy_id', $parents)->toBase()->get(['taxonomy_id', 'locale', 'name']) as $row) {
                    $names[Cast::int($row->taxonomy_id)][Cast::string($row->locale)] = Cast::string($row->name);
                }
                $versions = TaxonomyTranslation::query()->where('site_id', $siteId)->whereIn('taxonomy_id', array_keys($terms))->orderBy('taxonomy_id')->orderBy('locale')
                    ->toBase()->get(['taxonomy_id', 'locale', 'name', 'slug', 'description', 'seo_title', 'seo_description'])->all();

                return [$terms, $names, $versions];
            });
            foreach ($versions as $row) {
                $term = $terms[Cast::int($row->taxonomy_id)];
                $file->row($this->table('categories', $locale), self::cells([
                    $row->name, $row->slug, $row->locale,
                    self::word('vocabulary_'.match ($term->vocabulary) {
                        'post_cat' => 'post', 'product_cat' => 'product', Taxonomy::TAG => 'tag', default => 'other'
                    }, $locale),
                    $term->parent_id === null ? '' : ($names[Cast::int($term->parent_id)][Cast::string($row->locale)] ?? ''),
                    $row->description, $row->seo_title, $row->seo_description,
                ]));
            }
            $count += count($terms);
            $after = $terms === [] ? $after : (int) array_key_last($terms);
        } while (count($terms) === self::BATCH);

        return $count;
    }

    private function sharedBlocks(int $siteId, string $locale, SiteExportFile $file): void
    {
        $after = 0;
        do {
            $file->check();
            $rows = $this->tenancy->enter($siteId, function () use ($siteId, $after): array {
                // ten at once: a body is at most ValidPageJson::MAX_BYTES
                $rows = self::byId(ContentBlockTranslation::query()->where('site_id', $siteId)->where('id', '>', $after)->orderBy('id')->limit(10)->select(['id', 'content_block_id', 'locale', 'body']));
                $names = ContentBlock::query()->where('site_id', $siteId)->whereIn('id', array_map(static fn (stdClass $row): int => Cast::int($row->content_block_id), $rows))->pluck('name', 'id');
                $htmls = $this->addressed(array_map(fn (stdClass $row): string => $this->html($row->body), $rows));
                foreach ($rows as $id => $row) {
                    $row->title = Cast::string($names[Cast::int($row->content_block_id)] ?? '');
                    $row->html = $htmls[$id];
                    unset($row->body);
                }

                return $rows;
            });
            foreach ($rows as $row) {
                $title = Cast::string($row->title);
                $name = $file->name(self::word('texts', $locale).'/'.self::word('file_blocks', $locale).'/'.self::folder($row->locale), Str::slug($title), 'html');
                $file->text($name, self::page(Cast::string($row->locale), $title, Cast::string($row->html)));
            }
            $after = $rows === [] ? $after : (int) array_key_last($rows);
        } while (count($rows) === 10);
    }

    /**
     * @param  array{terms: array<int, array<string, array<string, list<string>>>>, authors: array<int, string>, covers: array<int, string>, zone: string, ...}  $batch
     * @return list<string>
     */
    private function line(string $kind, string $locale, stdClass $item, stdClass $version, string $name, array $batch): array
    {
        $id = Cast::int($item->id);
        $terms = $batch['terms'][$id][Cast::string($version->locale)] ?? [];
        $published = Cast::stringOrNull($item->published_at);
        $first = [$version->title, $version->slug, $version->locale, self::word('state_'.Cast::string($item->status), $locale)];
        $last = [
            $published === null ? '' : CarbonImmutable::parse($published)->setTimezone($batch['zone'])->format('Y-m-d H:i'),
            $version->excerpt, $version->seo_title, $version->seo_description, $batch['covers'][$id] ?? '', $name,
        ];
        $groups = [implode(', ', $terms['categories'] ?? []), implode(', ', $terms['tags'] ?? [])];

        return self::cells(match ($kind) {
            'products' => [...$first, $item->sku, $item->price, $item->sale_price, $item->stock, ...$groups, ...$last],
            'posts' => [...$first, Cast::stringOrNull($version->author_name) ?? ($batch['authors'][Cast::int($item->author_id)] ?? ''), ...$groups, ...$last],
            default => [...$first, ...$last],
        });
    }

    /** @return list<string> */
    private function head(string $kind, string $locale): array
    {
        $last = ['published', 'excerpt', 'seo_title', 'seo_description', 'cover', 'file'];
        $columns = match ($kind) {
            'products' => ['title', 'slug', 'language', 'state', 'sku', 'price', 'sale_price', 'stock', 'categories', 'tags', ...$last],
            'posts' => ['title', 'slug', 'language', 'state', 'author', 'categories', 'tags', ...$last],
            'pictures' => ['kind', 'slug', 'picture'],
            'categories' => ['title', 'slug', 'language', 'group', 'parent', 'description', 'seo_title', 'seo_description'],
            default => ['title', 'slug', 'language', 'state', ...$last],
        };

        return array_map(static fn (string $column): string => self::word('col_'.$column, $locale), $columns);
    }

    /** @param array<string, int> $counts */
    private function readme(int $siteId, string $locale, bool $texts, array $counts): string
    {
        $made = $this->tenancy->enter($siteId, fn (): string => $this->time->now()->format('Y-m-d H:i'));

        return implode("\r\n", [
            self::word('readme_title', $locale, ['time' => $made]),
            '',
            self::word('readme_counts', $locale, $counts),
            self::word('readme_tables', $locale),
            self::word($texts ? 'readme_texts' : 'readme_no_texts', $locale),
            self::word('readme_pictures', $locale),
            self::word('readme_left_out', $locale),
            '',
        ]);
    }

    private static function page(string $locale, string $title, string $html): string
    {
        return '<!doctype html>'."\n".'<html lang="'.e($locale).'">'."\n".'<head><meta charset="utf-8"><title>'.e($title).'</title></head>'."\n".'<body>'."\n".'<h1>'.e($title).'</h1>'."\n".$html."\n".'</body>'."\n".'</html>'."\n";
    }

    private function table(string $kind, string $locale): string
    {
        return self::word('file_'.$kind, $locale).'.csv';
    }

    /** A language as a folder name, whatever a stored row says. */
    private static function folder(mixed $locale): string
    {
        $name = (string) preg_replace('/[^A-Za-z0-9_-]+/', '', Cast::string($locale));

        return $name === '' ? '_' : $name;
    }

    /** @param array<string, int|string> $replace */
    private static function word(string $key, string $locale, array $replace = []): string
    {
        return Cast::string(__('site_export.file.'.$key, $replace, $locale));
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string>
     */
    private static function cells(array $values): array
    {
        return array_map(static fn (mixed $value): string => is_int($value) ? (string) $value : Cast::string($value), $values);
    }

    /**
     * Ids in groups whose texts add up to CHUNK_BYTES at most (one alone may pass it).
     *
     * @param  array<int, int>  $sizes  id => bytes
     * @return list<list<int>>
     */
    private static function chunks(array $sizes): array
    {
        $chunks = [];
        $bytes = 0;
        foreach ($sizes as $id => $size) {
            if ($chunks === [] || $bytes + $size > self::CHUNK_BYTES) {
                $chunks[] = [];
                $bytes = 0;
            }
            $chunks[count($chunks) - 1][] = $id;
            $bytes += $size;
        }

        return $chunks;
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @return array<int, stdClass>
     */
    private static function byId(Builder $query): array
    {
        $rows = [];
        foreach ($query->toBase()->get() as $row) {
            /** @var stdClass $row */
            $rows[Cast::int($row->id)] = $row;
        }

        return $rows;
    }
}
