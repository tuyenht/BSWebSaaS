<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\BlockKinds;
use App\Modules\Admin\Support\Builder\BuilderClipboard;
use App\Modules\Admin\Support\Builder\FormBlockIds;
use App\Modules\Admin\Support\Builder\LayoutForStorage;
use App\Modules\Admin\Support\Builder\LookRows;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Support\GridCategoryKey;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaLibraryUrls;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\BlockLists;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\ListDisplay;
use App\Modules\Theme\Components\MapLink;
use App\Modules\Theme\Components\SchemaImages;
use App\Modules\Theme\Components\SectionText;
use App\Modules\Theme\Components\SlideButtons;
use App\Modules\Theme\Components\StyleProps;
use App\Modules\Theme\Theming\ReadableColor;
use App\Modules\Theme\Theming\ThemeResolver;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The block list of «Trình dựng», shared by every screen that lays content out in blocks (a page or
 * post body, a reusable block): one block's content form open at a time, the order, the "Trình
 * bày" panel, list props, the image picker of a block field, and what the view needs to draw them
 * (kinds, looks, colour sets, image previews, gone products). Adding and removing a block stay with
 * each screen, which knows what else the body holds.
 *
 * Every public method asks the screen's authorizeEditing() first: the livewire/update endpoint
 * skips the route.
 *
 * @property list<array<string, mixed>> $blocks
 */
trait EditsBlockList
{
    use EditsColumnsBlock;
    use PicksBlockContent;

    /** Block image picker: the target prop path inside $blocks (e.g. "0.props.image_url" or
     *  "0.props.logos.1.image_url"), held while the shared «Chọn ảnh» dialog is open for a block
     *  image field (the host uses WithMediaLibraryPicker; its single pick lands in placeBlockImage).
     *  Set only by openBlockImagePicker, which checks the path's shape and that its block (and row) exist. */
    #[Locked]
    public string $blockImagePickerPath = '';

    /** The block whose content form is open under its row in «Trình dựng» (one at a time). */
    public ?int $openBlock = null;

    /**
     * The layout's version: one more for every request that changed the blocks, whatever changed them
     * (a button, a field, a template). «Hoàn tác» / «Làm lại» put a layout back only from the version the
     * browser saw (restoreLayout): another change in between refuses it. Never set by the browser.
     */
    #[Locked]
    public int $layoutVersion = 0;

    /** One more each time the layout is loaded whole in place: the browser starts its history again. */
    #[Locked]
    public int $layoutEpoch = 0;

    /** The layout's print as the request came in (null: not taken, e.g. the first render). */
    private ?string $layoutPrintIn = null;

    /**
     * The plain paragraphs this request's form still held, by the block's place (settlePlainText).
     *
     * @var array<int, array<array-key, mixed>>
     */
    private array $plainTextIn = [];

    public function hydrateEditsBlockList(): void
    {
        $this->settleOpenForm();
        $this->layoutPrintIn = $this->layoutPrint();
    }

    public function dehydrateEditsBlockList(): void
    {
        if ($this->layoutPrintIn !== null && $this->layoutPrint() !== $this->layoutPrintIn) {
            $this->layoutVersion++;
        }
        $this->layoutPrintIn = null;
    }

    /**
     * What the browser sends for the blocks enters as lists: the block list and every list prop keep
     * the keys 0..n-1 (BlockLists), whatever keys were sent. Runs after every field of the request is
     * set and before the host's own updatedBlocks(). A text sent as plain paragraphs enters formatted.
     */
    public function updatedEditsBlockList(string $name): void
    {
        if ($name === 'blocks' || str_starts_with($name, 'blocks.')) {
            $this->settlePlainText($name);
            /** @var list<array<string, mixed>> $blocks only the keys of lists change, and a text sent as plain paragraphs */
            $blocks = SectionText::settleAll(BlockLists::blocks($this->blocks));
            $this->blocks = $blocks;
        }
        if ($name === 'blocks') {
            $this->closePickSearch();
        }
    }

    /** The blocks, a written body and a page's frame where the screen has one: what one step of the history holds. */
    private function layoutPrint(): string
    {
        $prose = property_exists($this, 'prose') && $this->{'prose'} === true;
        $html = $prose && property_exists($this, 'bodyHtml') ? $this->{'bodyHtml'} : '';

        // a page's «Khung trang» is part of the step: a change of it alone is a new version
        $frame = property_exists($this, 'pageFrame') ? $this->{'pageFrame'} : [];

        return hash('xxh128', serialize([$this->blocks, $prose, $html, $frame]));
    }

    /**
     * Blocks whose "Trình bày" panel shows the top and bottom spacing apart, by index (editor state
     * only, never saved; a block whose two steps differ shows them apart anyway).
     *
     * @var array<int, bool>
     */
    public array $lookSplit = [];

    /** «Sửa nội dung» on a block row: opens its content form, or closes it when open. */
    public function toggleBlock(int $index): void
    {
        $this->authorizeEditing();
        $this->openBlock = $this->openBlock === $index || ! array_key_exists($index, $this->blocks) ? null : $index;
        $this->closePickSearch();
    }

    public function moveUp(int $index): void
    {
        $this->authorizeEditing();
        if ($index <= 0 || ! array_key_exists($index, $this->blocks)) {
            return;
        }

        $blocks = $this->blocks;
        [$blocks[$index - 1], $blocks[$index]] = [$blocks[$index], $blocks[$index - 1]];
        $this->blocks = $blocks;
        $this->lookSplit = [];
        $this->closePickSearch();
        $this->resetErrorBag('blocks');
        $this->followMove($index, $index - 1);
    }

    public function moveDown(int $index): void
    {
        $this->authorizeEditing();
        if (! array_key_exists($index + 1, $this->blocks)) {
            return;
        }

        $blocks = $this->blocks;
        [$blocks[$index], $blocks[$index + 1]] = [$blocks[$index + 1], $blocks[$index]];
        $this->blocks = $blocks;
        $this->lookSplit = [];
        $this->closePickSearch();
        $this->resetErrorBag('blocks');
        $this->followMove($index, $index + 1);
    }

