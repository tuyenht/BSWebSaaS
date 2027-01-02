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
use App\Modules\Cms\Support\ContentBlockMediaReconciler;
use App\Modules\Cms\Support\EntryCover;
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
 * language version as an HTML file, and the same rows as a machine reads them (SiteExportData), made from the same
 * reading.
 *
 *  - Batches of BATCH items in id order, each read in one short transaction of the website's context (RLS
 *    and the site scope); their long texts in chunks of at most CHUNK_BYTES, each a short transaction too.
 *    No transaction is open while a file is written. The number of queries of a batch does not depend on
 *    how many items it holds.
 *  - Everything not in the Trash, drafts included and marked with their state, in every language.
 *  - The text of a body is every text and every address its blocks hold (SiteExportBlocks: written text and
 *    layouts alike, a block hidden from visitors too, since it is still the website's own). A shared block
 *    is written once, in a folder of its own; the page that shows it does not repeat it.
 *  - Every picture the texts and covers name is in the list of addresses, one that lies in the Trash too: the
 *    text still names it. Stored formatted text goes out as it is, so each page forbids scripts (POLICY);
 *    only a `<meta>` in it is written as words, since no policy keeps one from leading the reader elsewhere.
 *  - Nothing internal leaves: no database id, no email, no member but the author's display name.
 *
 * @phpstan-import-type Facts from SiteExportData
 */
final class SiteExportContent
{
    private const int BATCH = 50;

    /** Long texts read at once: a body holds at most ValidPageJson::MAX_BYTES, so a chunk holds one at least. */
    private const int CHUNK_BYTES = 2_097_152;

    /** One attribute as a browser reads it: its name, then its value, quoted or not. */
    private const string ATTRIBUTE = '[\s/]*+([^\s/>][^\s/>=]*+)(?:\s*+=\s*+(?|"([^"]*+)"|\'([^\']*+)\'|([^\s>"\'][^\s>]*+)))?+';

    /**
     * One picture tag, a `>` inside a quoted value included. One that never ends is found too, without its
     * `>`: a pattern that failed there would read the rest of the text again for each.
     */
    private const string IMG = '~<img(?=[\s/>])(?:'.self::ATTRIBUTE.')*+[\s/]*+>?+~i';

    /** A text stored before texts were cleaned may hold a script, which must not run in a file opened from disk. */
    private const string POLICY = "default-src 'none'; img-src http: https: data:; media-src http: https:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'";

    public function __construct(
        private readonly Tenancy $tenancy,
        private readonly SiteExportBlocks $blocks,
        private readonly EntryProseBody $prose,
        private readonly MediaUrlResolver $urls,
        private readonly SiteTime $time,
        private readonly SiteExportData $data,
    ) {}

    /**
     * The whole file of an export of the content: everything, and the read-me that says so.
     *
     * @return array<string, int> items by kind
     */
    public function write(int $siteId, string $format, string $locale, SiteExportFile $file): array
    {
        $named = new SiteExportNamed;
        ['counts' => $counts, 'unread' => $unread] = $this->gather($siteId, $format, $locale, $file, $named);
        if ($format === SiteExport::ARCHIVE) {
            $this->data->finish($siteId, SiteExport::CONTENT, 1, true, 0, $file, $named);
        }
        $lines = $this->about($siteId, $locale, $format === SiteExport::ARCHIVE, $counts, $unread, [self::word('readme_pictures', $locale)]);
        $file->text(self::word('readme_name', $locale).'.txt', self::readme($lines));

        return $counts;
    }

    /**
     * Everything but the read-me and the end of the machine's part (SiteExportData::finish()), which waits for what
     * $named holds.
     *
     * @return array{counts: array<string, int>, unread: bool} items by kind; whether a block could not be read
     */
    public function gather(int $siteId, string $format, string $locale, SiteExportFile $file, SiteExportNamed $named): array
    {
        $texts = $format === SiteExport::ARCHIVE;
        if ($texts) {
            $this->data->begin($file, 1, true);
        }
        $counts = [];
        $unread = false;
        $file->row($this->table('pictures', $locale), $this->head('pictures', $locale));
        foreach (['pages', 'posts', 'products'] as $kind) {
            $file->row($this->table($kind, $locale), $this->head($kind, $locale));
            $counts[$kind] = $this->items($siteId, $kind, $locale, $texts, $file, $named, $unread);
        }
        $file->row($this->table('categories', $locale), $this->head('categories', $locale));
        $counts['categories'] = $this->categories($siteId, $locale, $file);
        $this->sharedBlocks($siteId, $locale, $texts, $file, $named, $unread);
        if ($texts) {
            $unread = $this->data->categories($siteId, $file, $named) || $unread;
        }

        return ['counts' => $counts, 'unread' => $unread];
    }

    private function items(int $siteId, string $kind, string $locale, bool $texts, SiteExportFile $file, SiteExportNamed $named, bool &$unread): int
    {
        $count = 0;
        $after = 0;
        do {
            $file->check();
            $batch = $this->tenancy->enter($siteId, fn (): array => $this->batch($siteId, $kind, $after, $texts ? $named : null));
            $count += count($batch['items']);
            $names = [];
            $sizes = [];
            foreach ($batch['versions'] as $id => $version) {
                $item = $batch['items'][Cast::int($version->item_id)];
                $names[$id] = $texts ? $file->name(self::word('texts', $locale).'/'.self::word('file_'.$kind, $locale).'/'.self::folder($version->locale), Cast::string($version->slug), 'html') : '';
                $sizes[$id] = Cast::int($version->size);
                $file->row($this->table($kind, $locale), $this->line($kind, $locale, $item, $version, $names[$id], $batch));
            }
            $this->pictureRows($kind, $locale, $batch['pictures'], $batch['slugs'], $file);
            if ($texts) {
                $this->texts($siteId, $kind, $locale, $batch, $names, $sizes, $file, $named, $unread);
            }
            $after = $batch['items'] === [] ? $after : (int) array_key_last($batch['items']);
        } while (count($batch['items']) === self::BATCH);

        return $count;
    }

    /**
     * The long texts of a batch, each to its file; an outside picture one of them shows joins the list. An item goes
     * to the machine's part with its last version, so no more than one waits for the next chunk.
     *
     * @param  array{items: array<int, stdClass>, versions: array<int, stdClass>, pictures: array<int, list<string>>, slugs: array<int, string>, authors: array<int, string>, facts: Facts, ...}  $batch
     * @param  array<int, string>  $names
     * @param  array<int, int>  $sizes
     */
    private function texts(int $siteId, string $kind, string $locale, array $batch, array $names, array $sizes, SiteExportFile $file, SiteExportNamed $named, bool &$unread): void
    {
        $listed = $batch['pictures'];
        $left = array_count_values(array_map(static fn (stdClass $version): int => Cast::int($version->item_id), $batch['versions']));
        foreach (array_diff_key($batch['items'], $left) as $item) {
            $this->data->item($kind, $item, [], $batch['facts'], $batch['authors'], $file);
        }
        $made = [];
        foreach (self::chunks($sizes) as $ids) {
            $file->check();
            $locales = array_map(static fn (int $id): string => Cast::string($batch['versions'][$id]->locale), array_combine($ids, $ids));
            $bodies = $this->tenancy->enter($siteId, fn (): array => $this->bodies($siteId, $kind, $locales, $named));
            $unread = $unread || $bodies['unread'];
            foreach ($bodies['htmls'] as $id => $html) {
                $version = $batch['versions'][$id];
                $item = Cast::int($version->item_id);
                $outside = array_values(array_diff($bodies['outside'][$id], $listed[$item] ?? []));
                $listed[$item] = [...$listed[$item] ?? [], ...$outside];
                $this->pictureRows($kind, $locale, [$item => $outside], $batch['slugs'], $file);
                $file->text($names[$id], self::page(Cast::string($version->locale), Cast::string($version->title), $html));
            }
            unset($bodies['htmls']);
            foreach ($ids as $id) {
                $version = $batch['versions'][$id];
                $item = Cast::int($version->item_id);
                // one deleted since the batch was read has no text any more
                if (array_key_exists($id, $bodies['stored'])) {
                    $made[$item][Cast::string($version->locale)] = $this->data->version($kind, $version, $bodies['stored'][$id], $bodies['media'] + $batch['facts']['media']);
                }
                if (--$left[$item] === 0) {
                    $this->data->item($kind, $batch['items'][$item], $made[$item] ?? [], $batch['facts'], $batch['authors'], $file);
                    unset($made[$item]);
                }
            }
        }
    }

    /**
     * @param  array<int, list<string>>  $pictures  item id => addresses
     * @param  array<int, string>  $slugs
     */
    private function pictureRows(string $kind, string $locale, array $pictures, array $slugs, SiteExportFile $file): void
    {
        foreach ($pictures as $item => $addresses) {
            foreach ($addresses as $address) {
                $file->row($this->table('pictures', $locale), self::cells([self::word('file_'.$kind, $locale), $slugs[$item] ?? '', $address]));
            }
        }
    }

    /**
     * One batch, without its long texts; with $named, what only the machine's part says of it too (`facts`).
     *
     * @return array{items: array<int, stdClass>, versions: array<int, stdClass>, terms: array<int, array<string, array<string, list<string>>>>, authors: array<int, string>, pictures: array<int, list<string>>, covers: array<int, string>, slugs: array<int, string>, zone: string, facts: Facts}
     */
    private function batch(int $siteId, string $kind, int $after, ?SiteExportNamed $named): array
    {
        $product = $kind === 'products';
        $query = $product
            ? Product::query()->select(['id', 'status', 'published_at', 'sku', 'price', 'sale_price', 'stock'])
            : Entry::query()->where('type', $kind === 'pages' ? 'page' : 'post')->select(['id', 'status', 'published_at', 'author_id', 'cover_media_id'])->selectRaw("meta->>'image_url' as old_cover");
        if ($named !== null) {
            $query->addSelect($product
                ? ['ulid', 'expires_at', 'sale_starts_at', 'sale_ends_at', 'is_featured', 'is_bestseller']
                : ['ulid', 'expires_at', 'type', 'page_kind', 'parent_id', 'position', 'template_override']);
            $query->selectRaw($product ? "meta->'videos' as videos" : "meta->'frame' as frame, meta->'facts' as facts, meta->'badge' as badge, meta->>'display_date' as display_date");
        }
        $items = self::byId($query->where('site_id', $siteId)->where('id', '>', $after)->orderBy('id')->limit(self::BATCH));
        $ids = array_keys($items);
        $empty = ['items' => $items, 'versions' => [], 'terms' => [], 'authors' => [], 'pictures' => [], 'covers' => [], 'slugs' => [], 'zone' => $this->time->zone(), 'facts' => SiteExportData::NO_FACTS];
        if ($ids === []) {
            return $empty;
        }

        $versions = self::byId($product
            ? ProductTranslation::query()->where('site_id', $siteId)->whereIn('product_id', $ids)->orderBy('product_id')->orderBy('locale')
                ->selectRaw('id, product_id as item_id, locale, name as title, slug, summary as excerpt, seo_title, seo_description, null as author_name, null as status, coalesce(octet_length(description), 0) as size')
            : EntryTranslation::query()->where('site_id', $siteId)->whereIn('entry_id', $ids)->orderBy('entry_id')->orderBy('locale')
                ->selectRaw('id, entry_id as item_id, locale, title, slug, excerpt, seo_title, seo_description, author_name, status, og_image_id, cover_alt, focus_keyword, octet_length(body::text) as size'));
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
        $gallery = [];
        if ($product) {
            foreach (DB::table('product_images')->where('site_id', $siteId)->whereIn('product_id', $ids)->orderBy('position')->orderBy('id')->get(['product_id', 'media_id']) as $row) {
                $used[Cast::int($row->product_id)][] = Cast::int($row->media_id);
                $covers[Cast::int($row->product_id)] ??= Cast::int($row->media_id);
            }
            $gallery = $used;
        } else {
            foreach ($items as $id => $item) {
                if ($item->cover_media_id !== null) {
                    $used[$id][] = $covers[$id] = Cast::int($item->cover_media_id);
                }
            }
        }
        $address = $this->addresses($siteId, $product ? 'product' : 'entry', $ids, $used);
        $covers = array_map(static fn (int $id): string => $address[$id] ?? '', $covers);
        $pictures = self::addressesOf($used, $address);
        foreach ($product ? [] : $items as $id => $item) {
            // the older way to name a cover, read as every page reads it: only while no file is named
            $old = $item->cover_media_id === null ? EntryCover::metaValue(['image_url' => $item->old_cover]) : '';
            if (self::isAddress($old)) {
                $covers[$id] = $old;
                $pictures[$id] = array_values(array_unique([$old, ...$pictures[$id] ?? []]));
            }
        }

        $authors = [];
        $authorIds = $product ? [] : array_values(array_unique(array_filter(array_map(static fn (stdClass $item): int => Cast::int($item->author_id), $items))));
        foreach ($authorIds === [] ? [] : User::query()->whereIn('id', $authorIds)->toBase()->get(['id', 'name']) as $user) {
            $authors[Cast::int($user->id)] = Cast::string($user->name);
        }

        $facts = $named === null ? SiteExportData::NO_FACTS : $this->data->facts($siteId, $kind, $items, $versions, $gallery, $named);

        return [...$empty, 'versions' => $versions, 'terms' => $terms, 'authors' => $authors, 'pictures' => $pictures, 'covers' => $covers, 'slugs' => $slugs, 'facts' => $facts];
    }

    /**
     * The addresses of the library pictures these owners use: $used, to which those of the usage index are
     * added. Two queries, whatever the number of owners; the Trash included.
     *
     * @param  list<int>  $ids
     * @param  array<int, list<int>>  $used  owner id => media ids
     * @return array<int, string> media id => address
     */
    private function addresses(int $siteId, string $owner, array $ids, array &$used): array
    {
        foreach (DB::table('mediables')->where('site_id', $siteId)->where('mediable_type', $owner)->whereIn('mediable_id', $ids)->orderBy('id')->get(['mediable_id', 'media_id']) as $row) {
            $used[Cast::int($row->mediable_id)][] = Cast::int($row->media_id);
        }
        $address = [];
        $wanted = array_values(array_unique(array_merge([], ...array_values($used))));
        foreach (Media::withTrashed()->where('site_id', $siteId)->whereIn('id', $wanted)->toBase()->get(['id', 'storage_key']) as $media) {
            $address[Cast::int($media->id)] = $this->urls->fileUrl(Cast::string($media->storage_key));
        }

        return $address;
    }

    /**
     * @param  array<int, list<int>>  $used  owner id => media ids
     * @param  array<int, string>  $address  media id => address
     * @return array<int, list<string>> owner id => addresses, each once
     */
    private static function addressesOf(array $used, array $address): array
    {
        return array_map(static fn (array $mediaIds): array => array_values(array_unique(array_filter(array_map(static fn (int $id): string => $address[$id] ?? '', $mediaIds)))), $used);
    }

    private static function isAddress(string $value): bool
    {
        return preg_match('~\Ahttps?://\S+\z~i', $value) === 1;
    }

    /**
     * The long texts of these versions as HTML, pictures at their address; the outside pictures each
     * shows; whether a block was met that cannot be read; the same texts as they are stored, and the ulids of the
     * files of the library those name.
     *
     * @param  array<int, string>  $locales  version id => language
     * @return array{htmls: array<int, string>, outside: array<int, list<string>>, unread: bool, stored: array<int, array<array-key, mixed>|string|null>, media: array<int, string>}
     */
    private function bodies(int $siteId, string $kind, array $locales, SiteExportNamed $named): array
    {
        $ids = array_keys($locales);
        $unread = false;
        if ($kind === 'products') {
            $htmls = [];
            $stored = [];
            foreach (ProductTranslation::query()->where('site_id', $siteId)->whereIn('id', $ids)->toBase()->get(['id', 'description']) as $row) {
                $htmls[Cast::int($row->id)] = Cast::string($row->description);
                $stored[Cast::int($row->id)] = is_string($row->description) ? $row->description : null;
            }
            $media = $this->data->lookup($siteId, [], $htmls, $named);
        } else {
            $query = $kind === 'blocks' ? ContentBlockTranslation::query() : EntryTranslation::query();
            $stored = [];
            foreach ($query->where('site_id', $siteId)->whereIn('id', $ids)->toBase()->get(['id', 'body']) as $row) {
                $stored[Cast::int($row->id)] = Cast::arr(json_decode(Cast::string($row->body), true));
            }
            ['htmls' => $htmls, 'unread' => $unread] = $this->blocks->htmls($siteId, $stored, $locales);
            $media = $this->data->lookup($siteId, array_map(static fn (array $body): array => Cast::arr($body['blocks'] ?? null), $stored), [], $named);
        }

        return ['htmls' => $this->addressed($htmls), 'outside' => array_map(self::outside(...), $htmls), 'unread' => $unread, 'stored' => $stored, 'media' => $media];
    }

    /** @return list<string> the pictures a stored text shows by an address of their own */
    private static function outside(string $html): array
    {
        $addresses = [];
        preg_match_all(self::IMG, $html, $tags);
        foreach ($tags[0] as $tag) {
            preg_match_all('~\G'.self::ATTRIBUTE.'~', $tag, $attributes, PREG_SET_ORDER, strlen('<img'));
            // the first one counts, as in a browser
            $src = array_find($attributes, static fn (array $attribute): bool => strcasecmp($attribute[1], 'src') === 0);
            $addresses[] = str_ends_with($tag, '>') ? trim(html_entity_decode($src[2] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        }

        return array_values(array_unique(array_filter($addresses, self::isAddress(...))));
    }

    /**
     * Library pictures named by id → their address, for all the texts in one lookup; the ids go. A picture
     * with an address of its own stays as it is stored.
     *
     * @param  array<int, string>  $htmls
     * @return array<int, string>
     */
    private function addressed(array $htmls): array
    {
        $tags = [];
        $marked = preg_replace_callback(self::IMG, static function (array $match) use (&$tags): string {
            if (! str_ends_with($match[0], '>') || preg_match('~\sdata-media-id\s*=~i', $match[0]) !== 1) {
                return $match[0];
            }
            $tags[] = $match[0];

            return "<\0".(count($tags) - 1).'>';
        }, $htmls) + $htmls;   // a text the pattern gives up on (a tag of 100,000s of attributes) stays as stored
        $shown = $this->prose->allForEditor($tags);

        return preg_replace_callback("~<\0(\d+)>~", static fn (array $match): string => $shown[(int) $match[1]] ?? '', $marked);
    }

    private function categories(int $siteId, string $locale, SiteExportFile $file): int
    {
        $count = 0;
        $after = 0;
        do {
            $file->check();
            [$terms, $names, $versions, $pictures] = $this->tenancy->enter($siteId, function () use ($siteId, $after): array {
                $terms = self::byId(Taxonomy::query()->where('site_id', $siteId)->where('id', '>', $after)->orderBy('id')->limit(self::BATCH)->select(['id', 'vocabulary', 'parent_id']));
                $parents = array_values(array_unique(array_filter(array_map(static fn (stdClass $term): int => Cast::int($term->parent_id), $terms))));
                $names = [];
                foreach (TaxonomyTranslation::query()->where('site_id', $siteId)->whereIn('taxonomy_id', $parents)->toBase()->get(['taxonomy_id', 'locale', 'name']) as $row) {
                    $names[Cast::int($row->taxonomy_id)][Cast::string($row->locale)] = Cast::string($row->name);
                }
                $versions = TaxonomyTranslation::query()->where('site_id', $siteId)->whereIn('taxonomy_id', array_keys($terms))->orderBy('taxonomy_id')->orderBy('locale')
                    ->toBase()->get(['taxonomy_id', 'locale', 'name', 'slug', 'description', 'seo_title', 'seo_description'])->all();

                $used = [];
                $address = $terms === [] ? [] : $this->addresses($siteId, 'taxonomy', array_keys($terms), $used);

                return [$terms, $names, $versions, self::addressesOf($used, $address)];
            });
            $slugs = [];
            foreach ($versions as $row) {
                $term = $terms[Cast::int($row->taxonomy_id)];
                $slugs[Cast::int($row->taxonomy_id)] ??= Cast::string($row->slug);
                $file->row($this->table('categories', $locale), self::cells([
                    $row->name, $row->slug, $row->locale,
                    self::word('vocabulary_'.match ($term->vocabulary) {
                        'post_cat' => 'post', 'product_cat' => 'product', Taxonomy::TAG => 'tag', default => 'other'
                    }, $locale),
                    $term->parent_id === null ? '' : ($names[Cast::int($term->parent_id)][Cast::string($row->locale)] ?? ''),
                    $row->description, $row->seo_title, $row->seo_description,
                ]));
            }
            $this->pictureRows('categories', $locale, $pictures, $slugs, $file);
            $count += count($terms);
            $after = $terms === [] ? $after : (int) array_key_last($terms);
        } while (count($terms) === self::BATCH);

        return $count;
    }

    private function sharedBlocks(int $siteId, string $locale, bool $texts, SiteExportFile $file, SiteExportNamed $named, bool &$unread): void
    {
        $after = 0;
        do {
            $file->check();
            $batch = $this->tenancy->enter($siteId, function () use ($siteId, $texts, $after): array {
                $items = self::byId(ContentBlock::query()->where('site_id', $siteId)->where('id', '>', $after)->orderBy('id')->limit(self::BATCH)->select(['id', 'ulid', 'key', 'name', 'region', 'status']));
                $ids = array_keys($items);
                $used = [];
                $address = $ids === [] ? [] : $this->addresses($siteId, ContentBlockMediaReconciler::OWNER, $ids, $used);
                $versions = $ids === [] || ! $texts ? [] : self::byId(ContentBlockTranslation::query()->where('site_id', $siteId)->whereIn('content_block_id', $ids)->orderBy('content_block_id')->orderBy('locale')
                    ->selectRaw('id, content_block_id as item_id, locale, octet_length(body::text) as size'));

                return [
                    'items' => $items, 'versions' => $versions, 'pictures' => self::addressesOf($used, $address),
                    'slugs' => array_map(static fn (stdClass $item): string => Str::slug(Cast::string($item->name)), $items),
                    'authors' => [], 'facts' => SiteExportData::NO_FACTS,
                ];
            });
            $names = [];
            $sizes = [];
            foreach ($batch['versions'] as $id => $version) {
                $item = Cast::int($version->item_id);
                $version->title = $batch['items'][$item]->name;
                $names[$id] = $file->name(self::word('texts', $locale).'/'.self::word('file_blocks', $locale).'/'.self::folder($version->locale), $batch['slugs'][$item], 'html');
                $sizes[$id] = Cast::int($version->size);
            }
            $this->pictureRows('blocks', $locale, $batch['pictures'], $batch['slugs'], $file);
            if ($texts) {
                $this->texts($siteId, 'blocks', $locale, $batch, $names, $sizes, $file, $named, $unread);
            }
            $after = $batch['items'] === [] ? $after : (int) array_key_last($batch['items']);
        } while (count($batch['items']) === self::BATCH);
    }

    /**
     * @param  array{terms: array<int, array<string, array<string, list<string>>>>, authors: array<int, string>, covers: array<int, string>, zone: string, ...}  $batch
     * @return list<string>
     */
    private function line(string $kind, string $locale, stdClass $item, stdClass $version, string $name, array $batch): array
    {
        $id = Cast::int($item->id);
        $terms = $batch['terms'][$id][Cast::string($version->locale)] ?? [];
        // a published page or post shows the languages published themselves; a product's have no state of their own
        $own = Cast::string($version->status, 'published');
        $waits = $item->status === 'published' && $own !== 'published';
        $published = $waits ? null : Cast::stringOrNull($item->published_at);
        $first = [$version->title, $version->slug, $version->locale, self::word('state_'.($waits ? $own : Cast::string($item->status)), $locale)];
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

    /**
     * The lines of the read-me of a file that holds the content.
     *
     * @param  array<string, int>  $counts
     * @param  list<string>  $pictures  what it says of the pictures
     * @param  string  $title  what the whole export is
     * @return list<string>
     */
    public function about(int $siteId, string $locale, bool $texts, array $counts, bool $unread, array $pictures, string $title = 'readme_title'): array
    {
        return [
            self::word($title, $locale, ['time' => $this->madeAt($siteId)]),
            '',
            self::word('readme_counts', $locale, $counts),
            self::word('readme_tables', $locale),
            self::word($texts ? 'readme_texts' : 'readme_no_texts', $locale),
            ...$texts ? [self::word('readme_data', $locale, ['folder' => SiteExportData::folder(1)])] : [],
            ...$pictures,
            ...$unread ? [self::word('readme_unread', $locale)] : [],
            self::word('readme_left_out', $locale),
        ];
    }

    /** @param  list<string>  $lines */
    public static function readme(array $lines): string
    {
        return "\u{FEFF}".implode("\r\n", [...$lines, '']);
    }

    /** Now, in the website's time zone. */
    public function madeAt(int $siteId): string
    {
        return $this->tenancy->enter($siteId, fn (): string => $this->time->now()->format('Y-m-d H:i'));
    }

    private static function page(string $locale, string $title, string $html): string
    {
        return '<!doctype html>'."\n".'<html lang="'.e($locale).'">'."\n".'<head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="'.self::POLICY.'"><title>'.e($title).'</title></head>'."\n".'<body>'."\n".'<h1>'.e($title).'</h1>'."\n".str_ireplace('<meta', '&lt;meta', $html)."\n".'</body>'."\n".'</html>'."\n";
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

    /**
     * A word or a line of the file, in its language.
     *
     * @param  array<string, int|string>  $replace
     */
    public static function word(string $key, string $locale, array $replace = []): string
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
    public static function chunks(array $sizes): array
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
