<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\Builder\TemplateRefused;
use App\Modules\Admin\Support\Entries\PageFrameNames;
use App\Modules\Admin\Support\Entries\SharedBlockPicker;
use App\Modules\Admin\Support\Locales;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\StyleProps;
use Illuminate\Support\Facades\Gate;

/**
 * «Mẫu trang dựng sẵn» of «Trình dựng» (board 27): on an empty page a template is applied at once. A
 * page that has blocks is asked first («Áp mẫu … cho trang …?»): «Thêm vào cuối trang» puts the
 * template's blocks at the END of this language's layout (a written body becomes the layout's first
 * block, as when one block is added); «Thay toàn bộ N khối» puts them in place of every block. The
 * answer names the layout's version the question was asked on: a layout changed since (a field sent
 * with the answer, say) gets the question again with its blocks counted anew, so what goes is always
 * what was asked about. Either way the layout changes in one request, so «Hoàn tác» takes it back as
 * one step. Its pictures are this website's library pictures (TemplateMedia: copied once, used again
 * after); the question copies nothing. A template that brings a «Khung trang» gives it to an empty or a
 * replaced page (EditsPageFrame::frameFromTemplate), and the question says so when it would change. A layout «Hoàn tác» would not take back (more bytes than a page
 * may hold, say) is never replaced: the question says why and the page stays. The template is written in
 * Vietnamese: in another language it is still inserted, and the message says the text is to be translated;
 * a template's legal note («Lưu ý») is said too. Nothing is saved: the page is saved as any other edit.
 *
 * @property string $title
 */
