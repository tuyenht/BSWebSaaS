<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Categories;

use App\Modules\Admin\Livewire\Concerns\FillsFormWithAi;
use App\Modules\Admin\Livewire\Concerns\WithMediaLibraryPicker;
use App\Modules\Admin\Navigation\MenuPlace;
use App\Modules\Admin\Support\Ai\AiFormTexts;
use App\Modules\Admin\Support\Categories\CategoryAiTexts;
use App\Modules\Admin\Support\Categories\CategoryBands;
use App\Modules\Admin\Support\Categories\CategoryDeletePreview;
use App\Modules\Admin\Support\Categories\CategoryMoveTargets;
use App\Modules\Admin\Support\Categories\CategoryScreen;
use App\Modules\Admin\Support\Categories\CategorySections;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Admin\Support\SectionWords;
use App\Modules\Admin\Support\SeoFields;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\DeleteTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\MergeTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\MoveTaxonomy;
use App\Modules\Cms\Actions\Taxonomies\SetCategoryLayoutBlocks;
use App\Modules\Cms\Actions\Taxonomies\UndoTaxonomyMove;
use App\Modules\Cms\Actions\Taxonomies\UpdateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Enums\CategoryChildrenOnDelete;
use App\Modules\Cms\Enums\CategoryItemsOnDelete;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Cms\Taxonomy\CategoryLimitGuard;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ConcurrencyError;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Rendering\TemplateCatalog;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View as Views;
use Illuminate\Support\Str;
use Illuminate\View\FileViewFinder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Throwable;

/**
 * The Chuyên mục screen (design 10) for one section (`?section=`, CategorySections): the post
 * categories of a content section, or the product categories (`catalog`). Like the menus screen it
 * holds no state on the server the browser could change: the script calls these methods
 * ($wire.load('tin-tuc'), $wire.move(…)…), each names its section and categories by key (ulid,
 * never a raw id) and returns a small array — {ok: true, …} on success, {ok: false, reason,
 * message} when refused, with a TaxonomyChangeRejectedException reason (or input_invalid,
 * section_invalid) and its plain-language sentence.
 *
 * Every method is an endpoint: boot() re-checks taxonomies.manage on each request, each method
 * authorizes through TaxonomyPolicy and validates every argument. A member limited to some
 * categories is refused outside them with outside_category_limits (the policy's per-category
 * abilities, and CategoryLimitGuard inside the write path). While support staff are signed in for a
 * member, every change is refused with support_session: the screen reads, searches and filters only.
 *
 * A section is only open to someone who may see its content (`{prefix}.view`, as the admin menu
 * shows it), else section_invalid; a parent, a target or the place an undo goes back to must lie in
 * the same section or in another one the person may see (section_invalid too). Every method that
 * changes the tree takes the tree lock (TaxonomyTree::lock) before it reads anything, so what it
 * checks and what it reports back (the old place of a move, the tree version) is what it changed.
 *
 * «Dịch» in the drawer (aiFill, FillsFormWithAi) hands the AI's names back to the browser and changes
 * nothing: it asks for the rights save() would, and save() stores the names with the rest of the drawer.
 */
#[Layout('admin::layouts.app')]
final class Index extends Component
{
    use FillsFormWithAi;
    use WithMediaLibraryPicker;

    /** The fields "save" accepts in its data, each a language → text map. */
    private const array TEXT_MAPS = ['names', 'slugs', 'descriptions', 'seoTitles', 'seoDescriptions'];

    /** The fields "save" accepts in its data, each a string or null. */
    private const array STRINGS = ['listTemplate', 'detailTemplate', 'cover'];

    /** The field "save" takes for the two bands around the list: slot → mode (CategoryBands). */
    private const string BANDS = 'bands';

    /**
     * The field "save" takes for the names that are still as the AI gave them: language → the name the
     * drawer read when it opened ('' for none).
     */
    private const string AI_READ = 'aiRead';

    /** The section the page was opened on, for its title; every method names its own section. */
    #[Locked]
    public string $section = '';

    /**
     * The category whose drawer opens with the page (`?open=`, a key), back from «Trình dựng trang»
     * on one of its bands, with what that screen said (BandEditor::FLASH); '' for none.
     */
    #[Locked]
    public string $open = '';

    #[Locked]
    public string $flash = '';

    /**
     * The drawer's language in view, mirrored for the shared Google preview (<x-bs-admin::seo-fields>
     * reads its fields from the component): the name, the slug and the two Google fields. The
     * drawer itself sends every language to save(); nothing is ever saved from these.
     */
    public string $seoName = '';

    public string $seoSlug = '';

    public string $seoTitle = '';

    public string $seoDescription = '';

    /**
     * Where the Google preview's address starts for the drawer's language (SeoFields::address),
     * set by the drawer as the language changes.
     *
     * @var array{base: string, home: string|null, homeSlug: string}
     */
    public array $address = ['base' => '', 'home' => null, 'homeSlug' => 'home'];

