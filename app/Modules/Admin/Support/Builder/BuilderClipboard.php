<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Admin\Support\Catalog\ProductListQuery;
use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Forms\Models\Form;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\SchemaHtml;
use App\Modules\Theme\Components\SchemaImages;
use App\Modules\Theme\Components\SectionProps;
use App\Modules\Theme\Rendering\RichHtml;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * What «Sao chép khối» keeps: one block (in its stored form, with the name it was copied under) on the
 * server's cache, under the member and the website the server knows (never anything the browser sends),
 * for 24 hours. Nothing is kept in the browser: a shared computer keeps no unsaved content. A cache that
 * cannot be read is the same as nothing copied.
 *
 * pastable() takes a copied block back for this website as it is now. Everything the block names is
 * looked up in the current website (tenant scope and RLS) and what is not there is said: by its name for a
 * category, a form or a product this website still knows, else counted by kind. A picture, a
 * video, a page or a file of a button, a category or a picked product is left out; a form keeps its name,
 * so the block asks for another form instead of quietly sending to the website's default one; a shared
 * block refuses the paste. What a save checks besides is the caller's (the editor's own save rule).
 */
final readonly class BuilderClipboard
{
    public const string BLOCK = 'builder-clip';

    public const int HOURS = 24;

    /** The most of one name the message shows: it stays until closed, on a phone too. */
    private const int NAME_SHOWN = 60;

    /** The most things the paste's message names; the rest are counted. */
    private const int NAMED = 3;

    public function __construct(private CurrentSite $site, private ComponentRegistry $registry, private ProductPicker $products, private EntryPicker $entries) {}

    /** The cache key for the member signed in on the current website, or null without either. */
    public function key(): ?string
    {
        $user = auth()->id();
        if (! $this->site->hasId() || $user === null) {
            return null;
        }

        return self::BLOCK.':'.Cast::int($this->site->id()).':'.Cast::int($user);
    }

    /**
     * Keep a block (as stored: its kind and props) under the name it was copied as.
     *
     * @param  array{type: string, props: array<string, mixed>, disabled?: true}  $block
     */
    public function putBlock(array $block, string $name): bool
    {
        $key = $this->key();
        if ($key === null) {
            return false;
        }
        try {
            return Cache::put($key, ['name' => $name, 'block' => $block], now()->addHours(self::HOURS));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * The block copied, with its name, or null (nothing copied, past 24 hours, not readable).
     *
     * @return array{name: string, block: array{type: string, props: array<string, mixed>, disabled?: true}}|null
     */
    public function block(): ?array
    {
        $kept = $this->read();
        $block = is_array($kept) ? ($kept['block'] ?? null) : null;
        if (! is_array($block) || ! is_string($block['type'] ?? null) || ! is_array($block['props'] ?? null) || ! is_string($kept['name'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $props a stored block's props, keyed by name */
        $props = $block['props'];

        return ['name' => $kept['name'], 'block' => ['type' => $block['type'], 'props' => $props] + HiddenBlocks::keyOf($block)];
    }

    /**
     * A copied block as it may go into this website now, and what it named that cannot be used here
     * (`dropped` how many, `list` as the message names them: at most NAMED, the rest counted); null with the
     * reason when it cannot go in at all (a kind no page holds, a shared block that is not the website's).
     *
     * @param  array{type: string, props: array<string, mixed>, disabled?: true}  $block
     * @return array{block: array{type: string, props: array<string, mixed>, disabled?: true}|null, dropped: int, list: string, why: string|null}
     */
    public function pastable(array $block): array
    {
        $type = $block['type'];
        if (! $this->registry->has($type) || $this->registry->slotOnly($type)) {
            return ['block' => null, 'dropped' => 0, 'list' => '', 'why' => Cast::string(__('entries.err_block_unsupported', ['type' => $type]))];
        }
        if (BlockReference::is($block)) {
            $ulid = BlockReference::ulid($block);
            $here = $ulid !== null && ContentBlock::query()->where('ulid', $ulid)->exists();

            return $here
                ? ['block' => ['type' => $type, 'props' => [BlockReference::PROP => $ulid]] + HiddenBlocks::keyOf($block), 'dropped' => 0, 'list' => '', 'why' => null]
                : ['block' => null, 'dropped' => 0, 'list' => '', 'why' => Cast::string(__('entries.pb.paste_ref_gone'))];
        }

        $schema = $this->registry->schemaFor($type);
        /** @var array<string, int> $count kind → how many gone, no name known */
        $count = [];
        /** @var list<array{string, string}> $named kind, name */
        $named = [];
        $props = $this->ownMedia($block['props'], $schema, $count);
        $props = $this->ownButtons($props, $schema, $count);
        $props = $this->ownSources($type, $props, $count, $named);

        $dropped = array_sum($count) + count($named);

        /** @var array<string, mixed> $props the walks keep the props' own keys */
        return ['block' => ['type' => $type, 'props' => $props] + HiddenBlocks::keyOf($block), 'dropped' => $dropped, 'list' => self::listOf($count, $named, $dropped), 'why' => null];
    }

    /**
     * The pictures and videos: the website's own, not in the Trash. The pictures inside a formatted text
     * are only counted here (its Trash counts as the website's, as a save keeps them): the editor's form
     * of the text (EntryProseBody::forEditor) leaves the others out.
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     * @param  array<string, int>  $count
     * @return array<array-key, mixed>
     */
    private function ownMedia(array $props, array $schema, array &$count): array
    {
        $ids = SchemaImages::ids($props, $schema);
        if ($ids !== []) {
            $live = array_values(array_map(static fn (mixed $id): int => Cast::int($id), Media::query()->whereIn('id', $ids)->pluck('id')->all()));
            $missing = array_diff($ids, $live);
            $videos = count(array_intersect($missing, SchemaImages::videoIds($props, $schema)));
            self::add($count, 'video', $videos);
            self::add($count, 'picture', count($missing) - $videos);
            $props = SchemaImages::retain($props, $schema, $live);
            if (($props['bg'] ?? null) === 'image' && ($props['bg_image'] ?? null) === null) {
                $props['bg'] = isset($props['scheme']) ? 'scheme' : 'none';
            }
        }

        $written = [];
        foreach (SchemaHtml::values($props, $schema) as $html) {
            $written = [...$written, ...RichHtml::imageIds($html)];
        }
        $written = array_values(array_unique($written));
        if ($written !== []) {
            self::add($count, 'picture', count($written) - Media::withTrashed()->whereIn('id', $written)->count());
        }

        return $props;
    }

    /**
     * The pages and files the buttons name, a slide's own buttons included: the website's own (its Trash
     * counts, as a save keeps them). A button whose target is gone is left with none chosen.
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<array-key, mixed>  $schema
     * @param  array<string, int>  $count
     * @return array<array-key, mixed>
     */
    private function ownButtons(array $props, array $schema, array &$count): array
    {
        $refs = ButtonLink::refs($props, $schema);
        if ($refs['pages'] === [] && $refs['media'] === []) {
            return $props;
        }
        $pages = $refs['pages'] === [] ? [] : self::keys(Entry::withTrashed()->whereIn('ulid', $refs['pages'])->pluck('ulid')->all());
        $media = $refs['media'] === [] ? [] : self::keys(Media::withTrashed()
            ->whereIn('mime', ButtonLink::DOCUMENT_MIMES)->whereIn('ulid', $refs['media'])->pluck('ulid')->all());

        return ButtonLink::walk($props, $schema, static function (array $do) use ($pages, $media, &$count): array {
            $kind = $do['k'] ?? null;
            $page = $do['page'] ?? null;
            $file = $kind === 'file' ? ButtonLink::fileRef($do) : null;
            $gone = ($kind === 'page' && is_string($page) && $page !== '' && ! in_array(strtoupper($page), $pages, true))
                || ($file !== null && ! in_array($file, $media, true));
            if ($gone) {
                self::add($count, $kind === 'page' ? 'page' : 'file', 1);

                return ['k' => 'page'];
            }

            return $do;
        });
    }

    /**
     * What a block draws from: the category of a grid (of the grid's own kind of category), the products
     * picked for a product grid, the form of a form block. A category known only by its slug is left out:
     * a slug belongs to one language, and here it could name another category. So is one of the «Văn bản»
     * section while the website's plan leaves it out (CategoryPicker does not offer it either). Every name
     * is read from this website alone (tenant scope and RLS).
     *
     * @param  array<array-key, mixed>  $props
     * @param  array<string, int>  $count
     * @param  list<array{string, string}>  $named
     * @return array<array-key, mixed>
     */
    private function ownSources(string $type, array $props, array &$count, array &$named): array
    {
        // what the present source does not use is still dropped when it is not this website's, and not reported
        $source = SectionProps::choice($props, 'source', $type === 'product_grid' ? SectionProps::PRODUCT_SOURCES : SectionProps::ENTRY_SOURCES);
        $usesCategory = $type === 'product_grid' ? $source === 'category' : $source !== 'picked';
        $usesPicked = $source === 'picked';

        $vocabulary = CategoryPicker::VOCABULARIES[$type] ?? null;
        if ($vocabulary !== null) {
            $key = GridCategoryKey::of($props['taxonomy_key'] ?? null);
            if ($key !== null && ! Taxonomy::query()->where('ulid', $key)->where('vocabulary', $vocabulary)
                ->whereRaw(...app(LegalDocumentSection::class)->openCategory('taxonomies.id'))->exists()) {
                unset($props['taxonomy_key']);
                if ($usesCategory) {
                    // a category of the website, only not of this grid's kind, is still known by its name
                    $other = Taxonomy::query()->where('ulid', $key)->with('translations')->first();
                    $name = $other === null ? '' : (($other->translationFor(app()->getLocale()) ?? $other->translations->first())->name ?? '');
                    $this->gone('category', $name, $count, $named);
                }
            }
            if ($usesCategory && $key === null && GridCategoryKey::legacySlug(['type' => $type, 'props' => $props]) !== null) {
                self::add($count, 'category', 1);
            }
            unset($props['taxonomy_slug']);
        }

        $picked = $type === 'product_grid' ? Cast::arr($props['product_keys'] ?? null) : [];
        if ($picked !== []) {
            $kept = ProductGridComponent::ownKeys($picked);
            $missing = array_values(array_diff(self::keys($picked), self::keys($kept)));
            $missing = $usesPicked ? $missing : [];
            $trashed = $missing === [] ? [] : $this->trashedSeen($missing);
            foreach ($trashed as $product) {
                $this->gone('product', ($product->translationFor(app()->getLocale()) ?? $product->translations->first())->name ?? '', $count, $named);
            }
            self::add($count, 'product', count($missing) - count($trashed));
            $props['product_keys'] = $kept;
        }

        $posts = $type === 'entry_grid' ? Cast::arr($props['entry_keys'] ?? null) : [];
        if ($posts !== []) {
            $kept = EntryGridComponent::ownKeys($posts);
            $missing = array_values(array_diff(self::keys($posts), self::keys($kept)));
            $missing = $usesPicked ? $missing : [];
            $trashed = $missing === [] ? [] : $this->entries->trashed($missing);
            foreach ($trashed as $post) {
                $this->gone('post', ($post->translationFor(app()->getLocale()) ?? $post->translations->first())->title ?? '', $count, $named);
            }
            self::add($count, 'post', count($missing) - count($trashed));
            $props['entry_keys'] = $kept;
        }

        $form = $type === 'form' ? ($props['form_key'] ?? null) : null;
        if (is_string($form) && $form !== '' && ! Form::query()->where('key', $form)->where('status', 'active')->exists()) {
            $off = Form::query()->where('key', $form)->first();
            $names = $off === null ? [] : Cast::arr($off->getAttribute('name'));
            $name = Cast::string($names[app()->getLocale()] ?? array_values($names)[0] ?? '');
            $this->gone('form', $name, $count, $named);
        }

        return $props;
    }

    /**
     * The products of $keys now in the Trash that the member may see, to be named: none for a member who may
     * not see products, and only those of their categories for one limited to some. The rest are counted.
     *
     * @param  list<string>  $keys
     * @return array<array-key, Product>
     */
    private function trashedSeen(array $keys): array
    {
        if (! $this->products->allowed()) {
            return [];
        }
        $query = Product::onlyTrashed()->whereIn('products.ulid', $keys)->with('translations');
        $within = $this->products->within();
        if ($within !== null) {
            ProductListQuery::whereMainCategoryIn($query, $this->site->id(), $within);
        }

        return $query->get()->all();
    }

    /**
     * What cannot be used here as one sentence names it: the first NAMED of them, then how many more.
     *
     * @param  array<string, int>  $count
     * @param  list<array{string, string}>  $named
     */
    private static function listOf(array $count, array $named, int $dropped): string
    {
        $said = [];
        $rest = $dropped;
        $count = array_filter($count);
        // the ones with a name first: a count says less
        foreach (array_slice($named, 0, self::NAMED) as [$kind, $name]) {
            $said[] = Cast::string(__('entries.pb.gone_'.$kind.'_named', ['name' => Str::limit($name, self::NAME_SHOWN, '…')]));
            $rest--;
        }
        foreach (array_slice($count, 0, self::NAMED - count($said), true) as $kind => $n) {
            $said[] = trans_choice('entries.pb.gone_'.$kind, $n, ['n' => $n]);
            $rest -= $n;
        }
        $list = implode(', ', $said);

        return $rest > 0 ? Cast::string(__('entries.pb.gone_more', ['list' => $list, 'n' => $rest])) : $list;
    }

    /**
     * @param  array<string, int>  $count
     * @param  list<array{string, string}>  $named
     */
    private function gone(string $kind, string $name, array &$count, array &$named): void
    {
        if (trim($name) === '') {
            self::add($count, $kind, 1);
        } else {
            $named[] = [$kind, trim($name)];
        }
    }

    /** @param  array<string, int>  $count */
    private static function add(array &$count, string $kind, int $n): void
    {
        if ($n > 0) {
            $count[$kind] = ($count[$kind] ?? 0) + $n;
        }
    }

    /**
     * Ulids as they are compared here: text, upper case.
     *
     * @param  array<array-key, mixed>  $ulids
     * @return list<string>
     */
    private static function keys(array $ulids): array
    {
        return array_values(array_map(static fn (mixed $ulid): string => strtoupper(Cast::string($ulid)), $ulids));
    }

    private function read(): mixed
    {
        $key = $this->key();
        if ($key === null) {
            return null;
        }
        try {
            return Cache::get($key);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
