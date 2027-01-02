<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\ContentPack;

use App\Modules\Admin\Support\Entries\SectionListViews;
use App\Modules\Admin\Support\Settings\BranchList;
use App\Modules\Admin\Support\Settings\FloatingContactInput;
use App\Modules\Admin\Support\Settings\HeadingDecorInput;
use App\Modules\Admin\Support\Settings\SetSiteChrome;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Cms\Casts\SanitizedPageBody;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Queries\EntryRevisions;
use App\Modules\Cms\Queries\PendingEntryDrafts;
use App\Modules\Cms\Routing\CategoryChange;
use App\Modules\Cms\Routing\CategoryRelinker;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\ContentSectionCategory;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\StorefrontChrome;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\SlideButtons;
use App\Modules\Theme\Rendering\LayoutSlots;
use App\Modules\Workflow\Models\Workflow;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Computes the plan: for every pack item, its live record (found by the item's key, or by the
 * ledger's ulid when staff renamed it), the record's managed fields in canonical form (`current`),
 * what the pack would make of them (`desired`) and the verdict (spec §3.3). Read-only; runs inside
 * the site's tenant context, one lookup query per kind (batched by key), never per item. The same
 * readers produce the hash the ledger records after a write, so a record read back right after the
 * loader wrote it hashes equal to its plan's `desired`.
 *
 * On the re-plan inside the --apply transaction (`$lock`), every row a verdict rests on is read
 * FOR NO KEY UPDATE (LOCK), so no staff save can land between the plan and the write; the dry run
 * takes no lock. Not FOR UPDATE: that also blocks the FOR KEY SHARE a staff save takes on a
 * category it files a post under (the foreign-key check), and the two transactions deadlock.
 * Every address the load would write is composed the way the platform composes it and checked
 * against the routes before anything is written (addresses()).
 *
 * Images: a slot resolves to the site's media row holding the slot's own file (same collection, same
 * sha256 — what the image step, `--media`, uploads), else to the row its `legacy_key` names: the row
 * holding that key, else the row that held it (`meta.moved_from`, written by media:rekey-site), else
 * the row copied from it (`meta.seed_source`, written by the seeders). A block
 * image prop whose slot does not resolve is left out; a card image, a product gallery or a setting
 * whose slot does not resolve keeps its live value. Rows in the Trash never resolve.
 */
final class Planner
{
    private const int FACET_BASE = 1000;

    /** The brand setting, and the images in it that the site profile now holds (as the settings screen's SetBrandImages moves them). */
    public const string BRAND_ITEM = 'setting:general.brand';

    /** The site-wide heading decoration. */
    public const string HEADING_ITEM = 'setting:theme.heading_decor';

    /** The footer setting, whose «only the places were saved» mark is the website's own: no pack sets it and no plan compares it. */
    public const string FOOTER_ITEM = 'setting:storefront.footer';

    /** The items whose stored value also says who saved it (SetSiteChrome::SAVED_AS), which is never a pack's. */
    public const array CHROME_ITEMS = ['setting:storefront.header', self::FOOTER_ITEM];

    public const array BRAND_IMAGES = ['logo', 'logo_dark', 'favicon', 'og_image'];

    private string $locale = '';

    /** @var list<string> */
    private array $locales = [];

    /** @var array<int, array{vocabulary: string, parent_id: int|null, position: int, list_template: string|null, detail_template: string|null, cover: string|null, layout_blocks: array<array-key, mixed>, tr: array<string, array{name: string, slug: string, description?: string}>}> */
    private array $taxonomies = [];

    /** @var array<int, string> taxonomy id → its key (the pack item's when matched, else derived) */
    private array $taxonomyKeys = [];

    /** @var array<int, string> entry id → key */
    private array $entryKeys = [];

    /** @var array<int, string> product id → key */
    private array $productKeys = [];

    /** @var array<int, string|null> matched page id → its live parent page's key (null at the top) */
    private array $pageParents = [];

    /** @var array<string, array{id: int, key: string, mime: string, size: int}|null> */
    private array $slots = [];

    /** Slots resolved to the pack's own file (the rest of the resolved ones use a legacy image). */
    private int $packed = 0;

    /** @var array<string, true> slots that name a file in the pack */
    private array $slotFiles = [];

    /** @var array<string, string> each media address the plan wrote into a setting → the storage key it names */
    private array $minted = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, int> pack key → matched record id (taxonomies, entries, products, menus) */
    private array $matched = [];

    /** @var array<string, string> pack key → the earlier ledger key it carries on (a renamed or moved category) */
    private array $carried = [];

    /** @var array<string, array<string, string>> pack key → locale → the address the load gives it */
    private array $plannedPaths = [];

    /** @var array<string, list<int>> category key → ids of the routes of the posts and products it carries along */
    private array $branchRoutes = [];

    /** @var array<string, list<array{column: string, id: int, locale: string, from: string, to: string}>> category key → the moves of the posts and products it carries along */
    private array $carriedMoves = [];

    /** @var array<string, array{key: string, type: string}> category key → the section this load builds on it (a new binding) */
    private array $plannedSections = [];

    private bool $lock = false;

    /** The row lock of the --apply re-plan (see the class comment). */
    private const string LOCK = 'for no key update';

    /** The kinds a category relink carries along: pivot, item column, item table, translation table. */
    private const array BRANCH_KINDS = [
        'post' => ['entry_taxonomies', 'entry_id', 'entries', 'entry_translations'],
        'product' => ['product_taxonomies', 'product_id', 'products', 'product_translations'],
    ];

    public function __construct(
        private readonly CurrentSite $site,
        private readonly MediaUrlResolver $urls,
        private readonly PathBuilder $paths,
        private readonly PermalinkConfig $permalinks,
        private readonly CategoryRelinker $relinker,
    ) {}

    /**
     * @param  list<string>  $forced  --force-item keys
     * @param  bool  $lock  read the rows the plan rests on FOR NO KEY UPDATE (only inside the --apply transaction)
     *
     * @throws PackRejected the pack's languages do not fit the site, or a forced key is not in the pack
     */
    public function plan(Pack $pack, string $siteUlid, string $siteName, string $host, array $forced = [], bool $lock = false): Plan
    {
        $this->reset();
        $this->lock = $lock;
        $this->languages($pack);

        foreach ($forced as $key) {
            if ($pack->item($key) === null) {
                throw new PackRejected("Refused: --force-item {$key} is not an item of the pack.");
            }
        }

        $ledger = Ledger::read($pack->code, $lock);
        $ledgerItems = $ledger['items'] ?? [];
        $this->resolveSlots($pack);
        $this->loadTaxonomies();

        $items = [];
        $context = new PlanContext($pack, $ledgerItems, $forced);
        foreach ($this->taxonomyItems($pack, $context) as $planned) {
            $items[] = $planned;
        }
        $sections = $this->sectionItems($pack, $context, $items);
        $entries = $this->entryItems($pack, $context);
        $products = $this->productItems($pack, $context);
        $menus = $this->menuItems($pack, $context);
        $forms = $this->formItems($pack, $context);

        foreach ($pack->items as $item) {
            $planned = match ($item->kind) {
                'setting' => $this->settingItem($item, $context),
                'profile' => $this->profileItem($item, $context),
                'taxonomy' => null,
                'section' => $sections[$item->key] ?? null,
                'product' => $products[$item->key] ?? null,
                'post', 'page' => $entries[$item->key] ?? null,
                'menu' => $menus[$item->key] ?? null,
                'form' => $forms[$item->key] ?? null,
                'redirect' => $this->redirectItem($item, $context, $entries),
                default => null,
            };
            if ($planned !== null) {
                $items[] = $planned;
            }
        }
        $items = $this->addresses($items);
        // By kind; among the sections, the removals first (a category the removed one covers is free
        // before another section takes it).
        usort($items, fn (PlanItem $a, PlanItem $b): int => [array_search($a->item->kind, Pack::KINDS, true), $a->item->removes() ? 0 : 1]
            <=> [array_search($b->item->kind, Pack::KINDS, true), $b->item->removes() ? 0 : 1]);

        $this->gridWarnings($pack);
        $orphans = array_values(array_diff(array_keys($ledgerItems), array_map(fn (PackItem $item): string => $item->key, $pack->items), array_values($this->carried)));
        sort($orphans, SORT_STRING);

        $resolved = count(array_filter($this->slots, fn (?array $slot): bool => $slot !== null));

        return new Plan(
            pack: $pack,
            siteUlid: $siteUlid,
            siteName: $siteName,
            host: $host,
            items: $items,
            forced: $forced,
            orphans: $orphans,
            warnings: array_values(array_unique($this->warnings)),
            ledger: $ledger,
            media: ['slots' => count($pack->slots), 'resolved' => $resolved, 'packed' => $this->packed],
            carried: $this->carried,
        );
    }

    /**
     * The address each category, page, post and product of the last plan is given, per language
     * (only the items that write, and only where the platform would route them).
     *
     * @return array<string, array<string, string>>
     */
    public function plannedPaths(): array
    {
        return $this->plannedPaths;
    }

    /**
     * Ids of the routes of the posts and products a category write of the last plan carries along.
     *
     * @return list<int>
     */
    public function branchRoutes(string $key): array
    {
        return $this->branchRoutes[$key] ?? [];
    }

    /**
     * Where each post and product a category write of the last plan carries along moves to — one
     * line per address that changes, under every moving category above the item.
     *
     * @return array<string, list<array{column: string, id: int, locale: string, from: string, to: string}>>
     */
    public function carriedMoves(): array
    {
        return $this->carriedMoves;
    }

    /** The record a planned key was matched to (after the plan; internal to the loader). */
    public function matchedId(string $key): ?int
    {
        return $this->matched[$key] ?? null;
    }

    /**
     * Each matched page's live parent page, by key, as the last plan read it: the ledger records
     * it so a later plan can tell a page staff moved from one the pack never placed.
     *
     * @return array<int, string|null>
     */
    public function pageParents(): array
    {
        return $this->pageParents;
    }

    /** @return array{id: int, key: string, mime: string, size: int}|null */
    public function slot(string $name): ?array
    {
        return $this->slots[$name] ?? null;
    }

    /** The live record id of a page, post, product or category key the pack does not hold. */
    public function liveTarget(string $key): ?int
    {
        $maps = match (true) {
            str_starts_with($key, 'tax:') => $this->taxonomyKeys,
            str_starts_with($key, 'product:') => $this->productKeys,
            default => $this->entryKeys,
        };
        $id = array_search($key, $maps, true);

        return is_int($id) ? $id : null;
    }

    public function defaultLocale(): string
    {
        return $this->locale;
    }

    private function reset(): void
    {
        $this->locale = '';
        $this->locales = [];
        $this->taxonomies = [];
        $this->taxonomyKeys = [];
        $this->entryKeys = [];
        $this->productKeys = [];
        $this->pageParents = [];
        $this->slots = [];
        $this->packed = 0;
        $this->slotFiles = [];
        $this->minted = [];
        $this->warnings = [];
        $this->matched = [];
        $this->carried = [];
        $this->plannedPaths = [];
        $this->branchRoutes = [];
        $this->carriedMoves = [];
        $this->plannedSections = [];
        $this->lock = false;
    }

    /**
     * The query, read FOR NO KEY UPDATE on the --apply re-plan.
     *
     * @template TQuery of Builder<*>|Relation<*, *, *>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function locked(Builder|Relation $query): Builder|Relation
    {
        if ($this->lock) {
            $query->lock(self::LOCK);
        }

        return $query;
    }

    private function languages(Pack $pack): void
    {
        $rows = SiteLocale::query()->where('enabled', true)->get(['locale', 'is_default']);
        $default = $rows->firstWhere('is_default', true);
        $enabled = $rows->pluck('locale')->map(fn (mixed $locale): string => Cast::string($locale))->all();

        if ($default === null || $default->locale !== $pack->defaultLocale) {
            throw new PackRejected("Refused: the pack's default language '{$pack->defaultLocale}' is not the site's default language.");
        }
        $missing = array_diff($pack->locales, $enabled);
        if ($missing !== []) {
            throw new PackRejected('Refused: the site has not enabled the language(s) '.implode(', ', $missing).' the pack uses.');
        }

        $this->locale = $pack->defaultLocale;
        $this->locales = $pack->locales;
    }

    // ---------------------------------------------------------------- images

    /** The picture or file of each slot the website already holds; an SVG icon of a contact channel is none. */
    private function resolveSlots(Pack $pack): void
    {
        $hashes = [];
        foreach ($pack->slots as $name => $slot) {
            $this->slots[$name] = null;
            $file = $slot['file'] ?? null;
            if (is_string($file) && $file !== '') {
                $this->slotFiles[$name] = true;
                $hashes[$name] = Cast::string($slot['collection'] ?? 'library')."\0".hash_file('sha256', $pack->dir.'/'.$file);
            }
        }
        if ($hashes !== []) {
            $rows = Media::query()->choosable()->whereIn('hash', array_values(array_unique(array_map(fn (string $at): string => explode("\0", $at, 2)[1], $hashes))))
                ->get(['id', 'collection', 'hash', 'storage_key', 'mime', 'size']);
            $byHash = [];
            foreach ($rows as $row) {
                $byHash[$row->collection."\0".$row->hash] = $row;
            }
            foreach ($hashes as $name => $at) {
                $row = $byHash[$at] ?? null;
                if ($row instanceof Media) {
                    $this->slots[$name] = ['id' => $row->id, 'key' => $row->storage_key, 'mime' => $row->mime, 'size' => $row->size];
                    $this->packed++;
                }
            }
        }

        // A legacy key names a file filed before website codes; media:rekey-site files it under the
        // site's code and records the old key in meta.moved_from, the seeders copy it there and record
        // it in meta.seed_source. The row holding the key wins, else the oldest moved row, else the
        // oldest seeded one.
        $keys = [];
        foreach ($pack->slots as $name => $slot) {
            $legacy = $slot['legacy_key'] ?? null;
            if ($this->slots[$name] === null && is_string($legacy) && $legacy !== '') {
                $keys[$name] = $legacy;
            }
        }
        if ($keys === []) {
            return;
        }

        $wanted = array_values(array_unique($keys));
        $byKey = Media::query()->choosable()->whereIn('storage_key', $wanted)->get(['id', 'storage_key', 'mime', 'size'])->keyBy('storage_key');
        $byPrevious = [];
        foreach (['moved_from', 'seed_source'] as $field) {
            $previousRows = Media::query()->choosable()->select(['id', 'storage_key', 'mime', 'size'])->selectRaw("meta->>'{$field}' AS previous_key")
                ->whereIn(DB::raw("meta->>'{$field}'"), $wanted)->orderBy('id')->get();
            foreach ($previousRows as $row) {
                $byPrevious[Cast::string($row->getAttribute('previous_key'))] ??= $row;
            }
        }
        foreach ($keys as $name => $key) {
            $row = $byKey->get($key) ?? $byPrevious[$key] ?? null;
            if ($row instanceof Media) {
                $this->slots[$name] = ['id' => $row->id, 'key' => $row->storage_key, 'mime' => $row->mime, 'size' => $row->size];
            }
        }
    }

    /** Why a slot did not resolve, for a warning: its file is not uploaded yet, or it has none. */
    private function unresolved(string $slot): string
    {
        return isset($this->slotFiles[$slot])
            ? "image slot '{$slot}' is not uploaded yet (run with --media first)"
            : "image slot '{$slot}' has no file and no existing image";
    }

    /**
     * A document slot's resolved file, or null: a slot that resolved (by `legacy_key`) to a file the
     * download button does not take, an image, counts as unresolved.
     *
     * @return array{id: int, key: string, mime: string, size: int}|null
     */
    private function document(string $name): ?array
    {
        $slot = $this->slots[$name] ?? null;

        return $slot !== null && in_array($slot['mime'], ButtonLink::DOCUMENT_MIMES, true) ? $slot : null;
    }

    /**
     * A body with every `{"media": slot}` replaced by the slot's media id — or left out when the
     * slot does not resolve (a list element is dropped, an object prop is removed). A file button
     * gets the document's storage key and its label the document's type and size; a document that
     * does not resolve leaves the button out and its label as the plain text.
     */
    private function resolveBody(mixed $value, string $at): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $list = array_is_list($value);
        $out = [];
        foreach ($value as $key => $child) {
            if (PackValidator::isFileButton($child)) {
                $name = $child['file']['media'];
                $slot = $this->document($name);
                if ($slot === null) {
                    $this->warnings[] = "{$at}: ".(isset($this->slots[$name])
                        ? "document slot '{$name}' names a file that is not a document"
                        : str_replace('image slot', 'document slot', $this->unresolved($name))).'; the download button is left out.';

                    continue;
                }
                $out[$key] = ['k' => 'file', 'file' => $slot['key']];

                continue;
            }
            if (PackValidator::isFileLabel($child)) {
                $slot = $this->document($child['type_and_size_of']);
                $out[$key] = $slot === null
                    ? $child['text']
                    : $child['text'].' ('.Media::typeAndSize($slot['mime'], $slot['size']).')';

                continue;
            }
            if (PackValidator::isMediaRef($child)) {
                $slot = $this->slots[$child['media']] ?? null;
                if ($slot === null) {
                    $this->warnings[] = "{$at}: {$this->unresolved($child['media'])}; the image is left out.";

                    continue;
                }
                $out[$key] = $slot['id'];

                continue;
            }
            $out[$key] = $this->resolveBody($child, $at);
        }

        return $list ? array_values($out) : $out;
    }

    // ---------------------------------------------------------------- verdict

    /**
     * @param  array<string, mixed>|null  $current
     * @param  array<string, mixed>  $desired
     * @param  list<string>  $notes
     * @param  string|null  $evidence  why a record with no ledger entry counts as staff-edited
     */
    private function decide(
        PlanContext $context,
        PackItem $item,
        ?array $current,
        array $desired,
        ?string $ref,
        ?int $recordId,
        array $notes = [],
        ?string $evidence = null,
        bool $draftPending = false,
        ?string $conflict = null,
        ?int $trashedId = null,
    ): PlanItem {
        $ledger = $context->ledger[$this->carried[$item->key] ?? $item->key] ?? null;
        $forced = in_array($item->key, $context->forced, true);

        if ($conflict !== null) {
            return new PlanItem($item, PlanItem::CONFLICT, $current, $desired, $ref, $recordId, [$conflict]);
        }

        if ($current === null) {
            if ($ledger !== null && ! $forced) {
                return new PlanItem($item, PlanItem::SKIP_DELETED, null, $desired, $ref, $recordId, ['deleted by staff since the last load; --force-item to recreate']);
            }

            if ($forced && $trashedId !== null) {
                return new PlanItem($item, PlanItem::CREATE, null, $desired, $ref, $trashedId, [...$notes, 'restored from the trash'], true);
            }

            return new PlanItem($item, PlanItem::CREATE, null, $desired, $ref, null, $notes, $forced);
        }

        $currentHash = CanonicalHash::of($current);
        if ($currentHash === CanonicalHash::of($desired)) {
            return new PlanItem($item, PlanItem::UNCHANGED, $current, $desired, $ref, $recordId);
        }

        $skip = null;
        if ($draftPending) {
            $skip = [PlanItem::SKIP_DRAFT, 'a staff draft is waiting; overwriting would make it stale'];
        } elseif ($ledger !== null && ! in_array($ledger['hash'], [...self::ledgerHashes($current, $ledger, $desired), ...self::olderMaskHashes($item, $current)], true) && ! self::bandButtonMatches($current, $ledger, $desired)) {
            $skip = [PlanItem::SKIP_EDITED, 'edited by staff since the last load'];
        } elseif ($ledger === null && $evidence !== null) {
            $skip = [PlanItem::SKIP_EDITED, $evidence];
        }

        if ($skip !== null) {
            if (! $forced) {
                return new PlanItem($item, $skip[0], $current, $desired, $ref, $recordId, [$skip[1].'; --force-item to overwrite']);
            }
            $notes[] = "forced over {$skip[0]}";
        }

        if (($current['status'] ?? null) === 'published' && ($desired['status'] ?? null) === 'draft') {
            $notes[] = 'unpublish'.(($item->data['verified'] ?? true) === false ? ' (unverified: '.self::quote(Cast::strings($item->data['claims'] ?? [])).')' : '');
        }

        $verdict = $ledger === null && ! $forced ? PlanItem::ADOPT : PlanItem::UPDATE;

        return new PlanItem($item, $verdict, $current, $desired, $ref, $recordId, $notes, $forced);
    }

    /**
     * The hashes a ledger line may hold for this live state: the state itself, and the state as
     * the line recorded it while the item named no date, no featured flag or no parent page. The state without its
     * parent is accepted only from a line that does not record the page's parent (written before
     * parents were managed), or one whose recorded parent is still the live one: a page staff moved
     * since the last load is never taken for the loader's own write.
     *
     * Each also with every download button whose file left the library for good (a `media` ulid no
     * row holds, so filesByKey could not give its key back) read as the button the plan writes at
     * the same place: the file is gone, so the button is no member's edit, and the item is planned
     * as an update that writes the pack's button again, never as skipped.
     *
     * @param  array<string, mixed>  $current
     * @param  array{hash: string, ref: string, parent?: string|null, created?: bool}  $ledger
     * @param  array<string, mixed>|null  $desired
     * @return list<string>
     */
    private static function ledgerHashes(array $current, array $ledger, ?array $desired = null): array
    {
        $optional = [[], ['published_at' => true], ['featured' => true], ['published_at' => true, 'featured' => true]];
        $readings = [$current];
        if ($desired !== null) {
            $asPlanned = self::goneFilesAsPlanned($current, $desired);
            if ($asPlanned !== $current) {
                $readings[] = Cast::arr($asPlanned);
            }
        }
        $states = [];
        foreach ($readings as $reading) {
            array_push($states, ...self::ledgerStates($reading, $ledger, $optional));
        }

        return array_values(array_unique(array_map(CanonicalHash::of(...), $states)));
    }

    /**
     * The hash of a heading decoration with no mask picture as a load recorded it while the blank mask
     * was stored as `mask_media` (or not at all) instead of `mask_ulid`: the same decoration, so it is
     * no member's edit. None for another item, or once a picture is set.
     *
     * @param  array<string, mixed>  $current
     * @return list<string>
     */
    private static function olderMaskHashes(PackItem $item, array $current): array
    {
        if ($item->key !== self::HEADING_ITEM || ($current['mask_ulid'] ?? '') !== '' || ($current['mask_media'] ?? '') !== '') {
            return [];
        }
        $older = array_diff_key($current, ['mask_ulid' => true, 'mask_media' => true]);

        return [CanonicalHash::of($older), CanonicalHash::of(['mask_media' => ''] + $older)];
    }

    /**
     * Whether the ledger line holds the hash of a state whose «Băng chuyển ảnh» buttons sat on the band, as
     * a load recorded it before cms:slider-slide-buttons moved a stored body's buttons onto the slides (the
     * move is not a staff edit). Each distinct button value among the slides is tried as the band's (the
     * editor offers at most five slides; more only means fewer tries); only a hash equal to the stored one
     * counts. Not recoverable, so planned skip:edited (`--force-item` loads the item anyway): a slide that
     * held its own value equal to the band's; a band dropped because every slide had its own; and a body
     * that needs a different try per button field, or per slider when it holds several (one try applies to
     * every field and every slider).
     *
     * @param  array<string, mixed>  $current
     * @param  array{hash: string, ref: string, parent?: string|null, created?: bool}  $ledger
     * @param  array<string, mixed>|null  $desired
     */
    private static function bandButtonMatches(array $current, array $ledger, ?array $desired): bool
    {
        $tried = [];
        for ($rank = 0; $rank < 5; $rank++) {
            $lifted = SlideButtons::liftToBand($current, $rank);
            if (! is_array($lifted) || $lifted === $current || in_array($lifted, $tried, true)) {
                continue;
            }
            $tried[] = $lifted;
            if (in_array($ledger['hash'], self::ledgerHashes(Cast::arr($lifted), $ledger, $desired), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array{hash: string, ref: string, parent?: string|null, created?: bool}  $ledger
     * @param  list<array<string, true>>  $optional
     * @return list<array<string, mixed>>
     */
    private static function ledgerStates(array $current, array $ledger, array $optional): array
    {
        $states = array_map(fn (array $drop): array => array_diff_key($current, $drop), $optional);
        if (! array_key_exists('parent', $ledger) || (array_key_exists('parent', $current) && $ledger['parent'] === $current['parent'])) {
            foreach ($optional as $drop) {
                $states[] = array_diff_key($current, $drop + ['parent' => true]);
            }
        }

        return $states;
    }

    /**
     * $current with every download button that still names its file by a ulid (filesByKey found no
     * row for it: the file was purged) given the file the plan writes at the same place, when the
     * plan writes a download button there; anything else as it is.
     */
    private static function goneFilesAsPlanned(mixed $current, mixed $desired): mixed
    {
        if (! is_array($current)) {
            return $current;
        }
        if (($current['k'] ?? null) === 'file') {
            $planned = is_array($desired) && ($desired['k'] ?? null) === 'file' && is_string($desired['file'] ?? null) ? $desired['file'] : null;
            if ($planned === null || ButtonLink::fileRef($current) === null) {
                return $current;
            }
            unset($current['media']);
            $current['file'] = $planned;

            return $current;
        }
        foreach ($current as $key => $child) {
            $current[$key] = self::goneFilesAsPlanned($child, is_array($desired) ? ($desired[$key] ?? null) : null);
        }

        return $current;
    }

    /** @param list<string> $claims */
    private static function quote(array $claims): string
    {
        $first = $claims[0] ?? '';

        return '"'.(mb_strlen($first) > 60 ? mb_substr($first, 0, 57).'…' : $first).'"'.(count($claims) > 1 ? ' …' : '');
    }

    // ---------------------------------------------------------------- taxonomies

    private function loadTaxonomies(): void
    {
        $rows = $this->locked(Taxonomy::query())->get(['id', 'vocabulary', 'parent_id', 'position', 'list_template', 'detail_template', 'cover_media_id', 'meta']);
        $covers = Media::query()->whereIn('id', $rows->pluck('cover_media_id')->filter()->all())->pluck('storage_key', 'id');
        // Every language, not only the pack's: a category write re-syncs the posts and products under
        // it in every language they are routed in, and their addresses there carry these slugs.
        $translations = $this->locked(TaxonomyTranslation::query())->get(['taxonomy_id', 'locale', 'name', 'slug', 'description', 'card_label', 'seo_title', 'seo_description']);

        foreach ($rows as $row) {
            $this->taxonomies[$row->id] = [
                'vocabulary' => $row->vocabulary,
                'parent_id' => $row->parent_id,
                'position' => $row->position,
                'list_template' => $row->list_template,
                'detail_template' => $row->detail_template,
                'cover' => $row->cover_media_id === null ? null : Cast::stringOrNull($covers[$row->cover_media_id] ?? null),
                'layout_blocks' => Cast::arr(Cast::arr($row->meta)[LayoutSlots::META_KEY] ?? null),
                'tr' => [],
            ];
        }
        foreach ($translations as $translation) {
            if (isset($this->taxonomies[$translation->taxonomy_id])) {
                $this->taxonomies[$translation->taxonomy_id]['tr'][$translation->locale] = ['name' => $translation->name, 'slug' => $translation->slug]
                    + (trim((string) $translation->description) === '' ? [] : ['description' => (string) $translation->description])
                    // Like the intro, part of the state only when set, so a category without one keeps its ledger hash.
                    + (trim((string) $translation->card_label) === '' ? [] : ['card_label' => (string) $translation->card_label])
                    + (trim((string) $translation->seo_title) === '' ? [] : ['seo_title' => (string) $translation->seo_title])
                    + (trim((string) $translation->seo_description) === '' ? [] : ['seo_description' => (string) $translation->seo_description]);
            }
        }
    }

    /** The key a live category is known by when no pack item claims it: tax:<vocabulary>/<root slug>/…/<slug>. */
    private function derivedTaxonomyKey(int $id): string
    {
        $slugs = [];
        $seen = [];
        $cursor = $id;
        while ($cursor !== null && isset($this->taxonomies[$cursor]) && ! isset($seen[$cursor])) {
            $seen[$cursor] = true;
            array_unshift($slugs, $this->taxonomies[$cursor]['tr'][$this->locale]['slug'] ?? 'untitled');
            $cursor = $this->taxonomies[$cursor]['parent_id'];
        }

        return 'tax:'.($this->taxonomies[$id]['vocabulary'] ?? 'unknown').'/'.implode('/', $slugs);
    }

    private function taxonomyKey(int $id): string
    {
        return $this->taxonomyKeys[$id] ??= $this->derivedTaxonomyKey($id);
    }

    /** @return list<PlanItem> */
    private function taxonomyItems(Pack $pack, PlanContext $context): array
    {
        $items = $pack->ofKind('taxonomy');
        foreach ($items as $item) {
            $chain = PackValidator::taxonomyChain($item->key);
            if ($chain === null) {
                continue;
            }
            $parentKey = Cast::stringOrNull($item->data['parent'] ?? null);
            $parentId = $parentKey === null ? null : ($this->matched[$parentKey] ?? null);
            if ($parentKey !== null && $parentId === null) {
                continue;   // the parent is new, so is this one
            }
            $slug = $chain['slugs'][count($chain['slugs']) - 1];
            $names = [$slug, ...Cast::strings($item->data['was'] ?? [])];
            $found = null;
            foreach ($names as $name) {
                foreach ($this->taxonomies as $id => $row) {
                    if (! in_array($id, $this->matchedOf($pack->ofKind('taxonomy')), true) && $row['vocabulary'] === $chain['vocabulary'] && $row['parent_id'] === $parentId && ($row['tr'][$this->locale]['slug'] ?? null) === $name) {
                        $found = $id;
                        break 2;
                    }
                }
            }
            if ($found !== null) {
                $this->matched[$item->key] = $found;
                $this->taxonomyKeys[$found] = $item->key;
            }
        }

        // Addresses (conflicts, and the posts a rename moves) are checked once every item is planned.
        $planned = [];
        foreach ($items as $item) {
            $id = $this->matched[$item->key] ?? null;
            $current = $id === null ? null : $this->taxonomyState($id);
            $desired = $this->desiredTaxonomy($item, $current);
            $notes = [];

            // A category whose key changed (renamed through `was`, or under a renamed parent) keeps
            // the ledger line of its earlier key, so a staff edit since the last load still counts.
            $ref = $current === null ? null : $this->derivedTaxonomyKey((int) $id);
            if ($ref !== null && ! isset($context->ledger[$item->key]) && isset($context->ledger[$ref]) && $pack->item($ref) === null) {
                $this->carried[$item->key] = $ref;
            }

            $planned[] = $this->decide($context, $item, $current, $desired, $ref, $id, $notes);
        }

        return $planned;
    }

    /**
     * Record ids already claimed by these items (ids are only unique within one kind).
     *
     * @param  list<PackItem>  $items
     * @return list<int>
     */
    private function matchedOf(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (isset($this->matched[$item->key])) {
                $ids[] = $this->matched[$item->key];
            }
        }

        return $ids;
    }

    private function taxonomySlug(PackItem $item): string
    {
        $chain = PackValidator::taxonomyChain($item->key);

        return $chain === null ? '' : $chain['slugs'][count($chain['slugs']) - 1];
    }

    /** @return array<string, mixed> */
    public function taxonomyState(int $id): array
    {
        $row = $this->taxonomies[$id];
        $translations = [];
        foreach ($this->locales as $locale) {
            $translations[$locale] = $row['tr'][$locale] ?? null;
        }

        // The intro picture and the category's own block slots are part of the state only when the category
        // has them, so a category without them keeps the state (and ledger hash) it had.
        $state = [
            'vocabulary' => $row['vocabulary'],
            'parent' => $row['parent_id'] === null ? null : $this->taxonomyKey($row['parent_id']),
            'position' => $row['position'],
            'list_template' => $row['list_template'],
            'detail_template' => $row['detail_template'],
        ];
        if ($row['layout_blocks'] !== []) {
            $state['layout_blocks'] = $row['layout_blocks'];
        }
        if ($row['cover'] !== null) {
            $state['cover'] = $row['cover'];
        }
        $state['translations'] = $translations;

        return $state;
    }

    /**
     * @param  array<string, mixed>|null  $current
     * @return array<string, mixed>
     */
    private function desiredTaxonomy(PackItem $item, ?array $current): array
    {
        $chain = PackValidator::taxonomyChain($item->key);
        $names = Cast::arr($item->data['name'] ?? null);
        $slugs = Cast::arr($item->data['slug'] ?? null);
        $live = Cast::arr($current['translations'] ?? null);

        $translations = [];
        foreach ($this->locales as $locale) {
            $name = Cast::stringOrNull($names[$locale] ?? null);
            $translation = $name === null
                ? ($live[$locale] ?? null)
                : ['name' => $name, 'slug' => $locale === $this->locale ? $this->taxonomySlug($item) : Cast::string($slugs[$locale] ?? null, $this->taxonomySlug($item))];
            if ($name !== null) {
                $intro = array_key_exists($locale, Cast::arr($item->data['description'] ?? null))
                    ? (TaxonomyRules::description(Cast::string(Cast::arr($item->data['description'])[$locale])) ?? '')
                    : Cast::string(Cast::arr($live[$locale] ?? null)['description'] ?? null);
                if ($intro !== '') {
                    $translation = Cast::arr($translation) + ['description' => $intro];
                }
                // The card label the same way: a pack that names it sets it ('' or null clears it), one that does not keeps the live one.
                $label = array_key_exists($locale, Cast::arr($item->data['card_label'] ?? null))
                    ? (TaxonomyRules::cardLabel(Cast::string(Cast::arr($item->data['card_label'])[$locale])) ?? '')
                    : Cast::string(Cast::arr($live[$locale] ?? null)['card_label'] ?? null);
                if ($label !== '') {
                    $translation = Cast::arr($translation) + ['card_label' => $label];
                }
                // The Google title and description the same way.
                foreach (['seo_title', 'seo_description'] as $field) {
                    $seo = array_key_exists($locale, Cast::arr($item->data[$field] ?? null))
                        ? (TaxonomyRules::seoText(Cast::string(Cast::arr($item->data[$field])[$locale])) ?? '')
                        : Cast::string(Cast::arr($live[$locale] ?? null)[$field] ?? null);
                    if ($seo !== '') {
                        $translation = Cast::arr($translation) + [$field => $seo];
                    }
                }
            }
            $translations[$locale] = $translation;
        }

        $extra = [];
        $cover = $item->data['cover'] ?? null;
        if (PackValidator::isMediaRef($cover)) {
            $slot = $this->slots[$cover['media']] ?? null;
            if ($slot === null) {
                $this->warnings[] = "{$item->key}: {$this->unresolved($cover['media'])}; the category keeps its live picture.";
            }
            $key = $slot['key'] ?? Cast::stringOrNull($current['cover'] ?? null);
        } else {
            $key = Cast::stringOrNull($current['cover'] ?? null);
        }
        if ($key !== null) {
            $extra['cover'] = $key;
        }

        $desired = $extra + [
            'vocabulary' => $chain['vocabulary'] ?? '',
            'parent' => Cast::stringOrNull($item->data['parent'] ?? null),
            'position' => array_key_exists('position', $item->data) ? Cast::int($item->data['position']) : Cast::int($current['position'] ?? null),
            'list_template' => array_key_exists('list_template', $item->data) ? Cast::stringOrNull($item->data['list_template']) : Cast::stringOrNull($current['list_template'] ?? null),
            'detail_template' => array_key_exists('detail_template', $item->data) ? Cast::stringOrNull($item->data['detail_template']) : Cast::stringOrNull($current['detail_template'] ?? null),
        ];
        // The block slots the pack names replace the same slots live; a slot it does not name (one an
        // editor set, or set to none) stays as it is.
        $layout = Cast::arr($current['layout_blocks'] ?? null);
        if (is_array($item->data['layout_blocks'] ?? null) && $item->data['layout_blocks'] !== []) {
            $layout = array_replace($layout, $this->cleanedSlots(Cast::arr($item->data['layout_blocks'])));
        }
        if ($layout !== []) {
            $desired['layout_blocks'] = $layout;
        }
        $desired['translations'] = $translations;

        return $desired;
    }

    // ---------------------------------------------------------------- content sections

    /**
     * Each pack section's line: the site's section under the same key, or a new one. A section
     * covers one category or several side by side (content_section_categories); its first one is
     * fixed (the loader never moves a section to another category), a category it covers is never
     * taken off it, and others may be added. It is never changed to another kind or to other
     * permissions (a conflict), and a category another section covers is not added to it, unless
     * the pack removes that section in the same load (the removal is written first). A new section
     * is refused when an active workflow already waits on its key: the workflow would govern the
     * branch's posts the moment the section exists, and no one chose that for them. A site's section
     * the loader has not written before keeps its label, icon and order (skip:edited, as products:
     * nothing tells a staff choice apart from an old default); when those already match the pack
     * and only the categories differ, it is adopted (no screen lets staff choose a section's
     * categories, so there is no staff choice to keep). Whether a new category takes its branch
     * from another section or moves a post's address is decided once the category tree is planned
     * (sectionMoves).
     *
     * @param  list<PlanItem>  $taxonomies  the plan's category lines
     * @return array<string, PlanItem>
     */
    private function sectionItems(Pack $pack, PlanContext $context, array $taxonomies): array
    {
        $items = $pack->ofKind('section');
        if ($items === []) {
            return [];
        }

        $live = [];
        $keys = array_map(fn (PackItem $item): string => $item->anchor(), $items);
        foreach ($this->locked(ContentSection::query()->whereIn('key', $keys))->get(['id', 'key', 'label', 'icon', 'sort_order', 'entry_type', 'taxonomy_id', 'permission_prefix', 'list_template', 'detail_template', 'meta']) as $row) {
            $live[$row->key] = $row;
        }
        $bound = [];   // category id → the section that covers it
        $covers = [];  // section key → the category ids it covers
        foreach ($this->locked(ContentSectionCategory::query()
            ->join('content_sections as cs', fn (JoinClause $join) => $join->on('cs.id', '=', 'content_section_categories.content_section_id')
                ->on('cs.site_id', '=', 'content_section_categories.site_id')))
            ->orderBy('content_section_categories.taxonomy_id')
            ->toBase()->get(['content_section_categories.taxonomy_id', 'cs.key']) as $row) {
            $bound[Cast::int($row->taxonomy_id)] = Cast::string($row->key);
            $covers[Cast::string($row->key)][] = Cast::int($row->taxonomy_id);
        }
        $removing = [];   // section keys the pack removes
        foreach ($items as $item) {
            if ($item->removes()) {
                $removing[$item->anchor()] = true;
            }
        }
        // Accepted race: a workflow switched on, or a section added by staff, between the apply's re-plan and its
        // commit is not blocked. The window is one transaction, and the next plan shows it.
        $waiting = [];   // section key → the active workflow already keyed to it
        foreach ($this->locked(Workflow::query()->whereIn('applies_to_type', $keys)->where('is_active', true))->get(['applies_to_type', 'name']) as $workflow) {
            $waiting[$workflow->applies_to_type] ??= $workflow->name;
        }
        $created = [];
        foreach ($taxonomies as $planned) {
            if ($planned->verdict === PlanItem::CREATE && $planned->recordId === null) {
                $created[$planned->item->key] = true;
            }
        }

        $removals = [];
        $planned = [];
        foreach ($items as $item) {
            $key = $item->anchor();
            if ($item->removes()) {
                $removals[$item->key] = $this->sectionRemoval($context, $item, $live[$key] ?? null, $waiting[$key] ?? null, $covers[$key] ?? []);

                continue;
            }
            $categoryKeys = $item->sectionCategories();
            $categoryKey = $categoryKeys[0] ?? '';
            $categoryId = $this->matched[$categoryKey] ?? null;
            $row = $live[$key] ?? null;
            $current = $row === null ? null : $this->sectionState($row, $covers[$key] ?? []);
            $desired = $this->desiredSection($item, $current);
            $added = $row === null ? $categoryKeys : array_values(array_diff($categoryKeys, [Cast::stringOrNull($current['category'] ?? null), ...Cast::strings($current['more_categories'] ?? [])]));
            $dropped = $row === null ? [] : array_values(array_diff(Cast::strings($current['more_categories'] ?? []), $categoryKeys));
            $taken = null;   // a category this section would add that another one covers
            foreach ($added as $adding) {
                $id = $this->matched[$adding] ?? null;
                if ($id === null && ! isset($created[$adding])) {
                    $taken = "{$adding} is not on the site and this load does not create it";
                    break;
                }
                if ($id !== null && isset($bound[$id]) && $bound[$id] !== $key && ! isset($removing[$bound[$id]])) {
                    $taken = "{$adding} is already the section «{$bound[$id]}»; a category carries one section";
                    break;
                }
            }
            $conflict = match (true) {
                $row === null => match (true) {
                    $taken !== null => $taken,
                    isset($waiting[$key]) => "the workflow «{$waiting[$key]}» already waits on the section key «{$key}»; it would govern the posts of {$categoryKey} the moment the section exists: switch that workflow off, or give the section another key, first",
                    default => null,
                },
                $row->entry_type !== 'post' => "the site's section «{$key}» is not a post section; the loader never changes a section's kind",
                ! in_array($row->permission_prefix, [null, '', 'entries'], true) => "the site's section «{$key}» uses the «{$row->permission_prefix}» permissions; the loader never changes a section's permissions",
                $row->taxonomy_id === null || Cast::int($row->taxonomy_id) !== $categoryId => "the site's section «{$key}» is built on ".(Cast::stringOrNull($current['category'] ?? null) ?? 'no category').'; the loader never moves a section to another category',
                $dropped !== [] => "the site's section «{$key}» also covers ".implode(', ', $dropped).'; the loader never takes a category off a section',
                default => $taken,
            };

            // Only the categories differ: nothing staff chose is overwritten.
            $onlyCategories = $current !== null
                && CanonicalHash::of(array_diff_key($current, ['more_categories' => true])) === CanonicalHash::of(array_diff_key($desired, ['more_categories' => true]));
            $line = $this->decide(
                $context,
                $item,
                $current,
                $desired,
                $row === null ? null : $key,
                $row?->id,
                evidence: $onlyCategories ? null : 'a section the loader has not written before keeps the label, icon and order the site gave it',
                conflict: $conflict,
            );
            if ($line->writes()) {
                foreach ($added as $adding) {
                    $this->plannedSections[$adding] = ['key' => $key, 'type' => 'posts'];
                }
            }
            $planned[$item->key] = $line;
        }

        return $removals + $planned;
    }

    /**
     * The line of a section the pack removes. Only a section this loader created and nobody changed
     * since may go: one the pack's ledger records as created here (a line written before lines
     * recorded that does not say, so it goes only when the run names it with --force-item: the
     * person vouches the load created it), whose label, icon and menu place still hash as
     * the ledger recorded, whose kind and permissions are the loader's, and on which staff set no
     * layout or setting of their own. Refused while an active workflow uses its key (its posts would
     * leave that workflow). Not on the site: nothing to remove. Where its posts go, and whether any
     * address moves, is decided once the category tree is planned (sectionRemovals).
     *
     * @param  list<int>  $covered  the category ids it covers
     */
    private function sectionRemoval(PlanContext $context, PackItem $item, ?ContentSection $row, ?string $workflow, array $covered): PlanItem
    {
        $key = $item->anchor();
        $desired = [PackItem::REMOVE => true];
        if ($row === null) {
            return new PlanItem($item, PlanItem::UNCHANGED, null, $desired, null, null, ['not on the site; nothing to remove']);
        }
        $current = $this->sectionState($row, $covered);
        $ledger = $context->ledger[$item->key] ?? null;
        $hashes = $ledger === null ? [] : self::ledgerHashes($current, $ledger);
        $conflict = match (true) {
            $ledger === null => "the site's section «{$key}» was not created by this pack's loads (no ledger line); a pack removes only a section it created",
            ($ledger['created'] ?? false) !== true && ! in_array($item->key, $context->forced, true) => ($ledger['created'] ?? null) === false
                ? "the loader took the section «{$key}» over from the site; a pack removes only a section it created"
                : "the ledger line of the section «{$key}» predates the record of who created it; if this pack's load created it, --force-item={$item->key} to remove it",
            ! in_array($ledger['hash'], $hashes, true) => "the section «{$key}» was edited by staff since the last load (label, icon or menu place); the loader removes only a section exactly as it wrote it",
            $row->entry_type !== 'post' || ! in_array($row->permission_prefix, [null, '', 'entries'], true) => "the section «{$key}» no longer has the kind or permissions the loader gave it; the loader removes only a section exactly as it wrote it",
            $row->list_template !== null || $row->detail_template !== null || Cast::arr($row->meta) !== [] => "staff gave the section «{$key}» layouts or settings of its own; the loader removes only a section exactly as it wrote it",
            $workflow !== null => "the workflow «{$workflow}» is active on the section «{$key}»; removing the section would take its posts out of it: switch that workflow off first",
            default => null,
        };
        if ($conflict !== null) {
            return new PlanItem($item, PlanItem::CONFLICT, $current, $desired, $key, $row->id, [$conflict]);
        }

        // Removed on the run's word that the load created it (a ledger line that does not say).
        $vouched = ($ledger['created'] ?? null) === null;

        return new PlanItem($item, PlanItem::REMOVE, $current, $desired, $key, $row->id, [], $vouched);
    }

    /**
     * What removing each section does once the tree is planned: the posts of its branches then
     * belong, category by category, to the nearest section above (in the tree the load leaves) or to
     * the section the load adds that category to, which must exist, or they would show in no admin
     * list; and no post address may move (a post's address follows its section's permalink). A
     * removal that passes leaves $bindings without the section (its categories in $freed), so every
     * address this load composes is the one the site has after it; the line says where the posts
     * go, which workflow then governs them, and how many saved list views go with the section.
     *
     * @param  list<PlanItem>  $items
     * @param  array<string, array{id: int|null, parent: string|null, slugs: array<string, string>}>  $tree
     * @param  array<int, array{key: string, type: string}>  $bindings  the live bindings; a removal that passes is taken out
     * @param  array<string, list<int>>  $freed  pack key → the categories a passing removal lets go of
     * @return array<string, array{0: string|null, 1: string}> pack key → [conflict, note]
     */
    private function sectionRemovals(array $items, array $tree, array &$bindings, array &$freed): array
    {
        $lines = [];
        foreach ($items as $planned) {
            if ($planned->verdict !== PlanItem::REMOVE || $planned->recordId === null) {
                continue;
            }
            $key = $planned->item->anchor();
            $categoryIds = array_keys(array_filter($bindings, static fn (array $bound): bool => $bound['key'] === $key));
            if ($categoryIds === []) {
                // Built on no category: none of the posts belong to it.
                $lines[$planned->item->key] = [null, "removes the section «{$key}»; no post belongs to it; 0 post addresses move".$this->savedViewsNote($key)];

                continue;
            }
            $without = $bindings;
            foreach ($categoryIds as $id) {
                unset($without[$id]);
            }
            $categoryKeys = array_map(fn (int $id): string => $this->taxonomyKey($id), $categoryIds);
            $receivers = [];
            $orphan = null;
            foreach ($categoryKeys as $categoryKey) {
                $receiver = $this->nearestSection($categoryKey, $tree, $without);
                if ($receiver === null) {
                    $orphan = $categoryKey;
                    break;
                }
                $receivers[$receiver['key']] = true;
            }
            if ($orphan !== null) {
                $lines[$planned->item->key] = ["without the section «{$key}», {$orphan} would belong to no section and its posts would show in no admin list; the loader removes a section only when another section takes each of its categories (one above it, or one the pack adds it to)", ''];

                continue;
            }

            $moves = [];
            $before = $this->permalinkOf(['key' => $key, 'type' => 'posts']);
            $changed = [];
            foreach ($tree as $node => $place) {
                if ($place['id'] === null || ($this->nearestSection($node, $tree, $bindings)['key'] ?? null) !== $key) {
                    continue;
                }
                if ($this->permalinkOf($this->nearestSection($node, $tree, $without)) !== $before) {
                    $changed[] = $place['id'];
                }
            }
            foreach (array_chunk($changed, 1000) as $chunk) {
                $query = $this->branchItems('post', $chunk, published: false)->orderBy('it.id')->orderBy('r.locale');
                if ($this->lock) {
                    $query->lock(self::LOCK);
                }
                foreach ($query->get(['pv.taxonomy_id', 'r.locale', 'r.path', 'tr.slug']) as $row) {
                    $path = Cast::string($row->path);
                    $new = $this->itemPath('post', $this->taxonomyKey(Cast::int($row->taxonomy_id)), $tree, $without, Cast::string($row->locale), Cast::string($row->slug));
                    if ($new !== $path) {
                        $moves[] = "{$path} → {$new}";
                    }
                }
            }
            $names = '«'.implode('», «', array_keys($receivers)).'»';
            if ($moves !== []) {
                $count = count($moves);
                $lines[$planned->item->key] = [
                    "{$count} post address".($count === 1 ? '' : 'es').' under '.implode(', ', $categoryKeys)." would move without the section «{$key}» (".implode(', ', array_slice($moves, 0, 3)).($count > 3 ? ', …' : '')
                        ."); the loader never moves addresses for a section: give {$names} the permalink these posts have now first",
                    '',
                ];

                continue;
            }

            $bindings = $without;
            $freed[$planned->item->key] = $categoryIds;
            $workflows = [];
            foreach (array_keys($receivers) as $receiver) {
                $workflow = $this->locked(Workflow::query()->where('applies_to_type', $receiver)->where('is_active', true))->value('name');
                if (is_string($workflow)) {
                    $workflows[] = "«{$workflow}»";
                }
            }
            $lines[$planned->item->key] = [null, "removes the section «{$key}» (built on ".implode(', ', $categoryKeys)."); its posts join {$names}"
                .($workflows === [] ? '' : ' and its workflow'.(count($workflows) === 1 ? ' ' : 's ').implode(', ', $workflows))
                .'; 0 post addresses move; the row is backed up first'.$this->savedViewsNote($key)];
        }

        return $lines;
    }

    /** How many of the site's members keep a saved view of the section's post list (pruned with it). */
    private function savedViewsNote(string $key): string
    {
        $count = SectionListViews::members($this->site->id(), $key)->count();

        return $count === 0 ? '' : "; {$count} saved list view".($count === 1 ? '' : 's').' of it pruned';
    }

    /**
     * A section's managed fields. Its key, kind and permissions are fixed (a mismatch is a conflict),
     * its templates and meta are the site's own. `category` is its first category; the others it
     * covers are `more_categories` (sorted), a key present only when there are some, so a section
     * over one category keeps the hash its ledger line recorded.
     *
     * @param  list<int>  $covered  the category ids content_section_categories gives it
     * @return array<string, mixed>
     */
    private function sectionState(ContentSection $row, array $covered = []): array
    {
        $first = $row->taxonomy_id === null ? null : Cast::int($row->taxonomy_id);
        $more = [];
        foreach ($covered as $id) {
            if ($id !== $first) {
                $more[] = $this->taxonomyKey($id);
            }
        }

        return self::withMoreCategories([
            'label' => $row->label,
            'entry_type' => $row->entry_type,
            'category' => $first === null ? null : $this->taxonomyKey($first),
            'icon' => $row->icon,
            'sort_order' => $row->sort_order,
        ], $more);
    }

    /**
     * @param  array<string, mixed>|null  $current
     * @return array<string, mixed>
     */
    private function desiredSection(PackItem $item, ?array $current): array
    {
        $categories = $item->sectionCategories();

        return self::withMoreCategories([
            'label' => Cast::string($item->data['label'] ?? null),
            'entry_type' => 'post',
            'category' => $categories[0] ?? '',
            // An item that names no icon keeps the live one.
            'icon' => array_key_exists('icon', $item->data) ? Cast::stringOrNull($item->data['icon']) : Cast::stringOrNull($current['icon'] ?? null),
            'sort_order' => Cast::int($item->data['sort_order'] ?? null),
        ], array_slice($categories, 1));
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<string>  $more
     * @return array<string, mixed>
     */
    private static function withMoreCategories(array $state, array $more): array
    {
        $more = array_values(array_unique($more));
        sort($more, SORT_STRING);

        return $more === [] ? $state : $state + ['more_categories' => $more];
    }

    /**
     * What each new section binding does to the posts already filed under its branch (a category a
     * section starts to cover, and every category below it that no other section covers). A branch
     * that belongs to another section, through a category above it or the category itself, is
     * refused: the new binding would take its posts out of that section (its workflow, its
     * reviewers' reach, its admin list), so a pack binds a section only to a branch that belongs to
     * no section, in the tree as it is and as the load leaves it (a section the load removes has
     * let go of its categories by now: $bindings). Then the addresses: a post's address follows its
     * section's permalink, so a binding whose section composes addresses differently from the one
     * the branch had ($liveBindings) would move them. The loader never moves addresses for a
     * section — such a binding is a conflict and leaves the plan; otherwise the line says that
     * nothing moves. Only categories whose permalink changes are read (one query per thousand of
     * them; none when the permalink stays, as for a flat section on a flat branch).
     *
     * @param  list<PlanItem>  $items
     * @param  array<string, array{id: int|null, parent: string|null, slugs: array<string, string>}>  $tree
     * @param  array<int, array{key: string, type: string}>  $bindings  as the load leaves them, but this load's new ones
     * @param  array<int, array{key: string, type: string}>  $liveBindings  as the site has them now
     * @return array<string, array{0: string|null, 1: string}> pack key → [conflict, note]
     */
    private function sectionMoves(array $items, array $tree, array $bindings, array $liveBindings): array
    {
        $lines = [];
        $live = $this->plannedTree([]);
        foreach ($items as $planned) {
            if ($planned->item->kind !== 'section' || $planned->item->removes() || ! $planned->writes()) {
                continue;
            }
            $sectionKey = $planned->item->anchor();
            $adding = array_keys(array_filter($this->plannedSections, static fn (array $section): bool => $section['key'] === $sectionKey));
            if ($adding === []) {
                continue;
            }
            $conflict = null;
            foreach ($adding as $categoryKey) {
                // The live tree is keyed by the category's live slugs, which this load may be renaming.
                $liveId = $this->matched[$categoryKey] ?? null;
                $owner = ($liveId === null ? null : $this->boundAbove($this->taxonomyKey($liveId), $live, $bindings))
                    ?? $this->boundAbove($categoryKey, $tree, $bindings);
                if ($owner !== null && $owner[0] !== $sectionKey) {
                    $conflict = "{$categoryKey} belongs to the section «{$owner[0]}» (built on {$owner[1]}); a section here would take its posts out of «{$owner[0]}»: its workflow, its reviewers and its admin list. The loader builds a section only on a branch that belongs to no section";
                    break;
                }
            }

            $moves = [];
            if ($conflict === null) {
                $after = $this->permalinkOf(['key' => $sectionKey, 'type' => 'posts']);
                $changed = [];
                foreach ($tree as $key => $node) {
                    if ($node['id'] === null || ($this->nearestSection($key, $tree, $bindings)['key'] ?? null) !== $sectionKey) {
                        continue;
                    }
                    if ($this->permalinkOf($this->nearestSection($key, $tree, $liveBindings, $sectionKey)) !== $after) {
                        $changed[] = $node['id'];
                    }
                }
                foreach (array_chunk($changed, 1000) as $chunk) {
                    $query = $this->branchItems('post', $chunk, published: false)->orderBy('it.id')->orderBy('r.locale');
                    if ($this->lock) {
                        $query->lock(self::LOCK);
                    }
                    foreach ($query->get(['pv.taxonomy_id', 'r.locale', 'r.path', 'tr.slug']) as $row) {
                        $path = Cast::string($row->path);
                        $new = $this->itemPath('post', $this->taxonomyKey(Cast::int($row->taxonomy_id)), $tree, $bindings, Cast::string($row->locale), Cast::string($row->slug));
                        if ($new !== $path) {
                            $moves[] = "{$path} → {$new}";
                        }
                    }
                }
            }
            $named = implode(', ', $adding);
            if ($conflict === null && $moves === []) {
                $lines[$planned->item->key] = [null, ($planned->verdict === PlanItem::CREATE ? 'built on ' : 'adds ')."{$named}; 0 post addresses move"];

                continue;
            }
            foreach ($adding as $categoryKey) {
                unset($this->plannedSections[$categoryKey]);
            }
            if ($conflict === null) {
                $count = count($moves);
                $conflict = "{$count} post address".($count === 1 ? '' : 'es').' under '.$named.' would move ('.implode(', ', array_slice($moves, 0, 3)).($count > 3 ? ', …' : '')
                    .'); the loader never moves addresses for a section: give the section the permalink its posts have now first';
            }
            $lines[$planned->item->key] = [$conflict, ''];
        }

        return $lines;
    }

    /**
     * The section a category's posts belong to as the load leaves the tree: the nearest category up
     * the planned tree that a section is built on (this load's new ones included, but $except).
     *
     * @param  array<string, array{id: int|null, parent: string|null, slugs: array<string, string>}>  $tree
     * @param  array<int, array{key: string, type: string}>  $bindings
     * @return array{key: string, type: string}|null
     */
    private function nearestSection(string $key, array $tree, array $bindings, ?string $except = null): ?array
    {
        $seen = [];
        for ($cursor = $key; $cursor !== null && isset($tree[$cursor]) && ! isset($seen[$cursor]); $cursor = $tree[$cursor]['parent']) {
            $seen[$cursor] = true;
            $planned = $this->plannedSections[$cursor] ?? null;
            if ($planned !== null && $planned['key'] !== $except) {
                return $planned;
            }
            $id = $tree[$cursor]['id'];
            if ($id !== null && isset($bindings[$id])) {
                return $bindings[$id];
            }
        }

        return null;
    }

    /**
     * The site's section a category's posts belong to before this load binds anything (the nearest
     * category up the given tree that a live section is built on, this load's new ones left out),
     * and the category it is built on.
     *
     * @param  array<string, array{id: int|null, parent: string|null, slugs: array<string, string>}>  $tree
     * @param  array<int, array{key: string, type: string}>  $bindings
     * @return array{0: string, 1: string}|null
     */
    private function boundAbove(string $key, array $tree, array $bindings): ?array
    {
        $seen = [];
        for ($cursor = $key; $cursor !== null && isset($tree[$cursor]) && ! isset($seen[$cursor]); $cursor = $tree[$cursor]['parent']) {
            $seen[$cursor] = true;
            $id = $tree[$cursor]['id'];
            if ($id !== null && isset($bindings[$id])) {
                return [$bindings[$id]['key'], $cursor];
            }
        }

        return null;
    }

    /**
     * How a section composes its posts' addresses: its permalink pattern, with the base segment for
     * the `base` preset (no section: the flat default).
     *
     * @param  array{key: string, type: string}|null  $section
     */
    private function permalinkOf(?array $section): string
    {
        if ($section === null) {
            return PermalinkConfig::DEFAULT_PATTERN;
        }
        $pattern = $this->permalinks->pattern($section['key'], $section['type']);

        return $pattern === 'base' ? 'base:'.($this->permalinks->base($section['key']) ?? '') : $pattern;
    }

    // ---------------------------------------------------------------- entries

    /** @return array<string, PlanItem> */
    private function entryItems(Pack $pack, PlanContext $context): array
    {
        $pages = $pack->ofKind('page');
        $posts = $pack->ofKind('post');
        if ($pages === [] && $posts === []) {
            return [];
        }

        $conflicts = [];
        $trashed = [];
        $routes = SiteRoute::query()->where('locale', $this->locale)
            ->whereIn('path', array_map(fn (PackItem $item): string => $item->anchor(), $pages))
            ->get(['path', 'entry_id', 'taxonomy_id', 'product_id'])->keyBy('path');
        $routeEntries = Entry::withTrashed()->whereIn('id', $routes->pluck('entry_id')->filter()->all())->get(['id', 'ulid', 'type', 'deleted_at'])->keyBy('id');

        foreach ($pages as $item) {
            $route = $routes->get($item->anchor());
            if (! $route instanceof SiteRoute) {
                continue;
            }
            $entry = $route->entry_id === null ? null : $routeEntries->get($route->entry_id);
            if (! $entry instanceof Entry || $entry->type !== 'page') {
                $conflicts[$item->key] = "the address {$item->anchor()} already belongs to something that is not a page";
            } elseif ($entry->trashed()) {
                if (($context->ledger[$item->key]['ref'] ?? null) === $entry->ulid) {
                    $trashed[$item->key] = $entry->id;
                } else {
                    $conflicts[$item->key] = "the address {$item->anchor()} belongs to a page in the trash";
                }
            } else {
                $this->matched[$item->key] = $entry->id;
            }
        }

        $slugs = array_map(fn (PackItem $item): string => $item->anchor(), $posts);
        $bySlug = EntryTranslation::query()->where('locale', $this->locale)->whereIn('slug', $slugs)
            ->whereIn('entry_id', Entry::query()->select('id')->where('type', 'post'))
            ->orderBy('entry_id')->get(['entry_id', 'slug']);
        foreach ($posts as $item) {
            $hit = $bySlug->firstWhere('slug', $item->anchor());
            if ($hit instanceof EntryTranslation && ! in_array($hit->entry_id, $this->matchedOf([...$pages, ...$posts]), true)) {
                $this->matched[$item->key] = $hit->entry_id;
            }
        }

        // A record staff renamed or moved is still found by the ulid the ledger keeps.
        $refs = [];
        foreach ([...$pages, ...$posts] as $item) {
            if (! isset($this->matched[$item->key]) && ! isset($conflicts[$item->key]) && isset($context->ledger[$item->key])) {
                $refs[$item->key] = $context->ledger[$item->key]['ref'];
            }
        }
        if ($refs !== []) {
            $byUlid = Entry::withTrashed()->whereIn('ulid', array_values($refs))->get(['id', 'ulid', 'type', 'deleted_at'])->keyBy('ulid');
            foreach ($refs as $key => $ulid) {
                $entry = $byUlid->get($ulid);
                if ($entry instanceof Entry && $entry->type === (str_starts_with($key, 'page:') ? 'page' : 'post')) {
                    if ($entry->trashed()) {
                        $trashed[$key] = $entry->id;
                    } else {
                        $this->matched[$key] = $entry->id;
                    }
                }
            }
        }

        $ids = [];
        foreach ([...$pages, ...$posts] as $item) {
            if (isset($this->matched[$item->key])) {
                $ids[$item->key] = $this->matched[$item->key];
            }
        }
        $dated = [];
        foreach ([...$pages, ...$posts] as $item) {
            if (isset($ids[$item->key]) && self::packDate($item) !== null) {
                $dated[] = $ids[$item->key];
            }
        }
        $parented = [];
        foreach ($pages as $item) {
            if (isset($ids[$item->key]) && array_key_exists('parent', $item->data)) {
                $parented[] = $ids[$item->key];
            }
        }
        foreach ($ids as $key => $id) {
            $this->entryKeys[$id] = $key;
        }
        $parentProblems = $this->pageParentProblems($pages);
        $states = $this->entryStates(array_values($ids), $dated, $parented);
        $drafts = app(PendingEntryDrafts::class)->among(array_values($ids));
        $edited = app(EntryRevisions::class)->editedByPeople(array_values($ids));

        $planned = [];
        foreach ([...$pages, ...$posts] as $item) {
            $id = $ids[$item->key] ?? null;
            $current = $id === null ? null : ($states[$id]['state'] ?? null);
            $desired = $this->desiredEntry($item, $current);
            $notes = [];
            if ($current !== null && ($states[$id]['expired'] ?? false)) {
                $desired = self::keepExpired($current, $desired, $notes);
            }
            if ($item->kind === 'page' && $current !== null) {
                $notes[] = $this->blockSummary($current, $desired);
            }
            if ($item->kind === 'post' && $current !== null && (Cast::strings($current['categories'] ?? null)[0] ?? null) !== (Cast::strings($desired['categories'] ?? null)[0] ?? null)) {
                $notes[] = 'primary category changes: the address moves with a 301';
            }

            // A parent page of the pack that this load leaves missing (deleted by staff, or in conflict)
            // would leave the page nothing to sit under: a conflict, not a refused load mid-way.
            $conflict = $conflicts[$item->key] ?? $parentProblems[$item->key] ?? null;
            $parentKey = $item->kind === 'page' ? Cast::stringOrNull($item->data['parent'] ?? null) : null;
            if ($conflict === null && $parentKey !== null && isset($planned[$parentKey]) && ! isset($this->matched[$parentKey]) && ! $planned[$parentKey]->writes()) {
                $conflict = "its parent page {$parentKey} would not exist after this load";
            }

            $planned[$item->key] = $this->decide(
                $context,
                $item,
                $current,
                $desired,
                $id === null ? null : ($states[$id]['ulid'] ?? null),
                $id,
                array_values(array_filter($notes)),
                evidence: $id !== null && in_array($id, $edited, true) ? 'changed by a person in the editor (revision history)' : null,
                draftPending: $id !== null && in_array($id, $drafts, true),
                conflict: $conflict,
                trashedId: $trashed[$item->key] ?? null,
            );
        }

        return $planned;
    }

    /**
     * Managed fields of these entries, as the ledger hashes them.
     *
     * `published_at` is part of the state only for the entries in `$dated` (their pack item states a date),
     * so an item without a date never reports or rewrites the live one. `parent` (the parent page's
     * key) likewise only for the pages in `$parented` (their pack item names a parent, or null);
     * every page's live parent is kept for its ledger line (pageParents()).
     *
     * @param  list<int>  $ids
     * @param  list<int>  $dated
     * @param  list<int>  $parented
     * @return array<int, array{ulid: string, expired: bool, state: array<string, mixed>}>
     */
    public function entryStates(array $ids, array $dated = [], array $parented = []): array
    {
        if ($ids === []) {
            return [];
        }

        $entries = $this->locked(Entry::query()->whereIn('id', $ids))->get(['id', 'ulid', 'type', 'status', 'published_at', 'expires_at', 'cover_media_id', 'meta', 'parent_id']);
        // a post's card image as every reader sees it (EntryCover): the file its row names, else the glyph
        // or address in its meta; one read for the page of entries, only when one names a file by its row
        $covers = EntryCover::refs($entries);
        $parentIds = [];
        foreach ($entries as $entry) {
            if ($entry->type === 'page' && $entry->parent_id !== null) {
                $parentIds[] = $entry->parent_id;
            }
        }
        $this->rememberEntryKeys($parentIds);
        $translations = $this->locked(EntryTranslation::query()->whereIn('entry_id', $ids)->whereIn('locale', $this->locales))
            ->get(['entry_id', 'locale', 'title', 'slug', 'body', 'excerpt', 'seo_title', 'seo_description', 'author_name', 'focus_keyword', 'status']);
        $byEntry = [];
        foreach ($translations as $translation) {
            $byEntry[$translation->entry_id][] = $translation;
        }
        $categories = $this->categoryKeys('entry_taxonomies', 'entry_id', $ids);
        $fileKeys = self::fileKeysByRow($translations->pluck('body')->all());

        $states = [];
        foreach ($entries as $entry) {
            $byLocale = [];
            foreach ($byEntry[$entry->id] ?? [] as $translation) {
                $row = [
                    'title' => $translation->title,
                    'excerpt' => $translation->excerpt,
                    'body' => $fileKeys === [] ? $translation->body : self::filesByKey($translation->body, $fileKeys),
                    'seo_title' => $translation->seo_title,
                    'seo_description' => $translation->seo_description,
                    'status' => $translation->status,
                ];
                // The focus keyword is part of the state only when set, so an item without one keeps its ledger hash.
                if (trim((string) $translation->focus_keyword) !== '') {
                    $row['focus_keyword'] = $translation->focus_keyword;
                }
                if ($entry->type === 'post') {
                    $row['slug'] = $translation->slug;
                    // A post's byline is part of the state only when set, so a post without one keeps its ledger hash.
                    if (trim((string) $translation->author_name) !== '') {
                        $row['author'] = $translation->author_name;
                    }
                }
                $byLocale[$translation->locale] = $row;
            }
            $state = ['status' => $entry->status];
            if (in_array($entry->id, $dated, true)) {
                $state['published_at'] = $entry->published_at?->copy()->utc()->format('Y-m-d');
            }
            if ($entry->type === 'page') {
                // a parent the plan cannot name (in the trash) still reads as a difference
                $parent = $entry->parent_id === null ? null : ($this->entryKeys[$entry->parent_id] ?? 'page:(not found)');
                $this->pageParents[$entry->id] = $parent;
                if (in_array($entry->id, $parented, true)) {
                    $state['parent'] = $parent;
                }
            }
            if ($entry->type === 'post') {
                // in the key form the ledger hashes (a post moved from its key to its row hashes as it did)
                $image = EntryCover::value($entry, $covers);
                $state['image'] = $image !== '' ? $image : null;
                $state['categories'] = $categories[$entry->id] ?? [];
                // Only when present, so a post without them hashes as it did before they existed
                // and ledger lines written then keep reading as unchanged.
                if (is_array($entry->meta['facts'] ?? null) && $entry->meta['facts'] !== []) {
                    $state['facts'] = $entry->meta['facts'];
                }
                if (is_array($entry->meta['badge'] ?? null) && $entry->meta['badge'] !== []) {
                    $state['badge'] = $entry->meta['badge'];
                }
            }
            $state['translations'] = [];
            foreach ($this->locales as $locale) {
                $state['translations'][$locale] = $byLocale[$locale] ?? null;
            }
            $states[$entry->id] = ['ulid' => $entry->ulid, 'expired' => self::pastEnd($entry->expires_at), 'state' => $state];
        }

        return $states;
    }

    /**
     * The storage key of every file a download button names by its library row (`do.media`, the
     * file's ulid) in these bodies, by upper-case ulid: one read for them all, none when no button
     * names a file by its row. The Trash counts (the same file, as its key named it).
     *
     * @param  array<array-key, mixed>  $bodies
     * @return array<string, string> upper-case ulid → storage key
     */
    private static function fileKeysByRow(array $bodies): array
    {
        $ulids = [];
        $collect = static function (mixed $value) use (&$collect, &$ulids): void {
            if (! is_array($value)) {
                return;
            }
            $ulid = ($value['k'] ?? null) === 'file' ? ButtonLink::fileRef($value) : null;
            if ($ulid !== null) {
                $ulids[$ulid] = true;

                return;
            }
            foreach ($value as $child) {
                $collect($child);
            }
        };
        $collect($bodies);
        if ($ulids === []) {
            return [];
        }

        $keys = [];
        foreach (Media::withTrashed()->whereIn('ulid', array_map('strval', array_keys($ulids)))->get(['ulid', 'storage_key']) as $row) {
            $keys[strtoupper($row->ulid)] = $row->storage_key;
        }

        return $keys;
    }

    /**
     * A body with every download button that names its file by row written in the key form the plan
     * writes (`{"k": "file", "file": <storage key>}`), so a body the loader stored by row (or a member
     * saved since) hashes as the ledger recorded it. A row not found is left as it is (it reads as a
     * change).
     *
     * @param  array<string, string>  $keys  upper-case ulid → storage key
     */
    private static function filesByKey(mixed $value, array $keys): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (($value['k'] ?? null) === 'file') {
            $ulid = ButtonLink::fileRef($value);
            if ($ulid !== null && isset($keys[$ulid])) {
                unset($value['media']);
                $value['file'] = $keys[$ulid];
            }

            return $value;
        }

        return array_map(static fn (mixed $child): mixed => self::filesByKey($child, $keys), $value);
    }

    /**
     * Category keys per item, primary first (facet terms are not categories).
     *
     * @param  list<int>  $ids
     * @return array<int, list<string>>
     */
    private function categoryKeys(string $pivot, string $column, array $ids): array
    {
        $query = DB::table($pivot)->where('site_id', $this->site->id())->whereIn($column, $ids)
            ->where('position', '<', self::FACET_BASE)->orderBy('position');
        if ($this->lock) {
            $query->lock(self::LOCK);
        }
        $rows = $query->get([$column, 'taxonomy_id']);

        $keys = [];
        foreach ($rows as $row) {
            $taxonomyId = Cast::int($row->taxonomy_id);
            if (isset($this->taxonomies[$taxonomyId])) {
                $keys[Cast::int($row->{$column})][] = $this->taxonomyKey($taxonomyId);
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>|null  $current
     * @return array<string, mixed>
     */
    private function desiredEntry(PackItem $item, ?array $current): array
    {
        $status = Cast::string($item->data['status'] ?? null, 'draft');
        $state = ['status' => $status];
        if (self::packDate($item) !== null) {
            $state['published_at'] = self::packDate($item);
        }
        if ($item->kind === 'page' && array_key_exists('parent', $item->data)) {
            $state['parent'] = Cast::stringOrNull($item->data['parent']);
        }

        if ($item->kind === 'post') {
            $image = $item->data['image'] ?? null;
            if (PackValidator::isMediaRef($image)) {
                $slot = $this->slots[$image['media']] ?? null;
                if ($slot === null) {
                    $this->warnings[] = "{$item->key}: {$this->unresolved($image['media'])}; the card keeps its live image.";
                }
                $state['image'] = $slot['key'] ?? Cast::stringOrNull($current['image'] ?? null);
            } else {
                $state['image'] = Cast::stringOrNull($image);
            }
            $state['categories'] = Cast::strings($item->data['categories'] ?? []);
            if (is_array($item->data['facts'] ?? null) && $item->data['facts'] !== []) {
                $state['facts'] = $item->data['facts'];
            }
            if (is_array($item->data['badge'] ?? null) && $item->data['badge'] !== []) {
                $state['badge'] = $item->data['badge'];
            }
        }

        $titles = Cast::arr($item->data['title'] ?? null);
        $slugs = Cast::arr($item->data['slug'] ?? null);
        $bodies = Cast::arr($item->data['body'] ?? null);
        $live = Cast::arr($current['translations'] ?? null);
        $state['translations'] = [];
        foreach ($this->locales as $locale) {
            $title = Cast::stringOrNull($titles[$locale] ?? null);
            if ($title === null) {
                $state['translations'][$locale] = $live[$locale] ?? null;

                continue;
            }
            $row = [
                'title' => $title,
                'excerpt' => self::text($item->data, 'excerpt', $locale),
                // as the editor stores it (formatted text sanitized, a slider's band buttons on each slide), so
                // the read-back check and the next run's comparison see the same body
                'body' => SanitizedPageBody::cleanBody(['blocks' => SlideButtons::moveAll(Cast::arr($this->resolveBody(Cast::arr($bodies[$locale] ?? $bodies[$this->locale] ?? []), $item->key)))['blocks']]),
                'seo_title' => self::text($item->data, 'seo_title', $locale),
                'seo_description' => self::text($item->data, 'seo_description', $locale),
                'status' => $status,
            ];
            $keyword = self::text($item->data, 'focus_keyword', $locale);
            if ($keyword !== null) {
                $row['focus_keyword'] = $keyword;
            }
            if ($item->kind === 'post') {
                $row['slug'] = $locale === $this->locale ? $item->anchor() : Cast::string($slugs[$locale] ?? null, $item->anchor());
                $author = self::text($item->data, 'author', $locale);
                if ($author !== null) {
                    $row['author'] = $author;
                }
            }
            $state['translations'][$locale] = $row;
        }

        return $state;
    }

    /** The publication date (Y-m-d) a published pack item states, or null when it gives none (or is a draft). */
    private static function packDate(PackItem $item): ?string
    {
        return Cast::string($item->data['status'] ?? null, 'draft') === 'published' ? Cast::stringOrNull($item->data['published_at'] ?? null) : null;
    }

    /** Whether a stored end time («Gỡ khỏi website lúc») has passed. */
    private static function pastEnd(?CarbonInterface $expiresAt): bool
    {
        return $expiresAt !== null && $expiresAt <= now();
    }

    /**
     * An item past its end time keeps the status and the dates it has: a reload never puts it back on
     * the website (the Applier holds the same line), so the plan names what the load will write.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $desired
     * @param  list<string>  $notes
     * @return array<string, mixed>
     */
    private static function keepExpired(array $current, array $desired, array &$notes): array
    {
        $kept = $desired;
        $kept['status'] = $current['status'] ?? $desired['status'];
        if (array_key_exists('published_at', $desired)) {
            $kept['published_at'] = $current['published_at'] ?? null;
        }
        if ($kept !== $desired) {
            $notes[] = 'past its end time: keeps its status ('.Cast::string($kept['status']).') and its dates, not the pack\'s';
        }

        return $kept;
    }

    /** @param array<string, mixed> $data */
    private static function text(array $data, string $field, string $locale): ?string
    {
        $text = Cast::stringOrNull(Cast::arr($data[$field] ?? null)[$locale] ?? null);

        return $text === '' ? null : $text;
    }

    /**
     * "blocks 9 → 7 (hero → hero_slider, …)" for a page whose block list changes.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $desired
     */
    private function blockSummary(array $current, array $desired): ?string
    {
        $types = function (array $state): array {
            $body = Cast::arr(Cast::arr(Cast::arr($state['translations'] ?? null)[$this->locale] ?? null)['body'] ?? null);

            return array_map(fn (mixed $block): string => Cast::string(Cast::arr($block)['type'] ?? null), Cast::arr($body['blocks'] ?? null));
        };
        $before = $types($current);
        $after = $types($desired);
        if ($before === $after) {
            return null;
        }
        $swaps = [];
        foreach ($before as $index => $type) {
            if (isset($after[$index]) && $after[$index] !== $type && count($swaps) < 2) {
                $swaps[] = "{$type} → {$after[$index]}";
            }
        }

        return 'blocks '.count($before).' → '.count($after).($swaps === [] ? '' : ' ('.implode(', ', $swaps).', …)');
    }

    // ---------------------------------------------------------------- products

    /** @return array<string, PlanItem> */
    private function productItems(Pack $pack, PlanContext $context): array
    {
        $items = $pack->ofKind('product');
        if ($items === []) {
            return [];
        }

        $bySlug = ProductTranslation::query()->where('locale', $this->locale)
            ->whereIn('slug', array_map(fn (PackItem $item): string => $item->anchor(), $items))
            ->orderBy('product_id')->get(['product_id', 'slug']);
        foreach ($items as $item) {
            $hit = $bySlug->firstWhere('slug', $item->anchor());
            if ($hit instanceof ProductTranslation) {
                $this->matched[$item->key] = $hit->product_id;
            }
        }
        $refs = [];
        foreach ($items as $item) {
            if (! isset($this->matched[$item->key]) && isset($context->ledger[$item->key])) {
                $refs[$item->key] = $context->ledger[$item->key]['ref'];
            }
        }
        if ($refs !== []) {
            $byUlid = Product::query()->whereIn('ulid', array_values($refs))->pluck('id', 'ulid');
            foreach ($refs as $key => $ulid) {
                if (isset($byUlid[$ulid])) {
                    $this->matched[$key] = Cast::int($byUlid[$ulid]);
                }
            }
        }

        $ids = [];
        foreach ($items as $item) {
            if (isset($this->matched[$item->key])) {
                $ids[$item->key] = $this->matched[$item->key];
                $this->productKeys[$this->matched[$item->key]] = $item->key;
            }
        }
        $dated = [];
        $flagged = [];
        foreach ($items as $item) {
            if (isset($ids[$item->key]) && self::packDate($item) !== null) {
                $dated[] = $ids[$item->key];
            }
            if (isset($ids[$item->key]) && is_bool($item->data['featured'] ?? null)) {
                $flagged[] = $ids[$item->key];
            }
        }
        $states = $this->productStates(array_values($ids), $dated, $flagged);

        $planned = [];
        foreach ($items as $item) {
            $id = $ids[$item->key] ?? null;
            $current = $id === null ? null : ($states[$id]['state'] ?? null);
            $desired = $this->desiredProduct($item, $current);
            $notes = [];
            if ($current !== null && ($states[$id]['expired'] ?? false)) {
                $desired = self::keepExpired($current, $desired, $notes);
            }
            $planned[$item->key] = $this->decide(
                $context,
                $item,
                $current,
                $desired,
                $id === null ? null : ($states[$id]['ulid'] ?? null),
                $id,
                $notes,
                evidence: 'catalog edits leave no history, so a product the loader has not written before counts as edited',
            );
        }

        return $planned;
    }

    /**
     * Managed fields of these products, as the ledger hashes them. Like an entry's date,
     * `published_at` is part of the state only for the products in `$dated` (their pack item states
     * a date) and `featured` only for those in `$flagged` (their pack item sets the flag), so an
     * item that names neither never reports or rewrites the live value.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $dated
     * @param  list<int>  $flagged
     * @return array<int, array{ulid: string, expired: bool, state: array<string, mixed>}>
     */
    public function productStates(array $ids, array $dated = [], array $flagged = []): array
    {
        if ($ids === []) {
            return [];
        }

        $products = $this->locked(Product::query()->whereIn('id', $ids))->get(['id', 'ulid', 'status', 'published_at', 'expires_at', 'is_featured']);
        $translations = $this->locked(ProductTranslation::query()->whereIn('product_id', $ids)->whereIn('locale', $this->locales))
            ->get(['product_id', 'locale', 'name', 'slug', 'summary', 'description', 'seo_title', 'seo_description']);
        $byProduct = [];
        foreach ($translations as $translation) {
            $byProduct[$translation->product_id][] = $translation;
        }
        $categories = $this->categoryKeys('product_taxonomies', 'product_id', $ids);
        $images = DB::table('product_images')->join('media', 'media.id', '=', 'product_images.media_id')
            ->where('product_images.site_id', $this->site->id())->whereIn('product_images.product_id', $ids)
            ->orderBy('product_images.position')->orderBy('product_images.id');
        if ($this->lock) {
            $images->lock(self::LOCK.' of product_images');
        }
        $images = $images->get(['product_images.product_id', 'media.storage_key']);
        $gallery = [];
        foreach ($images as $image) {
            $gallery[Cast::int($image->product_id ?? null)][] = Cast::string($image->storage_key ?? null);
        }

        $states = [];
        foreach ($products as $product) {
            $byLocale = [];
            foreach ($byProduct[$product->id] ?? [] as $translation) {
                $byLocale[$translation->locale] = [
                    'name' => $translation->name,
                    'slug' => $translation->slug,
                    'summary' => $translation->summary,
                    'description' => $translation->description,
                    'seo_title' => $translation->seo_title,
                    'seo_description' => $translation->seo_description,
                ];
            }
            $state = ['status' => $product->status];
            if (in_array($product->id, $dated, true)) {
                $state['published_at'] = $product->published_at?->copy()->utc()->format('Y-m-d');
            }
            if (in_array($product->id, $flagged, true)) {
                $state['featured'] = $product->is_featured;
            }
            $state += [
                'categories' => $categories[$product->id] ?? [],
                'images' => $gallery[$product->id] ?? [],
                'translations' => [],
            ];
            foreach ($this->locales as $locale) {
                $state['translations'][$locale] = $byLocale[$locale] ?? null;
            }
            $states[$product->id] = ['ulid' => $product->ulid, 'expired' => self::pastEnd($product->expires_at), 'state' => $state];
        }

        return $states;
    }

    /**
     * @param  array<string, mixed>|null  $current
     * @return array<string, mixed>
     */
    private function desiredProduct(PackItem $item, ?array $current): array
    {
        $images = [];
        $complete = true;
        foreach (Cast::arr($item->data['images'] ?? []) as $image) {
            $slot = PackValidator::isMediaRef($image) ? ($this->slots[$image['media']] ?? null) : null;
            if ($slot === null) {
                $complete = false;

                continue;
            }
            $images[] = $slot['key'];
        }
        if (! $complete) {
            $this->warnings[] = "{$item->key}: an image slot is not uploaded yet or has no file and no existing image; the gallery keeps its live images.";
            $images = Cast::strings($current['images'] ?? []);
        }

        $names = Cast::arr($item->data['name'] ?? null);
        $slugs = Cast::arr($item->data['slug'] ?? null);
        $live = Cast::arr($current['translations'] ?? null);
        $translations = [];
        foreach ($this->locales as $locale) {
            $name = Cast::stringOrNull($names[$locale] ?? null);
            $translations[$locale] = $name === null ? ($live[$locale] ?? null) : [
                'name' => $name,
                'slug' => $locale === $this->locale ? $item->anchor() : Cast::string($slugs[$locale] ?? null, $item->anchor()),
                'summary' => self::text($item->data, 'summary', $locale),
                'description' => self::text($item->data, 'description', $locale),
                'seo_title' => self::text($item->data, 'seo_title', $locale),
                'seo_description' => self::text($item->data, 'seo_description', $locale),
            ];
        }

        $state = ['status' => Cast::string($item->data['status'] ?? null, 'draft')];
        if (self::packDate($item) !== null) {
            $state['published_at'] = self::packDate($item);
        }
        if (is_bool($item->data['featured'] ?? null)) {
            $state['featured'] = $item->data['featured'];
        }

        return $state + [
            'categories' => Cast::strings($item->data['categories'] ?? []),
            'images' => $images,
            'translations' => $translations,
        ];
    }

    // ---------------------------------------------------------------- menus

    /** @return array<string, PlanItem> */
    private function menuItems(Pack $pack, PlanContext $context): array
    {
        $items = $pack->ofKind('menu');
        if ($items === []) {
            return [];
        }

        $regions = array_map(fn (PackItem $item): string => $item->anchor(), $items);
        $assignments = MenuAssignment::query()->where('locale', $this->locale)->whereIn('region_key', $regions)->get(['region_key', 'menu_id'])->keyBy('region_key');
        $menuIds = [];
        foreach ($items as $item) {
            $assignment = $assignments->get($item->anchor());
            // An area that follows another area (menu_id NULL) has no menu of its own to match.
            if ($assignment instanceof MenuAssignment && $assignment->menu_id !== null) {
                $menuIds[$item->key] = $assignment->menu_id;
                $this->matched[$item->key] = $assignment->menu_id;
            }
        }
        $states = $this->menuStates(array_values($menuIds));
        $wanted = [];
        foreach ($items as $item) {
            array_push($wanted, ...$this->menuTargets($this->desiredMenuNodes(Cast::arr($item->data['items'] ?? []))));
        }
        $this->rememberLiveTargets(array_values(array_diff(array_unique($wanted), $this->knownTargets($pack))));
        $known = $this->knownTargets($pack);

        $planned = [];
        foreach ($items as $item) {
            $id = $menuIds[$item->key] ?? null;
            $current = $id === null ? null : ($states[$id]['state'] ?? null);
            $desired = ['items' => $this->desiredMenuNodes(Cast::arr($item->data['items'] ?? []))];
            $missing = array_values(array_diff($this->menuTargets($desired['items']), $known));
            $conflict = $missing === [] ? null : 'menu links to '.implode(', ', $missing).', which is neither in the pack nor on the site';

            $notes = [];
            if ($current !== null) {
                $notes[] = count(Cast::arr($current['items'])).' → '.count($desired['items']).' top items';
            }

            $planned[$item->key] = $this->decide($context, $item, $current, $desired, $id === null ? null : ($states[$id]['ulid'] ?? null), $id, $notes, conflict: $conflict);
        }

        return $planned;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{ulid: string, state: array<string, mixed>}>
     */
    public function menuStates(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $menus = $this->locked(Menu::query()->whereIn('id', $ids))->pluck('ulid', 'id');
        $nodes = $this->locked(MenuItem::query()->whereIn('menu_id', $ids))->orderBy('position')->orderBy('id')
            ->with(['translations' => fn ($query) => $query->whereIn('locale', $this->locales)])
            ->get(['id', 'menu_id', 'parent_id', 'position', 'link_type', 'routable_type', 'routable_id', 'url', 'dynamic_key', 'meta']);
        $this->rememberTargets(array_values($nodes->all()));

        $states = [];
        foreach ($menus as $id => $ulid) {
            $states[Cast::int($id)] = [
                'ulid' => Cast::string($ulid),
                'state' => ['items' => $this->liveMenuNodes($nodes->where('menu_id', $id)->all(), null)],
            ];
        }

        return $states;
    }

    /**
     * @param  array<array-key, MenuItem>  $nodes
     * @return list<array<string, mixed>>
     */
    private function liveMenuNodes(array $nodes, ?int $parentId): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node->parent_id !== $parentId) {
                continue;
            }
            $labels = [];
            foreach ($node->translations as $translation) {
                $labels[$translation->locale] = $translation->label;
            }
            ksort($labels);
            $row = ['label' => $labels, 'link' => $this->liveLink($node)];
            // Only a set icon joins the state, so a menu without icons keeps the hash it was loaded with.
            $icon = Cast::arr($node->meta)['icon'] ?? null;
            if (is_string($icon) && $icon !== '') {
                $row['icon'] = $icon;
            }
            $children = $this->liveMenuNodes($nodes, $node->id);
            if ($children !== []) {
                $row['children'] = $children;
            }
            $out[] = $row;
        }

        return $out;
    }

    private function liveLink(MenuItem $node): string
    {
        $id = (int) $node->routable_id;

        return match ($node->link_type) {
            'entry' => 'target:'.($this->entryKeys[$id] ?? 'entry:unknown'),
            'taxonomy' => 'target:'.(isset($this->taxonomies[$id]) ? $this->taxonomyKey($id) : 'taxonomy:unknown'),
            'product' => 'target:'.($this->productKeys[$id] ?? 'product:unknown'),
            'url' => 'url:'.$node->url,
            default => 'dynamic:'.$node->dynamic_key,
        };
    }

    /**
     * Give the entries and products live menu items point at a key (pages by path, posts and
     * products by slug), two batched queries.
     *
     * @param  list<MenuItem>  $nodes
     */
    private function rememberTargets(array $nodes): void
    {
        $entryIds = [];
        $productIds = [];
        foreach ($nodes as $node) {
            $id = (int) $node->routable_id;
            if ($node->link_type === 'entry' && ! isset($this->entryKeys[$id])) {
                $entryIds[] = $id;
            } elseif ($node->link_type === 'product' && ! isset($this->productKeys[$id])) {
                $productIds[] = $id;
            }
        }
        $this->rememberEntryKeys($entryIds);
        if ($productIds !== []) {
            foreach (ProductTranslation::query()->where('locale', $this->locale)->whereIn('product_id', $productIds)->pluck('slug', 'product_id') as $id => $slug) {
                $this->productKeys[Cast::int($id)] = 'product:'.Cast::string($slug);
            }
        }
    }

    /**
     * Give these live entries a key (pages by path, posts by slug) unless they have one; three
     * batched queries. An entry in the trash gets none.
     *
     * @param  list<int>  $entryIds
     */
    private function rememberEntryKeys(array $entryIds): void
    {
        $entryIds = array_values(array_unique(array_filter($entryIds, fn (int $id): bool => ! isset($this->entryKeys[$id]))));
        if ($entryIds === []) {
            return;
        }
        $entries = Entry::query()->whereIn('id', $entryIds)->pluck('type', 'id');
        $paths = SiteRoute::query()->where('locale', $this->locale)->whereIn('entry_id', $entryIds)->pluck('path', 'entry_id');
        $slugs = EntryTranslation::query()->where('locale', $this->locale)->whereIn('entry_id', $entryIds)->pluck('slug', 'entry_id');
        foreach ($entries as $id => $type) {
            $id = Cast::int($id);
            $this->entryKeys[$id] = $type === 'page'
                ? 'page:'.Cast::string($paths[$id] ?? null, '/'.Cast::string($slugs[$id] ?? null))
                : 'post:'.Cast::string($slugs[$id] ?? null);
        }
    }

    /**
     * What stops each pack page that names a parent from getting it, keyed by page key: a site that
     * nests page addresses under their parent (the loader keeps a page's address its own, so a
     * parent would move it), a parent that is neither in the pack nor a live page, or a parent
     * chain — the pack's stated parents over the site's live ones — that leads back to the page.
     * The live links are read only when some page names a parent, and only above the stated parents.
     *
     * @param  list<PackItem>  $pages
     * @return array<string, string>
     */
    private function pageParentProblems(array $pages): array
    {
        $stated = [];
        $topLevel = [];
        foreach ($pages as $item) {
            if (! array_key_exists('parent', $item->data)) {
                continue;
            }
            $parent = Cast::stringOrNull($item->data['parent']);
            if ($parent === null) {
                $topLevel[$item->key] = true;
            } else {
                $stated[$item->key] = $parent;
            }
        }
        if ($stated === []) {
            return [];
        }
        if ($this->permalinks->pagesNested()) {
            return array_map(fn (): string => 'the site nests page addresses under their parent page, and the loader keeps a page at its own address', $stated);
        }

        $inPack = array_flip(array_map(fn (PackItem $item): string => $item->key, $pages));
        $this->rememberLiveTargets(array_values(array_diff(array_values($stated), array_keys($inPack))));
        $starts = [];
        foreach ($stated as $parent) {
            $id = $this->matched[$parent] ?? $this->liveTarget($parent);
            if ($id !== null) {
                $starts[] = $id;
            }
        }
        $links = $this->parentLinks($starts);
        $this->rememberEntryKeys(array_values($links));

        $problems = [];
        foreach ($stated as $key => $parent) {
            if (! isset($inPack[$parent]) && $this->liveTarget($parent) === null) {
                $problems[$key] = "its parent page {$parent} is neither in the pack nor on the site";

                continue;
            }
            $seen = [];
            for ($cursor = $parent; $cursor !== null && ! isset($seen[$cursor]);) {
                if ($cursor === $key) {
                    $problems[$key] = "its parent pages lead back to {$key} itself";

                    break;
                }
                $seen[$cursor] = true;
                if (isset($stated[$cursor]) || isset($topLevel[$cursor])) {
                    $cursor = $stated[$cursor] ?? null;

                    continue;
                }
                $id = $this->matched[$cursor] ?? $this->liveTarget($cursor);
                $up = $id === null ? null : ($links[$id] ?? null);
                $cursor = $up === null ? null : ($this->entryKeys[$up] ?? null);
            }
        }

        return $problems;
    }

    /**
     * The live parent links from these pages upward (page id → parent id), in one read: a walk up
     * the parent column bounded at depth 32, so a loop in the data ends. Pages in the trash have no link.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function parentLinks(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $siteId = $this->site->id();
        $up = 'with recursive up(id, parent_id, depth) as (select p.id, p.parent_id, 0 from entries p where p.site_id = ? and p.id = any(?::bigint[]) '
            .'union all select p.id, p.parent_id, up.depth + 1 from entries p join up on p.id = up.parent_id where p.site_id = ? and up.depth < 32) select up.id from up';
        $pages = $this->locked(Entry::query()->where('type', 'page')->whereNotNull('parent_id')->whereRaw("entries.id in ({$up})", [$siteId, '{'.implode(',', array_unique($ids)).'}', $siteId]))
            ->get(['id', 'parent_id']);

        $links = [];
        foreach ($pages as $page) {
            $links[$page->id] = Cast::int($page->parent_id);
        }

        return $links;
    }

    /**
     * Find the live pages (by address), posts and products (by slug) that menu items name but the
     * pack does not hold — three batched queries.
     *
     * @param  list<string>  $keys
     */
    private function rememberLiveTargets(array $keys): void
    {
        $paths = [];
        $posts = [];
        $products = [];
        foreach ($keys as $key) {
            match (true) {
                str_starts_with($key, 'page:') => $paths[] = substr($key, 5),
                str_starts_with($key, 'post:') => $posts[] = substr($key, 5),
                str_starts_with($key, 'product:') => $products[] = substr($key, 8),
                default => null,
            };
        }
        if ($paths !== []) {
            $routes = SiteRoute::query()->where('locale', $this->locale)->whereIn('path', $paths)->whereNotNull('entry_id')
                ->whereIn('entry_id', Entry::query()->select('id')->where('type', 'page'))->pluck('entry_id', 'path');
            foreach ($routes as $path => $id) {
                $this->entryKeys[Cast::int($id)] = 'page:'.$path;
            }
        }
        if ($posts !== []) {
            $rows = EntryTranslation::query()->where('locale', $this->locale)->whereIn('slug', $posts)
                ->whereIn('entry_id', Entry::query()->select('id')->where('type', 'post'))->pluck('entry_id', 'slug');
            foreach ($rows as $slug => $id) {
                $this->entryKeys[Cast::int($id)] ??= 'post:'.$slug;
            }
        }
        if ($products !== []) {
            foreach (ProductTranslation::query()->where('locale', $this->locale)->whereIn('slug', $products)->pluck('product_id', 'slug') as $slug => $id) {
                $this->productKeys[Cast::int($id)] ??= 'product:'.$slug;
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $nodes
     * @return list<array<string, mixed>>
     */
    private function desiredMenuNodes(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $node = Cast::arr($node);
            $labels = array_filter(Cast::arr($node['label'] ?? null), fn (mixed $label, mixed $locale): bool => is_string($label) && in_array($locale, $this->locales, true), ARRAY_FILTER_USE_BOTH);
            ksort($labels);
            $link = match (true) {
                isset($node['target']) => 'target:'.Cast::string($node['target']),
                isset($node['url']) => 'url:'.Cast::string($node['url']),
                default => 'dynamic:'.Cast::string($node['dynamic'] ?? null),
            };
            $row = ['label' => $labels, 'link' => $link];
            if (isset($node['icon']) && is_string($node['icon']) && $node['icon'] !== '') {
                $row['icon'] = $node['icon'];
            }
            $children = $this->desiredMenuNodes(Cast::arr($node['children'] ?? []));
            if ($children !== []) {
                $row['children'] = $children;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @return list<string>
     */
    private function menuTargets(array $nodes): array
    {
        $targets = [];
        foreach ($nodes as $node) {
            $link = Cast::string($node['link'] ?? null);
            if (str_starts_with($link, 'target:')) {
                $targets[] = substr($link, 7);
            }
            array_push($targets, ...$this->menuTargets(array_values(array_map(Cast::arr(...), Cast::arr($node['children'] ?? [])))));
        }

        return $targets;
    }

    /**
     * Keys a menu may link to: pack items that will exist after the load, plus live pages, posts,
     * products and categories outside the pack (looked up by their derived keys).
     *
     * @return list<string>
     */
    private function knownTargets(Pack $pack): array
    {
        $known = [];
        foreach ($pack->items as $item) {
            if (in_array($item->kind, ['taxonomy', 'page', 'post', 'product'], true)) {
                $known[] = $item->key;
            }
        }
        foreach (array_keys($this->taxonomies) as $id) {
            $known[] = $this->taxonomyKey($id);
        }
        array_push($known, ...array_values($this->entryKeys), ...array_values($this->productKeys));

        return array_values(array_unique($known));
    }

    // ---------------------------------------------------------------- settings, profile, redirects

    private function settingItem(PackItem $item, PlanContext $context): PlanItem
    {
        [$group, $name] = explode('.', $item->anchor(), 2);
        $row = $this->locked(SiteSetting::query()->where('group_name', $group)->where('key', $name))->first(['group_name', 'key', 'value']);
        $live = $row === null ? null : Cast::arr($row->value);
        $managed = $item->managedKeys();
        if ($item->key === self::BRAND_ITEM) {
            // The profile is read even before a brand row exists, so a picture staff chose there shows
            // in the plan whenever the load would take it away.
            $live = $this->brandImagesFromProfile($live ?? [], self::brandImagesOwned($managed));
            $live = $live === [] && $row === null ? null : $live;
        }
        if ($item->key === self::HEADING_ITEM && $live !== null) {
            $live = HeadingDecorInput::fields($live);
        }
        if ($item->key === self::FOOTER_ITEM && $live !== null) {
            unset($live[StorefrontChrome::PLACES_ONLY]);
        }
        if (in_array($item->key, self::CHROME_ITEMS, true) && $live !== null) {
            $live = SetSiteChrome::unmarked($live);
        }

        $current = $live === null ? null : self::settingState($live, $managed);
        $desired = [];
        foreach (Cast::arr($item->data['value'] ?? null) as $key => $value) {
            if ($managed !== null && ! in_array($key, $managed, true)) {
                continue;
            }
            if (PackValidator::isMediaRef($value)) {
                $slot = $this->slots[$value['media']] ?? null;
                if ($slot === null) {
                    $this->warnings[] = "{$item->key}: {$this->unresolved($value['media'])}; '{$key}' keeps its live value.";
                    if ($current !== null && array_key_exists($key, $current)) {
                        $desired[$key] = $current[$key];
                    }

                    continue;
                }
                $value = $this->mintedUrl($slot['key']);
            }
            $desired[$key] = $value;
        }

        return $this->decide($context, $item, $current, $this->asTheAdminStores($item, $desired, $managed, $live), $current === null ? null : $item->anchor(), null);
    }

    /**
     * The brand images (logo, logo on a dark background, favicon, share image) a brand item owns: every one for an item that
     * owns the whole value, only its managed ones otherwise. The item decides each of them: one its
     * value leaves out or states null ends with no image (Applier::brandImages clears the picture).
     *
     * @param  list<string>|null  $managed
     * @return list<string>
     */
    public static function brandImagesOwned(?array $managed): array
    {
        return $managed === null ? self::BRAND_IMAGES : array_values(array_intersect(self::BRAND_IMAGES, $managed));
    }

    /**
     * The brand setting with each image the pack item owns (BRAND_IMAGES) that the
     * setting no longer holds read from the site profile's picture, in the address form the plan
     * writes: the loader (and the settings screen) store a brand image as the profile's picture and
     * take its address out of the setting, so a brand image moved to the profile hashes as it did,
     * and one the item no longer names shows as there, to be removed. An image the item does not own
     * is never added. One read of the profile and one of its pictures (this website's, outside the
     * Trash, pictures only), none when the setting still holds every owned image.
     *
     * @param  array<array-key, mixed>  $live
     * @param  list<string>  $owned  the brand images the pack item owns (brandImagesOwned)
     * @return array<array-key, mixed>
     */
    private function brandImagesFromProfile(array $live, array $owned): array
    {
        $columns = [];
        foreach ($owned as $slot) {
            $held = $live[$slot] ?? null;
            if (! (is_string($held) && $held !== '')) {
                $columns[$slot] = SiteProfile::IMAGE_COLUMNS[$slot];
            }
        }
        $profile = $columns === [] ? null : $this->locked(SiteProfile::query())->first(array_values($columns));
        if ($profile === null) {
            return $live;
        }
        $ids = array_filter(array_map(fn (string $column): ?int => MediaRefs::id($profile->getAttribute($column)), $columns));
        $keys = $ids === [] ? collect() : Media::query()->whereIn('id', array_values(array_unique($ids)))->where('mime', 'like', 'image/%')->pluck('storage_key', 'id');
        foreach ($ids as $slot => $id) {
            $key = $keys->get($id);
            if (is_string($key)) {
                $live[$slot] = $this->mintedUrl($key);
            }
        }

        return $live;
    }

    /** A file's media address as the plan writes it into a setting, remembered so the loader can tell which file it names. */
    private function mintedUrl(string $key): string
    {
        $url = $this->urls->url($key);
        $this->minted[$url] = $key;

        return $url;
    }

    /** The storage key of the file behind a media address this plan wrote into a setting, null for any other value. */
    public function mintedKey(mixed $url): ?string
    {
        return is_string($url) ? ($this->minted[$url] ?? null) : null;
    }

    /**
     * The value in the shape the admin's own save stores it, so a pack-written setting and a
     * staff-written one read back the same: the heading decoration with every field filled in, the
     * floating contact as its form stores it (trimmed, built-in channels added) and a block slot's
     * text through the page-body sanitizer. When the item owns only some keys, the heading
     * decoration is checked as the whole it becomes once merged with the live value (the admin
     * refuses a custom colour without its hex), and only the owned keys are kept. Other settings
     * are written as given.
     *
     * @param  array<string, mixed>  $desired
     * @param  list<string>|null  $managed
     * @param  array<array-key, mixed>|null  $live
     * @return array<string, mixed>
     *
     * @throws PackRejected the merged heading decoration is one the admin would refuse
     */
    private function asTheAdminStores(PackItem $item, array $desired, ?array $managed, ?array $live): array
    {
        if ($item->key === self::HEADING_ITEM || $item->key === 'setting:storefront.floating_contact') {
            $whole = $managed === null ? $desired : array_replace($live ?? [], $desired);
            if ($item->key === self::HEADING_ITEM) {
                if (! array_key_exists('mask_media', $desired)) {
                    unset($whole['mask_media']); // a live value's older key, which nothing draws
                }
                try {
                    $stored = HeadingDecorInput::checked(array_combine(array_map('strval', array_keys($whole)), $whole)) ?? $whole;
                } catch (SettingsChangeRejected $e) {
                    throw new PackRejected("Refused: {$item->key} would leave the site's heading decoration with '{$e->field}' not accepted ({$e->reason}) once merged with its current value.");
                }
            } else {
                $stored = FloatingContactInput::stored($whole, $this->locales);
            }

            /** @var array<string, mixed> $stored */
            return $managed === null ? $stored : array_intersect_key($stored, array_flip($managed));
        }
        if ($item->key === self::FOOTER_ITEM && array_key_exists('factories', $desired)) {
            $desired['factories'] = $this->branches($item->key, $desired['factories'], Cast::arr($live)['factories'] ?? null);
        }
        if ($item->key === 'setting:storefront.layout_blocks') {
            $desired = $this->cleanedSlots($desired);
        }

        return $desired;
    }

    /**
     * A block-slot map (slot → language → {"blocks": […]}) with each block list cleaned the way the
     * page editor stores it (LayoutSlotInput: formatted text sanitized, a slider's band buttons on each slide).
     *
     * @param  array<string, mixed>  $slots
     * @return array<string, mixed>
     */
    private function cleanedSlots(array $slots): array
    {
        foreach ($slots as $slot => $perLocale) {
            if (! is_array($perLocale)) {
                continue;
            }
            $cleaned = [];
            foreach ($perLocale as $locale => $text) {
                $clean = SanitizedPageBody::cleanBody(['blocks' => Cast::arr(Cast::arr($text)['blocks'] ?? null)])['blocks'];
                $cleaned[$locale] = ['blocks' => is_array($clean) ? array_values(SlideButtons::moveAll($clean)['blocks']) : []];
            }
            $slots[$slot] = $cleaned;
        }

        return $slots;
    }

    /**
     * The branch list as the settings check stores it (BranchList): each picture reference becomes
     * the library key of its slot, which the check turns into the site's picture id. A slot that is
     * not on the site yet keeps the picture the live branch of the same key has (as a top-level
     * picture keeps its live value), or leaves the branch without one; with a warning either way.
     *
     * @return list<array<string, mixed>>
     *
     * @throws PackRejected the list is one the settings check refuses
     */
    private function branches(string $at, mixed $factories, mixed $live): array
    {
        $livePictures = [];
        foreach (Cast::arr($live) as $branch) {
            $branch = Cast::arr($branch);
            if (is_string($branch['key'] ?? null) && is_int($branch['image_media_id'] ?? null)) {
                $livePictures[$branch['key']] = $branch['image_media_id'];
            }
        }
        // a live picture that was purged is dropped when the list is stored, so it is not "kept"
        $present = $livePictures === [] ? [] : Media::withTrashed()->whereIn('id', array_values(array_unique($livePictures)))->where('mime', 'like', 'image/%')->pluck('id')->map(fn ($id): int => Cast::int($id))->all();
        $livePictures = array_filter($livePictures, fn (int $id): bool => in_array($id, $present, true));
        if (is_array($factories)) {
            $resolved = [];
            foreach ($factories as $index => $factory) {
                $image = is_array($factory) ? ($factory['image_media_id'] ?? null) : null;
                if (is_array($factory) && PackValidator::isMediaRef($image)) {
                    $slot = $this->slots[$image['media']] ?? null;
                    $kept = is_string($factory['key'] ?? null) ? ($livePictures[$factory['key']] ?? null) : null;
                    if ($slot === null) {
                        $this->warnings[] = "{$at}: {$this->unresolved($image['media'])}; factory ".(Cast::int($index) + 1).($kept === null ? ' is shown without a picture.' : ' keeps its live picture.');
                        if ($kept === null) {
                            unset($factory['image_media_id']);
                        } else {
                            $factory['image_media_id'] = $kept;
                        }
                    } else {
                        $factory['image_media_id'] = $slot['key'];
                    }
                }
                $resolved[$index] = $factory;
            }
            $factories = $resolved;
        }

        try {
            return BranchList::stored($factories);
        } catch (SettingsChangeRejected $e) {
            throw new PackRejected("Refused: {$at} '{$e->field}' is not accepted ({$e->reason}).");
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  list<string>|null  $managed
     * @return array<string, mixed>
     */
    public static function settingState(array $value, ?array $managed): array
    {
        $state = [];
        foreach ($value as $key => $sub) {
            if ($managed === null || in_array((string) $key, $managed, true)) {
                $state[(string) $key] = $sub;
            }
        }

        return $state;
    }

    private function profileItem(PackItem $item, PlanContext $context): PlanItem
    {
        $fields = array_keys(Cast::arr($item->data['fields'] ?? null));
        $localized = Cast::arr($item->data['localized'] ?? null);
        $current = $this->profileState(array_map('strval', $fields), array_map('strval', array_keys($localized)));

        $desired = [];
        foreach (Cast::arr($item->data['fields'] ?? null) as $name => $value) {
            $desired[(string) $name] = $value;
        }
        $live = Cast::arr($current['translations'] ?? null);
        $desired['translations'] = [];
        foreach ($this->locales as $locale) {
            $row = [];
            foreach ($localized as $name => $map) {
                $text = Cast::arr($map)[$locale] ?? null;
                $row[(string) $name] = is_string($text) ? $text : (Cast::arr($live[$locale] ?? null)[(string) $name] ?? null);
            }
            $desired['translations'][$locale] = $row;
        }

        if ($current !== null && Cast::stringOrNull(SiteProfile::query()->first()?->translations()->where('locale', $this->locale)->value('license_text')) !== null) {
            $this->warnings[] = 'profile: the site has its own licence text, which is shown instead of the pack\'s licence details.';
        }

        return $this->decide($context, $item, $current, $desired, $current === null ? null : 'profile', null);
    }

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $localized
     * @return array<string, mixed>|null
     */
    public function profileState(array $fields, array $localized): ?array
    {
        $profile = $this->locked(SiteProfile::query())->first();
        if ($profile === null) {
            return null;
        }

        $state = [];
        foreach ($fields as $field) {
            $value = $profile->getAttribute($field);
            $state[$field] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }
        $translations = $this->locked($profile->translations()->whereIn('locale', $this->locales))->get();
        $state['translations'] = [];
        foreach ($this->locales as $locale) {
            $translation = $translations->firstWhere('locale', $locale);
            $row = [];
            foreach ($localized as $field) {
                $row[$field] = $translation?->getAttribute($field);
            }
            $state['translations'][$locale] = $row;
        }

        return $state;
    }

    /** @param  array<string, PlanItem>  $entries  the plan's page and post items */
    private function redirectItem(PackItem $item, PlanContext $context, array $entries): PlanItem
    {
        [$locale, $from] = explode(':', $item->anchor(), 2);
        $redirect = $this->locked(Redirect::query()->where('locale', $locale)->where('from_path', $from))->first(['to_path', 'status_code']);
        $current = $redirect === null ? null : ['to' => $redirect->to_path, 'status' => $redirect->status_code];
        $desired = ['to' => Cast::string($item->data['to'] ?? null), 'status' => Cast::int($item->data['status'] ?? 301, 301)];
        $route = SiteRoute::query()->where('locale', $locale)->where('path', $from)->first(['entry_id', 'taxonomy_id', 'product_id']);
        $live = $route !== null && $this->stillServed($route, $locale, $entries);

        return $this->decide($context, $item, $current, $desired, $current === null ? null : $from, null,
            conflict: match (true) {
                $live => "{$from} is a live address; a redirect would hide it",
                // a member's redirect to another website is changed only by a member (see Redirect)
                $current !== null && $current !== $desired && Redirect::leadsAway($current['to']) => "{$from} leads to another website; only a member changes it, on the redirects screen",
                default => null,
            });
    }

    /**
     * Whether an address still shows its content once this load is applied: the storefront follows a
     * redirect only where it does not (RouteResolver). A page or post counts while it and its translation
     * stay published, as the plan writes it, or as it is live when the plan leaves it alone; so a post the
     * same load unpublishes can hand its address to a redirect. A category or product address always counts.
     *
     * @param  array<string, PlanItem>  $entries
     */
    private function stillServed(SiteRoute $route, string $locale, array $entries): bool
    {
        if ($route->entry_id === null) {
            return true;
        }

        foreach ($entries as $planned) {
            if ($planned->recordId === $route->entry_id) {
                $state = ($planned->writes() ? $planned->desired : $planned->current) ?? [];
                $translation = Cast::arr(Cast::arr($state['translations'] ?? null)[$locale] ?? null);
                if (($state['status'] ?? null) !== 'published') {
                    return false;
                }

                // a language the pack gives no text keeps its live translation as it is
                return $translation === []
                    ? EntryTranslation::query()->where('entry_id', $route->entry_id)->where('locale', $locale)->where('status', 'published')->exists()
                    : ($translation['status'] ?? null) === 'published';
            }
        }

        return Entry::query()->whereKey($route->entry_id)->where('status', 'published')
            ->whereHas('translations', fn (Builder $query) => $query->where('locale', $locale)->where('status', 'published'))
            ->exists();
    }

    // ---------------------------------------------------------------- forms

    /**
     * Each form item against the site's form of that key, two queries for all of them. The state is
     * the fields the pack names, each with what the pack manages of it — a platform field its place
     * (and its example when the pack gives one), a field the pack adds all of it — plus the thank-you
     * page by its key (the form stores the page's ulid). A language the pack gives no label or
     * example keeps its live text. A conflict, never a write: a form the site does not have, a
     * platform field or consent box it lacks (forms and their platform fields come with the site,
     * EnsureContactForm; the loader never invents them), a field that would end up after the
     * consent box, or a thank-you page that is neither in the pack nor on the site. On a first load
     * (no ledger line) a field the pack adds that staff already built differently counts as a staff
     * edit: it is overwritten only with --force-item.
     *
     * @return array<string, PlanItem>
     */
    private function formItems(Pack $pack, PlanContext $context): array
    {
        $items = $pack->ofKind('form');
        if ($items === []) {
            return [];
        }

        $forms = $this->locked(Form::query()->whereIn('key', array_map(fn (PackItem $item): string => $item->anchor(), $items)))
            ->get(['id', 'ulid', 'key', 'settings'])->keyBy('key');
        /** @var array<int, array<string, FormField>> $fields form id → field key → field */
        $fields = [];
        if ($forms->isNotEmpty()) {
            $rows = $this->locked(FormField::query()->whereIn('form_id', $forms->pluck('id')->all()))
                ->get(['id', 'form_id', 'key', 'type', 'label', 'is_required', 'options', 'sort_order']);
            foreach ($rows as $row) {
                $fields[$row->form_id][$row->key] = $row;
            }
        }

        $targets = [];
        foreach ($items as $item) {
            $target = Cast::arr($item->data['settings'] ?? null)['redirect_entry'] ?? null;
            if (is_string($target)) {
                $targets[] = $target;
            }
        }
        $this->rememberLiveTargets(array_values(array_diff(array_unique($targets), $this->knownTargets($pack))));
        $known = $this->knownTargets($pack);
        $stored = [];
        foreach ($forms as $form) {
            $ulid = Cast::arr($form->settings)['redirect_entry'] ?? null;
            if (is_string($ulid) && $ulid !== '') {
                $stored[] = $ulid;
            }
        }
        $pages = $stored === [] ? [] : Entry::query()->where('type', 'page')->whereIn('ulid', array_values(array_unique($stored)))->pluck('id', 'ulid')->all();
        $this->rememberEntryKeys(array_map(fn (mixed $id): int => Cast::int($id), array_values($pages)));

        $planned = [];
        foreach ($items as $item) {
            $formKey = $item->anchor();
            $form = $forms->get($formKey);
            $packFields = array_values(array_map(fn (mixed $field): array => Cast::arr($field), Cast::arr($item->data['fields'] ?? null)));
            if (! $form instanceof Form) {
                $planned[$item->key] = $this->decide($context, $item, null, $this->desiredForm($item, $packFields, []), null, null,
                    conflict: "the site has no form '{$formKey}'; forms come with the site, the loader never creates one");

                continue;
            }
            $this->matched[$item->key] = $form->id;

            $live = $fields[$form->id] ?? [];
            $desired = $this->desiredForm($item, $packFields, $live);
            $current = ['fields' => []];
            $problems = [];
            $staffBuilt = [];
            foreach ($packFields as $field) {
                $key = Cast::string($field['key'] ?? null);
                $row = $live[$key] ?? null;
                $current['fields'][$key] = $row === null ? null : self::fieldState($formKey, $field, $row);
                if ($row === null && ($key === 'consent' || PackValidator::isPlatformField($formKey, $key))) {
                    $problems[] = $key;
                }
                $wanted = Cast::arr(Cast::arr($desired['fields'])[$key] ?? null);
                if ($row !== null && array_key_exists('type', $wanted)
                    && CanonicalHash::of(array_diff_key(Cast::arr($current['fields'][$key]), ['sort_order' => true])) !== CanonicalHash::of(array_diff_key($wanted, ['sort_order' => true]))) {
                    $staffBuilt[] = $key;
                }
            }
            $settings = Cast::arr($item->data['settings'] ?? null);
            if (array_key_exists('redirect_entry', $settings)) {
                $ulid = Cast::arr($form->settings)['redirect_entry'] ?? null;
                $id = is_string($ulid) ? ($pages[$ulid] ?? null) : null;
                $current['redirect_entry'] = $id === null ? $ulid : ($this->entryKeys[Cast::int($id)] ?? $ulid);
            }

            $notes = [];
            /** @var array<string, int> $order field key → its place once the pack is loaded */
            $order = [];
            foreach ($packFields as $field) {
                $order[Cast::string($field['key'] ?? null)] = Cast::int($field['sort_order'] ?? null);
            }
            foreach ($live as $other => $row) {
                $other = (string) $other;
                if (! array_key_exists($other, $order)) {
                    $order[$other] = Cast::int($row->getAttribute('sort_order'));
                    $notes[] = "field {$other} is not in the pack and keeps its place ({$order[$other]})";
                }
            }

            $conflict = null;
            $target = Cast::stringOrNull($settings['redirect_entry'] ?? null);
            $afterConsent = self::fieldsAfterConsent($order, array_keys($current['fields']));
            if ($problems !== []) {
                $conflict = "the site's form has no platform field ".implode(', ', $problems)
                    .($formKey === 'contact' ? ' (forms:sync-contact-fields restores it)' : '')
                    .'; the loader places platform fields and the consent box, never creates them';
            } elseif ($afterConsent !== []) {
                $conflict = 'the consent box ('.$order['consent'].') would no longer come last: '.implode(', ', $afterConsent)
                    .' would follow it; list every field in the pack with a place above the box, or move it on the site';
            } elseif ($target !== null && ! in_array($target, $known, true)) {
                $conflict = "the thank-you page {$target} is neither in the pack nor on the site";
            }

            $evidence = $staffBuilt === [] ? null
                : 'the site already has field '.implode(', ', $staffBuilt).' built by staff, unlike the pack';

            $planned[$item->key] = $this->decide($context, $item, $current, $desired, $form->ulid, $form->id, $notes, $evidence, conflict: $conflict);
        }

        return $planned;
    }

    /**
     * What the pack makes of the form's fields and settings, in the shape fieldState() reads them.
     *
     * @param  list<array<array-key, mixed>>  $packFields
     * @param  array<string, FormField>  $live
     * @return array<string, mixed>
     */
    private function desiredForm(PackItem $item, array $packFields, array $live): array
    {
        $desired = ['fields' => []];
        foreach ($packFields as $field) {
            $key = Cast::string($field['key'] ?? null);
            $row = $live[$key] ?? null;
            $state = ['sort_order' => Cast::int($field['sort_order'] ?? null)];
            if (! PackValidator::isPlatformField($item->anchor(), $key) && $key !== 'consent') {
                $state['type'] = Cast::string($field['type'] ?? null);
                $state['label'] = self::localeTexts($row?->label, $field['label'] ?? null);
                $state['is_required'] = ($field['is_required'] ?? false) === true;
                $state['choices'] = self::choiceState(Cast::arr($field['choices'] ?? null));
            }
            if (array_key_exists('placeholder', $field)) {
                $state['placeholder'] = self::localeTexts(Cast::arr($row?->options)['placeholder'] ?? null, $field['placeholder']);
            }
            $desired['fields'][$key] = $state;
        }
        $settings = Cast::arr($item->data['settings'] ?? null);
        if (array_key_exists('redirect_entry', $settings)) {
            $desired['redirect_entry'] = Cast::string($settings['redirect_entry']);
        }

        return $desired;
    }

    /**
     * One live field as the pack's entry for it manages it (see desiredForm()).
     *
     * @param  array<array-key, mixed>  $field
     * @return array<string, mixed>
     */
    public static function fieldState(string $formKey, array $field, FormField $row): array
    {
        $key = Cast::string($field['key'] ?? null);
        $options = Cast::arr($row->getAttribute('options'));
        $state = ['sort_order' => Cast::int($row->getAttribute('sort_order'))];
        if (! PackValidator::isPlatformField($formKey, $key) && $key !== 'consent') {
            $state['type'] = $row->type;
            $state['label'] = self::localeTexts($row->label, null);
            $state['is_required'] = $row->is_required;
            $state['choices'] = self::choiceState(Cast::arr($options['choices'] ?? null));
        }
        if (array_key_exists('placeholder', $field)) {
            $state['placeholder'] = self::localeTexts($options['placeholder'] ?? null, null);
        }

        return $state;
    }

    /**
     * The fields that would come at or after the consent box once the pack is loaded, each with its
     * place — only those whose place relative to the box the pack decides (the pack names the field
     * or the box). A form without a consent box has none.
     *
     * @param  array<string, int>  $order  field key → place after the load
     * @param  list<array-key>  $named  the fields the pack names
     * @return list<string>
     */
    private static function fieldsAfterConsent(array $order, array $named): array
    {
        if (! array_key_exists('consent', $order)) {
            return [];
        }
        $named = array_map(strval(...), $named);
        $boxNamed = in_array('consent', $named, true);
        $after = [];
        foreach ($order as $key => $place) {
            if ($key !== 'consent' && $place >= $order['consent'] && ($boxNamed || in_array($key, $named, true))) {
                $after[] = "{$key} ({$place})";
            }
        }

        return $after;
    }

    /**
     * A language map of texts: the live one with the pack's languages written over it.
     *
     * @return array<string, string>
     */
    private static function localeTexts(mixed $live, mixed $pack): array
    {
        $texts = [];
        foreach (array_replace(Cast::arr($live), Cast::arr($pack)) as $locale => $text) {
            $texts[(string) $locale] = Cast::string($text);
        }
        ksort($texts, SORT_STRING);

        return $texts;
    }

    /**
     * Choices as the storefront reads them (FormFieldTypes::choices): value and label per language,
     * a choice without a value or with a value already listed dropped.
     *
     * @param  array<array-key, mixed>  $choices
     * @return list<array{value: string, label: array<string, string>}>
     */
    private static function choiceState(array $choices): array
    {
        $state = [];
        foreach ($choices as $choice) {
            $choice = Cast::arr($choice);
            $value = Cast::string($choice['value'] ?? null);
            if ($value !== '' && ! isset($state[$value])) {
                $state[$value] = ['value' => $value, 'label' => self::localeTexts($choice['label'] ?? null, null)];
            }
        }

        return array_values($state);
    }

    // ---------------------------------------------------------------- addresses

    /**
     * Every address the load would write — each category, page, post and product that writes, in
     * every pack language it has (posts and products only where the platform routes them: published,
     * or already routed), plus the published posts and products filed under a category whose slug or
     * parent changes, which the category write carries along — composed the way PathBuilder composes
     * it, then checked in one routes query per batch. An address that belongs to something else, or
     * that two items of this load both claim, makes the claiming item a conflict in the dry run. A
     * moving category also gets a scope: the hash of the rows it carries along, so a post filed
     * under it between the dry run and --apply changes the fingerprint.
     *
     * @param  list<PlanItem>  $items
     * @return list<PlanItem>
     */
    private function addresses(array $items): array
    {
        $tree = $this->plannedTree($items);
        $live = $bindings = $this->sectionBindings();
        // Before any address is composed: a section the load removes leaves the bindings (when its
        // removal holds), then a new binding that would take posts from another section or move a
        // post's address drops out.
        $freed = [];
        $removals = $this->sectionRemovals($items, $tree, $bindings, $freed);
        $sectionLines = $this->sectionMoves($items, $tree, $bindings, $live);
        // A removal whose posts were to join a binding that just dropped out stays: nothing takes them.
        foreach ($freed as $key => $categoryIds) {
            foreach ($categoryIds as $id) {
                $categoryKey = $this->taxonomyKey($id);
                if ($this->nearestSection($categoryKey, $tree, $bindings) === null) {
                    foreach ($categoryIds as $back) {
                        $bindings[$back] = $live[$back];
                    }
                    $removals[$key] = ['without the section «'.substr($key, strlen('section:'))."», {$categoryKey} would belong to no section: the section the pack adds it to does not take it (its own line says why)", ''];
                    break;
                }
            }
        }
        $sectionLines += $removals;
        $writing = array_values(array_filter($items, fn (PlanItem $planned): bool => $planned->writes()));

        $routed = $this->routedLocales($writing);
        $pages = $this->livePages($writing);

        /** @var list<array{key: string, locale: string, path: string, column: string, id: int|null, what: string}> $claims */
        $claims = [];
        foreach ($writing as $planned) {
            $kind = $planned->item->kind;
            $column = match ($kind) {
                'taxonomy' => 'taxonomy_id',
                'product' => 'product_id',
                'page', 'post' => 'entry_id',
                default => null,
            };
            if ($column === null) {
                continue;
            }
            $published = ($planned->desired['status'] ?? null) === 'published';
            $primary = Cast::strings($planned->desired['categories'] ?? [])[0] ?? null;
            foreach ($this->locales as $locale) {
                $row = Cast::arr(Cast::arr($planned->desired['translations'] ?? null)[$locale] ?? null);
                if ($row === []) {
                    continue;
                }
                $isRouted = $planned->recordId !== null && isset($routed[$column][$planned->recordId][$locale]);
                $path = match ($kind) {
                    'taxonomy' => $this->paths->forTaxonomy(Cast::string($row['slug'] ?? null)),
                    'page' => $this->pagePath($planned, $pages, $locale),
                    'post', 'product' => $published || $isRouted
                        ? $this->itemPath($kind, $primary, $tree, $bindings, $locale, Cast::string($row['slug'] ?? null))
                        : null,
                };
                if ($path !== null) {
                    $this->plannedPaths[$planned->item->key][$locale] = $path;
                    $claims[] = ['key' => $planned->item->key, 'locale' => $locale, 'path' => $path, 'column' => $column, 'id' => $planned->recordId, 'what' => $planned->item->key];
                }
            }
        }

        [$branchClaims, $moves, $scopes] = $this->branchMoves($writing, $tree, $bindings);
        array_push($claims, ...$branchClaims);

        $conflicts = $this->claimConflicts($claims);

        $out = [];
        foreach ($items as $planned) {
            $key = $planned->item->key;
            if (isset($sectionLines[$key])) {
                [$conflict, $note] = $sectionLines[$key];
                $out[] = $conflict !== null ? $planned->asConflict($conflict) : $planned->carrying([$note], null);

                continue;
            }
            if (isset($conflicts[$key])) {
                $out[] = $planned->asConflict($conflicts[$key]);

                continue;
            }
            if (isset($scopes[$key])) {
                $notes = [];
                $old = Cast::arr(Cast::arr($planned->current['translations'] ?? null)[$this->locale] ?? null)['slug'] ?? null;
                $new = $this->plannedPaths[$key][$this->locale] ?? null;
                if (is_string($old) && $new !== null && $this->paths->forTaxonomy($old) !== $new) {
                    $count = $moves[$key] ?? ['post' => 0, 'product' => 0];
                    $notes[] = "URL {$this->paths->forTaxonomy($old)} → {$new} (301 + {$count['post']} posts".($count['product'] > 0 ? ", {$count['product']} products" : '').')';
                }
                $planned = $planned->carrying($notes, $scopes[$key]);
            }
            $out[] = $planned;
        }

        return $out;
    }

    /**
     * The category tree as the load leaves it: every live category, with the writing pack items'
     * parent and slugs in their place. Keyed by category key.
     *
     * @param  list<PlanItem>  $items
     * @return array<string, array{id: int|null, parent: string|null, slugs: array<string, string>}>
     */
    private function plannedTree(array $items): array
    {
        $tree = [];
        foreach ($this->taxonomies as $id => $row) {
            $slugs = [];
            foreach ($row['tr'] as $locale => $translation) {
                $slugs[$locale] = $translation['slug'];
            }
            $tree[$this->taxonomyKey($id)] = ['id' => $id, 'parent' => $row['parent_id'] === null ? null : $this->taxonomyKey($row['parent_id']), 'slugs' => $slugs];
        }
        foreach ($items as $planned) {
            if ($planned->item->kind !== 'taxonomy' || ! $planned->writes()) {
                continue;
            }
            $slugs = $tree[$planned->item->key]['slugs'] ?? [];
            foreach (Cast::arr($planned->desired['translations'] ?? null) as $locale => $row) {
                $slug = Cast::arr($row)['slug'] ?? null;
                if (is_string($slug)) {
                    $slugs[(string) $locale] = $slug;
                }
            }
            $tree[$planned->item->key] = ['id' => $planned->recordId, 'parent' => Cast::stringOrNull($planned->desired['parent'] ?? null), 'slugs' => $slugs];
        }

        return $tree;
    }

    /**
     * The section that covers each category (content_section_categories, one at most), as
     * SectionResolver reads it.
     *
     * @return array<int, array{key: string, type: string}>
     */
    private function sectionBindings(): array
    {
        $bindings = [];
        $rows = ContentSectionCategory::query()
            ->join('content_sections as cs', fn (JoinClause $join) => $join->on('cs.id', '=', 'content_section_categories.content_section_id')
                ->on('cs.site_id', '=', 'content_section_categories.site_id'))
            ->toBase()->get(['content_section_categories.taxonomy_id', 'cs.key', 'cs.entry_type']);
        foreach ($rows as $row) {
            $bindings[Cast::int($row->taxonomy_id)] = ['key' => Cast::string($row->key), 'type' => $row->entry_type === 'page' ? 'pages' : 'posts'];
        }

        return $bindings;
    }

    /**
     * The languages each writing post and product is already routed in.
     *
     * @param  list<PlanItem>  $writing
     * @return array<string, array<int, array<string, true>>> column → id → locale
     */
    private function routedLocales(array $writing): array
    {
        $ids = ['entry_id' => [], 'product_id' => []];
        foreach ($writing as $planned) {
            if ($planned->recordId !== null && in_array($planned->item->kind, ['post', 'product'], true)) {
                $ids[$planned->item->kind === 'post' ? 'entry_id' : 'product_id'][] = $planned->recordId;
            }
        }
        $routed = [];
        foreach ($ids as $column => $list) {
            if ($list === []) {
                continue;
            }
            foreach (SiteRoute::query()->whereIn($column, $list)->get([$column, 'locale']) as $route) {
                $routed[$column][Cast::int($route->{$column})][$route->locale] = true;
            }
        }

        return $routed;
    }

    /**
     * The live pages the load writes, with their slugs (a page keeps its live slug).
     *
     * @param  list<PlanItem>  $writing
     * @return array<int, Entry>
     */
    private function livePages(array $writing): array
    {
        $ids = [];
        foreach ($writing as $planned) {
            if ($planned->item->kind === 'page' && $planned->recordId !== null) {
                $ids[] = $planned->recordId;
            }
        }

        $pages = [];
        if ($ids !== []) {
            foreach (Entry::withTrashed()->with(['translations:id,entry_id,locale,slug', 'parent.translations:id,entry_id,locale,slug'])->whereIn('id', $ids)->get(['id', 'type', 'parent_id']) as $page) {
                $pages[$page->id] = $page;
            }
        }

        return $pages;
    }

    /** @param array<int, Entry> $pages */
    private function pagePath(PlanItem $planned, array $pages, string $locale): string
    {
        $page = $planned->recordId === null ? null : ($pages[$planned->recordId] ?? null);
        $slug = $page?->translationFor($locale)?->slug;
        $slug ??= trim($planned->item->anchor(), '/') === '' ? PathBuilder::HOME_SLUG : trim($planned->item->anchor(), '/');
        if ($page instanceof Entry) {
            return $this->paths->forEntry($page, $locale, $slug);
        }
        if ($slug === PathBuilder::HOME_SLUG) {
            return '/';
        }
        $base = $this->permalinks->pattern('pages', 'pages') === 'base' ? $this->permalinks->base('pages') : null;

        return ($base === null ? '' : '/'.$base).'/'.$slug;   // a new page has no parent page
    }

    /**
     * A post's or product's address from its primary category in the planned tree — PathBuilder's
     * presets (flat, category, category_path, base) and SectionResolver's section walk, with the
     * sections this load builds.
     *
     * @param  array<string, array{id: int|null, parent: string|null, slugs: array<string, string>}>  $tree
     * @param  array<int, array{key: string, type: string}>  $bindings
     */
    private function itemPath(string $kind, ?string $primary, array $tree, array $bindings, string $locale, string $slug): string
    {
        if ($kind === 'product') {
            $section = 'products';
            $pattern = $this->permalinks->pattern('products', 'products');
        } else {
            $bound = null;
            $seen = [];
            for ($cursor = $primary; $cursor !== null && isset($tree[$cursor]) && ! isset($seen[$cursor]); $cursor = $tree[$cursor]['parent']) {
                $seen[$cursor] = true;
                $id = $tree[$cursor]['id'];
                $bound = $this->plannedSections[$cursor] ?? ($id !== null ? $bindings[$id] ?? null : null);
                if ($bound !== null) {
                    break;
                }
            }
            $section = $bound['key'] ?? null;
            $pattern = $bound === null ? PermalinkConfig::DEFAULT_PATTERN : $this->permalinks->pattern($bound['key'], $bound['type']);
        }

        $chain = [];
        $seen = [];
        for ($cursor = $primary; $pattern === 'category_path' && $cursor !== null && isset($tree[$cursor]) && ! isset($seen[$cursor]); $cursor = $tree[$cursor]['parent']) {
            $seen[$cursor] = true;
            $segment = trim($tree[$cursor]['slugs'][$locale] ?? '', '/');
            if ($segment !== '') {
                array_unshift($chain, $segment);
            }
        }
        $base = $section === null ? null : $this->permalinks->base($section);

        $prefix = match ($pattern) {
            'category' => $primary !== null && isset($tree[$primary]['slugs'][$locale]) ? '/'.trim($tree[$primary]['slugs'][$locale], '/') : '',
            'category_path' => $chain === [] ? '' : '/'.implode('/', $chain),
            'base' => $base === null ? '' : '/'.$base,
            default => '',
        };

        return $prefix.'/'.trim($slug, '/');
    }

    /**
     * The published posts and products filed (primary) under a category whose address changes,
     * other than the pack's own writing items: where each one moves to (a claim), how many move per
     * category, and the hash of each moving category's rows. It takes exactly the rows the Applier's
     * relink re-syncs: every language the item is routed in (not only the pack's), and only the kinds
     * CategoryRelinker re-syncs for the changes the category goes through (PlanItem::taxonomyChanges).
     *
     * @param  list<PlanItem>  $writing
     * @param  array<string, array{id: int|null, parent: string|null, slugs: array<string, string>}>  $tree
     * @param  array<int, array{key: string, type: string}>  $bindings
     * @return array{0: list<array{key: string, locale: string, path: string, column: string, id: int|null, what: string}>, 1: array<string, array{post: int, product: int}>, 2: array<string, string>}
     */
    private function branchMoves(array $writing, array $tree, array $bindings): array
    {
        $moving = [];   // taxonomy id → key
        $changes = [];  // key → what the write does to the addresses under it
        $own = ['post' => [], 'product' => []];
        foreach ($writing as $planned) {
            $change = $planned->item->kind === 'taxonomy' && $planned->recordId !== null ? PlanItem::taxonomyChanges($planned->current, $planned->desired) : [];
            if ($change !== []) {
                $moving[$planned->recordId] = $planned->item->key;
                $changes[$planned->item->key] = $change;
            }
            if (in_array($planned->item->kind, ['post', 'product'], true) && $planned->recordId !== null) {
                $own[$planned->item->kind][$planned->recordId] = true;
            }
        }
        if ($moving === []) {
            return [[], [], []];
        }

        // Every category under a moving one, with the moving categories above it (nearest first).
        $children = [];
        foreach ($this->taxonomies as $id => $row) {
            if ($row['parent_id'] !== null) {
                $children[$row['parent_id']][] = $id;
            }
        }
        $owners = [];
        foreach (array_keys($moving) as $root) {
            $stack = [$root];
            while ($stack !== []) {
                $id = array_pop($stack);
                if (isset($owners[$id]) && in_array($moving[$root], $owners[$id], true)) {
                    continue;
                }
                $owners[$id][] = $moving[$root];
                array_push($stack, ...($children[$id] ?? []));
            }
        }

        $rows = [];
        foreach (self::BRANCH_KINDS as $kind => [$pivot, $column]) {
            // The categories whose moving owners make the relink re-sync this kind.
            $followed = array_keys(array_filter($owners, fn (array $keys): bool => $this->relinker->resyncs(
                $pivot,
                ...array_merge(...array_map(fn (string $key): array => $changes[$key], $keys)),
            )));
            foreach (array_chunk($followed, 1000) as $chunk) {
                $query = $this->branchItems($kind, $chunk)->orderBy('it.id')->orderBy('r.locale');
                if ($this->lock) {
                    $query->lock(self::LOCK);
                }
                foreach ($query->get(['it.id', 'pv.taxonomy_id', 'r.id as route_id', 'r.locale', 'r.path', 'tr.slug']) as $row) {
                    $rows[] = ['kind' => $kind, 'column' => $column] + Cast::arr((array) $row);
                }
            }
        }

        $claims = [];
        $moves = [];
        $scoped = array_fill_keys(array_values($moving), []);
        foreach ($rows as $row) {
            $id = Cast::int($row['id']);
            $taxonomyId = Cast::int($row['taxonomy_id']);
            $locale = Cast::string($row['locale']);
            $path = Cast::string($row['path']);
            foreach ($owners[$taxonomyId] ?? [] as $key) {
                $scoped[$key][] = [$row['kind'], $id, $locale, $path, Cast::string($row['slug'])];
                $this->branchRoutes[$key][] = Cast::int($row['route_id']);
            }
            if (isset($own[$row['kind']][$id])) {
                continue;   // a pack item: claimed above with its own new address
            }
            $new = $this->itemPath($row['kind'], $this->taxonomyKey($taxonomyId), $tree, $bindings, $locale, Cast::string($row['slug']));
            if ($new === $path) {
                continue;
            }
            $key = ($owners[$taxonomyId] ?? [''])[0];
            $moves[$key] ??= ['post' => 0, 'product' => 0];
            $moves[$key][$row['kind']]++;
            $claims[] = ['key' => $key, 'locale' => $locale, 'path' => $new, 'column' => Cast::string($row['column']), 'id' => $id, 'what' => "a {$row['kind']} it moves from {$path}"];
            foreach ($owners[$taxonomyId] ?? [] as $owner) {
                $this->carriedMoves[$owner][] = ['column' => Cast::string($row['column']), 'id' => $id, 'locale' => $locale, 'from' => $path, 'to' => $new];
            }
        }

        $scopes = [];
        foreach ($scoped as $key => $list) {
            $scopes[$key] = CanonicalHash::of($list);
        }

        return [$claims, $moves, $scopes];
    }

    /**
     * The routes a category relink about to run with these changes would re-sync under the branch,
     * but which the last plan did not carry along for that category: a post or product published or
     * filed there after the plan was made. Its old address is not in the backup and its new one was
     * never checked, so the caller must not relink. One query.
     *
     * @param  list<int>  $branch  the category and every category under it, as the tree stands now
     * @return list<int> route ids
     */
    public function unplannedBranchRoutes(string $key, array $branch, CategoryChange ...$changes): array
    {
        $query = null;
        foreach (self::BRANCH_KINDS as $kind => [$pivot]) {
            if ($branch === [] || ! $this->relinker->resyncs($pivot, ...$changes)) {
                continue;
            }
            $part = $this->branchItems($kind, $branch)->select('r.id');
            $query = $query === null ? $part : $query->unionAll($part);
        }
        if ($query === null) {
            return [];
        }

        $planned = array_flip($this->branchRoutes[$key] ?? []);

        return array_values(array_filter(
            array_map(Cast::int(...), $query->pluck('id')->all()),
            fn (int $id): bool => ! isset($planned[$id]),
        ));
    }

    /**
     * The published posts (or products) filed primarily under these categories, one row per
     * language they are routed in: what CategoryRelinker re-syncs for that kind.
     *
     * @param  'post'|'product'  $kind
     * @param  list<int>  $taxonomyIds
     * @param  bool  $published  only published items (what a relink re-syncs); false: every item that holds an address
     */
    private function branchItems(string $kind, array $taxonomyIds, bool $published = true): QueryBuilder
    {
        [$pivot, $column, $table, $translations] = self::BRANCH_KINDS[$kind];
        $query = DB::table("{$pivot} as pv")
            ->join("{$table} as it", 'it.id', '=', "pv.{$column}")
            ->join('routes as r', "r.{$column}", '=', 'it.id')
            ->join("{$translations} as tr", fn (JoinClause $join) => $join->on("tr.{$column}", '=', 'it.id')->on('tr.locale', '=', 'r.locale'))
            ->where('pv.site_id', $this->site->id())
            ->where('pv.position', 0)
            ->whereIn('pv.taxonomy_id', $taxonomyIds)
            ->whereNull('it.deleted_at');
        if ($published) {
            $query->where('it.status', 'published');
        }
        if ($kind === 'post') {
            $query->where('it.type', 'post');
        }

        return $query;
    }

    /**
     * Which claiming items conflict, and why: the address belongs to another record or is the platform's
     * own (PathBuilder::isReserved()), or two claims of this load want it.
     *
     * @param  list<array{key: string, locale: string, path: string, column: string, id: int|null, what: string}>  $claims
     * @return array<string, string> pack key → reason
     */
    private function claimConflicts(array $claims): array
    {
        $conflicts = [];
        $byAddress = [];
        foreach ($claims as $claim) {
            $byAddress[$claim['locale']."\0".$claim['path']][] = $claim;
        }
        foreach ($byAddress as $list) {
            $owners = array_unique(array_map(fn (array $claim): string => $claim['column'].':'.($claim['id'] ?? 'new:'.$claim['key']), $list));
            if (count($owners) < 2) {
                continue;
            }
            foreach ($list as $claim) {
                $others = array_values(array_unique(array_map(fn (array $other): string => $other['what'], array_filter($list, fn (array $other): bool => $other !== $claim))));
                $conflicts[$claim['key']] ??= "the address {$claim['path']} ({$claim['locale']}) is also claimed in this load by ".implode(', ', $others);
            }
        }

        $paths = array_values(array_unique(array_map(fn (array $claim): string => $claim['path'], $claims)));
        $locales = array_values(array_unique(array_map(fn (array $claim): string => $claim['locale'], $claims)));
        $routes = [];
        foreach (array_chunk($paths, 1000) as $chunk) {
            foreach (SiteRoute::query()->whereIn('locale', $locales)->whereIn('path', $chunk)->get(['locale', 'path', 'entry_id', 'taxonomy_id', 'product_id']) as $route) {
                $routes[$route->locale."\0".$route->path] = $route;
            }
        }
        foreach ($claims as $claim) {
            $route = $routes[$claim['locale']."\0".$claim['path']] ?? null;
            if ($route instanceof SiteRoute && $claim['id'] !== null && $route->getAttribute($claim['column']) === $claim['id']) {
                continue;
            }
            $what = $claim['what'] === $claim['key'] ? '' : " (for {$claim['what']})";
            if (PathBuilder::isReserved($claim['path'])) {
                $conflicts[$claim['key']] ??= "the address {$claim['path']} ({$claim['locale']}) is kept by the platform for itself{$what}";
            }
            if (! $route instanceof SiteRoute) {
                continue;
            }
            $conflicts[$claim['key']] ??= "the address {$claim['path']} ({$claim['locale']}) already belongs to another page or item{$what}";
        }

        return $conflicts;
    }

    // ---------------------------------------------------------------- warnings

    /** Data-bound blocks whose source would show no published card after the load. */
    private function gridWarnings(Pack $pack): void
    {
        $publishedProducts = count(array_filter($pack->ofKind('product'), fn (PackItem $item): bool => ($item->data['status'] ?? null) === 'published'))
            + Product::query()->where('status', 'published')->whereNotIn('id', array_keys($this->productKeys))->count();

        foreach ($pack->ofKind('page') as $page) {
            foreach (Cast::arr(Cast::arr($page->data['body'] ?? null)[$pack->defaultLocale] ?? null) as $block) {
                $block = Cast::arr($block);
                $props = Cast::arr($block['props'] ?? null);
                if (($block['type'] ?? null) === 'product_grid' && $publishedProducts === 0) {
                    $this->warnings[] = "{$page->key}: product_grid would show 0 published cards (no published product).";
                }
                if (($block['type'] ?? null) === 'entry_grid' && is_string($props['taxonomy_slug'] ?? null)) {
                    $slug = $props['taxonomy_slug'];
                    $count = count(array_filter($pack->ofKind('post'), fn (PackItem $post): bool => ($post->data['status'] ?? null) === 'published'
                        && array_filter(Cast::strings($post->data['categories'] ?? []), fn (string $key): bool => str_ends_with($key, '/'.$slug)) !== []));
                    if ($count === 0) {
                        $this->warnings[] = "{$page->key}: entry_grid ({$slug}) would show 0 published cards from this pack.";
                    }
                }
            }
        }
    }
}
