<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Entries;

use App\Modules\Admin\Livewire\Concerns\ChecksAiDraft;
use App\Modules\Admin\Livewire\Concerns\EditsAiPostBrief;
use App\Modules\Admin\Livewire\Concerns\EditsAiPostOutline;
use App\Modules\Admin\Livewire\Concerns\WritesAiPost;
use App\Modules\Admin\Support\Ai\AiEntryRights;
use App\Modules\Admin\Support\Ai\AiPostBriefForm;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiPostDraftStatus;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\AiWordsShort;
use App\Modules\Admin\Support\Plans\AskToUpgrade;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Livewire\Component;

/**
 * The panel of «Trợ lý viết bài» for one post and language: the brief, the outline, the draft, its check. Every read and
 * write goes through AiPostDrafts, which asks who may in each call; nothing here changes a post.
 *
 *  - The host mounts it at the first press on its button ($atOnce: it opens as it comes into the page) and keeps
 *    it mounted, so what was typed stays when the panel is closed. The browser event `ai-writer-open` shows it.
 *    Closed, it draws nothing; after the first save it reads whether the post was given its draft, until that is
 *    settled.
 *  - The host hands over the post (its ulid once it is saved), the title, the category (its ulid) of a post not
 *    saved yet or filed anew in the form, the fields that hold text and a mark of each; the browser cannot change
 *    them. That category is asked again before every start.
 *  - $seen is the state of the draft this person was last shown, and is what every action names. It moves only
 *    when that state is drawn in the same answer, so a draft that went on elsewhere is shown, never overwritten.
 *  - A press that spends AI words (start, write, goOn, rewrite, and runStep for them) names the state it was made
 *    at, read in the browser at the press. It counts only for that state: mayStart() asks it, AiPostDrafts asks it
 *    again of the stored draft.
 *  - The kind «Chỉ tiêu đề & mô tả SEO» writes no draft: it shows the editor's own suggestion for Google ($seo) and
 *    asks the editor for it. While it is chosen, start() and runStep() do nothing.
 *  - What the browser sends (the form, the rows) is read into shape before it is used or drawn.
 *
 * @phpstan-import-type View from AiPostDrafts as DraftView
 * @phpstan-import-type Result from AiPostDrafts
 */
class AiPostWriter extends Component
{
    use ChecksAiDraft;
    use EditsAiPostBrief;
    use EditsAiPostOutline;
    use WritesAiPost;

    /** Polls that still found the draft queued before the panel says that many people are using the writer. */
    private const int BUSY_AFTER = 3;

    /** Polls after a stop, about a minute of them: the text that was under way still comes in. */
    private const int SETTLE_POLLS = 24;

    /** The post's ulid; null: a post not saved yet. */
    #[Reactive]
    public ?string $ulid = null;

    #[Locked]
    public bool $atOnce = false;

    #[Locked]
    public string $locale = 'vi';

    #[Reactive]
    public string $title = '';

    /** The ulid of the category chosen in the form; null too for a saved post that stays where it is filed. */
    #[Reactive]
    public ?string $category = null;

    /** @var list<string> the fields of the post that already hold text: title, excerpt, body */
    #[Reactive]
    public array $filled = [];

    /** @var array<string, string> what each field of the post holds, as a mark ('' for an empty one); the host's own form, only handed back */
    #[Reactive]
    public array $marks = [];

    /** @var array{why: string|null, pair: array{title: string, description: string}|null, at: string|null, saw: string}|null the editor's suggestion for Google (SuggestsSeoInWriter::writerSeo) */
    #[Reactive]
    public ?array $seo = null;

    public bool $shown = false;

    /** brief · outline · draft · check (a finished draft only) */
    #[Locked]
    public string $step = 'brief';

    /** A draft from an earlier time is there and the person has not said yet what to do with it. */
    #[Locked]
    public bool $asks = false;

    /** @var array{ulid: string, run: int, status: string, words_charged: int}|null */
    #[Locked]
    public ?array $seen = null;

    /** «Bắt đầu bài mới» was chosen over the draft $seen and nothing has started since: that draft is not this post's. */
    #[Locked]
    public bool $fresh = false;

    /**
     * This panel was used while the post had never been saved, and no look since has settled which draft is the
     * post's: only then may one that belongs to no post be this one's, also one whose start was never answered here.
     */
    #[Locked]
    public bool $unfiled = false;

    /** The first run from which every change of the draft up to $seen is an outline edit made in this panel. */
    #[Locked]
    public int $ownSince = 0;

