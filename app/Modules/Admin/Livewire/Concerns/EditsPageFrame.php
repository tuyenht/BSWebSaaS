<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\BlockKinds;
use App\Modules\Admin\Support\Entries\PageFrameNames;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\Settings\SiteChromeAccess;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Rendering\PageContents;
use App\Modules\Theme\Rendering\PageFrame;
use App\Modules\Theme\Rendering\TemplateCatalog;
use Livewire\Attributes\Locked;

/**
 * «Khung trang» of a page in the editor (PageFrame): what stands around its content, picked in the
 * builder's card (board 27) or in «Thuộc tính trang» (board 07), one value for both. Pages only, and one
 * value for every language: changed in the website's default language only, stored in the page's meta by
 * the save and only when the form changed it. The browser never sets the frame itself: each action below
 * judges what it is sent and a refused value changes nothing. A step of «Hoàn tác» holds it with the
 * layout (layoutPrint, restoreLayout).
 *
 * @phpstan-import-type Frame from PageFrame
 */
trait EditsPageFrame
{
    /**
     * Every part of the frame, always in PageFrame's order; [] on a post, and on a form opened before the
     * field existed: a save then leaves the stored frame as it is.
     *
     * @var array<string, string|bool>
     */
    #[Locked]
    public array $pageFrame = [];

    /** @var array<string, string|bool> The frame the form opened with (the pending change's when it holds one). */
    #[Locked]
    public array $pageFrameLoaded = [];

    /** The ready-made choice the frame is now, for the browser's select to follow («Hoàn tác» changes it too). */
    #[Locked]
    public string $pageFramePick = '';

    public function dehydrateEditsPageFrame(): void
    {
        $this->pageFramePick = $this->pageFrame !== [] ? PageFrame::presetOf($this->frameShown()) : '';
    }

    /** One of the ready-made choices. */
    public function pickPageFrame(mixed $name): void
    {
        $this->authorizeEditing();
        abort_unless($this->type === 'page', 404);
        if ($this->frameLocked()) {
            return;
        }
        $frame = is_string($name) && in_array($name, $this->frameChoices(), true) ? PageFrame::preset($name, PageFrame::read($this->pageFrame)) : null;
        if ($frame === null) {
            $this->addError('pageFrame', Cast::string(__('entries.fr.invalid')));

            return;
        }
        $this->resetErrorBag('pageFrame');
        $this->pageFrame = $frame;
    }

    /** One part of the frame («Tự chỉnh từng phần»). */
    public function setPageFrame(mixed $part, mixed $value): void
    {
        $this->authorizeEditing();
        abort_unless($this->type === 'page', 404);
        if ($this->frameLocked()) {
            return;
        }
        if (! is_string($part) || ! in_array((string) (is_bool($value) ? (int) $value : (is_scalar($value) ? $value : '')), $this->frameValues($part), true)) {
            $this->addError('pageFrame', Cast::string(__('entries.fr.invalid')));

            return;
        }
        $this->resetErrorBag('pageFrame');
        $this->pageFrame = PageFrame::read([$part => $part === 'toc' ? (bool) $value : $value] + $this->pageFrame);
    }

    /**
     * «Ẩn … khỏi mục lục» / «Hiện … trong mục lục» of one block, named by its place and its id: another
     * block there by now (the same press sent twice) is left as it is. This language's text, as the
     * block's other fields.
     */
    public function toggleContentsEntry(mixed $index, mixed $id): void
    {
        $this->authorizeEditing();
        abort_unless($this->type === 'page', 404);
        $block = is_int($index) ? ($this->blocks[$index] ?? null) : null;
        if (! is_int($index) || ! is_array($block) || ($block['id'] ?? null) !== $id) {
            return;
        }
        $props = Cast::arr($block['props'] ?? null);
        if (($props['nav_hide'] ?? null) === 'yes') {
            unset($props['nav_hide']);
        } else {
            $props['nav_hide'] = 'yes';
        }
        /** @var list<array<string, mixed>> $blocks only that block's props change */
        $blocks = array_replace($this->blocks, [$index => array_replace($block, ['props' => $props])]);
        $this->blocks = $blocks;
    }

    private function loadPageFrame(mixed $meta): void
    {
        $this->pageFrame = $this->pageFrameLoaded = PageFrame::ofMeta($meta, $this->kindHome);
    }

    /** Whether this save changes the page's frame: one read, and changed in the language that may. */
    private function frameChanged(): bool
    {
        return $this->type === 'page' && $this->pageFrameLoaded !== [] && $this->pageFrame !== $this->pageFrameLoaded && ! $this->sharedLocked();
    }

    /**
     * $meta as this save stores it: the form's frame when it changed it, else as it was.
     *
     * @param  array<array-key, mixed>  $meta
     * @return array<array-key, mixed>
     */
    private function frameInto(array $meta): array
    {
        if (! $this->frameChanged()) {
            return $meta;
        }
        $frame = PageFrame::read($this->pageFrame);

        return PageFrame::intoMeta($meta, $this->kindHome ? PageFrame::forHome($frame) : $frame);
    }

