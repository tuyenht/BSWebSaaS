<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiPostDraftStatus;
use App\Modules\Shared\Support\Cast;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * The draft of the writing panel, at its own step and at its check: stopping, going on, writing one row anew, choosing what goes into the
 * post, and clearing the draft. Each names the draft and the run the person was shown, and what spends words the
 * state it was pressed at ($at, AiPostWriter::mayStart()); AiPostDrafts asks who may and what is left of the words.
 *
 *  - No text goes through the browser: the event `ai-writer-insert` names the draft's state, the parts and the
 *    title chosen, and the editor reads the texts itself (PutsAiDraftIntoForm). Nothing here changes a post.
 *  - A part the post already holds is asked about first, and nothing is handed over before the answer.
 *  - The marks of the fields as they were when the person decided ($marks, or $askedAt under the question) go
 *    along, so a field somebody typed in since is told from one they saw.
 *  - A part counts as put in ($inserted) only once the editor says so, with `ai-writer-inserted`.
 *
 * @phpstan-import-type View from AiPostDrafts as DraftView
 */
trait WritesAiPost
{
    /** @var list<string> the parts of a draft, in the order they are drawn */
    private const array PARTS = ['title', 'excerpt', 'body'];

    /** @var array<array-key, mixed> the parts ticked; picked() reads it */
    public array $pick = self::PARTS;

    /** Which of the titles is chosen (from 0), as the radio button sends it. */
    public string $titleAt = '0';

    /** The question that stands over the panel: close · conflict. The browser may close it. */
    public string $ask = '';

    /** @var list<string> the parts the question is about */
    #[Locked]
    public array $asked = [];

    /** @var array<string, string> the fields' marks as the question was put */
    #[Locked]
    public array $askedAt = [];

    /** Whether the panel closes once the parts asked about were handed over. */
    #[Locked]
    public bool $thenShut = false;

    /** @var list<string> the parts of this run the editor has put into the post */
    #[Locked]
    public array $inserted = [];

    /** Whether the last hand-over was of every part the draft holds, and the page held them all already: nothing is left to put in. */
    #[Locked]
    public bool $inPage = false;

    /** @var array<string, bool> the parts the person decided on and nothing is left to do about; true: the page holds the draft's text, false: it was left as the page has it */
    #[Locked]
    public array $settled = [];

    /** @var array{no: int, parts: list<string>, offered: list<string>, title: string, all: bool, shut: bool}|null what the editor was asked to put in and has not answered yet; offered: the parts it was decided about, skipped ones too; title: the one chosen then; all: every part the draft holds */
    #[Locked]
    public ?array $handed = null;

    /** Counts the times the editor was asked: an answer to an earlier one says nothing. */
    #[Locked]
    public int $handNo = 0;

    public function stop(): void
    {
        if ($this->seen !== null) {
            $this->take($this->drafts()->stop($this->user(), $this->seen['ulid'], $this->seen['run']));
            $this->bring();   // a rewrite nobody had begun leaves a finished draft: a fix may have ended just before it
            // the text under way at the stop still comes in, and is looked for a little longer
            $this->settling = $this->seen !== null && $this->seen['status'] === AiPostDraftStatus::Stopped->value ? self::SETTLE_POLLS : 0;
        }
    }

    /** «Thử lại» and «Viết tiếp»: at the first step not done, the outline too. */
    public function goOn(mixed $at = null): void
    {
        // an outline on screen is written by write(), which keeps its edits first
        $offered = $this->step === 'draft' || ($this->step === 'outline' && $this->order === []);
        if ($offered && ! $this->asks && $this->seen !== null && ! $this->isActive() && $this->mayStart($at)) {
            $this->take($this->drafts()->resume($this->user(), $this->seen['ulid'], $this->seen['run'], $this->seen));
        }
    }

    /** Write row $row (from 0) anew; it is charged when the new text is there. */
    public function rewrite(int $row, mixed $at = null): void
    {
        if ($this->step === 'draft' && ! $this->asks && $this->seen !== null && ! $this->isActive() && $this->mayStart($at)) {
            $this->take($this->drafts()->rewriteRow($this->user(), $this->seen['ulid'], $this->seen['run'], $row, $this->seen));
        }
    }

    /** Another title was chosen: it is not the one the page holds. */
    public function updatedTitleAt(): void
    {
        unset($this->settled['title']);
    }

    /** Hand over one part, or the parts ticked when none is named. $at: the state drawn as the button was pressed. */
    public function insert(string $part = '', bool $shut = false, mixed $at = null): void
    {
        $this->closeQuestion();
        $draft = $this->isPressed($at) ? $this->restingDraft() : null;
        if ($draft === null) {
            return;
        }
        $parts = array_values(array_intersect(self::held($draft), $part === '' ? $this->picked() : [$part]));
        if ($parts === []) {
            $this->say(Cast::string(__('entries.write_ai.pick_none')));

            return;
        }
        if (array_intersect($parts, $this->filled) !== []) {
            $this->asked = $parts;
            $this->askedAt = $this->marks;
            $this->thenShut = $shut;
            $this->ask = 'conflict';

            return;
        }
        $this->handOver($draft, array_fill_keys($parts, 'replace'), $parts, $this->marks, $shut);
    }