    #[Locked]
    public int $queued = 0;

    /** Polls still to come after a stop. */
    #[Locked]
    public int $settling = 0;

    /** Why there is nothing to write with: the kind of the card (plan · other) and its sentence. */
    #[Locked]
    public string $refusal = '';

    #[Locked]
    public string $refusalText = '';

    /** What the server answered to the last action when it was not done. */
    #[Locked]
    public string $notice = '';

    /** Whether the notice says that something was done, not that it was refused. */
    #[Locked]
    public bool $told = false;

    /** @var array{field: string, text: string, row: string|null}|null the field the notice is about */
    #[Locked]
    public ?array $problem = null;

    /** @var DraftView|null the draft as this request read it */
    private ?array $draft = null;

    /** Whether the draft look() found belongs to no post while this one is saved: it may be another new post's. */
    private bool $loose = false;

    public function mount(): void
    {
        $this->form = AiPostBriefForm::blank();
    }

    #[On('ai-writer-open')]
    public function open(): void
    {
        $user = $this->user();
        $this->shown = true;
        $this->seoBack = false;
        $this->say('');
        $view = $this->look();
        if ($view !== null) {
            $this->refusal = '';
            // the draft the person left open a moment ago goes on; one from another time is asked about first
            $this->asks = $this->seen === null || $this->asks || $this->seen['ulid'] !== $view['ulid'];
            if ($this->asks) {
                $this->askAbout($view);
            } elseif ($this->step !== 'brief') {
                $this->show($view);
                $this->bring();
            }

            return;
        }
        $this->forget();
        $this->refused($user);
        $this->seedTopic();
    }

    /** Close the panel: the draft stays, and so does what was typed here. */
    public function shut(): void
    {
        $this->closeQuestion();
        $this->keepOutline();
        $this->shown = false;
    }

    /** «Tiếp tục bản nháp», and the way back from the brief to the draft it would replace. */
    public function resumeDraft(): void
    {
        $this->say('');
        $this->reload();
    }

    /**
     * «Bắt đầu bài mới»: an empty brief, or the one the person was at when a draft from elsewhere came up. The draft
     * there is cleared only by start(), under its lock.
     */
    public function startOver(): void
    {
        $this->say('');
        $this->asks = false;
        $this->fresh = $this->seen !== null;
        if ($this->step !== 'brief') {
            $this->form = AiPostBriefForm::blank();
            $this->nearest = null;
        }
        $this->step = 'brief';
        $this->refused($this->user());
        $this->seedTopic();
    }

    /** «Nhờ người quản lý thanh toán nâng gói»: AskToUpgrade says who may ask, how often, and whether anybody was told. */
    public function askForPlan(): void
    {
        if (! $this->shown || $this->asks || $this->refusal !== 'plan' || $this->told) {
            return;   // told: the second press of a double click leaves the answer to the first
        }
        $answer = app(AskToUpgrade::class)->ask($this->user(), AiEntryRights::FEATURE);
        $this->say($answer['say']);
        $this->told = $answer['sent'];
    }

    /** A step of the head: back to one passed, or forward again to the draft that is there. */
    public function goTo(string $step): void
    {
        if (! in_array($step, $this->reachable(), true)) {
            return;
        }
        $this->say('');
        if ($this->seoOnly) {
            $this->seoBack = $step === 'brief';

            return;
        }
        if ($step !== 'brief') {
            $this->unasked = '';
            $this->step = $step === 'check' ? 'check' : 'draft';   // show() takes it from here
            $this->reload();
            if ($step === 'outline' && $this->canEditOutline()) {
                $this->step = 'outline';
            }

            return;
        }
        $this->keepOutline();
        if (trim(Cast::string($this->form['topic'] ?? '')) === '') {
            $brief = $this->draft()['brief'] ?? null;
            $this->form = $brief === null ? $this->form : AiPostBriefForm::fromStorage($brief);
        }
        $this->step = 'brief';
    }