    /** After a save that went through: the frame on the form is the one the next save compares against. */
    private function frameSaved(): void
    {
        if ($this->type === 'page' && ! $this->sharedLocked()) {
            $this->pageFrameLoaded = $this->pageFrame;
        }
    }

    /** A frame the browser kept (a step of the history, a form kept on the device), put back where it may be changed. */
    private function restoreFrame(mixed $kept): void
    {
        $kept = is_string($kept) && strlen($kept) <= 1024 ? json_decode($kept, true) : $kept;
        if ($this->type !== 'page' || $this->pageFrame === [] || ! is_array($kept) || $kept === [] || $this->sharedLocked()) {
            return;
        }
        $frame = PageFrame::read($kept);
        $this->pageFrame = $this->kindHome ? PageFrame::forHome($frame) : $frame;
    }

    /**
     * The frame the page would take from a ready-made page that brings $frame (put in place of the page's
     * blocks, or onto an empty page); null when the page keeps its own: the template has none, the page has
     * no frame to change here (a post, a form that did not read it, another language than the default:
     * nothing is said then), or it would be the one it has. As a pick: the side column's source stays, the
     * Home page keeps a footer, and a legal text keeps the parts it does not offer.
     *
     * @param  Frame|null  $frame
     * @return Frame|null
     */
    private function frameFromTemplate(?array $frame): ?array
    {
        if ($frame === null || $this->type !== 'page' || $this->pageFrame === [] || $this->sharedLocked()) {
            return null;
        }
        $now = PageFrame::read($this->pageFrame);
        $next = PageFrame::read(['side_from' => $now['side_from']] + $frame);
        if ($this->frameLegal()) {
            $next = PageFrame::read(['toc' => $now['toc'], 'side' => $now['side']] + $next);
        }
        if ($this->kindHome) {
            // read again: forHome puts the footer first, and the order of the parts is part of the comparison
            $next = PageFrame::read(PageFrame::forHome($next));
        }

        return $next === $now ? null : $next;
    }

    /** In another language, and on a form that did not read the frame, nothing changes; why is said. */
    private function frameLocked(): bool
    {
        if ($this->sharedLocked()) {
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.shared_guard', ['lang' => Locales::label(app(SiteLocale::class)->default())])), stay: true, close: Cast::string(__('admin.close')));

            return true;
        }

        return $this->pageFrame === [];
    }

    /** A legal text has a table of contents of its own, and room for no side column beside it. */
    private function frameLegal(): bool
    {
        return PageKind::layoutOf(PageKind::tryFrom($this->pageKind)) === TemplateCatalog::PAGE_TOC;
    }

    /**
     * The frame as the page is drawn with it.
     *
     * @return Frame
     */
    private function frameShown(): array
    {
        $frame = PageFrame::read($this->pageFrame);

        return $this->frameLegal() ? PageFrameNames::onLegal($frame) : $frame;
    }

    /**
     * The ready-made choices this page may take: the Home page keeps its footer (the company's details).
     *
     * @return list<string>
     */
    private function frameChoices(): array
    {
        return array_values(array_filter(PageFrameNames::choices($this->frameLegal()), fn (string $name): bool => ! $this->kindHome || (PageFrame::PRESETS[$name]['foot'] ?? null) !== 'none'));
    }

    /**
     * The values one part may take on this page, as the browser sends them ([] for a part it has not).
     *
     * @return list<string>
     */
    private function frameValues(string $part): array
    {
        if ($this->frameLegal() && ! PageFrameNames::partOnLegal($part)) {
            return [];
        }

        return match ($part) {
            'head' => PageFrame::HEADS,
            'foot' => $this->kindHome ? array_values(array_diff(PageFrame::FOOTS, ['none'])) : PageFrame::FOOTS,
            'toc' => ['0', '1'],
            // the board's order: the usual side first
            'side' => ['none', 'right', 'left'],
            'side_from' => PageFrame::SIDE_SOURCES,
            default => [],
        };
    }

    /**
     * What the select of «Thuộc tính trang» shows; null on a post and on a form that did not read the frame.
     *
     * @return array{value: string, options: array<string, string>, text: string}|null
     */
    private function framePicker(): ?array
    {
        if ($this->type !== 'page' || $this->pageFrame === []) {
            return null;
        }
        $value = PageFrame::presetOf($this->frameShown());
        $options = [];
        foreach ([...$this->frameChoices(), ...($value === PageFrame::CUSTOM ? [$value] : [])] as $name) {
            $options[$name] = PageFrameNames::preset($name);
        }

        return ['value' => $value, 'options' => $options, 'text' => PageFrameNames::text($value)];
    }