    /**
     * The answer about parts the post already holds. replace: they take the place of what is there. append: the
     * body goes under what is there, a line already filled stays. skip: only what is still empty is filled.
     * $at: the state drawn as the answer was pressed.
     */
    public function resolve(string $mode, mixed $at = null): void
    {
        [$parts, $marks, $shut] = [$this->asked, $this->askedAt, $this->thenShut];
        $this->closeQuestion();
        $draft = $this->isPressed($at) ? $this->restingDraft() : null;
        if ($draft === null || $parts === [] || ! in_array($mode, ['replace', 'append', 'skip'], true)) {
            return;
        }
        $put = [];
        $parts = array_values(array_intersect($parts, self::held($draft)));
        foreach ($parts as $part) {
            $how = match (true) {
                $mode === 'replace' || ! in_array($part, $this->filled, true) => 'replace',
                $mode === 'append' && $part === 'body' => 'append',
                default => null,
            };
            if ($how !== null) {
                $put[$part] = $how;
            }
        }
        if ($put === []) {
            $this->settled += array_fill_keys($parts, false);
            $this->say(Cast::string(__('entries.write_ai.insert_none')));

            return;
        }
        $this->handOver($draft, $put, $parts, $marks, $shut);
    }

    /** «Đóng và bỏ bản nháp»: the draft the person was shown is cleared for good, and the panel closes. */
    public function discard(): void
    {
        $this->closeQuestion();
        if (! in_array($this->step, self::DRAFT_STEPS, true) || $this->seen === null) {
            return;
        }
        $result = $this->drafts()->discard($this->user(), $this->seen['ulid'], $this->seen['run']);
        if (! $result['ok']) {
            $this->take($result);

            return;
        }
        $this->forget();
        $this->say('');
        $this->shown = false;
    }

    /**
     * The editor's answer: the parts it put in, those it kept because they changed in the page meanwhile, and those
     * the page holds already, where nothing changed.
     */
    #[On('ai-writer-inserted')]
    public function wereInserted(mixed $no = null, mixed $done = null, mixed $kept = null, mixed $same = null): void
    {
        $handed = $this->handed;
        if ($handed === null || $no !== $handed['no']) {
            return;
        }
        $this->handed = null;
        $among = static fn (mixed $parts): array => array_values(array_intersect($handed['parts'], array_filter(Cast::arr($parts), is_string(...))));
        [$done, $kept, $same] = [$among($done), $among($kept), $among($same)];
        $this->inserted = array_values(array_intersect(self::PARTS, [...$this->inserted, ...$done]));
        $left = array_values(array_diff($handed['parts'], $done, $kept, $same));
        $this->inPage = $handed['all'] && $same === $handed['parts'];
        $this->settled = array_diff_key(
            [...$this->settled, ...array_fill_keys([...$done, ...$same], true)] + array_fill_keys($handed['offered'], false),
            array_flip([...$kept, ...$left]),
        );
        if ($handed['title'] !== $this->titleAt) {
            $this->updatedTitleAt();   // chosen while the editor was at the one before
        }
        $this->say(implode(' ', array_filter([
            $kept === [] ? '' : Cast::string(__('entries.write_ai.insert_kept', ['parts' => self::partNames($kept)])),
            $same === [] ? '' : Cast::string(__('entries.write_ai.insert_same', ['parts' => self::partNames($same)])),
            $left === [] ? '' : Cast::string(__('entries.write_ai.insert_failed', ['parts' => self::partNames($left)])),
        ])));
        if ($handed['shut'] && $kept === [] && $left === [] && $same === []) {   // it stays while it has something to say
            $this->shut();
        }
    }