    /** The outline is asked for: a draft starts. $at: the state of the draft at the press; null: there was none. */
    public function start(mixed $at = null): void
    {
        if ($this->step !== 'brief' || $this->asks || $this->seoOnly) {
            return;
        }
        $user = $this->user();
        $this->addKeyword();
        $this->addMaterial();
        if (! $this->mayStart($at)) {
            return;
        }
        $saw = $this->seen;
        if ($this->ulid !== null && ($saw !== null || $this->unfiled)) {
            // the draft the new one takes the place of is this post's; one started here whose answer was lost is asked about
            $view = $this->look();
            if ($view !== null && $this->loose) {
                $this->askAbout($view);
                // none was known here, or the same one could not go to the post, and «Tiếp tục bản nháp» tries again
                $this->say($saw === null || $view['ulid'] === $saw['ulid'] ? '' : AiPostDrafts::sentence(AiPostDrafts::parted($saw, $view)));

                return;
            }
            // «Bắt đầu bài mới» was chosen over one that is not this post's: there is none to take the place of
            $saw = $this->fresh && $view === null ? null : $saw;
        }
        $result = $this->drafts()->start($user, $this->brief(), $this->entryId(), $saw);
        if (! $result['ok'] && $result['draft'] !== null && AiPostDrafts::state($result['draft']) === $this->seen) {
            // refused with the person's own draft as they know it: they stay at what they typed
            $this->answer($result);

            return;
        }
        $this->take($result);
    }

    /**
     * ⌘/Ctrl + Enter: the main button of the step. A new outline over a draft that was written, and of which nothing
     * went into the post, is started by the button only: it stands under the card that says the draft is dropped.
     * $main: what the main button did as the keys went down; one that does something else by now is not pressed.
     */
    public function runStep(mixed $at = null, mixed $main = null): void
    {
        match (true) {
            ! $this->shown || $this->asks || $this->seoOnly || $this->refusal !== '' || $this->ask !== '' => null,
            $this->step === 'brief' && $this->seen !== null && $this->inserted === [] && $this->draftStep() === 'draft' => null,
            $this->step === 'brief' => $this->start($at),
            $this->step === 'outline' => $this->write($at),
            $this->isActive(), is_string($main) && $main !== $this->mainAct() => null,
            $this->isShown($at) => match ($this->mainAct()) {
                'check' => $this->openCheck($at),
                // while a fix runs, closing is asked about first, as at the button
                'close' => ($this->checked['busy'] ?? '') === '' ? $this->shut() : $this->ask = 'close',
                default => $this->insert(at: $at),
            },
            default => $this->say(AiPostDrafts::sentence(AiPostDrafts::parted(is_array($at) ? $at : null, $this->seen))),
        };
    }

    /** While a step waits or runs, and a little after a stop: read the draft, and draw only when something in it changed. */
    public function poll(): void
    {
        $seen = $this->seen;
        if ($this->isWatching()) {
            $this->pollCheck();

            return;
        }
        if ($seen === null || ! $this->shown || $this->asks || $this->step === 'brief' || (! $this->isActive() && $this->settling < 1)) {
            $this->skipRender();

            return;
        }
        $view = $this->look();
        if ($view === null) {
            $this->forget();
            $this->say(AiPostDrafts::sentence('gone'));

            return;
        }
        if (AiPostDrafts::state($view) !== $seen) {
            $step = $this->step;
            $this->show($view);
            $this->bring();   // a fix may have ended just before the draft was written on
            $parted = AiPostDrafts::parted($seen, $view);
            // a step that ended is what the person waits for: said only when it takes them off the outline
            $this->say($parted === 'landed' && $this->step === $step ? '' : AiPostDrafts::sentence($parted));

            return;
        }
        if (! $this->isActive()) {
            // the last one draws the panel without its poll
            if (--$this->settling > 0) {
                $this->skipRender();
            }

            return;
        }
        $waits = in_array($view['status'], [AiPostDraftStatus::OutlineQueued->value, AiPostDraftStatus::Queued->value], true);
        $this->queued = $waits ? min(self::BUSY_AFTER + 1, $this->queued + 1) : 0;
        if ($this->queued !== self::BUSY_AFTER) {
            $this->skipRender();
        }
    }

