<?php

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Support\Categories\CategorySections;
use App\Modules\Admin\Support\Settings\BranchList;
use App\Modules\Admin\Support\Settings\FloatingContactInput;
use App\Modules\Admin\Support\Settings\HeadingDecorInput;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\Catalog\Support\ProductDescriptionUsage;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\BlockMediaUsage;
use App\Modules\Cms\Support\ContentBlockMediaReconciler;
use App\Modules\Cms\Support\EntryCoverUsage;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\BrandMediaIds;
use App\Modules\Tenancy\Models\SiteProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * Finds which content uses a media master, and constrains the library grid to used/unused. Media
 * usage is only partly centralised in `mediables` (the branch list is its one producer so far), so
 * this reads the real relations directly: a product's gallery (product_images.media_id), an entry's cover image
 * (entries.cover_media_id, read through its "in use" row: mediables collection `cover`,
 * EntryCoverUsage, written with every save of the entry), a category's picture
 * (taxonomies.cover_media_id) and the site's four brand images (site_profiles: logo, logo on a dark
 * background, favicon, share image; role `brand`, kind `site`) and the site's branch and factory
 * pictures (mediables collection `branch`, written with the branch list; role `content`, kind
 * `site`, labelled "Địa điểm & chi nhánh") and a floating-contact channel's own icon picture
 * (mediables collection `contact_icon`, written on that screen's save; role `content`, kind `site`,
 * labelled with the screen's title "Nút liên hệ nổi") and the picture drawn under section headings
 * (mediables collection `heading_mask`, written with that setting; role `content`, kind `site`,
 * labelled "Hoa văn dưới tiêu đề") and a picture a product's description shows by its address
 * (mediables collection `description`, written with every save of a description; role `description`,
 * kind `product`; ProductDescriptionUsage says which addresses name a file) and the files of an official
 * document (mediables collection `document_file`, LegalDocumentFiles; role `content`, the post's, one
 * place with a block of the same post that shows the file). A picture an entry's
 * formatted text shows by address alone (no media id) is not found here.
 *
 * Lives in Admin (not Media) on purpose: it reaches into Catalog + Cms, and Catalog already depends
 * on Media — putting this in Media would make the module graph cyclic. All queries are site-scoped
 * (BelongsToSite + RLS), so a resolver call only ever sees the current tenant's content.
 */
final readonly class MediaUsageLocator
{
    /**
     * The collections of the library's "in use" rows (mediables) that mean "used": a block's
     * picture or file (content), a branch or factory picture (branch), a floating-contact channel's
     * own icon picture (contact_icon) and the heading mask picture (heading_mask). Every reader here
     * counts all four, so a picture named only by the branch list, the floating contact or the
     * heading decoration is never listed as unused.
     */
    private const array COLLECTIONS = [BlockMediaUsage::COLLECTION, BranchList::COLLECTION, FloatingContactInput::ICON_COLLECTION, HeadingDecorInput::MASK_COLLECTION];

    /** The collections of an entry's rows that are role `content`: its blocks' and its document files. */
    private const array ENTRY_CONTENT = [BlockMediaUsage::COLLECTION, LegalDocumentFiles::COLLECTION];

    /** The most products listed under "gallery" and under "description" each: a logo can stand in every product of a website. */
    /** The rows a group lists at most; the rest are counted (`more`). */
    public const int LISTED = 50;

    public function __construct(private CategorySections $sections) {}

    /**
     * Every place this media is used, tagged by role for the grouped detail panel: `gallery` (a
     * product image list), `cover` (an entry's featured/OG image, or a category's picture), `content`
     * (a block image, or a block button's file to download, inside an entry body, the site's block
     * slots, a category's own slot blocks or a shared block's body). An entry that uses the media in two roles appears once
     * per role. `description` is a product whose description shows the picture, in whatever language.
     * `url` is the screen the thing is changed on; null when no admin screen changes it yet (the
     * site's own block slots and its branch list are written by the content-pack loader only).
     * `sub` (products and entries only) is the short line the library's detail drawer prints under
     * the label: a product's code, an entry's address in that locale.
     *
     * Each group (gallery, description, cover, content) lists its first LISTED places; placesOf() says
     * how many more each has.
     *
     * @return list<array{kind: string, role: string, label: string, url: string|null, sub?: string|null}>
     */
    public function usagesFor(Media $media, string $locale): array
    {
        return $this->placesOf($media, $locale)['listed'];
    }

    /**
     * The places usagesFor() lists, how many more each group has beyond them (`more`, by role), and the
     * number of all of them together, as countsFor() counts it (`total`).
     *
     * @return array{listed: list<array{kind: string, role: string, label: string, url: string|null, sub?: string|null}>, more: array{gallery: int, description: int, cover: int, content: int}, total: int}
     */
    public function placesOf(Media $media, string $locale): array
    {
        $usages = [];

        // Gallery — a live product's image list (product_images, a file once per product); description — a
        // product whose description shows the picture (its "in use" row, kept with the text): of each the
        // first of them and the number of all. One read for both, the gallery first; of a product only
        // what its row shows.
        $inProducts = ProductImage::query()->toBase()->where('media_id', $media->id)->whereIn('product_id', Product::query()->select('id'))
            ->orderBy('product_id')->limit(self::LISTED)
            ->selectRaw("product_id as id, 'gallery' as role, count(*) over () as of_all")
            ->union($this->descriptionsOf($media->id)->orderBy('mediables.mediable_id')->limit(self::LISTED)
                ->selectRaw("mediables.mediable_id as id, 'description' as role, count(*) over () as of_all"))
            ->get();
        $products = Product::query()->with('translations:id,product_id,locale,name')->whereIn('id', $inProducts->pluck('id')->unique())
            ->orderBy('id')->get(['id', 'ulid', 'sku']);
        $more = ['gallery' => 0, 'description' => 0, 'cover' => 0, 'content' => 0];
        foreach (['gallery', 'description'] as $role) {
            $read = $inProducts->where('role', $role);
            $ids = $read->pluck('id')->flip();
            foreach ($products as $product) {
                if ($ids->has($product->id)) {
                    $usages[] = $this->productUsage($product, $role, $locale);
                }
            }
            $more[$role] = max(0, Cast::int($read->max('of_all')) - $read->count());
        }

        // Cover — the entry's featured/OG image (its "in use" row, kept with the entry's cover_media_id),
        // then a category's picture (one for every language): the first of each and the number of all.
        $covering = Mediable::query()->toBase()->where('media_id', $media->id)->where('mediable_type', 'entry')
            ->where('collection', EntryCoverUsage::COLLECTION)->whereIn('mediable_id', Entry::query()->select('id'))
            ->orderBy('mediable_id')->limit(self::LISTED)
            ->selectRaw("mediable_id as id, 'entry' as owner, count(*) over () as of_all")
            ->union(Taxonomy::query()->toBase()->where('cover_media_id', $media->id)->orderBy('id')->limit(self::LISTED)
                ->selectRaw("id, 'taxonomy' as owner, count(*) over () as of_all"))
            ->get();
        $cover = [];
        foreach (self::entries(self::idsOf($covering, 'entry')) as $entry) {
            $cover[] = $this->entryUsage($entry, 'cover', $locale);
        }
        $categoryIds = self::idsOf($covering, 'taxonomy');
        foreach ($categoryIds === [] ? [] : Taxonomy::query()->with('translations')->whereIn('id', $categoryIds)->orderBy('id')->get() as $category) {
            $translation = $category->translationFor($locale);
            $cover[] = [
                'kind' => 'category',
                'role' => 'cover',
                'label' => $translation !== null ? $translation->name : __('catalog.untitled'),
                'url' => route('admin.taxonomies.index'),
            ];
        }
        [$listed, $more['cover']] = self::capped($cover, self::allOf($covering));
        array_push($usages, ...$listed);

        // Brand — the site's logo, logo on a dark background, favicon or share image (one entry per
        // slot), each to the page it is changed on: the share image on "Google & mạng xã hội", the
        // others on "Giao diện website".
        $profile = SiteProfile::query()->first(array_values(SiteProfile::IMAGE_COLUMNS));
        foreach (SiteProfile::IMAGE_COLUMNS as $slot => $column) {
            if ($profile !== null && $profile->getAttribute($column) === $media->id) {
                $usages[] = [
                    'kind' => 'site',
                    'role' => 'brand',
                    'label' => $slot === 'og_image' ? __('admin.seoset.title') : __('admin.website_look'),
                    'url' => route($slot === 'og_image' ? 'admin.settings.seo' : 'admin.settings.appearance'),
                ];
            }
        }

        // Content — a block image or a button's file (materialized into mediables on save) or a document's
        // file: in an entry (its body or its document files), in the site's block slots (around posts, lists and products) or in a
        // category's own blocks for those slots, or in a shared block's body. Of the entries, the
        // categories and the shared blocks the first of each and the number of all (one row each: grouped
        // by owner), of owners their own models still show, as countsFor() counts them; the site's own
        // places are a handful of settings, read whole.
        $parts = [];
        foreach (['entry' => [Entry::query(), self::ENTRY_CONTENT], 'taxonomy' => [Taxonomy::query(), [BlockMediaUsage::COLLECTION]]] as $owner => [$live, $collections]) {
            $parts[] = Mediable::query()->toBase()->where('media_id', $media->id)->where('mediable_type', $owner)
                ->whereIn('collection', $collections)->whereIn('mediable_id', $live->select('id'))
                ->groupBy('mediable_id', 'mediable_type')->orderBy('mediable_id')->limit(self::LISTED)
                ->selectRaw('mediable_id as id, mediable_type as owner, count(*) over () as of_all');
        }
        // shared blocks are shown by name: the first of them by name
        $parts[] = ContentBlock::query()->toBase()->whereIn('id', Mediable::query()->where('media_id', $media->id)
            ->where('mediable_type', ContentBlockMediaReconciler::OWNER)->where('collection', BlockMediaUsage::COLLECTION)->select('mediable_id'))
            ->orderBy('name')->orderBy('id')->limit(self::LISTED)
            ->selectRaw("id, '".ContentBlockMediaReconciler::OWNER."' as owner, count(*) over () as of_all");
        $inBlocks = array_shift($parts);
        foreach ($parts as $part) {
            $inBlocks->union($part);
        }
        $inBlocks = $inBlocks->get();
        $ofSite = Mediable::query()->where('media_id', $media->id)->where('mediable_type', 'site_setting')
            ->whereIn('collection', self::COLLECTIONS)->distinct()->pluck('collection')->all();
        // A branch or factory picture, named by the site's branch list (storefront.footer); a channel's own
        // icon picture, named by the floating contact (storefront.floating_contact); the picture drawn under
        // section headings, named by the heading decoration (theme.heading_decor).
        $branch = in_array(BranchList::COLLECTION, $ofSite, true);
        $floating = in_array(FloatingContactInput::ICON_COLLECTION, $ofSite, true);
        $headingMask = in_array(HeadingDecorInput::MASK_COLLECTION, $ofSite, true);
        $slots = in_array(BlockMediaUsage::COLLECTION, $ofSite, true);
        $content = [];
        foreach (self::entries(self::idsOf($inBlocks, 'entry')) as $entry) {
            $content[] = $this->entryUsage($entry, 'content', $locale);
        }
        if ($slots) {
            $content[] = [
                'kind' => 'site',
                'role' => 'content',
                'label' => __('media.usage_layout_slots'),
                'url' => null,
            ];
        }
        if ($branch) {
            $content[] = [
                'kind' => 'site',
                'role' => 'content',
                'label' => __('media.usage_branches'),
                'url' => null,
            ];
        }
        if ($floating) {
            $content[] = [
                'kind' => 'site',
                'role' => 'content',
                'label' => __('admin.fc.title'),
                'url' => route('admin.settings.floating-contact'),
            ];
        }
        if ($headingMask) {
            $content[] = [
                'kind' => 'site',
                'role' => 'content',
                'label' => __('media.usage_heading_mask'),
                'url' => null,
            ];
        }
        $categoryIds = self::idsOf($inBlocks, 'taxonomy');
        if ($categoryIds !== []) {
            $categories = Taxonomy::query()->with('translations')->whereIn('id', $categoryIds)->orderBy('id')->get();
            $roots = $this->rootsOf($categories->all());
            foreach ($categories as $category) {
                $translation = $category->translationFor($locale);
                $section = $this->sectionOf($category, $roots);
                $content[] = [
                    'kind' => 'category',
                    'role' => 'content',
                    'label' => __('media.usage_layout_slots_of', ['name' => $translation !== null ? $translation->name : __('catalog.untitled')]),
                    'url' => route('admin.taxonomies.index', $section === null ? [] : ['section' => $section]),
                ];
            }
        }

        $blockIds = self::idsOf($inBlocks, ContentBlockMediaReconciler::OWNER);
        if ($blockIds !== []) {
            $blocks = ContentBlock::query()->whereIn('id', $blockIds)
                ->orderBy('name')->orderBy('id')->get(['id', 'ulid', 'name']);
            foreach ($blocks as $block) {
                $content[] = [
                    'kind' => 'block',
                    'role' => 'content',
                    'label' => __('media.usage_block', ['name' => $block->name]),
                    'url' => route('admin.blocks.edit', ['ulid' => $block->ulid]),
                ];
            }
        }

        $sitePlaces = count(array_filter([$slots, $branch, $floating, $headingMask]));
        [$listed, $more['content']] = self::capped($content, self::allOf($inBlocks) + $sitePlaces);
        array_push($usages, ...$listed);

        return ['listed' => $usages, 'more' => $more, 'total' => count($usages) + array_sum($more)];
    }

    /**
     * These entries with their translations, in id order; no read for none.
     *
     * @param  list<int>  $ids
     * @return iterable<Entry>
     */
    private static function entries(array $ids): iterable
    {
        return $ids === [] ? [] : Entry::query()->with('translations')->whereIn('id', $ids)->orderBy('id')->get();
    }

    /**
     * The ids one owner's part of a capped read names.
     *
     * @param  Collection<int, \stdClass>  $read
     * @return list<int>
     */
    private static function idsOf(Collection $read, string $owner): array
    {
        return array_values(array_map(Cast::int(...), $read->where('owner', $owner)->pluck('id')->all()));
    }

    /**
     * How many places all the parts of a capped read name together (each part counts all of its own).
     *
     * @param  Collection<int, \stdClass>  $read
     */
    private static function allOf(Collection $read): int
    {
        return Cast::int($read->groupBy('owner')->sum(static fn (Collection $part): int => Cast::int($part->max('of_all'))));
    }

    /**
     * A group's first LISTED rows, and how many of its `$all` places are left out.
     *
     * @param  list<array{kind: string, role: string, label: string, url: string|null, sub?: string|null}>  $rows
     * @return array{0: list<array{kind: string, role: string, label: string, url: string|null, sub?: string|null}>, 1: int}
     */
    private static function capped(array $rows, int $all): array
    {
        $listed = array_slice($rows, 0, self::LISTED);

        return [$listed, max(0, $all - count($listed))];
    }

    /**
     * The "in use" rows of products' descriptions, of these files (an id, or the id column of an outer
     * query) or of every file (null), each of a live product of the website; with $trashToo of one in
     * the Trash too. Asked by file it is read through the unique index that media_id leads, each product
     * by its primary key.
     *
     * @param  int|list<int>|string|null  $media
     */
    private function descriptionsOf(int|array|string|null $media, bool $trashToo = false): QueryBuilder
    {
        $product = ($trashToo ? Product::withTrashed() : Product::query())->whereColumn('products.id', 'mediables.mediable_id')->selectRaw('1');
        $rows = Mediable::query()->where('mediables.mediable_type', ProductDescriptionUsage::OWNER)
            ->where('mediables.collection', ProductDescriptionUsage::COLLECTION)->whereExists($product->toBase());

        return (match (true) {
            $media === null => $rows,
            is_string($media) => $rows->whereColumn('mediables.media_id', $media),
            default => $rows->whereIn('mediables.media_id', (array) $media),
        })->toBase();
    }

    /**
     * How many places use each of a page of files (media id => count), counted as usagesFor() lists
     * them, in one statement for the whole page: each kind of use is one grouped part of a UNION ALL
     * keyed by the page's media ids, its owners read through their own models (site scope, Trash
     * scope), so a soft-deleted product or post no longer counts — as constrain() reads them.
     * An entry's featured / share image is counted from its "in use" row (EntryCoverUsage), never
     * from entries.meta, which no index serves.
     *
     * @param  iterable<Media>  $files
     * @return array<int, int>
     */
    public function countsFor(iterable $files): array
    {
        $ids = [];
        foreach ($files as $file) {
            $ids[] = (int) $file->id;
        }
        if ($ids === []) {
            return [];
        }

        $content = BlockMediaUsage::COLLECTION;
        $parts = [
            // a product's image list: one place per product
            ProductImage::query()->toBase()->whereIn('media_id', $ids)->whereIn('product_id', Product::query()->select('id'))
                ->groupBy('media_id')->selectRaw('media_id as k, count(distinct product_id) as n'),
            // a product's descriptions: one place per product
            $this->descriptionsOf($ids)->groupBy('mediables.media_id')->selectRaw('mediables.media_id as k, count(distinct mediables.mediable_id) as n'),
            // a category's picture
            Taxonomy::query()->toBase()->whereIn('cover_media_id', $ids)
                ->groupBy('cover_media_id')->selectRaw('cover_media_id as k, count(*) as n'),
            // an entry's featured / share image: one place per entry
            Mediable::query()->toBase()->whereIn('media_id', $ids)->where('collection', EntryCoverUsage::COLLECTION)->where('mediable_type', 'entry')
                ->whereIn('mediable_id', Entry::query()->select('id'))
                ->groupBy('media_id')->selectRaw('media_id as k, count(distinct mediable_id) as n'),
            // a block image, a button's file or a document's file: one place per entry, per category, per shared block, and one for the site's own slots
            Mediable::query()->toBase()->whereIn('media_id', $ids)->whereIn('collection', self::ENTRY_CONTENT)->where('mediable_type', 'entry')
                ->whereIn('mediable_id', Entry::query()->select('id'))
                ->groupBy('media_id')->selectRaw('media_id as k, count(distinct mediable_id) as n'),
            Mediable::query()->toBase()->whereIn('media_id', $ids)->where('collection', $content)->where('mediable_type', 'taxonomy')
                ->whereIn('mediable_id', Taxonomy::query()->select('id'))
                ->groupBy('media_id')->selectRaw('media_id as k, count(distinct mediable_id) as n'),
            Mediable::query()->toBase()->whereIn('media_id', $ids)->where('collection', $content)->where('mediable_type', ContentBlockMediaReconciler::OWNER)
                ->whereIn('mediable_id', ContentBlock::query()->select('id'))
                ->groupBy('media_id')->selectRaw('media_id as k, count(distinct mediable_id) as n'),
            // the site's own block slots, its branch list, the floating contact and the heading mask: one place each
            Mediable::query()->toBase()->whereIn('media_id', $ids)->whereIn('collection', self::COLLECTIONS)->where('mediable_type', 'site_setting')
                ->groupBy('media_id')->selectRaw('media_id as k, count(distinct collection) as n'),
        ];
        // the site's four brand images: one place per slot
        foreach (array_values(SiteProfile::IMAGE_COLUMNS) as $column) {
            $parts[] = SiteProfile::query()->toBase()->whereIn($column, $ids)
                ->groupBy($column)->selectRaw("{$column} as k, count(*) as n");
        }

        $union = array_shift($parts);
        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        $out = array_fill_keys($ids, 0);
        foreach ($union->get() as $row) {
            $id = is_numeric($row->k) ? (int) $row->k : null;
            if ($id !== null && isset($out[$id])) {
                $out[$id] += is_numeric($row->n) ? (int) $row->n : 0;
            }
        }

        return $out;
    }

    /**
     * The root of each post category without a query per level: the first label of the stored
     * ltree path (ids from the root down), else the parent chain for a row that carries no path.
     *
     * @param  array<int, Taxonomy>  $categories
     * @return array<int, int> category id → root id
     */
    private function rootsOf(array $categories): array
    {
        $roots = [];
        foreach ($categories as $category) {
            if ($category->vocabulary === CategorySections::PRODUCT_VOCABULARY) {
                continue;
            }
            $first = $category->path !== null && $category->path !== '' ? explode('.', $category->path)[0] : '';
            $roots[$category->id] = ctype_digit($first) ? (int) $first : (TaxonomyTree::ancestorsOf($category->id)[0] ?? $category->id);
        }

        return $roots;
    }

    /**
     * The key of the Chuyên mục screen section a category is edited in (CategorySections): the
     * catalog for a product category, else the post section that covers the category's root. Null when
     * no section shows it (the screen then opens on its default).
     *
     * @param  array<int, int>  $roots  category id → its root id, from rootsOf()
     */
    private function sectionOf(Taxonomy $category, array $roots): ?string
    {
        if ($category->vocabulary === CategorySections::PRODUCT_VOCABULARY) {
            return CategorySections::CATALOG;
        }

        $root = $roots[$category->id] ?? $category->id;
        foreach ($this->sections->postSections() as $section) {
            if (in_array($root, $section['roots'], true)) {
                return $section['key'];
            }
        }

        return null;
    }

    /**
     * @return array{kind: string, role: string, label: string, url: string|null, sub: string|null}
     */
    private function entryUsage(Entry $entry, string $role, string $locale): array
    {
        $translation = $entry->translationFor($locale);

        return [
            'kind' => $entry->type === 'page' ? 'page' : 'post',
            'role' => $role,
            'label' => $translation !== null ? $translation->title : __('entries.untitled'),
            'url' => route('admin.entries.edit', ['ulid' => $entry->ulid]),
            'sub' => $translation !== null && $translation->slug !== '' ? '/'.$translation->slug : null,
        ];
    }

    /**
     * @return array{kind: string, role: string, label: string, url: string|null, sub: string|null}
     */
    private function productUsage(Product $product, string $role, string $locale): array
    {
        $translation = $product->translationFor($locale);

        return [
            'kind' => 'product',
            'role' => $role,
            'label' => $translation !== null ? $translation->name : __('catalog.untitled'),
            'url' => route('admin.catalog.edit', ['ulid' => $product->ulid]),
            'sub' => $product->sku !== null && $product->sku !== '' ? $product->sku : null,
        ];
    }

    /**
     * Constrain a media query to used (true) / unused (false): used = in a product gallery or description, an entry
     * cover, an entry body, a document's file, a block slot or a shared block's body, a branch or factory, a category's picture or one of the
     * site's brand images. The sub-selects are themselves site-scoped, so this never leaks across
     * tenants.
     *
     * $liveOwners (the library's «Dùng ở / Chưa dùng» filter): a use counts only while its owner is
     * live and in the shape countsFor() and usagesFor() read it, so a file used only by a product or
     * post in the Trash is «Chưa dùng» on its tile, in the filter and in its drawer alike. Without it
     * (who may send a file to the Trash) any row naming the file keeps it, the owner in the Trash too:
     * restoring that product or post still finds its picture.
     *
     * An entry's featured picture is read from its "in use" row (EntryCoverUsage); the protective
     * reading (without $liveOwners) also reads entries.cover_media_id itself. A product's description is
     * read from its row (ProductDescriptionUsage) either way, the product in the Trash too for the
     * protective reading; a row naming no product of this website keeps nothing.
     *
     * @param  Builder<Media>  $query
     */
    public function constrain(Builder $query, bool $used, bool $liveOwners = false): void
    {
        $galleryMediaIds = ProductImage::query()->select('media_id');
        if ($liveOwners) {
            $galleryMediaIds->whereIn('product_id', Product::query()->select('id'));
        }
        // An entry's featured picture: its "in use" row (collection cover) for a live entry. Without
        // $liveOwners the column is read too, so a cover set by a road that skipped the model (a raw
        // import before the next reconcile) still keeps its file out of the Trash, the cover of a post
        // in the Trash too, so restoring it still finds its picture (NOT IN with a NULL in the list
        // matches nothing, so no NULLs).
        $coverIds = $liveOwners ? null : Entry::withTrashed()->whereNotNull('cover_media_id')->select('cover_media_id');
        $blockMediaIds = $liveOwners
            ? Mediable::query()->whereIn('collection', [...self::ENTRY_CONTENT, EntryCoverUsage::COLLECTION])->where('mediable_type', 'entry')
                ->whereIn('mediable_id', Entry::query()->select('id'))->select('media_id')
                ->unionAll(Mediable::query()->where('collection', BlockMediaUsage::COLLECTION)->where('mediable_type', 'taxonomy')
                    ->whereIn('mediable_id', Taxonomy::query()->select('id'))->select('media_id'))
                ->unionAll(Mediable::query()->where('collection', BlockMediaUsage::COLLECTION)->where('mediable_type', ContentBlockMediaReconciler::OWNER)
                    ->whereIn('mediable_id', ContentBlock::query()->select('id'))->select('media_id'))
                ->unionAll(Mediable::query()->whereIn('collection', self::COLLECTIONS)->where('mediable_type', 'site_setting')->select('media_id'))
            : Mediable::query()->whereIn('collection', [...self::COLLECTIONS, EntryCoverUsage::COLLECTION, LegalDocumentFiles::COLLECTION])->select('media_id');
        // NOT IN with a NULL in the list matches nothing, so categories without a picture stay out.
        $categoryMediaIds = Taxonomy::query()->whereNotNull('cover_media_id')->select('cover_media_id');
        // The four brand image columns of the site's profile, as one list of ids (no NULLs).
        $brandMediaIds = BrandMediaIds::query();

        if ($used) {
            // One more list: inside an OR a question asked file by file is never planned as a join, only
            // priced for every file of the website, which makes PostgreSQL compile the whole query first.
            $describedIds = $this->descriptionsOf(null, trashToo: ! $liveOwners)->select('mediables.media_id');
            $query->where(function (Builder $q) use ($galleryMediaIds, $coverIds, $blockMediaIds, $categoryMediaIds, $brandMediaIds, $describedIds): void {
                $q->whereIn('id', $galleryMediaIds)
                    ->when($coverIds !== null, fn (Builder $q) => $q->orWhereIn('id', $coverIds))
                    ->orWhereIn('id', $blockMediaIds)
                    ->orWhereIn('id', $categoryMediaIds)
                    ->orWhereIn('id', $brandMediaIds)
                    ->orWhereIn('id', $describedIds);
            });

            return;
        }

        $query->whereNotIn('id', $galleryMediaIds)
            ->when($coverIds !== null, fn (Builder $q) => $q->whereNotIn('id', $coverIds))
            ->whereNotIn('id', $blockMediaIds)
            ->whereNotIn('id', $categoryMediaIds)
            ->whereNotIn('id', $brandMediaIds)
            // asked file by file: a page of unused files stops as soon as it is full
            ->whereNotExists($this->descriptionsOf($query->qualifyColumn('id'), trashToo: ! $liveOwners)->selectRaw('1'));
    }
}