    public function boot(): void
    {
        // The livewire/update endpoint bypasses route middleware: re-check on every request.
        abort_unless(Gate::allows('taxonomies.manage'), 403);
    }

    public function mount(): void
    {
        $this->section = Cast::string(request()->query('section'));
        app(MenuPlace::class)->put($this->section, MenuPlace::TAXONOMY);
        $open = request()->query('open');
        $this->open = $this->isUlid($open) ? $open : '';
        $this->flash = Cast::string(session()->pull(BandEditor::FLASH));
    }

    /**
     * Everything the screen draws for $section (CategoryScreen::load): the rows of the shared tree
     * (TreeRows, each `node` carrying the category), the languages, the limits and the tree version.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function load(mixed $section): array
    {
        Gate::authorize('viewAny', Taxonomy::class);

        return $this->inSection($section, fn (array $found): array => ['ok' => true, ...app(CategoryScreen::class)->load($found, $this->actor())]);
    }

    /**
     * "Lưu": a new category when $key is null — under $parent (a key), or for post categories
     * under the section's root when $parent is null — else the category $key. $data is the whole
     * drawer: names, slugs, descriptions, seoTitles, seoDescriptions (language → text),
     * listTemplate, detailTemplate (a layout name or null for the theme's default; left out, the
     * category keeps its own), cover (a media key, '' for none, null to keep) and bands (slot →
     * {mode, read}: the mode picked for a band around the list, CategoryBands, and the mode the
     * drawer read when it opened; only the bands whose choice moved are sent. A band left out, or
     * already in that mode, keeps what it has — own blocks are only ever changed in «Trình dựng
     * trang» — and one changed elsewhere since the drawer read it refuses the whole save as
     * version_stale) and aiRead (AI_READ): a language whose name nobody touched since the AI gave it
     * never takes the place of a name somebody stored meanwhile. Returns the category's key and the new
     * tree version, with `kept` (a sentence) when such a name was kept.
     *
     * @return array<string, mixed>
     */
    public function save(mixed $section, mixed $key, mixed $parent, mixed $data): array
    {
        $fields = $this->data($data);
        $bands = $this->bands($data);
        $aiRead = is_array($data) ? self::texts($data[self::AI_READ] ?? []) : null;
        if (($key !== null && ! $this->isUlid($key)) || ($parent !== null && ! $this->isUlid($parent)) || $fields === null || $bands === null || $aiRead === null) {
            return $this->invalid();
        }

        return $this->inSection($section, function (array $found) use ($key, $parent, $fields, $data, $bands, $aiRead): array {
            $theirs = [];
            if ($key === null) {
                Gate::authorize('create', Taxonomy::class);
                $under = $parent === null ? $this->root($found) : $this->place($found, $parent, 'parent_invalid');
                $saved = app(CreateTaxonomy::class)->handle($found['vocabulary'], $under, $fields);
            } else {
                $category = $this->category($found, $key);
                $this->ensure('update', $category);
                [$fields, $theirs] = $this->withoutTheirs($fields, $aiRead, $category);
                $saved = app(UpdateTaxonomy::class)->handle($category, $this->keepTemplates($fields, $data, $category));
            }
            $this->saveBands($saved, $bands);

            return ['ok' => true, 'key' => $saved->ulid, 'version' => TaxonomyTree::version($found['vocabulary']),
                ...($theirs === [] ? [] : ['kept' => __('categories.ui_ai_theirs', ['names' => implode(', ', $theirs)])])];
        }, write: true);
    }

    /**
     * Move $key — with its branch — under $parent (a key; null = the outer level, product
     * categories only) at $position among its new siblings. $confirm: the person agreed to the
     * posts changing section (section_changed otherwise). Returns the new tree version and what
     * undoMove() needs to put it back ({key, parent, position, version}; null when the old parent
     * has no key).
     *
     * @return array<string, mixed>
     */
    public function move(mixed $section, mixed $key, mixed $parent, mixed $position, mixed $confirm = false): array
    {
        if (! $this->isUlid($key) || ($parent !== null && ! $this->isUlid($parent)) || ! is_int($position) || $position < 0 || ! is_bool($confirm)) {
            return $this->invalid();
        }

        return $this->inSection($section, function (array $found) use ($key, $parent, $position, $confirm): array {
            $category = $this->category($found, $key);
            $this->ensureMovable($category);
            $under = $parent === null ? null : $this->place($found, $parent, 'parent_invalid');
            if ($under === null && $found['root'] !== null) {
                throw new TaxonomyChangeRejectedException('parent_invalid'); // a post category always sits under its section's root
            }

            // Read under the tree lock inSection took, so it is the place this move takes it from.
            $oldParent = $category->parent_id === null ? null : Taxonomy::query()->whereKey($category->parent_id)->value('ulid');
            $oldPosition = $this->positionOf($category);
            app(MoveTaxonomy::class)->handle($category, $under, $position, $confirm);
            $version = TaxonomyTree::version($found['vocabulary']);
            $undoable = $category->parent_id === null || is_string($oldParent);

            return ['ok' => true, 'version' => $version, 'undo' => $undoable ? [
                'key' => $key, 'parent' => is_string($oldParent) ? $oldParent : null, 'position' => $oldPosition, 'version' => $version,
            ] : null];
        }, write: true);
    }

