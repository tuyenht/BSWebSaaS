<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\Builder\TemplateRefused;
use App\Modules\Admin\Support\Locales;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Gate;

/**
 * «Mẫu trang dựng sẵn» of «Trình dựng» (board 27): a template's blocks go at the END of this
 * language's layout — they never replace what is there (a written body becomes the layout's first
 * block, as when one block is added). Its pictures are this website's library pictures (TemplateMedia:
 * copied once, used again after). The template is written in Vietnamese: in another language it is
 * still inserted, and the message says the text is to be translated; a template's legal note
 * («Lưu ý») is said too. Nothing is saved: the page is saved as any other edit.
 */
trait AppliesPageTemplates
{
    /**
     * Inserts a template: `at` is the position of its first block; when nothing was inserted, `error`
     * says why in plain words (also the `blocks` error), for the dialog to show it.
     *
     * @return array{at: int}|array{error: string}
     */
    public function applyPageTemplate(mixed $key): array
    {
        $this->authorizeEditing();
        $library = app(PageTemplateLibrary::class);
        $template = is_string($key) ? $library->template($key) : null;
        if ($template === null || $template['blocks'] === []) {
            return $this->templateRefused(Cast::string(__('entries.tpl.err_gone')));
        }

        // a template goes at the end, so the form open before stays the one open
        $open = $this->openBlock;
        $at = $this->placeLibraryBlocks($template['blocks'], null, 'entries.tpl.err_full');
        if (is_array($at)) {
            return $at;
        }
        $this->openBlock = $open;
        $blocks = array_slice($this->blocks, $at, count($template['blocks']));

        $this->dispatch('bs-toast', text: $this->templateToast($template['label'], count($blocks), $at > 0, $library->sampleCount($blocks), $template['note']));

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

        $placed = $this->placeLibraryBlocks($preset['blocks'], $at, 'entries.pb.preset_full');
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
     * the end). Returns where the first went, or the refusal (`$full` names the words for a page that
     * would hold more than the most blocks).
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $from
     * @return int|array{error: string}
     */
    private function placeLibraryBlocks(array $from, mixed $at, string $full): int|array
    {
        if ($this->blockCount() + count($from) > ValidPageJson::MAX_BLOCKS) {
            return $this->templateRefused(Cast::string(__($full, ['n' => count($from), 'max' => ValidPageJson::MAX_BLOCKS])));
        }

        try {
            $ids = app(TemplateMedia::class)->place(TemplateMedia::slotsIn($from), $this->user()->id, Gate::allows('media.upload'));
        } catch (TemplateRefused $refused) {
            return $this->templateRefused($refused->getMessage());
        }
        /** @var list<array{type: string, props: array<string, mixed>}> $blocks */
        $blocks = TemplateMedia::resolve($from, $ids);

        $this->resetErrorBag('blocks');
        if ($this->prose) {
            $this->leaveProse();
        }

        return $this->placeBlocks($this->layoutForEditor($blocks), $at);
    }

    /** @return array{error: string} */
    private function templateRefused(string $why): array
    {
        $this->addError('blocks', $why);

        return ['error' => $why];
    }

    /** What the builder says once a template is in: what went where, then what to do before publishing. */
    private function templateToast(string $name, int $count, bool $hadBlocks, int $samples, ?string $note): string
    {
        $parts = [Cast::string($hadBlocks ? __('entries.tpl.inserted', ['n' => $count, 'name' => $name]) : __('entries.tpl.applied', ['name' => $name]))];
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
