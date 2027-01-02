<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Catalog\Support\ProductVideos;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Support\DisplayDate;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Support\JobFacts;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Rendering\LayoutSlots;
use App\Modules\Theme\Rendering\PageFrame;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The part of an archive that a machine reads: the folder folder(), lists of one JSON object a line, a manifest that
 * says what each list holds, and its seal (SiteExportSignature). SiteExportContent and SiteExportLibrary read the
 * website and hand over what they read.
 *
 *  - Every row is named by its public ulid, in bodies too (SiteExportLabels). A ulid is a label inside the file: a
 *    category that has none yet (`cms:fill-ulids`) is written without one, and nothing can name it.
 *  - Categories come after their parent. All else comes in no order a reader may rely on (`position` says where an
 *    item stands), a page's parent after it too: a reader makes the pages first and sets their parents after.
 *  - The Trash stays out, but a file of the library that something names is described from there too, marked so.
 *  - `media` describes each file once: when it is packed, or else at the end, when something here named it. What
 *    is said of a packed file's bytes was measured on them; of another one the library's word is given, or none
 *    when it never read the file itself (size 0: EnsureMediaFromKey).
 *  - The manifest says whether more files of the export follow (`last`), and how many pictures of the library this
 *    one should hold and does not (`not_taken`), so that a reader can tell when something is missing.
 *  - Nothing internal leaves: no database id, no person but the author's display name, no state of the work on an
 *    item, and of the open `meta` columns only the keys named here. What is added must keep to that.
 *  - A change that an older reader would misread takes a new FORMAT.
 *
 * Every query names the website beside its scope, and their number does not depend on how many items a batch holds.
 *
 * @phpstan-type Facts array{media: array<int, string>, terms: array<int, list<array{ulid: string, position: int}>>, parents: array<int, string>, documents: array<int, array<string, mixed>>, gallery: array<int, list<int>>}
 */