trait AppliesPageTemplates
{
    /**
     * Applies a template. $mode is how it goes on a page that has blocks: 'append' (at the end) or
     * 'replace' (in place of them all), answering the question asked on the layout's version $asked;
     * without one, or on a layout changed since $asked, such a page gets the question back (`ask`: how
     * many blocks the page has, how many the template has, the template's and the page's names, and the
     * layout's version `v` to answer on; `why` when «Hoàn tác» could not bring the page back, so it is not
     * replaced, and `both` when the template cannot be added at its end either) and nothing changes,
     * nothing is copied. An empty page takes the template whatever $mode says. Applied, `at` is the
     * position of its first block; when nothing was applied, `error` says why in plain words (also the
     * `blocks` error), for the dialog to show it.
     *
     * @return array{at: int}|array{error: string}|array{ask: array{n: int, m: int, name: string, page: string, v: int, frame?: string, why?: string, both?: bool}}
     */
    public function applyPageTemplate(mixed $key, mixed $mode = null, mixed $asked = null): array
    {
        $this->authorizeEditing();
        $library = app(PageTemplateLibrary::class);
        $template = is_string($key) ? $library->template($key) : null;
        if ($template === null || $template['blocks'] === []) {
            return $this->templateRefused(Cast::string(__('entries.tpl.err_gone')));
        }

        $had = $this->blockCount();
        // «Hoàn tác» would refuse this layout: it is not taken away. One past the size a save takes holds no more either
        $stays = $had > 0 && ! $this->canComeBack();
        $tooBig = $stays && ! $this->fitsSave($this->keptLayout());
        $why = Cast::string($tooBig ? __('entries.tpl.err_undo_big', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)]) : __('entries.tpl.err_undo_parts'));
        if ($had > 0 && (($mode !== 'append' && $mode !== 'replace') || ! $this->askedOnThisLayout($asked))) {
            $page = trim($this->title);
            $frame = $stays ? null : $this->frameFromTemplate($template['frame']);

            return ['ask' => [
                'n' => $had,
                'm' => count($template['blocks']),
                'name' => $template['label'],
                'page' => $page !== '' ? $page : Cast::string(__('entries.untitled')),
                'v' => $this->layoutVersionOut(),
            ] + ($frame === null ? [] : ['frame' => Cast::string(__('entries.tpl.ask_frame', [
                'from' => PageFrameNames::summary($this->frameShown()),
                'to' => PageFrameNames::summary($this->frameOnPage($frame)),
            ]))]) + ($stays ? $this->whyStays($template['blocks'], $why, $tooBig) : [])];
        }

        $replace = $had > 0 && $mode === 'replace';
        if ($tooBig || ($replace && $stays)) {
            return $this->templateRefused($why);
        }
        // a replacement is measured on the template alone: its refusals say so, never «delete some blocks»
        $at = $replace
            ? $this->placeLibraryBlocks($template['blocks'], null, 'entries.tpl.err_full_replace', 'entries.tpl.err_big_replace', true)
            : $this->placeLibraryBlocks($template['blocks'], null, 'entries.tpl.err_full', 'entries.tpl.err_big');
        if (is_array($at)) {
            return $at;
        }
        // board 27 (applyTemplate): however it went in, no block is chosen after it
        $this->openBlock = null;
        // in the same request as the blocks, so one step of «Hoàn tác» takes both back; added at the end, the frame stays
        $frame = $replace || $had === 0 ? $this->frameFromTemplate($template['frame']) : null;
        if ($frame !== null) {
            $this->resetErrorBag('pageFrame');
            $this->pageFrame = $frame;
        }
        $blocks = array_slice($this->blocks, $at, count($template['blocks']));

        $lead = match (true) {
            $replace => __($frame === null ? 'entries.tpl.replaced' : 'entries.tpl.replaced_frame', ['n' => $had, 'name' => $template['label']]),
            $had > 0 => __('entries.tpl.inserted', ['n' => count($blocks), 'name' => $template['label']]),
            $frame !== null => __('entries.tpl.applied_frame', ['name' => $template['label'], 'frame' => PageFrameNames::summary($this->frameOnPage($frame))]),
            default => __('entries.tpl.applied', ['name' => $template['label']]),
        };
        $lead = Cast::string($lead);
        if ($replace) {
            $lead .= ' · '.Cast::string(__('entries.tpl.take_back'));
        } elseif ($had > 0 && $this->pageFrame !== []) {
            $lead .= ' · '.Cast::string(__('entries.tpl.frame_kept'));
        }
        $this->dispatch('bs-toast', text: $this->templateToast($lead, $library->sampleCount($blocks), $template['note']));

        return ['at' => $at];
    }

    /**
     * «Khối dựng sẵn» of «Chọn khối để chèn» (board 27): a ready-made block (or a few) of the library,
     * at $at — the place chosen on the page, else the end — the first of them chosen. Its pictures and
     * `:brand` as a template's; the message says what still holds sample text and, in another language,
     * that the text is Vietnamese.
     *
     * @return array{at: int}|array{error: string}
     */
    public function insertBlockPreset(mixed $key, mixed $at = null): array
    {
        $this->authorizeEditing();
        $library = app(PageTemplateLibrary::class);
        $preset = is_string($key) ? $library->preset($key) : null;
        if ($preset === null || $preset['blocks'] === []) {
            return $this->templateRefused(Cast::string(__('entries.pb.preset_gone')));
        }

        $placed = $this->placeLibraryBlocks($preset['blocks'], $at, 'entries.pb.preset_full', 'entries.pb.err_big');
        if (is_array($placed)) {
            return $placed;
        }
        $blocks = array_slice($this->blocks, $placed, count($preset['blocks']));

        $parts = [Cast::string(__('entries.pb.preset_in', ['name' => $preset['label']]))];
        $samples = $library->sampleCount($blocks);
        if ($samples > 0) {
            $parts[] = Cast::string(__('entries.tpl.samples', ['n' => $samples]));
        }
        if ($this->locale !== PageTemplateLibrary::LOCALE) {
            $parts[] = Cast::string(__('entries.tpl.translate', ['lang' => Locales::label($this->locale)]));
        }
        $this->dispatch('bs-toast', text: implode(' · ', $parts));

        return ['at' => $placed];
    }

    /**
     * The library's blocks, pictures made this website's, into this language's layout at $at (null:
     * the end), or in place of all of it ($replace). Returns where the first went, or the refusal. The
     * layout they make must hold no more than the most blocks ($full names the words), the most shared
     * blocks and the most bytes a save takes ($big): what is there stays as it was when it would not,
     * and no picture is copied. Every limit is checked before any picture is: the bytes with each
     * picture as the widest id there can be (PHP_INT_MAX), so the layout the copies make, whose ids are
     * no wider, is never larger than the one measured and cannot be refused once they are made. The
     * blocks take the editor's form as a saved, an added or a pasted block does (normalizeBlocks,
     * layoutForEditor), and an anchor the page already has gets a number, as when a block is pasted.
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $from
     * @return int|array{error: string}
     */
    private function placeLibraryBlocks(array $from, mixed $at, string $full, string $big, bool $replace = false): int|array
    {
        $fitted = $this->fitLibraryBlocks($from, $replace ? [] : $this->keptLayout(), $full, $big);
        if (is_string($fitted)) {
            return $this->templateRefused($fitted);
        }
        ['blocks' => $from, 'slots' => $slots] = $fitted;

        try {
            $ids = app(TemplateMedia::class)->place($slots, $this->user()->id, Gate::allows('media.upload'));
        } catch (TemplateRefused $refused) {
            return $this->templateRefused($refused->getMessage());
        }
        /** @var list<array<string, mixed>> $blocks */
        $blocks = TemplateMedia::resolve($from, $ids);

        $this->resetErrorBag('blocks');
        if ($this->prose) {
            $this->leaveProse();
        }
        if ($replace) {
            $this->showUpgradeAgain();
            $this->blocks = [];
            $this->lookSplit = [];
            $this->closePickSearch();
        }

        return $this->placeBlocks($blocks, $at);
    }

    /**
     * This language's layout as a template finds it: its blocks, or a written body as the one block it becomes.
     *
     * @return list<array<string, mixed>>
     */
    private function keptLayout(): array
    {
        return $this->prose ? $this->proseLayout() : $this->blocks;
    }

    /**
     * The part of the question about a page that is not replaced ($why): whether these blocks can still go
     * at its end, and when not, the reason of that too.
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $from
     * @return array{why: string, both: bool}
     */
    private function whyStays(array $from, string $why, bool $tooBig): array
    {
        $fitted = $tooBig ? $why : $this->fitLibraryBlocks($from, $this->keptLayout(), 'entries.tpl.err_full', 'entries.tpl.err_big');

        return ['why' => is_string($fitted) && ! $tooBig ? $why.' '.$fitted : $why, 'both' => is_string($fitted)];
    }

    /**
     * The library's blocks in the editor's form with their picture slots, or why the page cannot hold
     * them beside $kept (placeLibraryBlocks says how each limit is measured). Changes and copies nothing.
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $from
     * @param  list<array<string, mixed>>  $kept
     * @return array{blocks: list<array{type: string, props: array<array-key, mixed>}>, slots: list<string>}|string
     */
    private function fitLibraryBlocks(array $from, array $kept, string $full, string $big): array|string
    {
        if (count($kept) + count($from) > ValidPageJson::MAX_BLOCKS) {
            return Cast::string(__($full, ['n' => count($from), 'max' => ValidPageJson::MAX_BLOCKS]));
        }
        $refs = SharedBlockPicker::referenceCount($from);
        if ($refs > 0 && SharedBlockPicker::referenceCount($kept) + $refs > BlockReference::LIST_MAX) {
            return Cast::string(__('entries.err_block_refs_too_many', ['max' => BlockReference::LIST_MAX]));
        }

        // the pictures are still named by slot here: they get their ids last, once everything else is settled
        $from = $this->freeAnchors($this->layoutForEditor($this->normalizeBlocks($from)), $kept);
        $slots = TemplateMedia::slotsIn($from);
        /** @var list<array<string, mixed>> $widest */
        $widest = TemplateMedia::resolve($from, array_fill_keys($slots, PHP_INT_MAX));
        // each with a block id, as placeBlocks gives it one
        $widest = array_map(static fn (array $block): array => ['id' => BlockIds::fresh()] + $block, $widest);
        if (! $this->fitsSave([...$kept, ...$widest])) {
            return Cast::string(__($big, ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)]));
        }

        return ['blocks' => $from, 'slots' => $slots];
    }

    /**
     * The library's blocks with every anchor free on the page: one that a block kept there ($kept) or the
     * page layout already uses gets a number, and the buttons of these blocks that lead to it follow.
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $new
     * @param  list<array<string, mixed>>  $kept
     * @return list<array{type: string, props: array<array-key, mixed>}>
     */
    private function freeAnchors(array $new, array $kept): array
    {
        $onPage = [...StyleProps::LAYOUT_IDS, ...$this->anchorsOf($kept)];
        foreach (array_intersect(array_unique($this->anchorsOf($new)), $onPage) as $anchor) {
            $free = $this->numberedAnchor($anchor, [...$onPage, ...$this->anchorsOf($new)]);
            foreach ($new as $i => $block) {
                $props = $this->leadingTo($block['type'], $block['props'], $anchor, $free);
                if (($props['anchor_id'] ?? null) === $anchor) {
                    $props['anchor_id'] = $free;
                }
                $new[$i]['props'] = $props;
            }
        }

        return $new;
    }

    /**
     * The anchors these blocks are reached by.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<string>
     */
    private function anchorsOf(array $blocks): array
    {
        $anchors = [];
        foreach ($blocks as $block) {
            $anchor = is_array($block['props'] ?? null) ? ($block['props']['anchor_id'] ?? null) : null;
            if (is_string($anchor) && $anchor !== '') {
                $anchors[] = $anchor;
            }
        }

        return $anchors;
    }

    /**
     * Whether an answer to the question was asked on the layout as it is: the version the question
     * gave ($asked) is this layout's, and nothing sent with the answer changed the blocks.
     */
    private function askedOnThisLayout(mixed $asked): bool
    {
        return is_int($asked) && $asked === $this->layoutVersion && $this->layoutPrint() === $this->layoutPrintIn;
    }

    /** The layout's version once this request is through (one more when it changed the blocks). */
    private function layoutVersionOut(): int
    {
        return $this->layoutPrintIn !== null && $this->layoutPrint() !== $this->layoutPrintIn ? $this->layoutVersion + 1 : $this->layoutVersion;
    }

    /** @return array{error: string} */
    private function templateRefused(string $why): array
    {
        $this->refuseBlocks($why);

        return ['error' => $why];
    }

    /** What the builder says once a template is in: what went where ($lead), then what to do before publishing. */
    private function templateToast(string $lead, int $samples, ?string $note): string
    {
        $parts = [$lead];
        if ($samples > 0) {
            $parts[] = Cast::string(__('entries.tpl.samples', ['n' => $samples]));
        }
        if ($this->locale !== PageTemplateLibrary::LOCALE) {
            $parts[] = Cast::string(__('entries.tpl.translate', ['lang' => Locales::label($this->locale)]));
        }
        if ($note !== null) {
            $parts[] = Cast::string(__('entries.tpl.note', ['note' => $note]));
        }

        return implode(' · ', $parts);
    }
}
