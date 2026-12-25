<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Entries;

use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiTextOffer;
use App\Modules\Admin\Support\Ai\AiTextRuns;
use App\Modules\Admin\Support\Ai\AiTextStatus;
use App\Modules\Admin\Support\Ai\AiTextSubject;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Ai\AiWordsShort;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Livewire\Component;
use Symfony\Component\Uid\Ulid;

/**
 * The box «Nâng cấp bài viết / trang» for one saved entry and language: the jobs with their prices, the run, then
 * old and new text side by side. Every read and write goes through AiTextRuns, which asks who may in each call;
 * nothing here changes an entry or the form.
 *
 *  - The editor mounts it at the first press and hands over $answer (UpgradesTextWithAi): the offer worked out from
 *    the form's text and what its last start or insert came to. The browser cannot change it. The start and the
 *    insert are the editor's own methods, called from the view, as only the editor has the text.
 *  - $seen is the state of the run this person was last shown, and every action here goes to that run and number: a
 *    run that went on elsewhere is shown, never changed unseen.
 *  - A run goes on while the box is closed. It is polled only while the box is open and the run is under way, or was
 *    stopped while a part was being written: for as long as that part may come in and be charged, the box says so.
 *  - While the entry takes no text of AI (isRefused) the texts of a run are read and copied only: a run under way may
 *    be stopped, and nothing is started, run again, kept, given back or put in. `locked` is drawn with nothing to show.
 *
 * @phpstan-import-type View from AiTextRuns as RunView
 * @phpstan-import-type Upgrade from \App\Modules\Admin\Livewire\Concerns\UpgradesTextWithAi
 */
class AiTextUpgrade extends Component
{
    /** The session's list of ended runs that were shown to the person, each as its state; the newest SHOWN_ENDS. */
    private const string SHOWN = 'ai-upgrade-shown';

    private const int SHOWN_ENDS = 20;

    #[Reactive]
    public ?string $ulid = null;

    /** @var Upgrade */
    #[Reactive]
    public array $answer;

    #[Locked]
    public string $locale = 'vi';

    #[Locked]
    public string $type = 'post';

    #[Locked]
    public bool $atOnce = false;

    public bool $shown = false;

    /** @var array{ulid: string, run: int, status: string, words_charged: int}|null */
    #[Locked]
    public ?array $seen = null;

    /** The run of $seen ended while nobody saw it: before the box was opened, and not shown since. */
    #[Locked]
    public bool $back = false;

    /** Why the entry takes no text of AI, as a code; '' when it does. */
    #[Locked]
    public string $refusal = '';

    /** Why the last action on the run was not done, as a sentence. */
    #[Locked]
    public string $notice = '';

    /** How many jobs of the run have nothing left to wait for. */
    #[Locked]
    public int $ended = 0;

    /** The part being written when the run was stopped may still come in, and is charged then. */
    #[Locked]
    public bool $coming = false;

    /** A stopped run that wrote nothing is not shown: the jobs are chosen anew. */
    #[Locked]
    public bool $dropped = false;

    /** @var RunView|null the run as this request read it */
    private ?array $view = null;

    #[On('ai-upgrade-open')]
    public function open(): void
    {
        $this->notice = '';
        $this->askRefusal();
        $view = $this->look();
        $this->dropped = ! $this->coming;
        $this->back = $view !== null && $view['status'] === AiTextStatus::Done->value && $this->answer['there'] === [] && ! in_array(self::mark($view), self::shownEnds(), true);
        $this->shown = true;
        $this->lookAnew($view);
    }

    /** The editor answered: a run began, or why not; the box draws what there is now. */
    #[On('ai-upgrade-answered')]
    public function answered(): void
    {
        $this->notice = '';
        $this->back = false;
        $this->lookAnew($this->look());
    }

    /** The kept texts are in the form. */
    #[On('ai-upgrade-put')]
    public function shut(): void
    {
        $this->shown = false;
        $this->notice = '';
    }

    public function poll(): void
    {
        if (! $this->shown || (! $this->isBusy() && ! $this->coming)) {
            $this->skipRender();

            return;
        }
        $was = [$this->seen, $this->ended, $this->coming];
        $this->look();
        if ([$this->seen, $this->ended, $this->coming] !== $was) {
            $this->landed();
        } else {
            $this->skipRender();
        }
    }

