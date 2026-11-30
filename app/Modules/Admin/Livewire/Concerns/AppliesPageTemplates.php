<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Builder\PageTemplateLibrary;
use App\Modules\Admin\Support\Builder\TemplateMedia;
use App\Modules\Admin\Support\Builder\TemplateRefused;
use App\Modules\Admin\Support\EntryProseBody;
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

        $had = $this->prose ? (EntryProseBody::isBlank($this->bodyHtml) ? 0 : 1) : count($this->blocks);
        if ($had + count($template['blocks']) > ValidPageJson::MAX_BLOCKS) {
            return $this->templateRefused(Cast::string(__('entries.tpl.err_full', ['n' => count($template['blocks']), 'max' => ValidPageJson::MAX_BLOCKS])));
        }

        try {
            $ids = app(TemplateMedia::class)->place(TemplateMedia::slotsIn($template['blocks']), $this->user()->id, Gate::allows('media.upload'));
        } catch (TemplateRefused $refused) {
            return $this->templateRefused($refused->getMessage());
        }
        /** @var list<array{type: string, props: array<string, mixed>}> $blocks */
        $blocks = TemplateMedia::resolve($template['blocks'], $ids);

        $this->resetErrorBag('blocks');
        if ($this->prose) {
            $this->leaveProse();
        }
        $at = count($this->blocks);
        $this->blocks = [...$this->blocks, ...$this->layoutForEditor($blocks)];

        $this->dispatch('bs-toast', text: $this->templateToast($template['label'], count($blocks), $at > 0, $library->sampleCount($blocks), $template['note']));

        return ['at' => $at];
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