    public function render(): View
    {
        if ($this->unfiled && $this->ulid !== null && ! $this->asks) {
            $this->look();   // whatever is drawn: once the post has its own draft, no other is offered to it
        }
        if (! $this->shown) {
            return view('admin::livewire.entries.ai-post-writer', ['open' => false]);
        }
        $this->followRun();
        $draft = $this->asks || $this->refusal !== '' || $this->step === 'brief' ? null : $this->draft();
        if ($draft === null && ! $this->asks && $this->step !== 'brief') {
            $this->forget();
            $this->say(AiPostDrafts::sentence('gone'));
        }
        $check = $draft === null ? ['check' => null] : $this->checkData();
        if ($this->step === 'check' && $check['check'] === null) {
            $this->step = 'draft';   // nothing to check: the draft is shown as it is
        }
        $atDraft = $draft !== null && in_array($this->step, self::DRAFT_STEPS, true);
        if (! $atDraft || ! in_array($this->ask, ['close', 'conflict'], true) || ($this->ask === 'conflict' && $this->asked === [])) {
            $this->closeQuestion();
        }
        $this->form = AiPostBriefForm::read($this->form);
        $state = app(AiWordQuota::class)->state();
        $mayBuy = AiWordsShort::mayBuy();

        return view('admin::livewire.entries.ai-post-writer', [
            'open' => true,
            'draft' => $draft,
            'quota' => AiWordQuota::labels($state),
            'left' => $state['left'],
            'reachable' => $this->reachable(),
            'active' => $this->isActive(),
            'polls' => ($this->isActive() || $this->settling > 0 || $this->isWatching()) && ! $this->asks && $this->step !== 'brief',
            'outlinePrice' => AiPostDrafts::outlineWords(),
            'busy' => $this->queued >= self::BUSY_AFTER,
            'mayBuy' => $mayBuy,
            'plansUrl' => $mayBuy && Gate::allows('settings.manage') ? route('admin.settings.plan-usage').'#pu-plans' : null,
            ...($this->step === 'brief' ? $this->briefData() : []),
            ...($this->seoOnly ? $this->seoData($state['left']) : []),
            ...($this->step === 'outline' ? $this->outlineData() : []),
            ...($atDraft ? [...$this->draftData($draft, $state['left']), ...$check, 'mainAct' => $this->mainAct()] : []),
        ]);
    }

    /**
     * Whether a press that spends AI words counts: it was made at the state of the draft shown here, and the post
     * may be filed where the form has it. If not, the reason is said and nothing may start.
     */
    private function mayStart(mixed $at): bool
    {
        $why = $this->isShown($at) ? $this->filingRefusal($this->user())
            : AiPostDrafts::sentence(AiPostDrafts::parted(is_array($at) ? $at : null, $this->seen));
        if ($why !== null) {
            $this->say($why);
        }

        return $why === null;
    }

    /** Whether $at names the state shown here, or one that only this panel's own outline edits lie between. */
    private function isShown(mixed $at): bool
    {
        $seen = $this->seen;
        if ($seen === null || ! is_array($at)) {
            return $at === $seen;
        }
        [$run, $status] = [$at['run'] ?? null, $at['status'] ?? null];

        return ($at['ulid'] ?? null) === $seen['ulid'] && ($at['words_charged'] ?? null) === $seen['words_charged']
            && ($run === $seen['run'] ? $status === $seen['status'] : is_int($run) && $run >= $this->ownSince && $run < $seen['run']);
    }

    /**
     * Keep an answer of AiPostDrafts: its draft is shown, whoever changed it, with the server's sentence. Refused
     * with the draft as it was, the person stays at their step.
     *
     * @param  Result  $result
     * @param  bool  $sameRows  the rows on screen are the ones just sent, and stay
     */
    private function take(array $result, bool $sameRows = false): void
    {
        $gone = ! $result['ok'] && $result['draft'] === null && $result['message'] === AiPostDrafts::sentence('gone');
        if ($result['draft'] !== null) {
            $this->show($result['draft'], $sameRows, $sameRows || (! $result['ok'] && AiPostDrafts::state($result['draft']) === $this->seen), own: $result['ok']);
        } elseif ($gone) {
            $this->forget();
        }
        $this->answer($result);
    }

    /** @param  Result  $result */
    private function answer(array $result): void
    {
        $this->say($result['ok'] ? '' : $result['message']);
        $problem = $result['problem'];
        if ($problem === null) {
            return;
        }
        $values = ['limit' => number_format((int) $problem->limit, 0, ',', '.'), 'given' => number_format((int) $problem->given, 0, ',', '.')];
        $own = 'entries.write_ai.bad_'.str_replace('.', '_', $problem->field).'_'.$problem->fault->value;
        $text = Cast::string(__($own, $values));
        $text = $text === $own ? Cast::string(__('entries.write_ai.bad_'.$problem->fault->value, $values)) : $text;
        $row = $problem->row === null ? null : ($this->order[$problem->row] ?? null);
        $this->problem = ['field' => $problem->field, 'text' => $text, 'row' => $row];
        if (in_array($problem->field, ['notes', 'links', 'references'], true)) {
            $this->more = true;
        }
    }