    /** What waits is never asked and costs nothing; the part under way still comes in and is charged (AiTextRuns::stop). */
    public function stop(): void
    {
        $this->settle(fn (array $seen): array => $this->runs()->stop($this->user(), $seen['ulid'], $seen['run']));
        if ($this->notice === '' && $this->view !== null && $this->view['status'] === AiTextStatus::Stopped->value) {
            $this->dropped = ! $this->coming && self::isBare($this->view);
            $this->dispatch('bs-toast', text: Cast::string(__('entries.upgrade_ai.toast_'.($this->coming ? 'coming' : ($this->dropped ? 'unqueued' : 'stopped')))));
        }
        $this->landed();
    }

    /** «Chạy lại»: what failed or was left of one job. Not while a part of the stopped run comes in: it would be dropped. */
    public function again(mixed $job): void
    {
        if (is_string($job) && ! $this->coming && ! $this->askRefusal()) {
            $this->settle(fn (array $seen): array => $this->runs()->again($this->user(), $seen['ulid'], $seen['run'], $job), $job);
        }
    }

    /** «Giữ chữ mới» or «Trả lại chữ cũ» of one change. No word is charged or returned. */
    public function keep(mixed $change, mixed $kept): void
    {
        $change = is_int($change) ? (string) $change : $change;
        if (is_string($change) && ctype_digit($change) && is_bool($kept) && ! $this->askRefusal()) {
            $this->settle(fn (array $seen): array => $this->runs()->keep($this->user(), $seen['ulid'], $seen['run'], $change, $kept));
        }
    }

    public function render(): View
    {
        $view = $this->shown ? ($this->view ?? $this->look()) : null;
        $state = app(AiWordQuota::class)->state(...);
        $quota = $this->shown ? $state() : null;
        $refused = $this->isRefused();
        $step = match (true) {
            ! $this->shown => 'shut',   // nothing is read of a run that goes on behind a closed box
            $this->isBusy() => 'run',
            $refused => $view !== null && ($this->coming || $view['changes'] !== []) ? 'done' : 'locked',
            $view === null || (! $this->coming && ($this->isSettled($view) || ($this->dropped && $view['status'] === AiTextStatus::Stopped->value && self::isBare($view)))) => 'pick',
            default => 'done',
        };
        if ($step === 'done' && $view !== null) {
            session()->put(self::SHOWN, array_slice([...array_diff(self::shownEnds(), [self::mark($view)]), self::mark($view)], -self::SHOWN_ENDS));
        }
        $reads = $refused && in_array($step, ['run', 'done'], true);
        $mayBuy = $quota !== null && AiWordsShort::mayBuy();
        // the editor's word is about the run it looked at: a place in the list is another text in the next run
        $told = $view !== null && AiPostDrafts::isAt($this->answer['state'], $view);

        return view('admin::livewire.entries.ai-text-upgrade', [
            'step' => $step,
            'reads' => $reads,
            // the stored entry takes no more, so the next step ends the run; one refused for the unsaved form goes on
            'ends' => $reads && $step === 'run' && ($this->refusal !== '' || $this->runs()->refusal($this->user(), $this->subject()) !== null),
            'view' => $view,
            'noun' => AiTextOffer::noun($this->type),
            'clash' => $told ? $this->answer['clash'] : [],
            'there' => $told ? $this->answer['there'] : [],
            'left' => $quota['left'] ?? 0,
            'quota' => $quota === null ? null : AiWordQuota::labels($quota),
            'mayBuy' => $mayBuy,
            'plansUrl' => $mayBuy && Gate::allows('settings.manage') ? route('admin.settings.plan-usage').'#pu-plans' : null,
            'said' => match (true) {
                $step === 'locked' => '',
                $this->notice !== '' => $this->notice,
                $reads => '',   // the box says why itself
                $this->answer['code'] === 'one' && $step === 'run' => '',   // refused because this very run is under way: it is on the screen
                default => $this->answer['said'],
            },
            'polls' => $step === 'run' || ($step === 'done' && $this->coming),
            'why' => match (true) {
                $this->refusal !== '' => AiTextOffer::sentence($this->refusal, $this->type),
                $refused => $this->answer['said'],
                default => '',
            },
            // refused, the one reason is why; what the run rested on may ask for a press that is not there
            'rested' => $reads || $view === null || $view['error'] === '' ? '' : AiTextOffer::sentence($view['error'] === 'quota' ? 'quota_run' : $view['error'], $this->type),
            'startedAt' => $view === null || ! $this->back || $reads ? null : self::startedAt($view['ulid']),
        ]);
    }

