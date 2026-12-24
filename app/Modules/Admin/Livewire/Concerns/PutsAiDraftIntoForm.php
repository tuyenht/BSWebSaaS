<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiPostBody;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiWordsShort;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * «Trợ lý viết bài» in the post editor: the button that opens its panel (AiPostWriter, mounted at the first
 * press), the panel's texts put into the form, and «Hoàn tác bản AI» at each field they went into.
 *
 *  - The panel names a draft, the state it was handed over at and the parts chosen, never a text. The texts are
 *    read here again (AiPostDrafts::resting), so what passed through the browser can only name the person's own
 *    draft of this post and language.
 *  - Only the form changes; the person's save stores it. No AI word is spent here.
 *  - A part that replaces a field does so only while the field still holds what the panel was told of
 *    ($writer['saw'], what the form held at the last draw). One changed since stays, and the panel says so.
 *  - The undo of a part puts back what the field held, only while the text put there still stands as it was put.
 *  - A post not saved yet: its first save takes the draft its own panel shows along ($writerDraft), once.
 */
trait PutsAiDraftIntoForm
{
    /**
     * Null while AI writing is off, and on a page. offer: why there is no button (a code of AiPostDrafts::sentence,
     * '' when there is one), asked once per opening of the editor, as the panel asks again; on: the panel is
     * mounted; saw: a mark of each field at the last draw; undo: the parts put in, with what stood there.
     *
     * @var array{offer: string, on: bool, saw: array<string, string>, undo: array<string, array{was: mixed, put: string, of: string}>}|null
     */
    #[Locked]
    public ?array $writer = null;

    /** The draft the panel shows, as the browser says it: only ever used to name the person's own (AiPostDrafts::tie). */
    public mixed $writerDraft = null;

    /** «Viết mới»: the panel is mounted at the first press, and asks everything again as it opens. */
    public function openWriter(): void
    {
        $this->authorizeEditing();
        if ($this->type !== 'post' || $this->writer === null || $this->writer['offer'] !== '') {
            return;
        }
        if ($this->writer['on']) {
            $this->dispatch('ai-writer-open');
        }
        $this->writer['on'] = true;
    }

    /**
     * The parts of a draft into the form, and the answer the panel waits for: which went in, which were kept
     * because they changed meanwhile, or why nothing did.
     */
    #[On('ai-writer-insert')]
    public function insertAiDraft(mixed $no = null, mixed $draft = null, mixed $parts = null): void
    {
        if ($this->type !== 'post' || $this->writer === null || ! $this->writer['on']) {
            return;
        }
        $view = null;
        $why = $this->aiInsertRefusal();
        if ($why === null) {
            $view = app(AiPostDrafts::class)->resting($this->user(), $this->ulid === null ? null : $this->aiStoredPost()->id, $this->locale, $draft);
            $why = $view === null ? AiPostDrafts::sentence('changed') : null;
        }
        $done = [];
        $kept = [];
        $parts = is_array($parts) ? $parts : [];
        foreach (['title', 'excerpt', 'body'] as $part) {
            $mode = is_array($parts[$part] ?? null) ? ($parts[$part]['mode'] ?? null) : null;
            if ($view === null || ($mode !== 'replace' && ($mode !== 'append' || $part !== 'body'))) {
                continue;
            }
            $put = match ($part) {
                'title' => $this->putAiLine('title', PlainText::line($view['titles'][Cast::int(Cast::arr($parts['title'] ?? [])['at'] ?? 0)] ?? '')),
                'excerpt' => $this->putAiLine('excerpt', PlainText::lines($view['excerpt'])),
                'body' => $this->putAiBody(app(EntryProseBody::class)->forStorage(AiPostBody::html($view['rows']))['html'], $mode === 'append'),
            };
            if ($put === true) {
                $done[] = $part;
            } elseif ($put === false) {
                $kept[] = $part;
            } elseif ($put !== null) {
                $why = $put;
            }
        }
        if ($done !== []) {
            $this->writerDraft = $view['ulid'] ?? null;
            $this->dispatch('bs-toast', text: Cast::string(__('entries.write_ai.toast_in', ['parts' => self::aiPartNames($done)])));
        }
        if ($why !== null) {
            $this->dispatch('bs-toast', text: $why, icon: 'error', stay: true, close: Cast::string(__('admin.close')));
        }
        $this->dispatch('ai-writer-inserted', no: $no, done: $done, kept: $kept);
    }

