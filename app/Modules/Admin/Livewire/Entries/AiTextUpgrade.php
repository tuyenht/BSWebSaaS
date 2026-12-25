<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Entries;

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
 *  - A run goes on while the box is closed. It is polled only while it is under way and the box is open.
 *
 * @phpstan-import-type View from AiTextRuns as RunView
 * @phpstan-import-type Upgrade from \App\Modules\Admin\Livewire\Concerns\UpgradesTextWithAi
 */
class AiTextUpgrade extends Component
{
    #[Reactive]
    public ?string $ulid = null;

    /** @var Upgrade */
    #[Reactive]
    public array $answer = [];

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

    /** The run of $seen had ended before the box was opened. */
    #[Locked]
    public bool $back = false;

    /** Why the entry takes no text of AI, as a code; '' when it does. */
    #[Locked]
    public string $refusal = '';

    /** Why the last action on the run was not done, as a code. */
    #[Locked]
    public string $notice = '';

    /** @var RunView|null the run as this request read it */
    private ?array $view = null;

    #[On('ai-upgrade-open')]
    public function open(): void
    {
        $this->notice = '';
        $this->refusal = $this->runs()->refusal($this->user(), $this->subject()) ?? '';
        $this->look();
        $this->back = $this->view !== null && $this->view['status'] === AiTextStatus::Done->value && $this->answer['there'] === [];
        $this->shown = true;
    }

    /** The editor answered: a run began, or why not; the box draws what there is now. */
    #[On('ai-upgrade-answered')]
    public function answered(): void
    {
        $this->notice = '';
        $this->back = false;
        $this->look();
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
        $was = $this->seen;
        if (! $this->shown || ! $this->isBusy()) {
            $this->skipRender();

            return;
        }
        $jobs = $this->look()['jobs'] ?? null;
        if (! $this->isBusy()) {
            $this->dispatch('ai-upgrade-landed');
        } elseif ($jobs !== null && $this->seen === $was) {
            $this->skipRender();
        }
    }

    /** What waits is never asked and costs nothing; the part under way still comes in and is charged (AiTextRuns::stop). */
    public function stop(): void
    {
        $this->settle(fn (array $seen): array => $this->runs()->stop($this->user(), $seen['ulid'], $seen['run']));
        if (! $this->isBusy()) {
            $this->dispatch('ai-upgrade-landed');
        }
    }

    /** «Chạy lại»: what failed or was left of one job. */
    public function again(mixed $job): void
    {
        if (is_string($job) && in_array($job, array_column($this->look()['jobs'] ?? [], 'key'), true)) {
            $this->settle(fn (array $seen): array => $this->runs()->again($this->user(), $seen['ulid'], $seen['run'], $job));
        }
    }

    /** «Giữ chữ mới» or «Trả lại chữ cũ» of one change. No word is charged or returned. */
    public function keep(mixed $change, mixed $kept): void
    {
        $change = is_int($change) ? (string) $change : $change;
        if (is_string($change) && ctype_digit($change) && is_bool($kept)) {
            $this->settle(fn (array $seen): array => $this->runs()->keep($this->user(), $seen['ulid'], $seen['run'], $change, $kept));
        }
    }

    public function render(): View
    {
        $view = $this->shown ? ($this->view ?? $this->look()) : null;
        $state = app(AiWordQuota::class)->state(...);
        $quota = $this->shown ? $state() : null;
        $step = match (true) {
            $this->refusal !== '' => 'locked',
            $view === null || ($this->answer['settled'] && ! $this->isBusy()) => 'pick',
            $this->isBusy() => 'run',
            default => 'done',
        };
        $code = $this->notice !== '' ? $this->notice : $this->answer['code'];
        $job = $this->answer['job'];
        $mayBuy = $quota !== null && AiWordsShort::mayBuy();

        return view('admin::livewire.entries.ai-text-upgrade', [
            'step' => $step,
            'view' => $view,
            'noun' => AiTextOffer::noun($this->type),
            'left' => $quota['left'] ?? 0,
            'quota' => $quota === null ? null : AiWordQuota::labels($quota),
            'mayBuy' => $mayBuy,
            'plansUrl' => $mayBuy && Gate::allows('settings.manage') ? route('admin.settings.plan-usage') : null,
            'said' => ! $this->shown || $code === '' || ($code === 'one' && $step === 'run') ? '' : AiTextOffer::sentence($code, $this->type, $this->answer['offer']['jobs'][$job]['most'] ?? 0),
            'why' => $this->refusal === '' ? '' : AiTextOffer::sentence($this->refusal, $this->type),
            'rested' => $view === null || $view['error'] === '' ? '' : AiTextOffer::sentence($view['error'] === 'quota' ? 'quota_run' : $view['error'], $this->type),
            'startedAt' => $view === null || ! $this->back ? null : app(SiteTime::class)->forDisplay(Ulid::fromString($view['ulid'])->getDateTime())?->format('H:i'),
        ]);
    }

    /** @param  callable(array{ulid: string, run: int, status: string, words_charged: int}): array{ok: bool, code: string, run: RunView|null, ...}  $do */
    private function settle(callable $do): void
    {
        if ($this->seen === null) {
            return;
        }
        $result = $do($this->seen);
        $this->notice = $result['ok'] ? '' : $result['code'];
        if ($result['run'] === null) {
            $this->look();
        } else {
            $this->stand($result['run']);
        }
    }

    /** @return RunView|null */
    private function look(): ?array
    {
        $this->stand($this->runs()->open($this->user(), $this->subject()));

        return $this->view;
    }

    /** @param  RunView|null  $view */
    private function stand(?array $view): void
    {
        $this->view = $view;
        $this->seen = $view === null ? null : AiTextRuns::state($view);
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