    /** The editor took a part back out: it is no longer in the post. */
    #[On('ai-writer-undone')]
    public function wasUndone(mixed $part = null): void
    {
        $this->inPage = false;
        $this->inserted = array_values(array_filter($this->inserted, static fn (string $in): bool => $in !== $part));
        $this->settled = array_filter($this->settled, static fn (string $in): bool => $in !== $part, ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param  DraftView  $draft
     * @param  array<string, string>  $put  how each part goes in: replace · append
     * @param  list<string>  $offered  the parts the person decided about, those to skip too
     * @param  array<string, string>  $marks  what the fields held when the person decided
     */
    private function handOver(array $draft, array $put, array $offered, array $marks, bool $shut): void
    {
        $parts = [];
        foreach ($put as $part => $mode) {
            $parts[$part] = ['mode' => $mode] + ($part === 'title' ? ['at' => $this->chosenTitle($draft)] : []);
        }
        $this->say('');
        $this->handed = ['no' => ++$this->handNo, 'parts' => array_keys($parts), 'offered' => $offered, 'title' => $this->titleAt, 'all' => array_diff(self::held($draft), array_keys($parts)) === [], 'shut' => $shut];
        $this->dispatch('ai-writer-insert', no: $this->handNo, draft: AiPostDrafts::state($draft), parts: $parts, saw: array_intersect_key($marks, $parts));
    }

    /** @param  list<string>  $parts */
    private static function partNames(array $parts): string
    {
        return implode(', ', array_map(static fn (string $part): string => mb_strtolower(Cast::string(__('entries.write_ai.part_'.$part))), $parts));
    }

    /**
     * What the main button does now: start · write · check (a finished draft) · insert · close (the parts are in).
     */
    private function mainAct(): string
    {
        return match ($this->step) {
            'brief' => 'start',
            'outline' => 'write',
            'check' => $this->isAllIn() ? 'close' : 'insert',
            default => $this->isFinished() && $this->checked !== null ? 'check' : 'insert',
        };
    }

    /** Whether something of the draft is in the post, and no part that is ticked still waits to go. */
    private function isAllIn(): bool
    {
        if ($this->handed !== null || ! in_array(true, $this->settled, true)) {
            return false;
        }
        $draft = $this->draft();

        return $draft !== null && array_diff(array_intersect(self::held($draft), $this->picked()), array_keys($this->settled)) === [];
    }

    /**
     * Whether a press was made at the draft shown now. The browser holds a press back while another one is under way and
     * sends it after that one, over a draft the person has not seen; null: a call that names no state.
     */
    private function isPressed(mixed $at): bool
    {
        if ($at === null || $this->isShown($at)) {
            return true;
        }
        $this->say(AiPostDrafts::sentence(AiPostDrafts::parted(is_array($at) ? $at : null, $this->seen)));

        return false;
    }

    /**
     * The draft read again, when it rests and is still the one the person was shown; else null, and what is
     * there now is shown with its sentence. The paid texts of a fix go into it first: they are the person's own, so the
     * draft they make is the one handed over. While one is still made, nothing is.
     *
     * @return DraftView|null
     */
    private function restingDraft(): ?array
    {
        if (! $this->shown || $this->asks || ! in_array($this->step, self::DRAFT_STEPS, true) || $this->isActive()) {
            return null;
        }
        $seen = $this->seen;
        $draft = $this->draft();
        if ($draft === null || $this->seen !== $seen || ! $this->isBrought()) {
            return null;
        }
        $seen = $this->seen;
        $draft = $this->draft();

        return $draft !== null && $this->seen === $seen ? $draft : null;
    }

    private function closeQuestion(): void
    {
        $this->ask = '';
        $this->asked = [];
        $this->askedAt = [];
        $this->thenShut = false;
    }

    /** @return list<string> */
    private function picked(): array
    {
        return array_values(array_intersect(self::PARTS, array_filter($this->pick, is_string(...))));
    }

    /** @param  DraftView  $draft */
    private function chosenTitle(array $draft): int
    {
        $at = ctype_digit($this->titleAt) ? (int) $this->titleAt : 0;

        return isset($draft['titles'][$at]) ? $at : 0;
    }

    /**
     * The parts of the draft that hold a text.
     *
     * @param  DraftView  $draft
     * @return list<string>
     */
    private static function held(array $draft): array
    {
        return array_values(array_filter(self::PARTS, static fn (string $part): bool => match ($part) {
            'title' => $draft['titles'] !== [],
            'excerpt' => $draft['excerpt'] !== '',
            default => in_array(true, array_column($draft['rows'], 'written'), true),
        }));
    }

    /**
     * What the draft's view shows beside the draft.
     *
     * @param  DraftView  $draft
     * @return array<string, mixed>
     */
    private function draftData(array $draft, int $left): array
    {
        $this->pick = $this->picked();
        $this->titleAt = (string) $this->chosenTitle($draft);
        [$what, $row] = [...explode(':', $draft['step'], 2), ''];
        $written = array_column($draft['rows'], 'written');
        $clash = array_values(array_intersect($this->asked, $this->filled));

        return [
            'held' => self::held($draft),
            'picked' => $this->pick,
            'clash' => $clash,
            'done' => count(array_filter($written)),
            'all' => count($written),
            // the row the writer is at, or stopped at; null while the titles are written and once all is done
            'rowAt' => $draft['status'] !== AiPostDraftStatus::Done->value && $row !== '' ? (int) $row : null,
            'again' => $what === 'again',
            'prices' => array_map(static fn (array $row): int => $row['words'] * AiPostDrafts::wordsPerWord(), $draft['rows']),
            'after' => array_map(static fn (array $row): int => max(0, $left - $row['words'] * AiPostDrafts::wordsPerWord()), $draft['rows']),
            // each text's figures to read again: 0 to 2 the titles, 3 the excerpt
            'finishFigures' => array_map(static fn (int $place): array => array_values(array_unique(array_column(
                array_filter($draft['finish_to_read'], static fn (array $figure): bool => $figure['place'] === $place), 'words',
            ))), [0, 1, 2, 3]),
        ];
    }
}
