<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiDraftCheck;
use App\Modules\Admin\Support\Ai\AiDraftForm;
use App\Modules\Admin\Support\Ai\AiPostBody;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiTextOffer;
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
 *  - One rule says whether this post takes a text of the writer (writerRefusal, writerFiling): the button is off
 *    with its sentence, the panel starts nothing, and the insert puts nothing in. So no word is spent on a text
 *    this form would refuse.
 *  - A part that replaces a field does so only while the field holds what it held when the person decided (the
 *    marks the panel sends back), or nothing. One typed in since stays, and the panel says so.
 *  - The answer tells what went in from what the page holds already: nothing is called put in when nothing changed.
 *  - The undo of a part puts back what the field held, only while the text put there still stands as it was put.
 *    A second AI text over one that still stands keeps the first one's way back: the undo leads to the person's own.
 *    What it keeps stays while the field is edited, a whole body too: the text may be the AI's again a moment
 *    later, and a way back to the person's own text is worth what it adds to each request.
 *  - A post not saved yet: its first save takes the draft its own panel shows along ($writerDraft), once.
 *
 * @phpstan-type Writer array{offer: string, at: string, lure: bool, texts?: bool, filed: array{of: string|null, ulid: string|null, why: string}, on: bool, undo: array<string, array{was: mixed, put: string, of: string, under: bool, prior?: array<string, mixed>|null}>}
 */
trait PutsAiDraftIntoForm
{
    /**
     * Null while AI writing is off, and on a page while AI edits no texts. offer: why the post takes no text of the writer (a code of
     * AiPostDrafts::sentence, '' when it does), asked at the opening of the editor and again when at, the facts it
     * turns on in this form, is another; lure: the plan has no writer and the website shows the invitation to
     * upgrade; texts: whether the person has a run of UpgradesTextWithAi with texts to read here, asked only while
     * offer holds a code; filed: the category the form files the post under anew, and why that one takes no text; on: the
     * panel is mounted; undo: the parts put in, with what stood there.
     *
     * @var Writer|null
     */
    #[Locked]
    public ?array $writer = null;

    /** The ulid of the draft the panel shows, as the browser says it: only ever used to name the person's own (AiPostDrafts::tie). */
    public mixed $writerDraft = null;