    /**
     * "Hoàn tác" of a move: $undo is what move() returned. Refused as move_stale once the tree
     * changed since.
     *
     * @return array<string, mixed>
     */
    public function undoMove(mixed $section, mixed $undo): array
    {
        if (! is_array($undo) || ! $this->isUlid($undo['key'] ?? null) || (($undo['parent'] ?? null) !== null && ! $this->isUlid($undo['parent']))
            || ! is_int($undo['position'] ?? null) || $undo['position'] < 0 || ! is_string($undo['version'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $undo['version']) !== 1) {
            return $this->invalid();
        }

        return $this->inSection($section, function (array $found) use ($undo): array {
            /** @var array{key: string, parent: string|null, position: int, version: string} $undo */
            $category = $this->category($found, $undo['key']);
            $this->ensureMovable($category);
            // A move only ever reparents within one vocabulary (vocabulary_mismatch), so the way back does too.
            $parent = $undo['parent'] === null ? null : $this->place($found, $undo['parent'], 'parent_invalid');
            app(UndoTaxonomyMove::class)->handle($category, $parent, $undo['position'], $undo['version']);

            return ['ok' => true, 'version' => TaxonomyTree::version($found['vocabulary'])];
        }, write: true);
    }

    /**
     * "Chuyển tới…": every place $key could go, with the reason for each that is not allowed
     * (CategoryMoveTargets), filtered by $query on the names.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function moveTargets(mixed $section, mixed $key, mixed $query = ''): array
    {
        if (! $this->isUlid($key) || ! is_string($query) || mb_strlen($query) > TaxonomyRules::NAME_MAX) {
            return $this->invalid();
        }
        Gate::authorize('viewAny', Taxonomy::class);

        return $this->inSection($section, fn (array $found): array => [
            'ok' => true, ...app(CategoryMoveTargets::class)->for($found, $this->category($found, $key), $this->actor(), $query),
        ]);
    }

    /**
     * What the delete or merge dialog shows (CategoryDeletePreview). $children: lift | delete;
     * $target: where the items would go (a key) or null; $merge: the merge dialog; $items: reassign
     * | detach — "Bỏ gắn" sends the items nowhere, so it is previewed as no target, as delete() does.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function deletePreview(mixed $section, mixed $key, mixed $children = 'lift', mixed $target = null, mixed $merge = false, mixed $items = 'reassign'): array
    {
        $childrenOnDelete = is_string($children) ? CategoryChildrenOnDelete::tryFrom($children) : null;
        $itemsOnDelete = is_string($items) ? CategoryItemsOnDelete::tryFrom($items) : null;
        if (! $this->isUlid($key) || $childrenOnDelete === null || ($target !== null && ! $this->isUlid($target)) || ! is_bool($merge)
            || $itemsOnDelete === null || ($merge && $itemsOnDelete === CategoryItemsOnDelete::Detach)) {
            return $this->invalid();
        }
        Gate::authorize('viewAny', Taxonomy::class);

        return $this->inSection($section, function (array $found) use ($key, $childrenOnDelete, $target, $merge, $itemsOnDelete): array {
            $category = $this->category($found, $key);
            $into = $target === null || $itemsOnDelete === CategoryItemsOnDelete::Detach ? null : $this->place($found, $target, 'target_invalid');

            return ['ok' => true, ...app(CategoryDeletePreview::class)->for($found, $category, $this->actor(), $childrenOnDelete, $merge, $into)];
        });
    }

    /**
     * Delete $key. $children: lift | delete | null (refused as has_children when it has some);
     * $items: reassign (onto $target) | detach | null (refused as has_items when it has some);
     * $confirm: the person agreed to posts leaving their section; $limits: the preview's limitedMembers
     * the person has read, null (a page opened before it was sent) for none. Returns DeleteTaxonomy's counts.
     *
     * @return array<string, mixed>
     */
    public function delete(mixed $section, mixed $key, mixed $children = null, mixed $items = null, mixed $target = null, mixed $confirm = false, mixed $limits = null): array
    {
        $childrenOnDelete = is_string($children) ? CategoryChildrenOnDelete::tryFrom($children) : null;
        $itemsOnDelete = is_string($items) ? CategoryItemsOnDelete::tryFrom($items) : null;
        if (! $this->isUlid($key) || ($children !== null && $childrenOnDelete === null) || ($items !== null && $itemsOnDelete === null)
            || ($target !== null && ! $this->isUlid($target)) || ! is_bool($confirm) || ($limits !== null && ! is_int($limits))) {
            return $this->invalid();
        }

        return $this->inSection($section, function (array $found) use ($key, $childrenOnDelete, $itemsOnDelete, $target, $confirm, $limits): array {
            $category = $this->category($found, $key);
            $this->ensure('delete', $category);
            $into = $target === null ? null : $this->place($found, $target, 'target_invalid');
            $counts = app(DeleteTaxonomy::class)->handle($category, $itemsOnDelete, $into, $childrenOnDelete, $confirm, $limits ?? 0);

            return ['ok' => true, ...$counts, 'version' => TaxonomyTree::version($found['vocabulary'])];
        }, write: true);
    }

    /**
     * "Gộp vào chuyên mục khác": the items of $key move onto $target, its sub-categories go up a
     * level, and $key is removed (MergeTaxonomy). $confirm and $limits as for delete().
     *
     * @return array<string, mixed>
     */
    public function merge(mixed $section, mixed $key, mixed $target, mixed $confirm = false, mixed $limits = null): array
    {
        if (! $this->isUlid($key) || ! $this->isUlid($target) || ! is_bool($confirm) || ($limits !== null && ! is_int($limits))) {
            return $this->invalid();
        }

        return $this->inSection($section, function (array $found) use ($key, $target, $confirm, $limits): array {
            $category = $this->category($found, $key);
            $this->ensure('delete', $category);
            $into = $this->place($found, $target, 'target_invalid');
            $counts = app(MergeTaxonomy::class)->handle($category, $into, $confirm, $limits ?? 0);

            return ['ok' => true, ...$counts, 'version' => TaxonomyTree::version($found['vocabulary'])];
        }, write: true);
    }

    /**
     * The keys of the section's rows whose name, slug or "Thuộc …" trail holds $query, ignoring
     * case and Vietnamese marks, in drawing order.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function search(mixed $section, mixed $query): array
    {
        if (! is_string($query) || mb_strlen($query) > TaxonomyRules::NAME_MAX) {
            return $this->invalid();
        }
        Gate::authorize('viewAny', Taxonomy::class);

        return $this->inSection($section, fn (array $found): array => ['ok' => true, 'keys' => app(CategoryScreen::class)->search($found, $query)]);
    }

    /**
     * The screen as CategoryScreen::load draws it — the server draws the tree's rows, each carrying
     * its category for the drawer — or the state that stands in for it: `locked` (the product
     * catalogue is not part of the plan) or `noperm` (no such section for this person). Also the
     * website's address (the slug prefix, "Sao chép đường dẫn"), the theme's layouts for the
     * template choices, the viewer's role and limits for the role note, and the list it came from.
     */
    public function render(): View
    {
        Gate::authorize('viewAny', Taxonomy::class);
        $found = $this->visibleSection($this->section);
        $state = $found !== null ? 'data' : ($this->section === CategorySections::CATALOG ? 'locked' : 'noperm');
        $locales = app(SiteLocale::class);
        $main = $locales->default();
        $actor = $this->actor();
        // the viewer's limits on this section's axis (post categories, product categories)
        $limits = app(CategoryScopes::class)->rootIds($actor, $found !== null && CategoryScopes::isAxis($found['vocabulary']) ? $found['vocabulary'] : CategoryScopes::POSTS);
        $host = SeoFields::publicHost();
        $bases = [];
        foreach ($locales->enabled() as $locale) {
            $bases[$locale] = SeoFields::address($host, '/', $locale, false)['base'];
        }

        return view('admin::livewire.categories.index', [
            'state' => $state,
            'screen' => $found === null ? null : app(CategoryScreen::class)->load($found, $actor),
            'products' => $found !== null && $found['root'] === null,
            // the plan does not give the section: nothing added, changed or re-ordered (CategoryLimitGuard)
            'closed' => $found !== null && ($found['root'] === null ? app(SectionWrites::class)->productCategoriesClosed() : app(SectionWrites::class)->closed($found['key'])),
            'label' => $found['label'] ?? '',
            'bases' => $bases,
            'layouts' => TemplateCatalog::names(TemplateCatalog::ROLE_LIST, $found !== null && $found['root'] === null ? TemplateCatalog::KIND_PRODUCT : TemplateCatalog::KIND_POST),
            'detailLayouts' => $this->detailLayouts($found === null || $found['root'] !== null),
            'role' => RoleLabel::topOf($actor),
            'limitNames' => $limits === null ? null : $this->namesOf($limits, $main),
            'pickOnly' => $found === null ? [] : $this->pickOnlyRoles($found['root'] === null),
            'listUrl' => $found !== null && $found['root'] === null ? route('admin.catalog.index') : route('admin.entries.index', $found !== null ? ['section' => $found['key']] : []),
            // "Liên hệ hỗ trợ" on the locked state: the platform's support mailbox
            'supportMail' => $state === 'locked' ? app(PlatformBrand::class)->supportEmail() : '',
            'canManage' => Gate::allows('manage', Taxonomy::class),
            // «Quản lý ngôn ngữ» in the drawer's language panel, for a member who may change the site's languages
            'langManage' => count($locales->enabled()) > 1 && $actor->can('settings.manage') ? route('admin.settings.languages') : null,
            // «Khối trên / dưới danh sách»: the site's default blocks of each band per language, and where «Sửa trong Trình dựng trang» goes
            'bandSite' => $found === null ? [] : app(CategoryBands::class)->site(),
            'bandUrl' => route('admin.taxonomies.band', ['ulid' => '__key__', 'slot' => '__slot__']),
            // support staff signed in for a member: everything reads, nothing changes (inSection refuses it too)
            'support' => app(SupportSession::class)->active(),
            // «Dịch»: for who may change the categories, on a website in several languages
            'ai' => $found !== null && count($locales->enabled()) > 1 && Gate::allows('manage', Taxonomy::class) ? $this->aiFormBar() : null,
        ]);
    }

    /**
     * The one picture picked for the cover (single mode of the shared «Chọn ảnh») goes back to the
     * drawer: its key for save() and a small picture. A file that is not a picture is not taken.
     */
    protected function pickedSingleImage(Media $media): void
    {
        if (! str_starts_with($media->mime, 'image/')) {
            return;
        }
        $this->dispatch('category-cover-picked', key: $media->storage_key, url: app(MediaUrlResolver::class)->url($media->storage_key, 400));
    }

    /**
     * The cover's footer words in «Chọn ảnh», as the editors' cover says them.
     *
     * @return array{insert: string, note: string}
     */
    protected function singlePickWords(): array
    {
        return ['insert' => Cast::string(__('media.picker_insert_one')), 'note' => Cast::string(__('media.picker_note_cover'))];
    }

    /** «Dịch» works on a category's names: the right every change of the categories asks. */
    private function aiFormAuthorize(): void
    {
        Gate::authorize('manage', Taxonomy::class);
    }

    /**
     * The names in the drawer, for a category this person could save now: $item is {section, key (null
     * for a new category), parent (a new one's, null for the section's own place), names, read (the names
     * the drawer read when it opened)}. Refused with the reason save() would give.
     */
    private function aiFormTexts(mixed $item): AiFormTexts|string
    {
        $item = is_array($item) ? $item : [];
        $key = $item['key'] ?? null;
        $parent = $item['parent'] ?? null;
        $names = self::texts($item['names'] ?? null);
        $read = self::texts($item['read'] ?? null);
        if (($key !== null && ! $this->isUlid($key)) || ($parent !== null && ! $this->isUlid($parent)) || $names === null || $read === null) {
            return $this->invalid()['message'];
        }
        if (app(SupportSession::class)->active()) {
            return $this->refused('support_session')['message'];
        }

        $texts = null;
        $answer = $this->inSection($item['section'] ?? null, function (array $found) use ($key, $parent, $names, $read, &$texts): array {
            $category = null;
            if ($key === null) {
                Gate::authorize('create', Taxonomy::class);
                app(CategoryLimitGuard::class)->create($found['vocabulary'], $parent === null ? $this->root($found) : $this->place($found, $parent, 'parent_invalid'));
            } else {
                $category = $this->category($found, $key);
                $this->ensure('update', $category);
                app(CategoryLimitGuard::class)->change($category);
            }
            $texts = new CategoryAiTexts(Cast::string($found['key']), $category, $this->actor()->id, app(SiteLocale::class)->default(), $names, $read);

            return ['ok' => true];
        });

        return $texts ?? Cast::string($answer['message'] ?? '');
    }

    /**
     * Nothing to keep here: the browser holds the drawer, and tells save() which names are still the AI's.
     *
     * @param  array<string, string>  $texts
     */
    private function aiFormFilled(string $code, array $texts): void {}

    /**
     * A language → text map as the browser sent it, or null when it is not one.
     *
     * @return array<string, string>|null
     */
    private static function texts(mixed $map): ?array
    {
        if (! is_array($map)) {
            return null;
        }
        $texts = [];
        foreach ($map as $locale => $text) {
            if (! is_string($locale) || ! is_string($text)) {
                return null;
            }
            $texts[$locale] = $text;
        }

        return $texts;
    }

    /**
     * The drawer's fields without the AI's names ($aiRead) for languages somebody named since the drawer
     * read them, and those languages' names. Such a language keeps its stored name and address, and its
     * other texts where the drawer has none. Read under the tree lock.
     *
     * @param  array<string, string>  $aiRead
     * @return array{TaxonomyData, list<string>}
     */
    private function withoutTheirs(TaxonomyData $fields, array $aiRead, Taxonomy $category): array
    {
        if ($aiRead === []) {
            return [$fields, []];
        }
        $stored = TaxonomyTranslation::query()->where('taxonomy_id', $category->id)->whereIn('locale', array_keys($aiRead))->pluck('name', 'locale');
        $theirs = array_filter($aiRead, static fn (string $read, string $locale): bool => CategoryAiTexts::filledSince(Cast::string($stored->get($locale)), $read), ARRAY_FILTER_USE_BOTH);
        if ($theirs === []) {
            return [$fields, []];
        }

        return [new TaxonomyData(
            names: array_diff_key($fields->names, $theirs),
            slugs: array_diff_key($fields->slugs, $theirs),
            listTemplate: $fields->listTemplate,
            detailTemplate: $fields->detailTemplate,
            descriptions: self::withoutBlanks($fields->descriptions, $theirs),
            seoTitles: self::withoutBlanks($fields->seoTitles, $theirs),
            seoDescriptions: self::withoutBlanks($fields->seoDescriptions, $theirs),
            cover: $fields->cover,
            cardLabels: $fields->cardLabels,
        ), array_map(LangBar::name(...), array_keys($theirs))];
    }

    /**
     * Texts without the empty ones of these languages, so those keep what is stored.
     *
     * @param  array<string, string>  $texts
     * @param  array<string, string>  $locales  by language
     * @return array<string, string>
     */
    private static function withoutBlanks(array $texts, array $locales): array
    {
        return array_filter($texts, static fn (string $text, string $locale): bool => ! isset($locales[$locale]) || trim($text) !== '', ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The detail layouts a category may take: the post layouts of the theme's template list for a
     * post category; for a product category (whose detail layout is read nowhere today) any layout
     * of the active theme except the reserved ones.
     *
     * @return list<string>
     */
    private function detailLayouts(bool $postDetail): array
    {
        if ($postDetail) {
            return TemplateCatalog::names(TemplateCatalog::ROLE_POST, TemplateCatalog::KIND_POST);
        }

        $names = [];
        $finder = Views::getFinder();
        $dirs = $finder instanceof FileViewFinder ? ($finder->getHints()['theme'] ?? []) : [];
        foreach ($dirs as $dir) {
            foreach (glob(rtrim(Cast::string($dir), '/').'/layouts/*.blade.php') ?: [] as $file) {
                $name = basename($file, '.blade.php');
                if ($name !== 'not-found' && TaxonomyRules::template($name)) {
                    $names[] = $name;
                }
            }
        }
        sort($names);

        return array_values(array_unique($names));
    }

    /**
     * The website's roles that add to this section but do not manage its categories, as people
     * read them, highest first: the role note's «Người viết, Cộng tác viên: chỉ chọn chuyên mục
     * khi viết bài» (board 10). Writing a post is `entries.create`, adding a product
     * `catalog.manage`; the owner manages categories. One query, at most 20 roles.
     *
     * @return list<string>
     */
    private function pickOnlyRoles(bool $products): array
    {
        $adds = $products ? 'catalog.manage' : 'entries.create';
        $roles = Role::query()->where('site_id', app(CurrentSite::class)->id())->where('name', '<>', 'owner')
            ->whereHas('permissions', fn ($p) => $p->where('name', $adds))
            ->whereDoesntHave('permissions', fn ($p) => $p->where('name', 'taxonomies.manage'))
            ->select(['id', 'name', 'is_system', 'level'])->orderByDesc('level')->orderBy('name')->limit(20)->get();

        return array_values($roles->map(fn (Role $role): string => RoleLabel::for($role))->all());
    }

    /**
     * The main-language names of the categories a limited member works in, for the role note.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function namesOf(array $ids, string $main): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(array_map(Cast::string(...), TaxonomyTranslation::query()
            ->whereIn('taxonomy_id', $ids)->where('locale', $main)->orderBy('name')->pluck('name')->all()));
    }

    /**
     * Resolve the section the person may see, run $run — for a change ($write), inside one
     * transaction that takes the tree lock first — and turn a refusal into its reason. A change that met another
     * one on the way (a lock conflict) is taken back whole, and the person is told to try again.
     *
     * @param  Closure(array{key: string, label: string, vocabulary: string, root: int|null, prefix: string}): array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function inSection(mixed $section, Closure $run, bool $write = false): array
    {
        $found = is_string($section) ? $this->visibleSection($section) : null;
        if ($found === null) {
            return $this->refused('section_invalid');
        }

        try {
            if (! $write) {
                return $run($found);
            }
            // a support session only looks: search, filters and the editor's fields, never a change
            if (app(SupportSession::class)->active()) {
                return $this->refused('support_session', section: $found['key']);
            }

            return DB::transaction(function () use ($run, $found): array {
                TaxonomyTree::lock(app(CurrentSite::class)->id());

                return $run($found);
            });
        } catch (TaxonomyChangeRejectedException $refusal) {
            return $this->refused($refusal->reason, $refusal->count, $found['key']);
        } catch (Throwable $e) {
            if (! $write || ! ConcurrencyError::is($e)) {
                throw $e;
            }
            app(SectionResolver::class)->flush();   // what it remembers may be the tree that was taken back

            return ['ok' => false, 'reason' => 'conflict', 'message' => Cast::string(__('categories.band_err_generic'))];
        }
    }

    /**
     * The section with this key, when the person may see its content — the ability the admin menu
     * shows it by (`{prefix}.view`) — else null.
     *
     * @return array{key: string, label: string, vocabulary: string, root: int|null, prefix: string}|null
     */
    private function visibleSection(string $key): ?array
    {
        $found = app(CategorySections::class)->find($key);

        return $found !== null && Gate::allows($found['prefix'].'.view') ? $found : null;
    }

    /**
     * A parent or target named by the screen: a category of the section's vocabulary ($reason
     * when there is none), lying in this section or in another post section the person may see
     * (section_invalid otherwise — also for a post category that belongs to no section).
     *
     * @param  array{key: string, label: string, vocabulary: string, root: int|null, prefix: string}  $section
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function place(array $section, string $ulid, string $reason): Taxonomy
    {
        $category = $this->ofVocabulary($section, $ulid) ?? throw new TaxonomyChangeRejectedException($reason);
        if ($section['root'] === null) {
            return $category; // product categories: the whole vocabulary is the one section
        }

        $roots = [];
        foreach (app(CategorySections::class)->postSections() as $post) {
            foreach ($post['roots'] as $root) {
                $roots[$root] ??= $post;
            }
        }
        foreach ([$category->id, ...array_reverse(TaxonomyTree::ancestorsOf($category->id))] as $at) {
            if (isset($roots[$at])) {
                $owner = $roots[$at];
                if ($owner['key'] === $section['key'] || Gate::allows($owner['prefix'].'.view')) {
                    return $category;
                }

                break;
            }
        }

        throw new TaxonomyChangeRejectedException('section_invalid');
    }

    /**
     * The category $ulid of this section — a category the section covers or one under it, or for
     * product categories any of them; another site's key is never found (BelongsToSite, RLS).
     *
     * @param  array{key: string, label: string, vocabulary: string, root: int|null, prefix: string}  $section
     *
     * @throws TaxonomyChangeRejectedException taxonomy_invalid
     */
    private function category(array $section, string $ulid): Taxonomy
    {
        $category = $this->ofVocabulary($section, $ulid);
        $roots = CategoryScreen::rootsOf($section);
        if ($category !== null && $roots !== [] && ! in_array($category->id, $roots, true)
            && array_intersect($roots, TaxonomyTree::ancestorsOf($category->id)) === []) {
            $category = null;
        }

        return $category ?? throw new TaxonomyChangeRejectedException('taxonomy_invalid');
    }

    /**
     * A category of the section's vocabulary, in any section: a parent or a merge target may sit
     * in another section (the move then changes the posts' section, which the person confirms).
     *
     * @param  array{key: string, label: string, vocabulary: string, root: int|null, prefix: string}  $section
     */
    private function ofVocabulary(array $section, string $ulid): ?Taxonomy
    {
        return Taxonomy::query()->where('ulid', $ulid)->where('vocabulary', $section['vocabulary'])->first();
    }

    /**
     * @param  array{key: string, label: string, vocabulary: string, root: int|null, prefix: string}  $section
     */
    private function root(array $section): ?Taxonomy
    {
        return $section['root'] === null ? null : (Taxonomy::query()->whereKey($section['root'])->first() ?? throw new TaxonomyChangeRejectedException('parent_invalid'));
    }

    /**
     * The person may change categories (else 403) and this one in particular — a member limited
     * to some categories is told it is outside them.
     *
     * @throws TaxonomyChangeRejectedException outside_category_limits
     */
    private function ensure(string $ability, Taxonomy $category): void
    {
        Gate::authorize('manage', Taxonomy::class);
        if (Gate::denies($ability, $category)) {
            throw new TaxonomyChangeRejectedException('outside_category_limits');
        }
    }

    /**
     * A section's root always stays at level 1 (section_bound); otherwise as ensure('move').
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function ensureMovable(Taxonomy $category): void
    {
        if (app(SectionResolver::class)->boundAmong([$category->id]) !== []) {
            throw new TaxonomyChangeRejectedException('section_bound');
        }
        $this->ensure('move', $category);
    }

    /** The category's place among its siblings (0 first), as MoveTaxonomy counts positions. */
    private function positionOf(Taxonomy $category): int
    {
        $siblings = Taxonomy::query()
            ->where('vocabulary', $category->vocabulary)
            ->when($category->parent_id === null, fn ($query) => $query->whereNull('parent_id'), fn ($query) => $query->where('parent_id', $category->parent_id))
            ->orderBy('position')->orderBy('id')
            ->pluck('id')->all();
        $at = array_search($category->id, array_values(array_map(static fn (mixed $id): int => Cast::int($id), $siblings)), true);

        return $at === false ? 0 : $at;
    }

    /**
     * The drawer's fields as TaxonomyData, or null when anything is missing its shape or unknown.
     * The Google fields are made one line first, as on posts (SeoFields::singleLine).
     */
    private function data(mixed $data): ?TaxonomyData
    {
        if (! is_array($data) || array_diff(array_keys($data), [...self::TEXT_MAPS, ...self::STRINGS, self::BANDS, self::AI_READ]) !== []) {
            return null;
        }

        $maps = [];
        foreach (self::TEXT_MAPS as $field) {
            $value = self::texts($data[$field] ?? []);
            if ($value === null) {
                return null;
            }
            $maps[$field] = in_array($field, ['seoTitles', 'seoDescriptions'], true) ? array_map(SeoFields::singleLine(...), $value) : $value;
        }
        foreach (self::STRINGS as $field) {
            if (($data[$field] ?? null) !== null && ! is_string($data[$field])) {
                return null;
            }
        }

        return new TaxonomyData(
            names: $maps['names'],
            slugs: $maps['slugs'],
            listTemplate: Cast::stringOrNull($data['listTemplate'] ?? null),
            detailTemplate: Cast::stringOrNull($data['detailTemplate'] ?? null),
            descriptions: $maps['descriptions'],
            seoTitles: $maps['seoTitles'],
            seoDescriptions: $maps['seoDescriptions'],
            cover: is_string($data['cover'] ?? null) ? $data['cover'] : null,
        );
    }

    /**
     * The drawer's bands (slot → {mode, read}), [] when it sends none, or null when they have the
     * wrong shape: only the two list bands, each mode one of CategoryBands::MODES.
     *
     * @return array<string, array{mode: string, read: string}>|null
     */
    private function bands(mixed $data): ?array
    {
        $bands = is_array($data) ? ($data[self::BANDS] ?? []) : [];
        if (! is_array($bands)) {
            return null;
        }
        $out = [];
        foreach ($bands as $slot => $band) {
            $mode = is_array($band) ? ($band['mode'] ?? null) : null;
            $read = is_array($band) ? ($band['read'] ?? null) : null;
            if (! in_array($slot, CategoryBands::SLOTS, true) || ! in_array($mode, CategoryBands::MODES, true) || ! in_array($read, CategoryBands::MODES, true)) {
                return null;
            }
            /** @var string $mode */
            /** @var string $read */
            $out[$slot] = ['mode' => $mode, 'read' => $read];
        }

        return $out;
    }

    /**
     * The bands the drawer moved to another mode, through SetCategoryLayoutBlocks (which asks the
     * category policy again and checks every value), in the save's own transaction: a refusal
     * undoes the whole save. A band already in its mode is left alone, so its own blocks stay; one
     * no longer in the mode the drawer read was changed elsewhere meanwhile (blocks saved in «Trình
     * dựng trang» from another tab, say), so the save is refused rather than drop what the drawer
     * never showed.
     *
     * @param  array<string, array{mode: string, read: string}>  $bands
     *
     * @throws TaxonomyChangeRejectedException
     */
    private function saveBands(Taxonomy $category, array $bands): void
    {
        if ($bands === []) {
            return;
        }
        $values = [];
        $helper = app(CategoryBands::class);
        $category = $category->fresh() ?? $category; // its meta as it is now, under the tree lock
        foreach ($bands as $slot => $band) {
            $now = CategoryBands::modeOf($category, $slot);
            if ($now === $band['mode']) {
                continue;
            }
            if ($now !== $band['read']) {
                throw new TaxonomyChangeRejectedException('version_stale');
            }
            $values[$slot] = $helper->valueFor($band['mode']);
        }
        if ($values !== []) {
            app(SetCategoryLayoutBlocks::class)->handle($category, $values);
        }
    }

    /**
     * A save that leaves a template out keeps the category's current one, as it keeps a language
     * left out of the names or the descriptions; null still means the theme's default.
     *
     * @param  array<mixed>  $data
     */
    private function keepTemplates(TaxonomyData $fields, array $data, Taxonomy $category): TaxonomyData
    {
        return new TaxonomyData(
            names: $fields->names,
            slugs: $fields->slugs,
            listTemplate: array_key_exists('listTemplate', $data) ? $fields->listTemplate : $category->list_template,
            detailTemplate: array_key_exists('detailTemplate', $data) ? $fields->detailTemplate : $category->detail_template,
            descriptions: $fields->descriptions,
            seoTitles: $fields->seoTitles,
            seoDescriptions: $fields->seoDescriptions,
            cover: $fields->cover,
        );
    }

    /**
     * A refusal in the words of $section («loại văn bản» in «Văn bản»), the general ones without it.
     *
     * @return array{ok: false, reason: string, message: string}
     */
    private function refused(string $reason, int $count = 0, ?string $section = null): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => SectionWords::text($section, 'categories.reason_'.$reason, ['depth' => TaxonomyRules::MAX_DEPTH, 'count' => $count])
            .($reason === 'section_locked' ? ' '.SectionWords::text($section, 'categories.why_section_locked') : '')];
    }

    /**
     * @return array{ok: false, reason: string, message: string}
     */
    private function invalid(): array
    {
        return $this->refused('input_invalid');
    }

    private function actor(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @phpstan-assert-if-true string $value */
    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }
}