    /** @param  callable(array{ulid: string, run: int, status: string, words_charged: int}): array{ok: bool, code: string, run: RunView|null, ...}  $do */
    private function settle(callable $do, string $job = ''): void
    {
        if ($this->seen === null) {
            return;
        }
        $result = $do($this->seen);
        $need = $result['code'] === 'quota' ? (array_column($result['run']['jobs'] ?? [], 'rest', 'key')[$job] ?? 0) : 0;
        $this->notice = $result['ok'] ? '' : AiTextOffer::sentence($result['code'], $this->type, $need, $job);
        if ($result['run'] === null) {
            $this->look();
        } else {
            $this->stand($result['run']);
        }
        if ($result['code'] === 'changed') {
            $this->landed();   // another run than the one the editor looked at
        }
    }

    /** @return RunView|null */
    private function look(): ?array
    {
        $had = $this->seen !== null;
        $this->stand($this->runs()->open($this->user(), $this->subject()));
        if ($had && $this->view === null) {
            $this->askRefusal();   // its text is no longer theirs to edit
        }

        return $this->view;
    }

    /** Whether the entry takes no text of AI: what this box was told when it last asked, or the editor of its form. */
    private function isRefused(): bool
    {
        return $this->refusal !== '' || $this->answer['code'] === 'no';
    }

    /** isRefused(), asked as it is now. */
    private function askRefusal(): bool
    {
        $this->refusal = $this->runs()->refusal($this->user(), $this->subject()) ?? '';

        return $this->isRefused();
    }

    /** @param  RunView|null  $view */
    private function stand(?array $view): void
    {
        $this->view = $view;
        $this->seen = $view === null ? null : AiTextRuns::state($view);
        $this->ended = count(array_filter($view['jobs'] ?? [], static fn (array $job): bool => $job['state'] !== 'waits'));
        $this->coming = array_any($view['jobs'] ?? [], static fn (array $job): bool => $job['coming']);
    }

    /** @param  RunView|null  $view */
    private function lookAnew(?array $view): void
    {
        if ($view !== null && ! AiPostDrafts::isAt($this->answer['state'], $view)) {
            $this->landed();   // it went on since the editor looked
        }
    }

    /** What the run brought is held against the form, once nothing is under way. */
    private function landed(): void
    {
        if ($this->seen !== null && ! $this->isBusy()) {
            $this->dispatch('ai-upgrade-landed');
        }
    }

    /**
     * Whether the editor's word that nothing of the run waits for the person is about the run as it is now.
     *
     * @param  RunView  $view
     */
    private function isSettled(array $view): bool
    {
        return $this->answer['settled'] && AiPostDrafts::isAt($this->answer['state'], $view);
    }

    /** @return list<string> */
    private static function shownEnds(): array
    {
        return array_values(array_filter(Cast::arr(session()->get(self::SHOWN)), is_string(...)));
    }

    /** @param  RunView  $view */
    private static function mark(array $view): string
    {
        return implode(':', AiTextRuns::state($view));
    }

    /** When the run began, on the website's clock; with its day when that is not today. */
    private static function startedAt(string $ulid): ?string
    {
        $time = app(SiteTime::class);
        $at = $time->forDisplay(Ulid::fromString($ulid)->getDateTime());

        return $at?->format($at->isSameDay($time->now()) ? 'H:i' : 'H:i d/m/Y');
    }

    /**
     * Whether the run has written nothing.
     *
     * @param  RunView  $view
     */
    private static function isBare(array $view): bool
    {
        return $view['words_charged'] === 0 && $view['changes'] === [];
    }

    private function isBusy(): bool
    {
        return AiTextStatus::tryFrom($this->seen['status'] ?? '')?->isActive() === true;
    }

    /** The entry on this website; 0 (no entry has it) for one that is gone or another website's. */
    private function subject(): AiTextSubject
    {
        return AiTextSubject::entry($this->ulid === null ? 0 : Cast::int(Entry::query()->where('ulid', $this->ulid)->value('id')), $this->locale);
    }

    private function runs(): AiTextRuns
    {
        return app(AiTextRuns::class);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