    /**
     * Stand on a draft. One with no post may be that of another new post, open elsewhere, which the first save here
     * would take away: unless it is the one this panel stands on or has just started ($own), it is asked about first,
     * and what was typed in the brief stays.
     *
     * @param  DraftView  $view
     */
    private function show(array $view, bool $sameRows = false, bool $sameStep = false, bool $own = false): void
    {
        $here = $this->seen !== null && $this->seen['ulid'] === $view['ulid'] && ! $this->fresh;
        if (! $own && ! $here && ($this->ulid === null || $this->loose)) {
            $this->askAbout($view);

            return;
        }
        $this->asks = false;
        $this->fresh = false;
        $this->seoOnly = false;
        $this->refusal = '';
        $moved = $this->seen === null || $this->seen['ulid'] !== $view['ulid'] || $this->seen['run'] !== $view['run'];
        $this->saw($view);
        if ($view['titles'] === [] && $view['words_charged'] === 0) {
            // a draft that has just started: the choices made for the one before it do not count
            $this->pick = self::PARTS;
            $this->titleAt = '0';
        }
        if (! $sameStep) {
            $this->step = match (true) {
                $view['rows'] === [], $view['status'] === AiPostDraftStatus::Outlined->value => 'outline',
                $this->step === 'check' && $view['status'] === AiPostDraftStatus::Done->value => 'check',
                default => 'draft',
            };
        }
        if ($this->rows === [] || ($moved && ! $sameRows)) {
            $this->loadRows($view['rows']);
        }
    }

    /**
     * «Bạn có bản nháp từ lần trước»: known, but not stood on; nothing of the one before it stays, its rows included.
     * The person is at the brief, with what was typed in it.
     *
     * @param  DraftView  $view
     */
    private function askAbout(array $view): void
    {
        $this->saw($view);
        $this->loadRows([]);
        $this->dropCheck();
        $this->closeQuestion();
        $this->fresh = false;
        $this->asks = true;
        $this->step = 'brief';
    }

    /** @param  DraftView  $view */
    private function saw(array $view): void
    {
        $this->draft = $view;
        $state = AiPostDrafts::state($view);
        if ($state['ulid'] !== ($this->seen['ulid'] ?? null)) {
            $this->dropCheck();
        }
        if ($state !== $this->seen) {
            $this->forgetCheck();
            $this->queued = 0;
            $this->settling = 0;
            $this->ownSince = $state['run'];
        }
        if ($this->seen === null || $state['ulid'] !== $this->seen['ulid'] || $state['run'] !== $this->seen['run']) {
            // another run may hold other texts: none of them was handed over yet, and no question is about them
            $this->inserted = [];
            $this->inPage = false;
            $this->settled = [];
            $this->handed = null;
            $this->closeQuestion();
        }
        $this->seen = $state;
        $this->unfiled = $this->unfiled || $this->ulid === null;
    }

    /**
     * The person's draft for the post, read anew. A new post may have been saved while the answer that brought its
     * draft was still on its way: that save could not name the draft, so it goes to the post here (AiPostDrafts::tie).
     * Only the one this panel stands on: none that waits to be asked about, and none another is to be started over.
     * One that could not go to the post for a fault is still shown, and goes at the next look. Where another waits
     * instead (the answer to a start was lost, or another new post started over in it), it is that one, to be asked
     * about (show). A post that had a draft of its own is offered no other, and none is offered that the person has
     * just chosen not to go on with.
     *
     * @return DraftView|null
     */
    private function look(): ?array
    {
        $user = $this->user();
        $view = $this->drafts()->open($user, $this->entryId(), $this->locale);
        if ($view !== null || $this->ulid === null) {
            $this->unfiled = $this->unfiled && $this->ulid === null;

            return $view;
        }
        if (! $this->unfiled) {
            return null;
        }
        $entry = Entry::query()->where('ulid', $this->ulid)->first();
        if ($entry === null || Gate::forUser($user)->denies('update', $entry)) {
            return null;
        }
        if ($this->seen !== null && ! $this->asks && ! $this->fresh) {
            $this->drafts()->tie($user, $this->seen['ulid'], $entry, $this->locale);
            $view = $this->drafts()->open($user, $entry->id, $this->locale);
            if ($view !== null) {
                $this->unfiled = false;

                return $view;
            }
        }
        $waits = $this->drafts()->waiting($user, $this->locale);
        $this->unfiled = $waits !== null;   // none waits: one that comes later is another post's
        $this->loose = $waits !== null && ! ($this->fresh && $waits['ulid'] === ($this->seen['ulid'] ?? null));

        return $this->loose ? $waits : null;
    }