final readonly class SiteExportData
{
    /** The version of the whole part. */
    public const int FORMAT = 1;

    /** What the file is, for whoever reads one back. */
    public const string KIND = 'website-export';

    /** Names inside folder(), the same in every language. */
    public const string MANIFEST = 'manifest.json';

    public const string SIGNATURE = 'signature.txt';

    public const string MEDIA = 'media.ndjson';

    public const string CATEGORIES = 'categories.ndjson';

    public const string BLOCKS = 'blocks.ndjson';

    public const string PRODUCTS = 'products.ndjson';

    public const string ENTRIES = 'entries.ndjson';

    public const string MENUS = 'menus.ndjson';

    /** facts() of a batch that names nothing beside its texts. */
    public const array NO_FACTS = ['media' => [], 'terms' => [], 'parents' => [], 'documents' => [], 'gallery' => []];

    /** Categories read at once, as SiteExportContent reads the other kinds. */
    private const int BATCH = 50;

    /** Files or menus described at once: short lines. */
    private const int LINES = 500;

    /** Further from the top than any category lies: where a broken tree stops being followed. */
    private const int DEEPEST = 100;

    public function __construct(
        private Tenancy $tenancy,
        private SiteExportLabels $labels,
        private SiteExportSignature $signature,
        private MediaUrlResolver $urls,
        private SiteLocale $locales,
    ) {}

    /** The folder of the how manieth file of an export, each its own: files unpacked into one place keep apart. */
    public static function folder(int $part): string
    {
        return $part === 1 ? 'data' : 'data-'.$part;
    }

    /** Begin the lists of file $part of an export, which holds the content ($content), or pictures alone. */
    public function begin(SiteExportFile $file, int $part, bool $content): void
    {
        foreach ($content ? [self::MEDIA, self::CATEGORIES, self::BLOCKS, self::PRODUCTS, self::ENTRIES, self::MENUS] : [self::MEDIA] as $list) {
            $file->list($list, self::folder($part).'/'.$list);
        }
    }

    /**
     * What the rows of one batch name, beside their long texts. In the website's context.
     *
     * @param  array<int, stdClass>  $items
     * @param  array<int, stdClass>  $versions
     * @param  array<int, list<int>>  $gallery  product id => media ids, in order
     * @return Facts
     */
    public function facts(int $siteId, string $kind, array $items, array $versions, array $gallery, SiteExportNamed $named): array
    {
        $facts = [...self::NO_FACTS, 'gallery' => $gallery];
        $ids = array_keys($items);
        $product = $kind === 'products';
        $pivot = $product ? 'product_taxonomies' : 'entry_taxonomies';
        $owner = $product ? 'product_id' : 'entry_id';
        $terms = DB::table($pivot)->join('taxonomies', 'taxonomies.id', '=', $pivot.'.taxonomy_id')
            ->where($pivot.'.site_id', $siteId)->where('taxonomies.site_id', $siteId)->whereIn($pivot.'.'.$owner, $ids)->whereNotNull('taxonomies.ulid')
            ->orderBy($pivot.'.position')->orderBy('taxonomies.id')->get([$pivot.'.'.$owner.' as item_id', 'taxonomies.ulid', $pivot.'.position']);
        foreach ($terms as $term) {
            $facts['terms'][Cast::int($term->item_id)][] = ['ulid' => Cast::string($term->ulid), 'position' => Cast::int($term->position)];
        }

        $files = array_merge([], ...array_values($gallery));
        if (! $product) {
            foreach ($items as $item) {
                $files[] = Cast::int($item->cover_media_id);
            }
            foreach ($versions as $version) {
                $files[] = Cast::int($version->og_image_id);
            }
            $parents = array_unique(array_filter(array_map(static fn (stdClass $item): int => Cast::int($item->parent_id), $items)));
            foreach ($parents === [] ? [] : Entry::query()->where('site_id', $siteId)->whereIn('id', $parents)->toBase()->get(['id', 'ulid']) as $parent) {
                $facts['parents'][Cast::int($parent->id)] = Cast::string($parent->ulid);
            }
        }
        if ($kind === 'posts') {
            $facts['documents'] = $this->documents($siteId, $ids, $files);
        }
        $facts['media'] = $this->files($siteId, $files, [], [], $named);

        return $facts;
    }

    /**
     * What these block lists and formatted texts name, each file of the library by its id; noted in $named. In the
     * website's context.
     *
     * @param  iterable<array<array-key, mixed>>  $lists
     * @param  iterable<string>  $htmls
     * @return array<int, string> media id => ulid
     */
    public function lookup(int $siteId, iterable $lists, iterable $htmls, SiteExportNamed $named): array
    {
        $refs = $this->labels->refs($lists, $htmls);
        foreach ($refs['menus'] as $menu) {
            $named->menu($menu);
        }

        return $this->files($siteId, $refs['ids'], $refs['ulids'], $refs['keys'], $named);
    }

    /**
     * One language version of an item.
     *
     * @param  array<array-key, mixed>|string|null  $text  its long text as stored: a body, or a product's description
     * @param  array<int, string>  $media  media id => ulid (lookup() and facts())
     * @return array<string, mixed>
     */
    public function version(string $kind, stdClass $version, array|string|null $text, array $media): array
    {
        $body = is_array($text) ? $this->body($text, $media) : null;
        $seo = static fn (): array => ['seo_title' => Cast::stringOrNull($version->seo_title), 'seo_description' => Cast::stringOrNull($version->seo_description)];

        return match ($kind) {
            'blocks' => ['body' => $body],
            'products' => [
                'name' => Cast::string($version->title), 'slug' => Cast::string($version->slug), 'summary' => Cast::stringOrNull($version->excerpt),
                'description' => is_string($text) ? SiteExportLabels::html($text, self::ulid($media), product: true) : null, ...$seo(),
            ],
            default => [
                'title' => Cast::string($version->title), 'slug' => Cast::string($version->slug), 'excerpt' => Cast::stringOrNull($version->excerpt),
                'status' => Cast::string($version->status), 'author_name' => Cast::stringOrNull($version->author_name), ...$seo(),
                'focus_keyword' => Cast::stringOrNull($version->focus_keyword), 'cover_alt' => Cast::stringOrNull($version->cover_alt), 'og_image' => self::named($media, $version->og_image_id), 'body' => $body,
            ],
        };
    }

    /**
     * Write one item with its versions.
     *
     * @param  array<string, array<string, mixed>>  $versions  by language
     * @param  Facts  $facts
     * @param  array<int, string>  $authors  user id => display name
     */
    public function item(string $kind, stdClass $item, array $versions, array $facts, array $authors, SiteExportFile $file): void
    {
        $id = Cast::int($item->id);
        $ulid = Cast::string($item->ulid);
        $last = ['versions' => (object) $versions];
        $state = $kind === 'blocks' ? [] : [
            'status' => Cast::string($item->status), 'published_at' => self::moment($item->published_at), 'expires_at' => self::moment($item->expires_at),
        ];
        [$list, $record] = match ($kind) {
            'blocks' => [self::BLOCKS, ['ulid' => $ulid, 'key' => Cast::string($item->key), 'name' => Cast::string($item->name), 'region' => Cast::string($item->region), 'status' => Cast::string($item->status)]],
            'products' => [self::PRODUCTS, [
                'ulid' => $ulid, ...$state, 'sku' => Cast::stringOrNull($item->sku), 'price' => self::number($item->price), 'sale_price' => self::number($item->sale_price),
                'sale_starts_at' => self::moment($item->sale_starts_at), 'sale_ends_at' => self::moment($item->sale_ends_at), 'stock' => self::number($item->stock),
                'is_featured' => Cast::bool($item->is_featured), 'is_bestseller' => Cast::bool($item->is_bestseller),
                'gallery' => array_values(array_filter(array_map(static fn (int $media): ?string => self::named($facts['media'], $media), $facts['gallery'][$id] ?? []))),
                'terms' => $facts['terms'][$id] ?? [], 'videos' => ProductVideos::clean(self::decoded($item->videos)),
            ]],
            default => [self::ENTRIES, [
                'ulid' => $ulid, 'type' => Cast::string($item->type), 'page_kind' => Cast::stringOrNull($item->page_kind), 'parent' => $facts['parents'][Cast::int($item->parent_id)] ?? null,
                ...$state, 'position' => Cast::int($item->position), 'template' => Cast::stringOrNull($item->template_override),
                'cover' => self::named($facts['media'], $item->cover_media_id), 'old_cover' => $item->cover_media_id === null ? $this->oldCover($item->old_cover) : null,
                'author' => $authors[Cast::int($item->author_id)] ?? null, 'terms' => $facts['terms'][$id] ?? [],
                'meta' => (object) self::meta($item), 'document' => $facts['documents'][$id] ?? null,
            ]],
        };
        $file->record($list, SiteExportFile::line([...$record, ...$last]));
    }

    /** Write every category and tag, each after its parent; whether a block of their own slots could not be read. */
    public function categories(int $siteId, SiteExportFile $file, SiteExportNamed $named): bool
    {
        $unread = false;
        foreach (array_chunk($this->tree($siteId), self::BATCH) as $ids) {
            $file->check();
            [$terms, $versions, $media] = $this->tenancy->enter($siteId, fn (): array => $this->terms($siteId, $ids, $named));
            $sizes = array_map(static fn (stdClass $term): int => Cast::int($term->size), $terms);
            foreach (SiteExportContent::chunks($sizes) as $chunk) {
                $file->check();
                $held = array_values(array_filter($chunk, static fn (int $id): bool => $sizes[$id] > 0));
                [$slots, $shown] = $held === [] ? [[], []] : $this->tenancy->enter($siteId, fn (): array => $this->slots($siteId, $held, $named));
                foreach ($chunk as $id) {
                    $term = $terms[$id];
                    $file->record(self::CATEGORIES, SiteExportFile::line([
                        'ulid' => Cast::stringOrNull($term->ulid), 'vocabulary' => Cast::string($term->vocabulary), 'parent' => Cast::stringOrNull($term->parent), 'position' => Cast::int($term->position),
                        'cover' => self::named($media, $term->cover_media_id), 'list_template' => Cast::stringOrNull($term->list_template), 'detail_template' => Cast::stringOrNull($term->detail_template),
                        'layout_blocks' => (object) $this->layout($slots[$id] ?? [], $shown, $unread), 'versions' => (object) ($versions[$id] ?? []),
                    ]));
                }
            }
        }

        return $unread;
    }

    /** Describe a file of the library that has just been packed as $path, of $bytes that give $sha256. */
    public function packed(stdClass $media, string $path, int $bytes, string $sha256, SiteExportFile $file, SiteExportNamed $named): void
    {
        $file->promise(-$named->described(Cast::int($media->id)));
        $file->record(self::MEDIA, $this->line($media, $path, $bytes, $sha256));
    }

    /**
     * Describe what was named and not packed, then write the manifest and its seal. The last thing written to the lists.
     *
     * @param  string  $scope  what the whole export holds (SiteExport::SCOPES)
     * @param  int  $part  which file of it this is, from 1
     * @param  bool  $last  whether no other file follows
     * @param  int  $notTaken  the pictures this file should hold and does not
     */
    public function finish(int $siteId, string $scope, int $part, bool $last, int $notTaken, SiteExportFile $file, SiteExportNamed $named): void
    {
        foreach (array_chunk($named->files(), self::LINES) as $ids) {
            $file->check();
            $rows = $this->tenancy->enter($siteId, fn (): array => $this->media($siteId)->whereIn('id', $ids)->orderBy('id')->toBase()->get()->all());
            foreach ($ids as $id) {
                $file->promise(-$named->described($id));
            }
            foreach ($rows as $media) {
                $file->record(self::MEDIA, $this->unpacked($media));
            }
        }
        foreach (array_chunk($named->menus(), self::LINES) as $ulids) {
            $menus = $this->tenancy->enter($siteId, fn (): array => Menu::query()->where('site_id', $siteId)->whereIn('ulid', $ulids)->orderBy('id')->toBase()->get(['ulid', 'handle'])->all());
            foreach ($menus as $menu) {
                $file->record(self::MENUS, SiteExportFile::line(['ulid' => Cast::string($menu->ulid), 'handle' => Cast::string($menu->handle)]));
            }
        }

        [$default, $locales] = $this->tenancy->enter($siteId, fn (): array => [$this->locales->default(), $this->locales->enabled()]);
        $manifest = json_encode([
            'format' => self::FORMAT, 'kind' => self::KIND, 'export' => $file->ulid, 'scope' => $scope, 'part' => $part, 'last' => $last, 'not_taken' => $notTaken,
            'made_at' => self::moment(now()->toIso8601String()), 'default_locale' => $default, 'locales' => $locales, 'files' => $file->sealed(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $file->besideLists(self::folder($part).'/'.self::MANIFEST, $manifest);
        $file->besideLists(self::folder($part).'/'.self::SIGNATURE, $this->signature->make($manifest));
    }

    /**
     * The files named, the Trash included, in one query; each is noted with the bytes its line takes.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $ulids
     * @param  list<string>  $keys  storage keys
     * @return array<int, string> media id => ulid
     */
    private function files(int $siteId, array $ids, array $ulids, array $keys, SiteExportNamed $named): array
    {
        $by = array_filter(['id' => array_values(array_unique(array_filter($ids))), 'ulid' => $ulids, 'storage_key' => $keys], static fn (array $values): bool => $values !== []);
        if ($by === []) {
            return [];
        }
        $query = $this->media($siteId)->where(static function (Builder $any) use ($by): void {
            foreach ($by as $column => $values) {
                $any->orWhereIn($column, $values);
            }
        });
        $found = [];
        foreach ($query->toBase()->get() as $media) {
            $id = Cast::int($media->id);
            $named->file($id, strlen($this->unpacked($media)));
            $found[$id] = Cast::string($media->ulid);
        }

        return $found;
    }

    /** @return Builder<Media> */
    private function media(int $siteId): Builder
    {
        return Media::withTrashed()->where('site_id', $siteId)->select(['id', 'ulid', 'hash', 'collection', 'original_filename', 'mime', 'size', 'alt', 'title', 'storage_key', 'deleted_at']);
    }

    /** One file of the library that is not packed here, as the library knows it. */
    private function unpacked(stdClass $media): string
    {
        $bytes = Cast::int($media->size);

        return $bytes > 0 ? $this->line($media, null, $bytes, Cast::string($media->hash)) : $this->line($media, null, null, null);
    }

    /** One file of the library; $path: its name in this ZIP. */
    private function line(stdClass $media, ?string $path, ?int $bytes, ?string $sha256): string
    {
        return SiteExportFile::line([
            'ulid' => Cast::string($media->ulid), 'sha256' => $sha256, 'collection' => Cast::string($media->collection), 'name' => Cast::stringOrNull($media->original_filename),
            'mime' => Cast::string($media->mime), 'bytes' => $bytes, 'alt' => (object) self::words(self::decoded($media->alt)), 'title' => (object) self::words(self::decoded($media->title)),
            'address' => $this->urls->fileUrl(Cast::string($media->storage_key)), 'trashed' => $media->deleted_at !== null, 'path' => $path,
        ]);
    }

    /**
     * The official documents among these posts: their files in order, and their facts. The ids of the files join $files.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $files
     * @return array<int, array<string, mixed>> entry id => document
     */
    private function documents(int $siteId, array $ids, array &$files): array
    {
        $documents = [];
        $none = ['files' => [], 'doc_number' => null, 'issued_on' => null, 'effective_on' => null, 'issuer' => null, 'validity' => null];
        $attached = DB::table('mediables')->join('media', static fn (JoinClause $join) => $join->on('media.id', '=', 'mediables.media_id')->on('media.site_id', '=', 'mediables.site_id'))
            ->where('mediables.site_id', $siteId)->where('mediables.mediable_type', 'entry')->whereIn('mediables.mediable_id', $ids)->where('mediables.collection', LegalDocumentFiles::COLLECTION)
            ->orderBy('mediables.sort_order')->orderBy('mediables.id')->get(['mediables.mediable_id', 'media.id', 'media.ulid']);
        foreach ($attached as $row) {
            $files[] = Cast::int($row->id);
            $entry = Cast::int($row->mediable_id);
            $documents[$entry] ??= $none;
            $documents[$entry]['files'][] = Cast::string($row->ulid);
        }
        foreach (LegalDocumentDetail::query()->where('site_id', $siteId)->whereIn('entry_id', $ids)->toBase()->get(['entry_id', 'doc_number', 'issued_on', 'effective_on', 'issuer', 'validity']) as $row) {
            $documents[Cast::int($row->entry_id)] = [
                'files' => $documents[Cast::int($row->entry_id)]['files'] ?? [],
                'doc_number' => Cast::stringOrNull($row->doc_number), 'issued_on' => Cast::stringOrNull($row->issued_on), 'effective_on' => Cast::stringOrNull($row->effective_on),
                'issuer' => Cast::stringOrNull($row->issuer), 'validity' => Cast::string($row->validity),
            ];
        }

        return $documents;
    }

    /**
     * The ids of every category, parents first: taken once, so one that is moved meanwhile is still written once.
     *
     * @return list<int>
     */
    private function tree(int $siteId): array
    {
        $parents = $this->tenancy->enter($siteId, fn (): array => Taxonomy::query()->where('site_id', $siteId)->orderBy('id')->toBase()->pluck('parent_id', 'id')->all());
        $depth = [];
        foreach ($parents as $id => $parent) {
            for ($steps = 0; $parent !== null && $steps < self::DEEPEST; $steps++) {
                $parent = $parents[Cast::int($parent)] ?? null;
            }
            $depth[Cast::int($id)] = $steps;
        }
        asort($depth);   // keeps the order of the rows within one depth

        return array_keys($depth);
    }

    /**
     * One batch of categories without the blocks of their slots, in the order of $ids.
     *
     * @param  list<int>  $ids
     * @return array{array<int, stdClass>, array<int, array<string, array<string, string|null>>>, array<int, string>}
     */
    private function terms(int $siteId, array $ids, SiteExportNamed $named): array
    {
        $terms = [];
        $rows = Taxonomy::query()->where('taxonomies.site_id', $siteId)->whereIn('taxonomies.id', $ids)
            ->leftJoin('taxonomies as parent', static fn (JoinClause $join) => $join->on('parent.id', '=', 'taxonomies.parent_id')->where('parent.site_id', $siteId))
            ->select(['taxonomies.id', 'taxonomies.ulid', 'taxonomies.vocabulary', 'taxonomies.position', 'taxonomies.cover_media_id', 'taxonomies.list_template', 'taxonomies.detail_template', 'parent.ulid as parent'])
            ->selectRaw("coalesce(octet_length((taxonomies.meta->'".LayoutSlots::META_KEY."')::text), 0) as size")->toBase()->get()->keyBy('id');
        foreach ($ids as $id) {
            $row = $rows->get($id);
            if ($row !== null) {
                $terms[$id] = $row;
            }
        }
        $versions = [];
        foreach (TaxonomyTranslation::query()->where('site_id', $siteId)->whereIn('taxonomy_id', $ids)->orderBy('taxonomy_id')->orderBy('locale')
            ->toBase()->get(['taxonomy_id', 'locale', 'name', 'slug', 'description', 'card_label', 'seo_title', 'seo_description']) as $row) {
            $versions[Cast::int($row->taxonomy_id)][Cast::string($row->locale)] = [
                'name' => Cast::string($row->name), 'slug' => Cast::string($row->slug), 'description' => Cast::stringOrNull($row->description), 'card_label' => Cast::stringOrNull($row->card_label),
                'seo_title' => Cast::stringOrNull($row->seo_title), 'seo_description' => Cast::stringOrNull($row->seo_description),
            ];
        }

        return [$terms, $versions, $this->files($siteId, array_values(array_map(static fn (stdClass $term): int => Cast::int($term->cover_media_id), $terms)), [], [], $named)];
    }

    /**
     * What these categories hold in their own slots, and what the blocks there name.
     *
     * @param  list<int>  $ids
     * @return array{array<int, array<array-key, mixed>>, array<int, string>}
     */
    private function slots(int $siteId, array $ids, SiteExportNamed $named): array
    {
        $slots = [];
        foreach (Taxonomy::query()->where('site_id', $siteId)->whereIn('id', $ids)->select('id')->selectRaw("meta->'".LayoutSlots::META_KEY."' as slots")->toBase()->get() as $row) {
            $slots[Cast::int($row->id)] = Cast::arr(self::decoded($row->slots));
        }

        return [$slots, $this->lookup($siteId, array_merge([], ...array_values(array_map(LayoutSlots::blockLists(...), $slots))), [], $named)];
    }

    /**
     * A category's slots as stored: NONE, or a block list for each language.
     *
     * @param  array<array-key, mixed>  $slots
     * @param  array<int, string>  $media
     * @return array<string, object|string>
     */
    private function layout(array $slots, array $media, bool &$unread): array
    {
        $kept = [];
        foreach ($slots as $slot => $value) {
            if (! is_string($slot) || ! LayoutSlots::has($slot)) {
                continue;
            }
            if ($value === LayoutSlots::NONE) {
                $kept[$slot] = LayoutSlots::NONE;
            } elseif (is_array($value)) {
                $texts = [];
                foreach ($value as $locale => $text) {
                    if (is_string($locale) && is_array($text)) {
                        $read = $this->labels->blocks(Cast::arr($text['blocks'] ?? null), self::ulid($media));
                        $texts[$locale] = ['blocks' => $read['blocks']];
                        $unread = $unread || $read['unread'];
                    }
                }
                $kept[$slot] = (object) $texts;
            }
        }

        return $kept;
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<int, string>  $media
     * @return array{blocks: list<array<string, mixed>>}
     */
    private function body(array $body, array $media): array
    {
        return ['blocks' => $this->labels->blocks(Cast::arr($body['blocks'] ?? null), self::ulid($media))['blocks']];
    }

    /**
     * The keys of an entry's `meta` that are content, each as its own class reads it.
     *
     * @return array<string, mixed>
     */
    private static function meta(stdClass $item): array
    {
        $facts = [];
        foreach (array_slice(Cast::arr(self::decoded($item->facts)), 0, JobFacts::FACTS_MAX) as $fact) {
            if (is_array($fact)) {
                $tone = $fact['tone'] ?? null;
                $facts[] = ['text' => (object) self::words($fact['text'] ?? null), 'tone' => in_array($tone, JobFacts::TONES, true) ? $tone : JobFacts::TONES[0]];
            }
        }
        $badge = self::words(self::decoded($item->badge));

        return array_filter([
            PageFrame::META_KEY => PageFrame::stored(PageFrame::read(self::decoded($item->frame))),
            DisplayDate::KEY => DisplayDate::of([DisplayDate::KEY => $item->display_date]),
            'facts' => $facts,
            'badge' => $badge,
        ], static fn (array|string $value): bool => $value !== [] && $value !== '');
    }

    /** A cover named the older way: the name of a drawn sign, or an address outside the library. */
    private function oldCover(mixed $stored): ?string
    {
        $value = EntryCover::metaValue(['image_url' => $stored]);
        $outside = preg_match('~\Ahttps://\S+\z~i', $value) === 1 && $this->urls->keyFromUrl($value) === null;

        return $outside || preg_match('/\A[a-z][a-z0-9:_-]*\z/i', $value) === 1 ? $value : null;
    }

    /**
     * Words by language.
     *
     * @return array<string, string>
     */
    private static function words(mixed $texts): array
    {
        return array_filter(is_array($texts) ? $texts : [], static fn (mixed $text, int|string $locale): bool => is_string($text) && is_string($locale), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array<int, string>  $media
     * @return Closure(int): (string|null)
     */
    private static function ulid(array $media): Closure
    {
        return static fn (int $id): ?string => $media[$id] ?? null;
    }

    /** @param  array<int, string>  $media */
    private static function named(array $media, mixed $id): ?string
    {
        return $media[Cast::int($id)] ?? null;
    }

    private static function decoded(mixed $json): mixed
    {
        return is_string($json) ? json_decode($json, true) : null;
    }

    private static function number(mixed $value): ?int
    {
        return $value === null ? null : Cast::int($value);
    }

    /** A stored time in UTC. */
    private static function moment(mixed $time): ?string
    {
        return is_string($time) ? CarbonImmutable::parse($time)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