    /** Whether «Sao chép khối» holds a block for this member on this website (readClip, copyBlock): «Dán khối đã sao chép» shows. */
    #[Locked]
    public bool $hasClip = false;

    /** The copied block's name, under «Dán khối đã sao chép». */
    #[Locked]
    public string $clipName = '';

    /**
     * A row of «Bố cục» dragged to $position (wire:sort): the block leaves its place and takes that one,
     * the others close up. A block or a place that is not on the list (a stale drag, a hand-made call)
     * changes nothing; the open form goes with its block.
     */
    public function sortBlocks(mixed $index, mixed $position): void
    {
        $this->authorizeEditing();
        $last = count($this->blocks) - 1;
        if (! is_int($index) || ! is_int($position) || $index < 0 || $index > $last || $position < 0 || $position > $last || $index === $position) {
            return;
        }

        $blocks = $this->blocks;
        $moved = array_splice($blocks, $index, 1);
        array_splice($blocks, $position, 0, $moved);
        $this->blocks = $blocks;
        $this->lookSplit = [];
        $this->closePickSearch();
        $this->resetErrorBag('blocks');
        if ($this->openBlock !== null) {
            $open = $this->openBlock;
            $this->openBlock = match (true) {
                $open === $index => $position,
                $index < $open && $open <= $position => $open - 1,
                $position <= $open && $open < $index => $open + 1,
                default => $open,
            };
        }
    }

    /** Whether something is copied, and its name, read as the builder opens (and after a copy). */
    private function readClip(): void
    {
        $clip = app(BuilderClipboard::class)->block();
        $this->hasClip = $clip !== null;
        $this->clipName = $clip['name'] ?? '';
    }

    /**
     * Another tab of this member copied a block: «Dán khối đã sao chép» shows here too, under the name of
     * what a paste would put in now. Nothing is drawn again when it already says so.
     */
    public function refreshClip(): void
    {
        $this->authorizeEditing();
        $shown = [$this->hasClip, $this->clipName];
        $this->readClip();
        if ($shown === [$this->hasClip, $this->clipName]) {
            $this->skipRender();
        }
    }

    /**
     * «Sao chép khối» (board 27, the chosen block's panel): the block as a save stores it, kept on the
     * server for this member on this website for 24 hours (BuilderClipboard), to paste on another page.
     * A block a save would refuse as it is (a picture of no library of this website in its text), or of a
     * kind «Thêm khối» does not offer here (written text kept as one block), is not copied; the reason is said.
     */
    public function copyBlock(int $index): void
    {
        $this->authorizeEditing();
        if (! array_key_exists($index, $this->blocks)) {
            return;
        }
        $block = $this->blocks[$index];
        try {
            $stored = app(LayoutForStorage::class)->blocks([$block])[0];
        } catch (ValidationException $e) {
            $this->refusePaste(Cast::string(collect($e->errors())->flatten()->first()));

            return;
        }
        // a kind no «Thêm khối» offers (written text kept as one block) could never be pasted: say so now
        if (! in_array($stored['type'], $this->pasteKinds(), true)) {
            $this->refusePaste(Cast::string(__('entries.pb.copy_kind', ['name' => BlockKinds::of($stored['type'])['label']])));

            return;
        }
        // a copy is a block of its own wherever it goes: it takes no block id along (a hidden one stays hidden)
        $stored = ['type' => $stored['type'], 'props' => $stored['props']] + HiddenBlocks::keyOf($stored);
        $json = json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $name = $this->clipNameOf($stored);
        if ($json === false || strlen($json) > ValidPageJson::MAX_BYTES || ! app(BuilderClipboard::class)->putBlock($stored, $name)) {
            $this->refusePaste(Cast::string(__('entries.pb.clip_failed')));

            return;
        }
        $this->hasClip = true;
        $this->clipName = $name;
        $this->dispatch('bs-toast', text: Cast::string(__('entries.pb.copied', ['name' => $name])));
    }

    /**
     * «Dán khối đã sao chép» (board 27, «Thêm Khối»): the block this member copied on this website goes at
     * the end of the layout, chosen. Only a kind «Thêm Khối» offers on this screen goes in (pasteKinds). It
     * is taken as a saved block opens: what it names is looked up in this website and what is gone is said
     * (BuilderClipboard::pastable), then put in the editor's form (layoutForEditor). Then come the save's
     * checks (LayoutForStorage, the screen's ValidPageJson rule) and the screen's own limits (pastePlaced:
     * the most blocks, the most shared blocks, the size of the whole layout). A hidden block stays hidden
     * only where the screen can show it again (pasteKeepsHidden). Returns where it went, or null when
     * nothing was pasted (the reason is said).
     */
    public function pasteBlock(): ?int
    {
        $this->authorizeEditing();
        $clipboard = app(BuilderClipboard::class);
        $clip = $clipboard->block();
        if ($clip === null) {
            $this->hasClip = false;
            $this->clipName = '';
            $this->refusePaste(Cast::string(__('entries.pb.clip_none')));

            return null;
        }
        $taken = $clipboard->pastable($clip['block']);
        if ($taken['block'] === null) {
            $this->refusePaste($taken['why'] ?? Cast::string(__('entries.err_blocks_invalid')));

            return null;
        }
        if (! in_array($taken['block']['type'], $this->pasteKinds(), true)) {
            $this->refusePaste(Cast::string(__('entries.err_block_unsupported', ['type' => BlockKinds::of($taken['block']['type'])['label']])));

            return null;
        }

        if (! $this->pasteKeepsHidden()) {
            unset($taken['block'][HiddenBlocks::KEY]);
        }
        $dropped = $taken['dropped'];
        $block = $this->normalizeBlocks([$taken['block']])[0] ?? null;
        if ($block === null) {
            $this->refusePaste(Cast::string(__('entries.err_blocks_invalid')));

            return null;
        }
        $block = $this->layoutForEditor([$block])[0];
        try {
            $stored = app(LayoutForStorage::class)->blocks([$block]);
        } catch (ValidationException $e) {
            $this->refusePaste(Cast::string(collect($e->errors())->flatten()->first()));

            return null;
        }
        $check = Validator::make(['blocks' => $stored], ['blocks' => [$this->pasteRule()]]);
        if ($check->fails()) {
            $this->refusePaste(Cast::string($check->errors()->first('blocks')));

            return null;
        }

        $anchor = $block['props']['anchor_id'] ?? null;
        $at = $this->pastePlaced($block);
        if ($at === null) {
            return null;
        }
        if (is_string($anchor) && $anchor !== '') {
            $this->renameAnchor($at, $anchor, $this->freeAnchor($anchor, $at));
        }
        $this->resetErrorBag('blocks');
        if ($dropped > 0) {
            // what to choose again is read, not glimpsed: it stays until closed
            $text = Cast::string(__('entries.pb.pasted_dropped', ['name' => $clip['name'], 'n' => $dropped, 'list' => $taken['list']]));
            $this->dispatch('bs-toast', text: $text, stay: true, close: Cast::string(__('admin.close')));
        } else {
            $this->dispatch('bs-toast', text: Cast::string(__('entries.pb.pasted', ['name' => $clip['name']])));
        }

        return $at;
    }