    /** The draft as it is now, whatever changed it: the person goes on with it. */
    private function reload(): void
    {
        $this->asks = false;
        $this->fresh = false;
        $view = $this->look();
        if ($view === null) {
            $this->forget();
            $this->say(AiPostDrafts::sentence('gone'));

            return;
        }
        $this->show($view);
        $this->bring();
    }

    /** There is no draft any more: back to the brief, with what was typed. */
    private function forget(): void
    {
        $this->draft = null;
        $this->seen = null;
        $this->unfiled = $this->ulid === null;
        $this->asks = false;
        $this->fresh = false;
        $this->queued = 0;
        $this->settling = 0;
        $this->inserted = [];
        $this->inPage = false;
        $this->settled = [];
        $this->handed = null;
        $this->dropCheck();
        $this->closeQuestion();
        $this->step = 'brief';
        $this->loadRows([]);
    }

    /**
     * The draft this panel stands on; null when it is gone, and when another came up to be asked about first.
     *
     * @return DraftView|null
     */
    private function draft(): ?array
    {
        if ($this->draft === null && $this->seen !== null && ! $this->asks) {
            $view = $this->look();
            if ($view !== null && AiPostDrafts::state($view) !== $this->seen) {
                $parted = AiPostDrafts::parted($this->seen, $view);
                $this->show($view);
                $this->say(AiPostDrafts::sentence($parted));
            }
            $this->draft = $view;
        }

        return $this->asks ? null : $this->draft;
    }

    /** Whether a person may write this post at all, as the card drawn instead of the brief. */
    private function refused(User $user): void
    {
        $code = $this->drafts()->refusal($user, $this->entryId(), $this->locale);
        $this->refusalText = $code !== null ? AiPostDrafts::sentence($code) : ($this->filingRefusal($user) ?? '');
        $this->refusal = match (true) {
            $code === 'plan' => 'plan',
            $this->refusalText !== '' => 'other',
            default => '',
        };
    }

    /** Why the post may not be written for the category the form holds (AiPostDrafts::filingRefusal); null when it may. */
    private function filingRefusal(User $user): ?string
    {
        $entry = $this->ulid === null || $this->category === null ? null : Entry::query()->where('ulid', $this->ulid)->first();
        if ($this->ulid !== null && $entry === null) {
            return null;   // filed as it is stored, or gone: refusal() answers for both
        }

        return $this->drafts()->filingRefusal($user, $entry, $this->category);
    }

    /** @return list<string> the steps the head may lead to from here */
    private function reachable(): array
    {
        if ($this->asks || $this->refusal !== '') {
            return [];
        }
        if ($this->seoOnly) {
            return ($this->seo['pair'] ?? null) === null ? ['brief'] : ['brief', 'draft'];
        }
        if ($this->seen === null) {
            return ['brief'];
        }
        $rest = ! $this->isActive();

        return match ($this->step) {
            'brief' => ['brief', $this->draftStep()],
            'outline' => $rest ? ['brief', 'outline'] : ['outline'],
            default => ! $rest ? ['draft'] : ['brief', ...($this->canEditOutline() ? ['outline'] : []), 'draft', ...($this->isFinished() ? ['check'] : [])],
        };
    }

    /** The step the draft stands at, told from $seen alone: an outline that is there was charged for. */
    private function draftStep(): string
    {
        return match (AiPostDraftStatus::tryFrom($this->seen['status'] ?? '')) {
            AiPostDraftStatus::OutlineQueued, AiPostDraftStatus::Outlining, AiPostDraftStatus::Outlined => 'outline',
            AiPostDraftStatus::Stopped, AiPostDraftStatus::Failed => ($this->seen['words_charged'] ?? 0) > 0 ? 'draft' : 'outline',
            default => 'draft',
        };
    }

    private function isActive(): bool
    {
        return AiPostDraftStatus::tryFrom($this->seen['status'] ?? '')?->isActive() === true;
    }

    private function say(string $notice): void
    {
        $this->notice = $notice;
        $this->told = false;
        $this->problem = null;
    }

    /** The post's id: null for one not saved yet, 0 (no post has it) for one that is gone or another website's. */
    private function entryId(): ?int
    {
        return $this->ulid === null ? null : Cast::int(Entry::query()->where('ulid', $this->ulid)->value('id'));
    }

    private function drafts(): AiPostDrafts
    {
        return app(AiPostDrafts::class);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