    /** «Hoàn tác bản AI» at one field. */
    public function undoAiInsert(mixed $part): void
    {
        $this->authorizeEditing();
        if (! is_string($part) || $this->writer === null || ! isset($this->writer['undo'][$part])) {
            return;
        }
        $undo = $this->writer['undo'][$part];
        $stands = $this->aiPartStands($part);
        unset($this->writer['undo'][$part]);
        if (! $stands) {
            $this->dispatch('bs-toast', text: Cast::string(__('entries.write_ai.undo_edited')), icon: 'error', stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        $was = $undo['was'];
        if ($part === 'title') {
            $this->title = Cast::string($was);
            $this->updatedTitle();
        } elseif ($part === 'excerpt') {
            $this->excerpt = Cast::string($was);
        } elseif ($this->prose) {
            $this->showAiBody(is_int($was) ? substr($this->bodyHtml, 0, $was) : Cast::string($was));
        } else {
            /** @var list<array<string, mixed>> $blocks what stood there, kept by this trait */
            $blocks = is_int($was) ? array_slice($this->blocks, 0, $was) : array_values(Cast::arr($was));
            $this->blocks = $blocks;
            $this->lookSplit = [];
            $this->openBlock = null;
        }
        $this->resetErrorBag($part === 'body' ? ['bodyHtml', 'blocks'] : $part);
        $this->dispatch('bs-toast', text: Cast::string(__('entries.write_ai.undone', ['parts' => self::aiPartNames([$part])])));
        $this->dispatch('ai-writer-undone', part: $part);
    }

    /**
     * What the view draws, or null for nothing: may: the button; plan: the line about a plan without the writer,
     * with the way to the plans for who may buy; undo: the fields whose AI text still stands. No query after
     * the first draw, but the new post's category while the panel is mounted.
     *
     * @return array{may: bool, plan: array{url: string|null}|null, on: bool, filled: list<string>, category: string|null, undo: list<string>}|null
     */
    private function writerCard(bool $locked): ?array
    {
        if ($this->type !== 'post' || ! AiGateway::enabled(AiTask::WritePost)) {
            return null;
        }
        $this->writer ??= ['offer' => $this->writerRefusal(), 'on' => false, 'saw' => [], 'undo' => []];
        $on = $this->writer['on'];
        $this->writer['saw'] = $on ? $this->aiPartMarks() : [];

        return [
            'may' => $this->writer['offer'] === '' && ! $locked && ! $this->sectionShut,
            'plan' => $this->writer['offer'] === 'plan' && $this->aiPartMarks()['body'] === '' && app(UpgradeInvitation::class)->isOn()
                ? ['url' => AiWordsShort::mayBuy() && Gate::allows('settings.manage') ? route('admin.settings.plan-usage') : null] : null,
            'on' => $on,
            'filled' => array_keys(array_filter($this->writer['saw'], static fn (string $mark): bool => $mark !== '')),
            'category' => $on && $this->ulid === null && $this->categoryId !== null
                ? Cast::string(Taxonomy::query()->where('vocabulary', 'post_cat')->whereKey($this->categoryId)->value('ulid')) : null,
            'undo' => array_values(array_filter(array_keys($this->writer['undo']), $this->aiPartStands(...))),
        ];
    }

    /** The first save of a new post: its panel's draft goes with it (AiPostDrafts::tie). */
    private function tieAiDraft(Entry $entry): void
    {
        if ($this->writerDraft !== null) {
            app(AiPostDrafts::class)->tie($this->user(), $this->writerDraft, $entry, $this->locale);
            $this->writerDraft = null;
        }
    }

    /** Why this post has no button, '' when it has: the website first, then the post, read once. */
    private function writerRefusal(): string
    {
        $drafts = app(AiPostDrafts::class);
        $why = $drafts->siteRefusal();
        if ($why === null && $this->ulid === null && $this->sectionKey === LegalDocumentSection::KEY) {
            $why = 'legal';
        }

        return $why ?? $drafts->postRefusal($this->user(), $this->ulid === null ? null : $this->aiStoredPost()) ?? '';
    }

    /** Why nothing may be put into the form now, in plain words: the right to edit, the post's lock, the plan's section, a legal text. */
    private function aiInsertRefusal(): ?string
    {
        try {
            $this->authorizeEditing();
        } catch (AuthorizationException|ModelNotFoundException) {
            return AiPostDrafts::sentence('right');
        }
        if ($this->categoryId !== null && $this->sectionKeyOf($this->choices(), $this->categoryId) === LegalDocumentSection::KEY) {
            return AiPostDrafts::sentence('legal');
        }

        $code = $this->writerRefusal();

        return $code !== '' ? AiPostDrafts::sentence($code) : $this->seoLocked();
    }

    private function aiStoredPost(): Entry
    {
        return $this->aiEntry ??= $this->resolveOrFail(Cast::string($this->ulid));
    }

    /** True: put in; false: kept, as the field changed since the panel was told of it; null: the draft has no such text. */
    private function putAiLine(string $field, string $text): ?bool
    {
        if ($text === '' || $this->writer === null) {
            return null;
        }
        $now = $field === 'title' ? $this->title : $this->excerpt;
        if ($now === $text) {
            return true;
        }
        if ($this->aiPartMarks()[$field] !== ($this->writer['saw'][$field] ?? '')) {
            return false;
        }
        $this->writer['undo'][$field] = ['was' => $now, 'put' => md5($text), 'of' => ''];
        if ($field === 'title') {
            $this->title = $text;
            $this->updatedTitle();
        } else {
            $this->excerpt = $text;
        }
        $this->resetErrorBag($field);

        return true;
    }

    /**
     * The cleaned body into the kind of body the form holds now: a written one, or a layout, where it is one
     * formatted-text block. True, false and null as in putAiLine(); a sentence: it does not fit. The text put
     * there last, still standing, is not put there twice.
     */
    private function putAiBody(string $html, bool $under): bool|string|null
    {
        $writer = $this->writer;
        if ($writer === null || EntryProseBody::isBlank($html)) {
            return null;
        }
        $marks = $this->aiPartMarks();
        $under = $under && $marks['body'] !== '';
        $last = $writer['undo']['body'] ?? null;
        if ($last !== null && $last['of'] === md5($html) && $this->aiPartStands('body')) {
            return true;
        }
        if (! $under && $marks['body'] !== ($writer['saw']['body'] ?? '')) {
            return false;
        }
        $next = $this->prose && $under ? $this->bodyHtml.$html : $html;
        $block = ['type' => EntryProseBody::TYPE, 'props' => ['html' => $html]];
        $layout = $this->prose ? $this->proseLayout($next) : [...($under ? $this->blocks : []), $block];
        if (count($layout) > ValidPageJson::MAX_BLOCKS) {
            return Cast::string(__('entries.pb.err_full', ['max' => ValidPageJson::MAX_BLOCKS]));
        }
        if (mb_strlen($next) > ValidPageJson::MAX_HTML_CHARS || ! $this->fitsSave($layout)) {
            return Cast::string(__('entries.pb.err_big', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)]));
        }
        if ($this->prose) {
            $was = $under ? strlen($this->bodyHtml) : $this->bodyHtml;
            $this->showAiBody($next);
        } else {
            $was = $under ? count($this->blocks) : $this->blocks;
            if (! $under) {
                $this->blocks = [];
                $this->lookSplit = [];
            }
            $this->placeBlocks([$block], null);
            $this->openBlock = null;
        }
        $writer['undo']['body'] = ['was' => $was, 'put' => $this->aiBodyPrint(), 'of' => md5($html)];
        $this->writer = $writer;
        $this->resetErrorBag(['bodyHtml', 'blocks']);

        return true;
    }