    /**
     * The name a copied block is shown under: its kind, or a shared block's own name.
     *
     * @param  array{type: string, props: array<string, mixed>}  $block
     */
    private function clipNameOf(array $block): string
    {
        $ulid = BlockReference::ulid($block);
        if ($ulid !== null) {
            $name = ContentBlock::query()->where('ulid', $ulid)->value('name');
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        return BlockKinds::of($block['type'])['label'];
    }

    /**
     * Whether this screen's layout with a block more ($layout, in the editor's form) still fits under a
     * save's size ceiling (ValidPageJson::MAX_BYTES), measured as the save measures it: the layout as
     * stored. A layout the save would refuse for another reason is measured as the form holds it.
     *
     * @param  list<array<string, mixed>>  $layout
     */
    private function fitsSave(array $layout): bool
    {
        try {
            $layout = app(LayoutForStorage::class)->blocks($layout, ids: $this->keepsBlockIds());
        } catch (ValidationException) {
            // the save says what is wrong with that block itself; its size is still counted
        }
        $json = json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json !== false && strlen($json) <= ValidPageJson::MAX_BYTES;
    }

    /** Why a block did not go in because the page would be too large, in the words of the block limit. */
    private function refuseTooBig(): void
    {
        $this->refusePaste(Cast::string(__('entries.pb.err_big', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)])));
    }

    /** Why a copy or a paste did not go: shown where the screen shows why a change of the layout was refused. */
    private function refusePaste(string $why): void
    {
        $this->addError('blocks', $why);
        if (property_exists($this, 'blocksNote')) {
            $this->{'blocksNote'} = Cast::int($this->{'blocksNote'}) + 1;
        }
    }

    /** The open content form follows its block when two blocks swap places. */
    private function followMove(int $from, int $to): void
    {
        $this->openBlock = match ($this->openBlock) {
            $from => $to,
            $to => $from,
            default => $this->openBlock,
        };
    }

    /**
     * One choice on a block's "Trình bày" panel. Only a value listed in StyleProps is kept, and only
     * where the block's schema takes the look prop (page_header's own `overlay` is not this one). A
     * colour set paints the band (under a photo it waits until the photo is removed); `spacing` sets
     * the top and bottom step together.
     */
    public function setLook(int $index, string $prop, string $value): void
    {
        $this->authorizeEditing();
        if (! in_array($value, StyleProps::CHOICES[$prop] ?? [], true) || ! $this->takesLook($index, $prop === 'spacing' ? 'spacing_top' : $prop)) {
            return;
        }

        $props = $this->lookProps($index);
        if ($prop === 'scheme') {
            $props['scheme'] = $value;
            $props['bg'] = ($props['bg'] ?? null) === 'image' ? 'image' : 'scheme';
        } elseif ($prop === 'spacing') {
            $props['spacing_top'] = $value;
            $props['spacing_bottom'] = $value;
        } else {
            $props[$prop] = $value;
        }
        $this->setBlockProp("{$index}.props", $props);
    }

    /**
     * One choice of the block's own schema made on the builder's «Trình bày» (LookRows): its layout, a
     * presentation choice, how its list is laid out. Only a value the schema lists is kept, on a prop
     * that belongs there; the choice already shown changes nothing. The list's settings count only once
     * the block has a `layout`, so the first one on an older block writes with it, in the same change,
     * how its list is drawn so far (ListDisplay::begin).
     */
    public function setBlockChoice(int $index, string $prop, string $value): void
    {
        $this->authorizeEditing();
        $type = $this->blocks[$index]['type'] ?? null;
        $registry = app(ComponentRegistry::class);
        if (! is_string($type) || $type === BlockReference::TYPE || ! $registry->has($type)) {
            return;
        }
        $spec = $registry->schemaFor($type)[$prop] ?? null;
        $kept = is_array($spec) ? LookRows::kept($type, $prop, $spec, $value) : null;
        if (! is_array($spec) || $kept === null) {
            return;
        }

        $props = $this->lookProps($index);
        if ((is_int($kept) ? ($props[$prop] ?? null) : LookRows::now($prop, $spec, $props)) === $kept) {
            return;
        }
        if (($spec['group'] ?? null) === 'display') {
            $props = $this->listBegun($type, $props);
        }
        $props[$prop] = $kept;
        $this->setBlockProp("{$index}.props", $props);
    }

    /**
     * One tick of «Hiện trên mỗi thẻ» (LookRows::ticks). What the page draws already changes nothing. A news
     * card's category and excerpt start an older list's settings like any other (setBlockChoice): what a
     * silent block draws of them follows those. Every other tick writes its own key only.
     */
    public function setBlockTick(int $index, string $prop, bool $on): void
    {
        $this->authorizeEditing();
        $type = $this->blocks[$index]['type'] ?? null;
        $registry = app(ComponentRegistry::class);
        if (! is_string($type) || $type === BlockReference::TYPE || ! $registry->has($type)) {
            return;
        }
        $props = $this->lookProps($index);
        $now = array_column(LookRows::ticks($type, $registry->schemaFor($type), $props), 'on', 'prop')[$prop] ?? null;
        if ($now === null || $now === $on) {
            return;
        }

        if (ListDisplay::kind($type, $props) === 'news' && in_array($prop, ['show_category', 'show_excerpt'], true)) {
            $props = $this->listBegun($type, $props);
        }
        $props[$prop] = $on;
        $this->setBlockProp("{$index}.props", $props);
    }

    /**
     * The props of a list block with its settings begun (ListDisplay::begin), as the page draws it now.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    private function listBegun(string $type, array $props): array
    {
        return ListDisplay::applies($props) ? $props : ListDisplay::begin($type, $props, $this->tabsDrawn($type, $props));
    }

    /**
     * Whether the page draws the tabs of this block: they need two sub-categories with posts.
     *
     * @param  array<array-key, mixed>  $props
     */
    private function tabsDrawn(string $type, array $props): bool
    {
        return $type === GridCategoryKey::TYPE && app(EntryGridComponent::class)->drawsTabs($props, $this->locale);
    }

    /** Show the top and bottom spacing apart, or join them again (bottom takes the top step). */
    public function toggleLookSplit(int $index): void
    {
        $this->authorizeEditing();
        if (! array_key_exists($index, $this->blocks)) {
            return;
        }

        if ($this->spacingSplit($index)) {
            unset($this->lookSplit[$index]);
            $props = $this->lookProps($index);
            $top = $props['spacing_top'] ?? null;
            if (is_string($top)) {
                $props['spacing_bottom'] = $top;
            } else {
                unset($props['spacing_bottom']);
            }
            $this->setBlockProp("{$index}.props", $props);
        } else {
            $this->lookSplit[$index] = true;
        }
    }

    /** Take the background photo away: the band goes back to the chosen colour set, if any. */
    public function removeLookImage(int $index): void
    {
        $this->authorizeEditing();
        if (! $this->takesLookPhoto($index)) {
            return;
        }

        $props = $this->lookProps($index);
        unset($props['bg_image'], $props['overlay']);
        $props['bg'] = isset($props['scheme']) ? 'scheme' : 'none';
        $this->setBlockProp("{$index}.props", $props);
    }

    /** Whether the block at $index takes this look prop from the panel (not a same-named prop of its own). */
    private function takesLook(int $index, string $key): bool
    {
        $type = $this->blocks[$index]['type'] ?? null;
        $registry = app(ComponentRegistry::class);

        // a shared block keeps its own look: its place holds only the block's ulid
        return is_string($type) && $type !== BlockReference::TYPE && $registry->has($type)
            && ($registry->schemaFor($type)[$key] ?? null) === (StyleProps::SCHEMA[$key] ?? false);
    }

    /**
     * Whether the panel's background photo applies: a block with a photo and darkening of its own
     * (page_header, hero_slider) keeps those, and the panel offers no second photo.
     */
    private function takesLookPhoto(int $index): bool
    {
        return $this->takesLook($index, 'bg_image') && $this->takesLook($index, 'overlay');
    }

    /** The block at $index is reached by $to instead of $from, its own buttons that lead to it included. */
    private function renameAnchor(int $index, string $from, string $to): void
    {
        $type = $this->blocks[$index]['type'] ?? null;
        if ($from === $to || ! is_string($type)) {
            return;
        }
        $props = $this->lookProps($index);
        $props['anchor_id'] = $to;
        $this->setBlockProp("{$index}.props", $this->leadingTo($type, $props, $from, $to));
    }

    /**
     * The props of a block of $type, its buttons that lead to the anchor $from leading to $to.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    private function leadingTo(string $type, array $props, string $from, string $to): array
    {
        $registry = app(ComponentRegistry::class);
        if (! $registry->has($type)) {
            return $props;
        }

        return ButtonLink::walk($props, $registry->schemaFor($type), static function (array $do) use ($from, $to): array {
            if (($do['k'] ?? null) === 'anchor' && ($do['anchor'] ?? null) === $from) {
                $do['anchor'] = $to;
            }

            return $do;
        }, static fn (string $address): string => trim($address) === '#'.$from ? '#'.$to : $address);
    }

    /** $anchor, or it with the first free number, when another block or the layout already uses it. */
    private function freeAnchor(string $anchor, int $index): string
    {
        $taken = StyleProps::LAYOUT_IDS;
        foreach (array_keys($this->blocks) as $other) {
            $used = $this->lookProps($other)['anchor_id'] ?? null;
            if ($other !== $index && is_string($used)) {
                $taken[] = $used;
            }
        }

        return $this->numberedAnchor($anchor, $taken);
    }

    /**
     * $anchor, or it with the first number that makes it none of $taken.
     *
     * @param  list<string>  $taken
     */
    private function numberedAnchor(string $anchor, array $taken): string
    {
        $candidate = $anchor;
        for ($n = 2; in_array($candidate, $taken, true); $n++) {
            $suffix = '-'.$n;
            $candidate = rtrim(substr($anchor, 0, 64 - strlen($suffix)), '-').$suffix;
        }

        return $candidate;
    }

    private function spacingSplit(int $index): bool
    {
        $props = $this->lookProps($index);

        return ($this->lookSplit[$index] ?? false) || ($props['spacing_top'] ?? null) !== ($props['spacing_bottom'] ?? null);
    }

    /**
     * A block's props (an empty list for a missing block).
     *
     * @return array<array-key, mixed>
     */
    private function lookProps(int $index): array
    {
        $props = $this->blocks[$index]['props'] ?? null;

        return is_array($props) ? $props : [];
    }

    /** Append a blank item (shaped by the list's `of` schema) to a list-typed prop. */
    public function addItem(int $index, string $key): void
    {
        $this->authorizeEditing();
        $list = $this->resolveList($index, $key);
        if ($list === null) {
            return;
        }

        // Clear a stale save-time error so it doesn't linger over valid edits (mirrors addBlock).
        $this->resetErrorBag('blocks');
        $items = $list['items'];
        // A full list takes no more (the form shows «Đã đủ» in place of the button; the save check refuses more too).
        if ($list['max'] !== null && count($items) >= $list['max']) {
            return;
        }
        $blank = $list['blank'];
        if ($key === 'items' && is_array($blank) && ($this->blocks[$index]['type'] ?? null) === 'features') {
            // a tick, which can be changed on the page (board 27)
            $blank['icon'] = 'check';
        }
        $items[] = $blank;
        $this->putItems($index, $key, $items);
    }

    public function removeItem(int $index, string $key, int $itemIndex): void
    {
        $this->authorizeEditing();
        $list = $this->resolveList($index, $key);
        if ($list === null || ! array_key_exists($itemIndex, $list['items'])) {
            return;
        }

        $items = $list['items'];
        array_splice($items, $itemIndex, 1);
        $this->putItems($index, $key, $items);
    }

    public function moveItemUp(int $index, string $key, int $itemIndex): void
    {
        $this->authorizeEditing();
        $this->swapItems($index, $key, $itemIndex, $itemIndex - 1);
    }

    public function moveItemDown(int $index, string $key, int $itemIndex): void
    {
        $this->authorizeEditing();
        $this->swapItems($index, $key, $itemIndex, $itemIndex + 1);
    }

    public function openBlockImagePicker(string $path): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);

        if (! $this->isBlockFieldPath($path)) {
            return;
        }
        $this->openImagePicker('single');
        $this->blockImagePickerPath = $path;
    }

    /**
     * Set a block image prop to the picture picked in the shared dialog — a live media of THIS site
     * (the picker re-resolves the id through the site's scope, never the wire's word); a file that is
     * not a picture is not taken. Content references media by id (ADR-17), not a URL.
     */
    protected function placeBlockImage(Media $media): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);

        $path = $this->blockImagePickerPath;
        $this->blockImagePickerPath = '';
        // the item the picture was chosen for may be gone by now: nothing takes its place
        if (! $this->isBlockFieldPath($path) || ! str_starts_with($media->mime, 'image/')) {
            return;
        }
        $this->setBlockProp($path, $media->id);
        if (preg_match('/\A(0|[1-9]\d*)\.props\.bg_image\z/', $path, $match) === 1 && $this->takesLookPhoto((int) $match[1])) {
            $this->setBlockProp("{$match[1]}.props.bg", 'image');
        }
    }

    public function clearBlockImage(string $path): void
    {
        $this->authorizeEditing();
        if (! $this->isBlockFieldPath($path)) {
            return;
        }
        $this->setBlockProp($path, null);
    }

    /**
     * A field path the block forms send for a picture: "{block}.props.{prop}" of a block on the list,
     * or "{block}.props.{prop}.{row}.{field}" of an existing repeater row in it — never "0.type", a
     * new block or row, a leading zero or a trailing newline. (Which prop is a picture is the form's
     * business: $blocks itself is the form's state.)
     */
    private function isBlockFieldPath(string $path): bool
    {
        if (preg_match('/^(0|[1-9]\d*)\.props\.([a-z][a-z0-9_]*)(?:\.(0|[1-9]\d*)\.[a-z][a-z0-9_]*)?\z/', $path, $m) !== 1) {
            return false;
        }
        $props = $this->blocks[(int) $m[1]]['props'] ?? null;
        if (! is_array($props)) {
            return false;
        }

        return ! isset($m[3]) || (is_array($props[$m[2]] ?? null) && isset($props[$m[2]][(int) $m[3]]));
    }

    /** Set a dotted prop path inside $blocks (e.g. "0.props.logos.1.image_url"), keeping the list type. */
    private function setBlockProp(string $path, mixed $value): void
    {
        $blocks = $this->blocks;
        data_set($blocks, $path, $value);
        /** @var list<array<string, mixed>> $blocks */
        $this->blocks = $blocks;
    }

    /**
     * The formatted-text blocks of a layout in the editor's form: library pictures by address, so no
     * id reaches the browser (as in the written body). An article grid saved with only its category's
     * slug opens with the category's key (read in the language being edited, the screen's `locale`), so
     * its list shows the category chosen and saving writes the key (GridCategoryKey). A slider saved
     * with the band's buttons opens with them on each slide (SlideButtons), so saving writes that shape.
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $blocks
     * @return list<array{type: string, props: array<string, mixed>}>
     */
    private function layoutForEditor(array $blocks): array
    {
        $locale = Cast::string(data_get($this, 'locale')); // every host screen has a public `locale`
        if ($locale !== '') {
            /** @var list<array{type: string, props: array<string, mixed>}> $blocks only props of article grids change */
            $blocks = app(GridCategoryKey::class)->upgrade($blocks, $locale)['blocks'];
        }
        /** @var list<array{type: string, props: array<string, mixed>}> $blocks only a slider's props change */
        $blocks = SlideButtons::moveAll($blocks)['blocks'];
        $texts = [];
        foreach ($blocks as $index => $block) {
            if ($block['type'] === EntryProseBody::TYPE && is_string($block['props']['html'] ?? null)) {
                $texts[$index] = $block['props']['html'];
            }
        }
        // every formatted text at once: one lookup of their pictures, whatever the number of blocks
        $texts = app(EntryProseBody::class)->allForEditor($texts);
        foreach ($blocks as $index => $block) {
            if (isset($texts[$index])) {
                $blocks[$index]['props']['html'] = $texts[$index];
            }
        }

        return $blocks;
    }

    /**
     * The layout as stored: each formatted-text block names its library pictures by id. A picture
     * that is not one of this site's library pictures refuses: saving would drop it (LayoutForStorage).
     *
     * @return list<array{type: string, props: array<string, mixed>, id?: string, src?: string}>
     */
    private function layoutForStorage(): array
    {
        return app(LayoutForStorage::class)->blocks($this->blocks, ids: $this->keepsBlockIds());
    }

    /**
     * Whether this screen's blocks carry block ids (BlockIds: a page body does, for «Mã trang»). A
     * host that keeps them declares its own keepsBlockIds() returning true.
     */
    private function keepsBlockIds(): bool
    {
        return false;
    }

    /**
     * A host whose saved blocks carry no ids: every block on screen has one while the form is open
     * (FormBlockIds), given as the form is drawn, whatever put the block on the list.
     */
    private function nameBlocks(): void
    {
        /** @var list<array<string, mixed>> $blocks only that key is added */
        $blocks = FormBlockIds::give($this->blocks);
        $this->blocks = $blocks;
    }

    /**
     * The kinds «Thêm khối» offers here, in the add list's order (a host that offers more says so).
     *
     * @return list<string>
     */
    private function addableTypes(): array
    {
        return app(ComponentRegistry::class)->listedTypes();
    }

    /**
     * The name, chip, glyph and tint of every kind «Trình dựng» shows: the body's blocks and the
     * kinds the add list offers, in the add list's order.
     *
     * @return array<string, array{label: string, chip: string, icon: string, tint: string}>
     */
    private function blockKinds(): array
    {
        $kinds = [];
        foreach ([...$this->addableTypes(), ...array_column($this->blocks, 'type')] as $type) {
            if (is_string($type)) {
                $kinds[$type] ??= BlockKinds::of($type);
            }
        }

        return $kinds;
    }

    /**
     * What each block's "Trình bày" panel shows: the colour set it paints today, whether a heavy set
     * (brand, dark) repeats on a neighbour (two such bands side by side read as one), the photo band,
     * the first block (it never moves), whether its spacing is shown apart and whether it draws a section
     * heading (its decoration and alignment are then offered).
     *
     * @return array<int, array{scheme: string, clash: bool, image: bool, first: bool, split: bool, heading: bool}>
     */
    private function looks(): array
    {
        $schemes = [];
        $types = [];
        // the ground a visitor sees between two blocks: a block under its own photos shows no colour set
        $grounds = [];
        foreach (array_keys($this->blocks) as $i) {
            $props = $this->lookProps($i);
            $types[$i] = is_string($this->blocks[$i]['type'] ?? null) ? $this->blocks[$i]['type'] : '';
            $schemes[$i] = ($props['bg'] ?? null) === 'image' ? null : StyleProps::schemeOf($props, $types[$i]);
            $grounds[$i] = LookRows::photoBehind($types[$i], $props) ? null : $schemes[$i];
        }

        $looks = [];
        foreach (array_keys($this->blocks) as $i) {
            $scheme = $schemes[$i];
            $ground = $grounds[$i];
            $heavy = $ground === 'brand' || $ground === 'dark';
            $looks[$i] = [
                'scheme' => $scheme ?? StyleProps::schemeOf(['bg' => 'scheme'] + $this->lookProps($i), $types[$i]),
                'clash' => $heavy && (($grounds[$i - 1] ?? null) === $ground || ($grounds[$i + 1] ?? null) === $ground),
                'image' => $scheme === null,
                'first' => $i === 0,
                'split' => $this->spacingSplit($i),
                'heading' => $this->takesLook($i, 'heading_decor') && $this->takesLook($i, 'heading_align'),
            ];
        }

        return $looks;
    }

    /**
     * The site's colours for each set, so a "Bộ màu" card shows the band it paints: `light` is the
     * page itself, the others the roles ThemeResolver derives. `readable`: the heading and the body text
     * on the band and the words on the button all reach 4.5:1; null when a colour cannot be measured.
     * `secondary` is the text and the line of the outlined second button.
     * `light` paints no band: its words stand on the page's own background, and on the surface in cards.
     *
     * @return array<string, array{bg: string, head: string, body: string, button: string, button_text: string, secondary: string, readable: bool|null}>
     */
    private function schemeColours(): array
    {
        $variables = app(ThemeResolver::class)->cssVariables();
        $colours = ['light' => [
            'bg' => $variables['surface'], 'head' => $variables['ink'], 'body' => $variables['body'],
            'button' => $variables['color-primary'], 'button_text' => $variables['color-on-primary'],
            // storefront.css .sf-s--sch-light: the page's strong text colour
            'secondary' => $variables['color-text-strong'],
        ]];
        foreach (['soft', 'brand', 'dark'] as $set) {
            $colours[$set] = [
                'bg' => $variables["sch-{$set}-bg"], 'head' => $variables["sch-{$set}-head"], 'body' => $variables["sch-{$set}-body"],
                'button' => $variables["sch-{$set}-pri-bg"], 'button_text' => $variables["sch-{$set}-pri-fg"],
                'secondary' => $variables["sch-{$set}-sec-fg"],
            ];
        }

        $page = $variables['page'] ?? ReadableColor::mix($variables['surface'], $variables['ink'], ThemeResolver::PAGE_SURFACE_SHARE) ?? '';

        return array_map(static function (array $c) use ($colours, $page): array {
            $ratios = [ReadableColor::ratio($c['button_text'], $c['button'])];
            foreach ($c === $colours['light'] ? [$c['bg'], $page] : [$c['bg']] as $behind) {
                $ratios[] = ReadableColor::ratio($c['head'], $behind);
                $ratios[] = ReadableColor::ratio($c['body'], $behind);
            }

            return $c + ['readable' => in_array(null, $ratios, true) ? null : min($ratios) >= ReadableColor::AA_NORMAL_TEXT];
        }, $colours);
    }

    /**
     * Preview URLs for every block image prop, resolved in ONE query (a thumbnail sits next to each
     * picker). A media_id → its URL; unknown ids are simply absent.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $schemas
     * @return array<int, string>
     */
    private function resolveBlockImageUrls(array $schemas): array
    {
        $ids = [];
        foreach ($this->blocks as $block) {
            $type = $block['type'] ?? null;
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            if (is_string($type) && isset($schemas[$type])) {
                $ids = array_merge($ids, SchemaImages::ids($props, $schemas[$type]));
            }
        }

        return app(MediaLibraryUrls::class)->urlsForIds($ids);
    }

    /**
     * Resolve a list-typed prop: its current items (re-indexed) + a blank item template
     * shaped by the schema `of`. Returns null when #index.$key isn't an authorable list.
     *
     * @return array{items: array<int, mixed>, blank: mixed, max: int|null}|null
     */
    private function resolveList(int $index, string $key): ?array
    {
        if (! array_key_exists($index, $this->blocks)) {
            return null;
        }

        $type = $this->blocks[$index]['type'] ?? null;
        $registry = app(ComponentRegistry::class);
        if (! is_string($type) || ! $registry->has($type)) {
            return null;
        }

        $spec = $registry->schemaFor($type)[$key] ?? null;
        if (! is_array($spec) || ($spec['type'] ?? null) !== 'list') {
            return null;
        }

        $props = $this->blocks[$index]['props'] ?? null;
        $current = is_array($props) ? ($props[$key] ?? null) : null;

        return [
            'items' => is_array($current) ? array_values($current) : [],
            'blank' => $this->blankFromOf($spec['of'] ?? null),
            'max' => is_int($spec['max'] ?? null) ? $spec['max'] : null,
        ];
    }

    /** A blank item value for a list's `of` schema (a scalar default, or a field map). */
    private function blankFromOf(mixed $of): mixed
    {
        if (! is_array($of)) {
            return '';
        }

        return isset($of['type']) && is_string($of['type'])
            ? $this->defaultForSpec($of)
            : $this->defaultsFromSchema($of);
    }

    /**
     * Write items back into a block's list prop (copy-narrow-reassign for static safety).
     *
     * @param  array<int, mixed>  $items
     */
    private function putItems(int $index, string $key, array $items): void
    {
        $blocks = $this->blocks;
        $block = $blocks[$index];
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
        $props[$key] = $items;
        $block['props'] = $props;
        $blocks[$index] = $block;
        $this->blocks = $blocks;
    }

    private function swapItems(int $index, string $key, int $a, int $b): void
    {
        $list = $this->resolveList($index, $key);
        if ($list === null || ! array_key_exists($a, $list['items']) || ! array_key_exists($b, $list['items'])) {
            return;
        }

        $items = $list['items'];
        [$items[$a], $items[$b]] = [$items[$b], $items[$a]];
        $this->putItems($index, $key, $items);
    }

    /**
     * Starter props for a freshly added block, derived from its §E7 schema.
     *
     * @return array<string, mixed>
     */
    private function defaultProps(string $type): array
    {
        $registry = app(ComponentRegistry::class);
        if (! $registry->has($type)) {
            return [];
        }
        $schema = $registry->get($type)->schema();
        $props = $this->defaultsFromSchema($schema);
        if ($type === 'hero_slider') {
            // two slides to write over, each with a button (board 27), in the language of the page
            $locale = Cast::string(data_get($this, 'locale'));
            $in = static fn (string $key): ?string => Lang::hasForLocale($key, $locale) ? $locale : null;
            $blank = (array) $this->blankFromOf($schema['slides']['of'] ?? null);
            $props['slides'] = array_map(static fn (int $n): array => array_replace($blank, [
                'heading' => Cast::string(__('entries.pb.new_slide', ['n' => $n], $in('entries.pb.new_slide'))),
                'cta_label' => Cast::string(__('storefront.pricing_contact', [], $in('storefront.pricing_contact'))),
                'cta_url' => '/lien-he',
            ]), [1, 2]);
        }
        if ($type === 'columns') {
            $props['items'] = $this->newColumnsItems();
        }

        return $props;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<string, mixed>
     */
    private function defaultsFromSchema(array $schema): array
    {
        $props = [];
        foreach ($schema as $prop => $spec) {
            // a tick with no starter value is not saved: the block draws its own default
            if (is_array($spec) && ($spec['type'] ?? null) === 'bool' && ! is_bool($spec['default'] ?? null)) {
                continue;
            }
            $props[(string) $prop] = $this->defaultForSpec($spec);
        }

        return $props;
    }

    /** A prop's starter value from its spec (array with a `type`); safe default otherwise. */
    private function defaultForSpec(mixed $spec): mixed
    {
        $type = is_array($spec) ? ($spec['type'] ?? 'text') : 'text';
        $default = is_array($spec) ? ($spec['default'] ?? null) : null;

        return match ($type) {
            'list' => [],
            'int' => $default ?? 0,
            'image', 'video' => $default,   // a media_id, or null for an unset picker
            default => $default ?? '',
        };
    }

    /**
     * Every registered type's §E7 schema with the look props, for the editor view to render
     * inputs/repeaters (the look props, group `style`, render on the "Trình bày" panel instead). A prop
     * another one has taken the place of (`replaced`) is left out: no form draws it.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function schemas(): array
    {
        $registry = app(ComponentRegistry::class);
        $schemas = [];
        foreach ($registry->types() as $type) {
            $schemas[$type] = array_filter($registry->schemaFor($type), static fn (array $spec): bool => ($spec['replaced'] ?? false) !== true);
        }

        return $schemas;
    }

    /**
     * A saved number outside its schema's range (a list block's `limit` is 1-50) is pulled into it
     * when the block loads, so saving it again never fails on a value the visitor-facing page already
     * treated as the nearest one. A value that is not a number at all reads as the schema default.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    private function clampNumbers(string $type, array $props): array
    {
        $registry = app(ComponentRegistry::class);
        if (! $registry->has($type)) {
            return $props;
        }

        foreach ($registry->get($type)->schema() as $prop => $spec) {
            if (($spec['type'] ?? null) !== 'int' || ! array_key_exists($prop, $props)
                || (! isset($spec['min']) && ! isset($spec['max'])) || $props[$prop] === null || $props[$prop] === '') {
                continue;
            }
            $value = $props[$prop];
            $props[$prop] = is_numeric($value)
                ? min($spec['max'] ?? PHP_INT_MAX, max($spec['min'] ?? PHP_INT_MIN, (int) $value))
                : ($spec['default'] ?? $spec['min'] ?? 0);
        }

        return $props;
    }

    /**
     * The one way blocks kept anywhere (a saved body, a version, a copy on the device, a copied block, a
     * template, a step of «Hoàn tác») enter the editor's form: a text kept as plain paragraphs comes in as
     * the same text formatted (SectionText), so the form never holds paragraphs it does not show. Each
     * block has its type and props (numbers pulled into range), and
     * its lists renumbered (BlockLists: a body stored with other keys opens as 0..n-1), and
     * `disabled` while it is hidden from visitors, and
     * its block id and source id when well-formed (BlockIds; a malformed one is dropped here and a host
     * that keeps ids gives a new one when the layout opens).
     *
     * @return list<array{type: string, props: array<string, mixed>, id?: string, src?: string}>
     */
    private function normalizeBlocks(mixed $blocks): array
    {
        if (! is_array($blocks)) {
            return [];
        }

        $registry = app(ComponentRegistry::class);
        $normalized = [];
        foreach ($blocks as $block) {
            if (is_array($block) && isset($block['type']) && is_string($block['type'])) {
                $clamped = $this->clampNumbers($block['type'], is_array($block['props'] ?? null) ? $block['props'] : []);
                /** @var array<string, mixed> $props block props are keyed by prop name (a stored body is JSON objects) */
                $props = $registry->has($block['type']) ? BlockLists::props($clamped, $registry->schemaFor($block['type'])) : $clamped;
                $normalized[] = BlockIds::keysOf($block) + ['type' => $block['type'], 'props' => $props];
            }
        }

        /** @var list<array{type: string, props: array<string, mixed>, id?: string, src?: string}> $settled a block keeps its keys */
        $settled = SectionText::settleAll($normalized);

        return $settled;
    }

    /**
     * A form opened while a text was still a list of plain paragraphs, and sent back now: its writing area
     * shows the formatted text, so the text goes there before anything is typed into it.
     */
    private function settleOpenForm(): void
    {
        $this->plainTextIn = [];
        /** @var mixed $block the client's copy of the form is signed, not checked for its shape */
        foreach ($this->blocks as $index => $block) {
            $props = is_array($block) && SectionText::has($block['type'] ?? null) ? ($block['props'] ?? null) : null;
            if (is_array($props) && ! is_string($props['html'] ?? null) && is_array($props['paragraphs'] ?? null)) {
                $this->plainTextIn[$index] = $props['paragraphs'];
            }
        }
        if ($this->plainTextIn !== []) {
            /** @var list<array<string, mixed>> $blocks only a text kept as plain paragraphs changes */
            $blocks = SectionText::settleAll($this->blocks);
            $this->blocks = $blocks;
        }
    }

    /** A paragraph such an open form still sends ($name, one field at a time) changes the text it belongs to. */
    private function settlePlainText(string $name): void
    {
        if (preg_match('/\Ablocks\.(\d+)\.props\.paragraphs(?:\.|\z)/', $name, $match) !== 1) {
            return;
        }
        $index = (int) $match[1];
        $props = $this->blocks[$index]['props'] ?? null;
        if (! isset($this->plainTextIn[$index]) || ! is_array($props) || ! is_array($props['paragraphs'] ?? null)) {
            return;
        }
        $this->plainTextIn[$index] = $props['paragraphs'] = array_replace($this->plainTextIn[$index], $props['paragraphs']);
        unset($props['html']);
        $this->setBlockProp("{$index}.props", $props);
    }

    /**
     * A typed link anchor becomes a valid one ("Liên hệ" → "lien-he"); blank clears it. One that another
     * block or the page layout already uses gets a number ("lien-he-2"), so a link never lands on the
     * wrong place. Text with no Latin letter or digit (お問い合わせ, emoji) stays as typed, with a message
     * saying how to fix it, instead of vanishing. A map pasted as Google's whole code becomes its
     * address (settleMap). Other keys are left alone.
     */
    private function settleAnchor(mixed $value, ?string $key): void
    {
        if ($key !== null && preg_match('/\A(0|[1-9]\d*)\.props\.map_embed\z/', $key, $match) === 1) {
            $this->settleMap((int) $match[1], $value);

            return;
        }
        if ($key === null || preg_match('/\A(0|[1-9]\d*)\.props\.anchor_id\z/', $key, $match) !== 1) {
            return;
        }

        $index = (int) $match[1];
        if (! array_key_exists($index, $this->blocks)) {
            return; // no such block: nothing is written at that place
        }
        if (BlockReference::is($this->blocks[$index])) {
            return; // a shared block's place holds only the block's ulid (its own blocks keep their anchors)
        }
        $field = "blocks.{$index}.props.anchor_id";
        $typed = is_string($value) ? trim($value) : '';
        $anchor = rtrim(Str::limit(Str::slug($typed), 64, ''), '-');
        if ($typed !== '' && $anchor === '') {
            $this->addError($field, __('entries.look_anchor_invalid'));

            return;
        }

        $this->resetErrorBag($field);
        $props = $this->lookProps($index);
        if ($anchor === '') {
            unset($props['anchor_id']);
        } else {
            $props['anchor_id'] = $this->freeAnchor($anchor, $index);
        }
        $this->setBlockProp("{$index}.props", $props);
    }

    /** What the map field took: the address the page can show; one it cannot stays as typed, and the field says so. */
    private function settleMap(int $index, mixed $typed): void
    {
        $address = is_string($typed) ? MapLink::embed($typed) : null;
        if ($address !== null && $address !== $typed && array_key_exists($index, $this->blocks) && ! BlockReference::is($this->blocks[$index])) {
            $this->setBlockProp("{$index}.props.map_embed", $address);
        }
    }

    abstract private function authorizeEditing(): void;

    /** The rule this screen's save checks its layout with (ValidPageJson, or one of its variants). */
    abstract private function pasteRule(): ValidPageJson;

    /**
     * The kinds «Thêm Khối» offers on this screen: the only ones a paste puts in.
     *
     * @return list<string>
     */
    abstract private function pasteKinds(): array;

    /** Whether a hidden block is pasted hidden: only on a screen that marks it and can show it again. */
    private function pasteKeepsHidden(): bool
    {
        return false;
    }

    /**
     * A pasted block goes at the end of the layout, its form open (the page editor has its own place for it); refused when the layout holds the most
     * blocks or would be larger than a save takes.
     *
     * @param  array{type: string, props: array<string, mixed>}  $block
     */
    private function pastePlaced(array $block): ?int
    {
        if (count($this->blocks) >= ValidPageJson::MAX_BLOCKS) {
            $this->addError('blocks', Cast::string(__('entries.pb.err_full', ['max' => ValidPageJson::MAX_BLOCKS])));

            return null;
        }
        if (! $this->fitsSave([...$this->blocks, $block])) {
            $this->refuseTooBig();

            return null;
        }
        $this->blocks[] = $block;
        $this->openBlock = array_key_last($this->blocks);

        return $this->openBlock;
    }
}