    /** «Viết mới»: the panel is mounted at the first press. Whether the post takes a text is asked as it is now, not as it was drawn. */
    public function openWriter(): void
    {
        $this->authorizeEditing();
        if ($this->type !== 'post' || $this->writer === null) {
            return;
        }
        $writer = $this->writer = $this->askWriter($this->writer);
        $why = $this->writerWhy($writer);
        if ($why !== null) {
            $this->dispatch('bs-toast', text: $why, icon: 'error', stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        if ($writer['on']) {
            $this->dispatch('ai-writer-open');
        }
        $this->writer = [...$writer, 'on' => true];
    }

    /**
     * The parts of a draft into the form, and the answer the panel waits for: which went in, which were kept
     * because they changed since the person decided ($saw: the marks of that moment), which the page holds
     * already, or why nothing was done.
     */
    #[On('ai-writer-insert')]
    public function insertAiDraft(mixed $no = null, mixed $draft = null, mixed $parts = null, mixed $saw = null): void
    {
        if ($this->type !== 'post' || $this->writer === null || ! $this->writer['on']) {
            return;
        }
        $view = null;
        $why = $this->aiInsertRefusal();
        if ($why === null) {
            $view = app(AiPostDrafts::class)->resting($this->user(), $this->ulid === null ? null : ($this->aiStoredPost()->id ?? 0), $this->locale, $draft);
            $why = $view === null ? AiPostDrafts::sentence('changed') : null;
        }
        $answer = ['done' => [], 'kept' => [], 'same' => []];
        [$parts, $saw] = [Cast::arr($parts), Cast::arr($saw)];
        foreach (['title', 'excerpt', 'body'] as $part) {
            $mode = Cast::arr($parts[$part] ?? null)['mode'] ?? null;
            if ($view === null || ($mode !== 'replace' && ($mode !== 'append' || $part !== 'body'))) {
                continue;
            }
            $was = $saw[$part] ?? '';
            $put = match ($part) {
                'title' => $this->putAiLine('title', PlainText::line($view['titles'][Cast::int(Cast::arr($parts['title'] ?? [])['at'] ?? 0)] ?? ''), $was),
                'excerpt' => $this->putAiLine('excerpt', PlainText::lines($view['excerpt']), $was),
                'body' => $this->putAiBody(app(EntryProseBody::class)->forStorage(AiPostBody::html($view['rows']))['html'], $mode === 'append', $was),
            };
            if ($put === 'done' || $put === 'kept' || $put === 'same') {
                $answer[$put][] = $part;
            } elseif ($put !== null) {
                $why = $put;
            }
        }
        if ($answer['done'] !== [] || $answer['same'] !== []) {
            $this->writerDraft = $view['ulid'] ?? null;
        }
        // one message for all of it (a second one would take the first away); a part the page held already is said by the panel
        $in = $answer['done'] === [] ? '' : Cast::string(__('entries.write_ai.toast_in', ['parts' => self::aiPartNames($answer['done'])]));
        if ($why !== null) {
            $this->dispatch('bs-toast', text: ($in === '' ? '' : $in.'. ').$why, icon: 'error', stay: true, close: Cast::string(__('admin.close')));
        } elseif ($in !== '') {
            $this->dispatch('bs-toast', text: $in);
        }
        $this->dispatch('ai-writer-inserted', no: $no, done: $answer['done'], kept: $answer['kept'], same: $answer['same']);
    }

    /**
     * What the panel's check cut short for free, into the field that holds it: the form's own Google description, or
     * the address. $was: the text it was made from; a field that holds another one by now stays as it is.
     */
    #[On('ai-writer-tidy')]
    public function putAiTidy(mixed $line = null, mixed $was = null, mixed $now = null): void
    {
        $this->authorizeEditing();
        if ($this->type !== 'post' || $this->writer === null || ! $this->writer['on'] || ! is_string($was) || ! is_string($now) || trim($now) === '') {
            return;
        }
        $held = match ($line) {
            AiDraftCheck::DESCRIPTION => trim($this->seoDescription),
            // an address the form does not hold yet is made from the title
            AiDraftCheck::ADDRESS => trim($this->slug) === '' ? $was : trim($this->slug),
            default => null,
        };
        $why = $this->seoLocked() ?? ($held === null || $held !== trim($was) ? AiDraftCheck::sentence('changed') : null);
        if ($why !== null) {
            $this->dispatch('bs-toast', text: $why, icon: 'error', stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        if ($line === AiDraftCheck::ADDRESS) {
            $this->slug = mb_substr(trim($now), 0, AiDraftForm::ADDRESS_MAX);
            $this->updatedSlug();
        } else {
            $this->seoDescription = mb_substr(trim($now), 0, AiDraftForm::SEO_MAX);
            $this->resetErrorBag('seoDescription');
        }
        $this->dispatch('bs-toast', text: Cast::string(__($line === AiDraftCheck::ADDRESS ? 'entries.ai_check.tidied_address' : 'entries.ai_check.tidied_seo_description')));
    }

    /** «Hoàn tác bản AI» at one field. Refused, with its reason, while the AI's text does not stand there; the way back is kept. */
    public function undoAiInsert(mixed $part): void
    {
        $this->authorizeEditing();
        if (! in_array($part, ['title', 'excerpt', 'body'], true) || $this->writer === null) {
            return;
        }
        $undo = $this->writer['undo'][$part] ?? null;
        if ($undo === null || ! $this->aiPartStands($part)) {
            $this->dispatch('bs-toast', text: Cast::string(__('entries.write_ai.undo_edited')), icon: 'error', stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        unset($this->writer['undo'][$part]);
        if (($undo['prior'] ?? null) !== null) {
            /** @var array{was: mixed, put: string, of: string, under: bool} $prior the writer's text that stood there has its own way back */
            $prior = $undo['prior'];
            $this->writer['undo'][$part] = $prior;
        }
        if ($part === 'body') {
            $this->showUpgradeAgain();
        }
        $was = $undo['was'];
        if ($part === 'title') {
            $this->title = Cast::string($was);
            $this->updatedTitle();
        } elseif ($part === 'excerpt') {
            $this->excerpt = Cast::string($was);
        } elseif ($this->prose) {
            $this->showAiBody(Cast::string($this->aiBodyBefore($was)));
        } else {
            /** @var list<array<string, mixed>> $blocks what stood there, kept by this trait */
            $blocks = array_values(Cast::arr($this->aiBodyBefore($was)));
            $this->blocks = $blocks;
            $this->lookSplit = [];
            $this->openBlock = null;
        }
        $this->resetErrorBag($part === 'body' ? ['bodyHtml', 'blocks'] : $part);
        $this->dispatch('bs-toast', text: Cast::string(__('entries.write_ai.undone', ['parts' => self::aiPartNames([$part])])));
        $this->dispatch('ai-writer-undone', part: $part);
    }

    /**
     * What the view draws, or null for nothing: button: whether there is one (AI buttons outside the plan are
     * hidden while the website shows no invitation to upgrade and there is no text to read); reads: whether it opens the
     * box on those texts though the post takes none; edits: whether AI edits a text that is there (UpgradesTextWithAi); ai: whether the plan has the writer; why: the sentence it is off with; plan: the line
     * about a plan without the writer on an empty post, with the way to the plans for who may buy; category: the
     * one the form files the post under anew; marks and filled: what the fields hold; undo: the fields whose AI
     * text still stands; seo: the suggestion for Google as the panel shows it (writerSeo), null before the panel is there; page: aiPageFacts(), as late. $shut: the bar offers no save. No query while nothing the offer turns on has changed.
     *
     * @return array{button: bool, reads: bool, ai: bool, edits: bool, why: string|null, plan: array{url: string|null}|null, on: bool, filled: list<string>, marks: array<string, string>, category: string|null, undo: list<string>, seo: array{why: string|null, pair: array{title: string, description: string}|null, at: string|null, saw: string}|null, page: array<string, mixed>}|null
     */
    private function writerCard(bool $shut): ?array
    {
        $edits = $this->ulid !== null && AiGateway::enabled(AiTask::Rewrite);
        if ($this->type === 'post' ? ! AiGateway::enabled(AiTask::WritePost) : ! ($this->type === 'page' && $edits)) {
            return null;
        }
        $writer = $this->writer ?? ['offer' => '', 'at' => '', 'lure' => false, 'filed' => ['of' => null, 'ulid' => null, 'why' => ''], 'on' => false, 'undo' => []];
        $at = implode('|', [$this->ulid ?? 'new', $this->status ?? '', (int) $shut, (int) ($this->sectionShut !== null)]);
        if ($writer['at'] !== $at) {
            if ($writer['at'] !== '') {
                $this->aiEntry = null;   // read before this request changed it
            }
            $writer = [...$this->askOffer($writer), 'at' => $at];
        }
        $anew = $writer['at'] !== ($this->writer['at'] ?? '');
        if ($writer['offer'] === '' && $writer['filed']['of'] !== $this->filedAnew()) {
            [$writer['filed'], $anew] = [$this->writerFiling(), true];
        }
        if ($anew) {
            $writer['texts'] = $this->hasTextsToRead($writer);
        }
        $this->writer = $writer;
        $marks = $this->aiPartMarks();
        $reads = $edits && ($writer['texts'] ?? false);

        return [
            'button' => $writer['offer'] !== 'plan' || $writer['lure'] || $reads,
            'reads' => $reads,
            'ai' => $writer['offer'] !== 'plan',
            'why' => $this->writerWhy($writer),
            'edits' => $edits,
            'plan' => $this->type === 'post' && $writer['lure'] && $marks['body'] === ''
                ? ['url' => AiWordsShort::mayBuy() && Gate::allows('settings.manage') ? route('admin.settings.plan-usage').'#pu-plans' : null] : null,
            'on' => $writer['on'],
            'filled' => array_keys(array_filter($marks, static fn (string $mark): bool => $mark !== '')),
            'marks' => $marks,
            'category' => $writer['filed']['ulid'],
            'undo' => array_values(array_filter(array_keys($writer['undo']), $this->aiPartStands(...))),
            'seo' => $writer['on'] ? $this->writerSeo() : null,
            'page' => $writer['on'] ? $this->aiPageFacts() : [],
        ];
    }

    /**
     * The first save of a new post: its panel's draft goes with it. Whatever goes wrong there, the post is saved
     * (AiPostDrafts::tie).
     */
    private function tieAiDraft(Entry $entry): void
    {
        if ($this->writerDraft !== null) {
            app(AiPostDrafts::class)->tie($this->user(), $this->writerDraft, $entry, $this->locale);
            $this->writerDraft = null;
        }
    }

    /**
     * Whether the post, as stored and as the form files it, takes a text of the writer, asked anew.
     *
     * @param  Writer  $writer
     * @return Writer
     */
    private function askWriter(array $writer): array
    {
        $writer = [...$this->askOffer($writer), 'filed' => $this->writerFiling()];

        return [...$writer, 'texts' => $this->hasTextsToRead($writer)];
    }

    /**
     * @param  Writer  $writer
     * @return Writer
     */
    private function askOffer(array $writer): array
    {
        $offer = $this->writerRefusal();

        return [...$writer, 'offer' => $offer, 'lure' => $offer === 'plan' && app(UpgradeInvitation::class)->isOn()];
    }

    /**
     * Whether an entry that takes no text of AI, as stored or as the form files it, has texts of this person's run
     * to read: asked where one is refused, and at no other.
     *
     * @param  Writer  $writer
     */
    private function hasTextsToRead(array $writer): bool
    {
        return ($writer['offer'] !== '' || $writer['filed']['why'] !== '') && $this->ulid !== null && AiGateway::enabled(AiTask::Rewrite) && $this->hasUpgradeTexts();
    }

    /**
     * The sentence the post takes no text of the writer with; null when it takes one.
     *
     * @param  Writer  $writer
     */
    private function writerWhy(array $writer): ?string
    {
        return match (true) {
            $writer['offer'] !== '' => $this->type === 'post' ? AiPostDrafts::sentence($writer['offer']) : AiTextOffer::sentence($writer['offer'], $this->type),
            $writer['filed']['why'] !== '' => $writer['filed']['why'],
            default => null,
        };
    }

    /** Why the post takes no text of the writer, '' when it does: the website first, then the post, read once. */
    private function writerRefusal(): string
    {
        if ($this->type === 'page') {
            return $this->pageRefusal();
        }
        $drafts = app(AiPostDrafts::class);
        $why = $drafts->siteRefusal();
        if ($why === null && $this->ulid === null && $this->sectionKey === LegalDocumentSection::KEY) {
            $why = 'legal';
        }
        if ($why !== null) {
            return $why;
        }
        $entry = $this->ulid === null ? null : $this->aiStoredPost();

        return $this->ulid !== null && $entry === null ? 'right' : ($drafts->postRefusal($this->user(), $entry, $this->locale) ?? '');
    }

    /** What the form files the post under and is not stored: a new post's main category, or another one than the saved post's; '' for none. */
    private function filedAnew(): string
    {
        if ($this->ulid === null) {
            return 'new:'.$this->categoryId;
        }
        $stored = json_decode($this->saved['categoryIds'] ?? '', true);

        return $this->categoryId === null || $this->categoryId === (is_array($stored) ? ($stored[0] ?? null) : null) ? '' : 'moved:'.$this->categoryId;
    }

    /** @return array{of: string, ulid: string|null, why: string} the category of filedAnew(), and why it takes no text of the writer */
    private function writerFiling(): array
    {
        $of = $this->filedAnew();
        $ulid = $of === '' || $this->categoryId === null ? null
            : Cast::string(Taxonomy::query()->where('vocabulary', 'post_cat')->whereKey($this->categoryId)->value('ulid'));

        return ['of' => $of, 'ulid' => $ulid, 'why' => $of === '' ? ''
            : (app(AiPostDrafts::class)->filingRefusal($this->user(), $this->ulid === null ? null : $this->aiStoredPost(), $ulid) ?? '')];
    }

    /** Why nothing may be put into the form now, in plain words: the right to edit, then the rule of the button. */
    private function aiInsertRefusal(): ?string
    {
        try {
            $this->authorizeEditing();
        } catch (AuthorizationException|ModelNotFoundException) {
            return AiPostDrafts::sentence('right');
        }
        if ($this->writer === null) {
            return AiPostDrafts::sentence('off');
        }
        $writer = $this->writer = $this->askWriter($this->writer);

        return $this->writerWhy($writer);
    }

    private function aiStoredPost(): ?Entry
    {
        return $this->aiEntry ??= Entry::query()->where('ulid', Cast::string($this->ulid))->first();
    }

    /**
     * `done`: put in; `kept`: the field holds a text typed since the person decided ($saw: its mark then); `same`:
     * it holds this very text already; null: the draft has no such text.
     */
    private function putAiLine(string $field, string $text, mixed $saw): ?string
    {
        if ($text === '' || $this->writer === null) {
            return null;
        }
        $now = $field === 'title' ? $this->title : $this->excerpt;
        if ($now === $text) {
            return 'same';
        }
        if (! in_array($this->aiPartMarks()[$field], ['', $saw], true)) {
            return 'kept';
        }
        $was = $this->aiPartStands($field) ? ($this->writer['undo'][$field]['was'] ?? $now) : $now;
        $this->writer['undo'][$field] = ['was' => $was, 'put' => md5($text), 'of' => '', 'under' => false];
        if ($field === 'title') {
            $this->title = $text;
            $this->updatedTitle();
        } else {
            $this->excerpt = $text;
        }
        $this->resetErrorBag($field);

        return 'done';
    }

    /**
     * The cleaned body into the kind of body the form holds now: a written one, or a layout, where it is one
     * formatted-text block. The answers of putAiLine(), or a sentence: it does not fit. The same text, put there
     * last and still standing, is not put under itself; put in the place of all, it takes the place of what stood
     * before it too. The undo leads back to what stood before the first AI text of those still standing; where that
     * is a text of the writer itself (under one of UpgradesTextWithAi), its own way back stays under it.
     */
    private function putAiBody(string $html, bool $under, mixed $saw): ?string
    {
        $writer = $this->writer;
        if ($writer === null || EntryProseBody::isBlank($html)) {
            return null;
        }
        $mark = $this->aiPartMarks()['body'];
        $under = $under && $mark !== '';
        $last = $this->aiPartStands('body') ? ($writer['undo']['body'] ?? null) : null;
        $there = $last !== null && $last['of'] === md5($html);
        if (($there && ($under || ! $last['under'])) || (! $under && $this->prose && $this->bodyHtml === $html)) {
            return 'same';
        }
        if (! $under && ! in_array($mark, ['', $saw], true)) {
            return 'kept';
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
        $was = match (true) {
            $last !== null => $under ? $last['was'] : $this->aiBodyBefore($last['was']),
            $under => $this->prose ? strlen($this->bodyHtml) : count($this->blocks),
            default => $this->prose ? $this->bodyHtml : $this->blocks,
        };
        if ($this->prose) {
            $this->showAiBody($next);
        } else {
            if (! $under) {
                $this->blocks = [];
                $this->lookSplit = [];
            }
            $this->placeBlocks([$block], null);
            $this->openBlock = null;
        }
        $writer['undo']['body'] = ['was' => $was, 'put' => $this->aiBodyPrint(), 'of' => md5($html), 'under' => $under];
        if (($last['prior'] ?? null) !== null) {
            $writer['undo']['body']['prior'] = $last['prior'];
        }
        $this->writer = $writer;
        if (! $under) {
            $this->showUpgradeAgain();
        }
        $this->resetErrorBag(['bodyHtml', 'blocks']);

        return 'done';
    }

    /** What stood in the body before the AI's text that stands there now: kept whole ($was), or the start of the body, up to $was. */
    private function aiBodyBefore(mixed $was): mixed
    {
        if (! is_int($was)) {
            return $was;
        }

        return $this->prose ? substr($this->bodyHtml, 0, $was) : array_slice($this->blocks, 0, $was);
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

    /**
     * What the form holds that the panel's checks ask about and a draft does not (AiDraftForm). No query.
     *
     * @return array{seoTitle: string, seoDescription: string, address: string, pictures: int, cover: string|null}
     */
    private function aiPageFacts(): array
    {
        $body = $this->prose ? $this->bodyHtml : (string) json_encode($this->blocks, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return [
            'seoTitle' => $this->seoTitle,
            'seoDescription' => $this->seoDescription,
            'address' => $this->slug,
            // a picture in a text, and a block's own, named by its media key (as AiTextOffer counts them)
            'pictures' => (int) preg_match_all('~<img\b|"[a-z0-9-]+-[0-9a-f]{12}"~i', $body),
            'cover' => $this->coverUlid === '' ? null : $this->coverAlt,
        ];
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