    /**
     * The builder's card «Khung trang»; null where framePicker() is, and while the builder is shut.
     *
     * @return array{value: string, custom: bool, choices: list<array{value: string, label: string, caption: string, off: bool}>, parts: list<array{part: string, label: string, value: string, options: array<string, string>}>, warnings: list<string>, contents: list<array{index: int, id: string, name: string, own: string, hidden: bool}>, chrome: string|null}|null
     */
    private function frameCard(): ?array
    {
        if (! $this->builderOpen || $this->type !== 'page' || $this->pageFrame === []) {
            return null;
        }
        $frame = $this->frameShown();
        $value = PageFrame::presetOf($frame);
        $may = $this->frameChoices();
        $parts = [];
        foreach ($frame as $part => $now) {
            $values = $part === 'side_from' && $frame['side'] === 'none' ? [] : $this->frameValues($part);
            if ($values !== []) {
                $parts[] = ['part' => $part, 'label' => PageFrameNames::part($part), 'value' => (string) (is_bool($now) ? (int) $now : $now),
                    'options' => array_combine($values, array_map(static fn (string $one): string => PageFrameNames::value($part, $one), $values))];
            }
        }
        $blocks = $this->prose ? $this->proseLayout() : $this->blocks;
        $entries = $frame['toc'] ? PageContents::entries($blocks) : [];

        return [
            'value' => $value,
            'custom' => $value === PageFrame::CUSTOM,
            'choices' => array_map(static fn (string $name): array => ['value' => $name, 'label' => PageFrameNames::preset($name),
                'caption' => in_array($name, $may, true) ? PageFrameNames::caption($name) : Cast::string(__('entries.fr.home_keeps')), 'off' => ! in_array($name, $may, true)], PageFrameNames::choices($this->frameLegal())),
            'parts' => $parts,
            'warnings' => $this->frameWarnings($frame, $blocks, $entries),
            'contents' => $this->prose ? [] : $this->frameContents($entries),
            'chrome' => app(SiteChromeAccess::class)->allowed() ? route('admin.settings.chrome') : null,
        ];
    }

    /**
     * @param  array<array-key, array{heading: string, own: string, label: string, hide: bool}>  $entries
     * @return list<array{index: int, id: string, name: string, own: string, hidden: bool}>
     */
    private function frameContents(array $entries): array
    {
        $rows = [];
        foreach ($entries as $index => $entry) {
            $block = $this->blocks[$index] ?? null;
            if (is_array($block) && is_int($index)) {
                $rows[] = ['index' => $index, 'id' => Cast::string($block['id'] ?? null), 'name' => $entry['heading'] !== '' ? $entry['heading'] : BlockKinds::of(Cast::string($block['type'] ?? null))['label'],
                    'own' => $entry['own'], 'hidden' => $entry['hide']];
            }
        }

        return $rows;
    }

    /**
     * What a visitor would not get from this frame with the page's blocks as they are. What a shared block
     * holds is not read here, so a page is never warned about one.
     *
     * @param  Frame  $frame
     * @param  array<array-key, mixed>  $blocks
     * @param  array<array-key, array{heading: string, own: string, label: string, hide: bool}>  $entries
     * @return list<string>
     */
    private function frameWarnings(array $frame, array $blocks, array $entries): array
    {
        $shown = array_values(array_filter($blocks, static fn (mixed $block): bool => is_array($block) && ! HiddenBlocks::is($block)));
        $first = $shown[0] ?? null;
        $warnings = [];
        if ($frame['head'] === 'over' && ! PageFrame::liesUnder(is_array($first) ? $first : null) && ! BlockReference::is($first ?? [])) {
            $warnings[] = Cast::string(__($first === null ? 'entries.fr.w_over_empty' : 'entries.fr.w_over'));
        }
        if ($frame['head'] === 'none' && $frame['foot'] === 'none' && ! array_any($shown, self::leadsOn(...))) {
            $warnings[] = Cast::string(__('entries.fr.w_dead_end'));
        }
        $named = count(array_filter($entries, static fn (array $entry): bool => ! $entry['hide'] && $entry['label'] !== ''));
        if ($frame['toc'] && $named < PageFrame::TOC_MIN && ! array_any($shown, BlockReference::is(...))) {
            $warnings[] = Cast::string(__('entries.fr.w_toc', ['min' => PageFrame::TOC_MIN, 'n' => $named]));
        }

        return $warnings;
    }

    /** Whether a block gives the visitor somewhere to go: a call, a form, a list of links, a button of its own or of a slide. */
    private static function leadsOn(mixed $block): bool
    {
        if (! is_array($block)) {
            return false;
        }
        if (in_array($block['type'] ?? null, ['cta', 'contact', 'quick_links'], true) || BlockReference::is($block)) {
            return true;
        }
        $found = false;
        $props = Cast::arr($block['props'] ?? null);
        array_walk_recursive($props, static function (mixed $value, int|string $key) use (&$found): void {
            $found = $found || (in_array($key, ['cta_url', 'cta2_url', 'button_url', 'button2_url'], true) && is_string($value) && trim($value) !== '');
        });

        return $found;
    }
}