    /** The written body, in the form and in the writing area. */
    private function showAiBody(string $html): void
    {
        $this->bodyHtml = $html;
        $this->dispatch('admin-editor-set-html', target: 'bodyHtml', html: $html);
    }

    /** Whether the AI's text still stands in the field exactly as it was put. */
    private function aiPartStands(string $part): bool
    {
        $put = $this->writer['undo'][$part]['put'] ?? null;

        return $put !== null && $put === match ($part) {
            'title' => md5($this->title),
            'excerpt' => md5($this->excerpt),
            default => $this->aiBodyPrint(),
        };
    }

    private function aiBodyPrint(): string
    {
        return $this->prose ? 'text:'.md5($this->bodyHtml) : 'blocks:'.$this->blocksHash();
    }

    /** @return array{title: string, excerpt: string, body: string} what each field holds, as a mark; '' for an empty one */
    private function aiPartMarks(): array
    {
        $blank = $this->prose ? EntryProseBody::isBlank($this->bodyHtml) : $this->blocks === [];

        return [
            'title' => trim($this->title) === '' ? '' : md5($this->title),
            'excerpt' => trim($this->excerpt) === '' ? '' : md5($this->excerpt),
            'body' => $blank ? '' : $this->aiBodyPrint(),
        ];
    }

    /** @param  list<string>  $parts */
    private static function aiPartNames(array $parts): string
    {
        return implode(', ', array_map(static fn (string $part): string => mb_strtolower(Cast::string(__('entries.write_ai.part_'.$part))), $parts));
    }
}
