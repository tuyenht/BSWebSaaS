<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\Builder\TemplateRefused;
use App\Modules\Admin\Support\Entries\SharedBlockPicker;
use App\Modules\Admin\Support\Locales;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\BlockReference;
use Illuminate\Support\Facades\Gate;

/**
 * «Mẫu trang dựng sẵn» of «Trình dựng» (board 27): on an empty page a template is applied at once. A
 * page that has blocks is asked first («Áp mẫu … cho trang …?»): «Thêm vào cuối trang» puts the
 * template's blocks at the END of this language's layout (a written body becomes the layout's first
 * block, as when one block is added); «Thay toàn bộ N khối» puts them in place of every block. Either
 * way the layout changes in one request, so «Hoàn tác» takes it back as one step. Its pictures are this
 * website's library pictures (TemplateMedia: copied once, used again after); the question copies
 * nothing. The template is written in Vietnamese: in another language it is still inserted, and the
 * message says the text is to be translated; a template's legal note («Lưu ý») is said too. Nothing is
 * saved: the page is saved as any other edit.
 *
 * @property string $title
 */
trait AppliesPageTemplates
{
    /**
     * Applies a template. $mode is how it goes on a page that has blocks: 'append' (at the end) or
     * 'replace' (in place of them all); without one, such a page gets the question back (`ask`: how many
     * blocks the page has, how many the template has, the template's and the page's names) and nothing
     * changes, nothing is copied. An empty page takes the template whatever $mode says. Applied, `at` is
     * the position of its first block; when nothing was applied, `error` says why in plain words (also
     * the `blocks` error), for the dialog to show it.
     *
     * @return array{at: int}|array{error: string}|array{ask: array{n: int, m: int, name: string, page: string}}
     */
    public function applyPageTemplate(mixed $key, mixed $mode = null): array
    {
        $this->authorizeEditing();
        $library = app(PageTemplateLibrary::class);
        $template = is_string($key) ? $library->template($key) : null;
        if ($template === null || $template['blocks'] === []) {
            return $this->templateRefused(Cast::string(__('entries.tpl.err_gone')));
        }

        $had = $this->blockCount();
        if ($had > 0 && $mode !== 'append' && $mode !== 'replace') {
            $page = trim($this->title);

            return ['ask' => [
                'n' => $had,
                'm' => count($template['blocks']),
                'name' => $template['label'],
                'page' => $page !== '' ? $page : Cast::string(__('entries.untitled')),
            ]];
        }

        // added at the end, the form open before stays the one open; in place of every block, the
        // template's first is the one chosen
        $replace = $had > 0 && $mode === 'replace';
        $open = $this->openBlock;
        $at = $this->placeLibraryBlocks($template['blocks'], null, 'entries.tpl.err_full', 'entries.tpl.err_big', $replace);
        if (is_array($at)) {
            return $at;
        }
        if (! $replace) {
            $this->openBlock = $open;
        }
        $blocks = array_slice($this->blocks, $at, count($template['blocks']));

        $lead = match (true) {
            $replace => __('entries.tpl.replaced', ['n' => $had, 'name' => $template['label']]),
            $had > 0 => __('entries.tpl.inserted', ['n' => count($blocks), 'name' => $template['label']]),
            default => __('entries.tpl.applied', ['name' => $template['label']]),
        };
        $this->dispatch('bs-toast', text: $this->templateToast(Cast::string($lead), $library->sampleCount($blocks), $template['note']));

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
     * blocks and the most bytes a save takes ($big): what is there stays as it was when it would not.
     * The blocks and the shared blocks are counted before any picture is copied; the bytes once the
     * pictures are the library's (a picture copied then stays in the library, for the next time).
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $from
     * @return int|array{error: string}
     */
    private function placeLibraryBlocks(array $from, mixed $at, string $full, string $big, bool $replace = false): int|array
    {
        $kept = $replace ? [] : $this->bodyBlocks();
        if (count($kept) + count($from) > ValidPageJson::MAX_BLOCKS) {
            return $this->templateRefused(Cast::string(__($full, ['n' => count($from), 'max' => ValidPageJson::MAX_BLOCKS])));
        }
        $refs = SharedBlockPicker::referenceCount($from);
        if ($refs > 0 && SharedBlockPicker::referenceCount($kept) + $refs > BlockReference::LIST_MAX) {
            return $this->templateRefused(Cast::string(__('entries.err_block_refs_too_many', ['max' => BlockReference::LIST_MAX])));
        }

        try {
            $ids = app(TemplateMedia::class)->place(TemplateMedia::slotsIn($from), $this->user()->id, Gate::allows('media.upload'));
        } catch (TemplateRefused $refused) {
            return $this->templateRefused($refused->getMessage());
        }
        /** @var list<array{type: string, props: array<string, mixed>}> $resolved */
        $resolved = TemplateMedia::resolve($from, $ids);
        $blocks = $this->layoutForEditor($resolved);
        if (! $this->fitsSave([...$kept, ...$blocks])) {
            return $this->templateRefused(Cast::string(__($big, ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)])));
        }

        $this->resetErrorBag('blocks');
        if ($replace) {
            $this->openLayout([]);
            $this->lookSplit = [];
        } elseif ($this->prose) {
            $this->leaveProse();
        }

        return $this->placeBlocks($blocks, $at);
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
