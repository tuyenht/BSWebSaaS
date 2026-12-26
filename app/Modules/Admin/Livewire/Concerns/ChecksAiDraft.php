<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Admin\Support\Ai\AiDraftCheck;
use App\Modules\Admin\Support\Ai\AiDraftForm;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiPostDraftStatus;
use App\Modules\Admin\Support\Ai\AiTextRuns;
use App\Modules\Admin\Support\Ai\AiTextStatus;
use App\Modules\Admin\Support\Ai\AiTextSubject;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\TurnstileHosts;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Theme\Theming\SiteSeo;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Reactive;

/**
 * The checks of a finished draft in the writing panel: «Bảng kiểm & tự chỉnh» beside the draft, and the step
 * «Kiểm định». What is checked, what a fix costs and who may start one is AiDraftCheck's; AiTextRuns keeps the runs.
 *
 *  - Words are spent by a press only, at the price drawn beside it. A press names $checked['mark'], which stands for
 *    the draft, its text, the run and every price as they were drawn: at any other mark, or over a draft that moved on
 *    since, nothing starts.
 *  - A text of a run is paid for when it comes in, and reaches the draft only by bring(): as the draft is opened,
 *    when a run rests, after a stop and again once its last part has landed, and before anything goes into the post.
 *    A text that could not go in stays on the screen.
 *  - The whole text is read once for a drawing (checkView), and not at all by a poll that finds nothing new.
 *  - Nothing here writes to the post. What belongs in a field of the form is handed to the editor (putAiTidy).
 *
 * @phpstan-import-type View from AiDraftCheck as CheckView
 * @phpstan-import-type Applied from AiDraftCheck
 */
trait ChecksAiDraft
{
    /** @var list<string> the steps that show a finished draft */
    private const array DRAFT_STEPS = ['draft', 'check'];

    /** @var array<string, mixed> what the post's form holds that a draft does not (PutsAiDraftIntoForm::aiPageFacts) */
    #[Reactive]
    public array $page = [];

    /**
     * What was last drawn of the checks. print: the text they are of; busy: '' · run · coming; asking: the free question waits for its answer; saw and
     * reading: the runs' states, handed back as they came; prices: what may be started, by name.
     *
     * @var array{mark: string, run: int, print: string, busy: string, asking: bool, saw: array<string, mixed>|null, reading: array<string, mixed>|null, prices: array<string, array{keys: list<string>, most: int}>}|null
     */
    #[Locked]
    public ?array $checked = null;

    /** The mark of the last press that counted: a second click of the same press is passed over in silence. */
    #[Locked]
    public string $pressedAt = '';

    /** @var array<string, string> each run as the last poll found it */
    #[Locked]
    public array $polled = [];

    /** Why paid texts could not be put into the draft, as a code. */
    #[Locked]
    public string $unapplied = '';

    /** @var array<array-key, string> why single texts were left out, by their key */
    #[Locked]
    public array $leftOut = [];

    /** Why the free question was not asked, as a code. */
    #[Locked]
    public string $unasked = '';

    /** @var CheckView|null */
    private ?array $check = null;

    private bool $checkRead = false;

    /** Whether bring() ran in this request. */
    private bool $brought = false;

    /** «Kiểm định chất lượng»: the step opens, and the one free question is asked if it was not asked of this text yet. */
    public function openCheck(mixed $at = null): void
    {
        if ($this->step !== 'draft' || ! $this->shown || $this->asks || ! $this->isFinished()) {
            return;
        }
        if (! $this->isShown($at)) {
            $this->say(AiPostDrafts::sentence(AiPostDrafts::parted(is_array($at) ? $at : null, $this->seen)));

            return;
        }
        $this->goTo('check');
        if ($this->step === 'check' && ($this->checkView()['reading']['state'] ?? '') === 'unasked') {
            $this->askModel();
        }
    }

    /** «Xem lại»: the free question once more. */
    public function readAgain(mixed $mark = null): void
    {
        if ($this->isPress($mark)) {
            $this->askModel();
        }
    }

    /** Start the fix $name, or those of one of the two buttons for all (`all`, `all_lines`), at the price drawn. */
    public function fix(string $name, mixed $mark = null): void
    {
        $checked = $this->checked;
        if (! $this->isPress($mark) || $checked === null || $this->seen === null) {
            return;
        }
        $price = $checked['prices'][$name] ?? null;
        if ($price === null || $checked['busy'] !== '') {
            return;
        }
        $why = $this->filingRefusal($this->user());
        if ($why !== null) {
            $this->say($why);

            return;
        }
        $answer = $this->checks()->start($this->user(), $this->seen['ulid'], $price['keys'], $price['most'], $checked['print'], $checked['saw']);
        $this->forgetCheck();
        if ($answer['ok']) {
            $this->leftOut = [];
            $this->unapplied = '';
        } elseif ($answer['code'] === 'unapplied' && $this->bring()) {
            $this->say(Cast::string(__('entries.ai_check.fix_held')));

            return;
        }
        $this->say($answer['ok'] ? '' : AiDraftCheck::sentence($answer['code'], $price['most']));
    }

    /** What waits is never asked and costs nothing; the part under way still comes in and is charged (AiTextRuns::stop). */
    public function stopFix(): void
    {
        $saw = $this->checked['saw'] ?? null;
        if (! $this->isAtDraft() || $saw === null || ($this->checked['busy'] ?? '') !== 'run') {
            return;
        }
        $answer = $this->runs()->stop($this->user(), Cast::string($saw['ulid'] ?? ''), Cast::int($saw['run'] ?? 0));
        $this->polled = [];
        $this->forgetCheck();
        $this->bring();
        $this->say($answer['ok'] ? '' : AiDraftCheck::sentence($answer['code']));
    }

    /** «Trả lại chữ cũ» of one fix. No word is given back. */
    public function undoFix(string $key, mixed $mark = null): void
    {
        $this->settle($key, $mark, false);
    }

    /** «Giữ chữ mới» of a fix whose texts were taken out, or never went in. No word is charged. */
    public function useFix(string $key, mixed $mark = null): void
    {
        $this->settle($key, $mark, true);
    }

    /** «Thử lại»: the paid texts that could not go into the draft. */
    public function bringAgain(mixed $mark = null): void
    {
        if ($this->isPress($mark)) {
            $this->say('');
            $this->bring();
        }
    }

    /** What code puts right for free: in the draft, or, where the form holds the text, by the editor. */
    public function tidy(string $line, mixed $mark = null): void
    {
        if (! in_array($line, [AiDraftCheck::DESCRIPTION, AiDraftCheck::ADDRESS], true) || ! $this->isPress($mark) || $this->checked === null || $this->seen === null) {
            return;
        }
        $done = $this->checks()->tidy($this->user(), $this->seen['ulid'], $this->checked['run'], $line, $this->checkForm());
        $this->forgetCheck();
        $this->say($done['ok'] ? '' : AiDraftCheck::sentence($done['code']));
        if ($done['ok'] && $done['stored']) {
            $this->reread();
        } elseif ($done['ok']) {
            $this->dispatch('ai-writer-tidy', line: $line, was: $done['was'], now: $done['now']);
        }
    }

    /** @param  bool  $kept  put the texts in; false: take them out */
    private function settle(string $key, mixed $mark, bool $kept): void
    {
        $saw = $this->checked['saw'] ?? null;
        if (! $this->isPress($mark) || $saw === null || $this->seen === null || ($this->checked['busy'] ?? '') !== '') {
            return;
        }
        $done = $kept ? $this->checks()->apply($this->user(), $this->seen['ulid'], $saw, $key) : $this->checks()->undo($this->user(), $this->seen['ulid'], $saw, $key);
        $this->reread();
        $this->say(match (true) {
            ! $done['ok'] => AiDraftCheck::sentence($done['code']),
            $done['left'] !== [] => AiDraftCheck::leftSentence($done['left'][0]['why'], ! $kept),
            default => '',
        });
        if ($done['ok']) {
            $this->unapplied = '';
            $this->leftOut = $kept ? self::whys($done) + $this->leftOut : [];
        }
    }

    private function askModel(): void
    {
        $view = $this->checkView();
        $reading = $view['reading'] ?? null;
        // a text about to change is not asked about: the answer would be about the one before
        if ($view === null || $reading === null || ! $reading['may_ask'] || $this->seen === null || ($view['fixes'] !== null && ($view['fixes']['coming'] || self::isRunning($view['fixes']['status'])))) {
            return;
        }
        $answer = $this->checks()->ask($this->user(), $this->seen['ulid'], $reading['saw']);
        $this->unasked = $answer['ok'] ? '' : $answer['code'];
        $this->forgetCheck();
    }

    /**
     * Put the paid texts of a run at rest into the draft. A run or a draft that moved on in between is read again once;
     * any other refusal is kept, and the texts with it. True once they are in: the draft is another one than was drawn.
     */
    private function bring(): bool
    {
        $this->brought = true;
        if (! $this->isAtDraft()) {
            return false;
        }
        $this->unapplied = '';
        for ($try = 0; $try < 2; $try++) {
            $fixes = $this->checkView()['fixes'] ?? null;
            if ($fixes === null || $fixes['to_apply'] === 0 || self::isRunning($fixes['status']) || $this->seen === null) {
                return false;
            }
            $done = $this->checks()->apply($this->user(), $this->seen['ulid'], $fixes['saw']);
            $this->reread();
            if ($done['ok']) {
                $this->leftOut = self::whys($done);

                return true;
            }
            $this->unapplied = $done['code'];
            if ($done['code'] !== 'changed') {
                return false;
            }
        }

        return false;
    }

    /**
     * Before anything is drawn: a fix that was under way at the last drawing may rest by now, whatever was pressed since,
     * and nothing asks for it once it is drawn at rest. A closing question that stood only because of it goes away.
     */
    private function followRun(): void
    {
        if (($this->checked['busy'] ?? '') === '') {
            return;
        }
        if (! $this->brought) {
            $this->bring();
        }
        if (! $this->isAtRest()) {
            return;
        }
        if (in_array($this->notice, [__('entries.ai_check.insert_running'), __('entries.ai_check.insert_coming')], true)) {
            $this->say('');
        }
        if ($this->ask === 'close' && ($this->inserted !== [] || $this->inPage || $this->mainAct() === 'close')) {
            $this->closeQuestion();
        }
    }

    /** Whether no fix of the draft is at work and no part of one is still to come. */
    private function isAtRest(): bool
    {
        $fixes = $this->checkView()['fixes'] ?? null;

        return $fixes === null || (! $fixes['coming'] && ! self::isRunning($fixes['status']));
    }

    /**
     * Whether the draft holds all that was paid for it, so that it may go into the post; if not, why is said. Texts that
     * come in only now were never on the screen: they are drawn first, and the next press puts them into the post.
     */
    private function isBrought(): bool
    {
        if (! $this->isFinished()) {
            return true;
        }
        $moved = $this->bring();
        $fixes = $this->checkView()['fixes'] ?? null;
        $why = match (true) {
            $fixes !== null && self::isRunning($fixes['status']) => Cast::string(__('entries.ai_check.insert_running')),
            $fixes !== null && $fixes['coming'] => Cast::string(__('entries.ai_check.insert_coming')),
            $moved => Cast::string(__('entries.ai_check.fixed_now')),
            $fixes === null => '',
            $fixes['to_apply'] > 0 => $this->unapplied === '' ? AiDraftCheck::sentence('unapplied') : AiDraftCheck::sentence($this->unapplied),
            default => '',
        };
        if ($why !== '') {
            $this->say($why);
        }

        return $why === '';
    }

    /** Whether the poll is about a fix or the question, not about the writing. */
    private function isWatching(): bool
    {
        return $this->isAtDraft() && $this->checked !== null && ($this->checked['busy'] !== '' || $this->checked['asking']);
    }

    /** Read the runs alone; the text is read again, and drawn, only when one of them moved on. */
    private function pollCheck(): void
    {
        $seen = $this->seen;
        // the number of the draft is for the run's own rights; AiTextRuns asks whose it is
        $draft = $seen === null ? null : AiPostDraft::query()->where('user_id', $this->user()->id)->where('ulid', $seen['ulid'])->first(['id', 'site_id', 'ulid', 'locale']);
        $polled = [];
        foreach ([AiTextRun::EDIT => ($this->checked['busy'] ?? '') !== '', AiTextRun::CHECK => $this->checked['asking'] ?? false] as $kind => $watched) {
            if ($watched) {
                $run = $draft === null ? null : $this->runs()->open($this->user(), AiTextSubject::draft($draft->id, $draft->ulid, $draft->locale), $kind);
                $polled[$kind] = $run === null ? 'none' : md5((string) json_encode([AiTextRuns::state($run), array_map(static fn (array $job): array => [$job['state'], $job['coming']], $run['jobs'])]));
            }
        }
        if ($draft !== null && $polled === $this->polled) {
            $this->skipRender();

            return;
        }
        $this->polled = $polled;
        $wasBusy = ($this->checked['busy'] ?? '') !== '';
        $this->bring();
        if ($wasBusy && $this->isAtRest()) {
            $this->say('');   // «not while AI is fixing» no longer holds
        }
    }

    /** The draft anew after its texts changed here; the person stays at their step. */
    private function reread(): void
    {
        $ulid = $this->seen['ulid'] ?? null;
        $this->draft = null;
        $this->forgetCheck();
        $view = $this->look();
        if ($view === null) {
            $this->forget();
            $this->say(AiPostDrafts::sentence('gone'));

            return;
        }
        $this->show($view, sameStep: $view['ulid'] === $ulid, own: $view['ulid'] === $ulid);
    }

    /**
     * The checks of the draft as it is now, read once; null while there is no finished draft to check.
     *
     * @return CheckView|null
     */
    private function checkView(): ?array
    {
        if (! $this->checkRead) {
            $this->checkRead = true;
            $this->check = $this->isAtDraft() && $this->seen !== null ? $this->checks()->view($this->user(), $this->seen['ulid'], $this->checkForm()) : null;
        }

        return $this->check;
    }

    private function forgetCheck(): void
    {
        $this->check = null;
        $this->checkRead = false;
    }

    /** No draft stands here any more: nothing of its checks stays. */
    private function dropCheck(): void
    {
        $this->forgetCheck();
        $this->checked = null;
        $this->polled = [];
        $this->leftOut = [];
        [$this->unapplied, $this->unasked, $this->pressedAt] = ['', '', ''];
    }

    /**
     * What both views of the checks show, and what a press on them names from here on.
     *
     * @return array<string, mixed>
     */
    private function checkData(): array
    {
        $view = $this->checkView();
        if ($view === null || $this->seen === null) {
            $this->checked = null;

            return ['check' => null];
        }
        $fixes = $view['fixes'];
        $prices = [];
        foreach ([...$view['criteria'], ...$view['lines']] as $one) {
            if ($one['fix']['by'] === 'ai') {
                $prices[$one['fix']['key']] = ['keys' => [$one['fix']['key']], 'most' => $one['fix']['most']];
            }
        }
        foreach (['all', 'all_lines'] as $name) {
            if ($view[$name]['keys'] !== []) {
                $prices[$name] = $view[$name];
            }
        }
        $busy = match (true) {
            $fixes === null => '',
            self::isRunning($fixes['status']) => 'run',
            $fixes['coming'] => 'coming',
            default => '',
        };
        $checked = [
            'run' => $view['run'], 'print' => $view['print'], 'busy' => $busy, 'asking' => ($view['reading']['state'] ?? '') === 'looking',
            'saw' => $fixes['saw'] ?? null, 'reading' => $view['reading']['saw'] ?? null, 'prices' => $prices,
        ];
        $this->checked = ['mark' => md5((string) json_encode([$this->seen, $checked])), ...$checked];
        $changes = collect([...$view['criteria'], ...$view['lines']])->flatMap(static fn (array $one): array => array_map(static fn (array $change): array => [...$change, 'work' => $one['work'], 'of' => $one['label']], $one['changes']))->unique('key');

        return [
            'check' => $view,
            'busyFix' => $busy,
            // paid texts that are not in the draft and that nobody took out
            'waiting' => $fixes === null || $busy === 'run' ? [] : $changes->filter(static fn (array $change): bool => $change['kept'] && ! $change['stands']
                && ($fixes['to_apply'] > 0 || in_array($change['key'], $fixes['left'], true)))->values()->all(),
            'whyWaiting' => $this->unapplied === '' ? '' : AiDraftCheck::sentence($this->unapplied),
            'whyLeft' => $this->leftOut,
            'whyUnasked' => $this->unasked === '' ? '' : AiDraftCheck::sentence($this->unasked),
            // the next run takes the place of this one: its texts, used or not, are gone then
            'endsRun' => $changes->isNotEmpty(),
            'afterPublish' => $this->step === 'check' ? $this->afterPublish() : [],
        ];
    }

    /**
     * What the platform does for a published post on this website as it is set up now; the texts' keys. IndexNow is told
     * only for a website on its own domain that search engines may read (Storefront\IndexNow\AnnounceSitePages).
     *
     * @return list<string>
     */
    private function afterPublish(): array
    {
        $seo = app(SiteSeo::class);
        $address = app(SiteDirectory::class)->addressInService(app(CurrentSite::class)->id());
        $told = Cast::bool(config('services.indexnow.enabled')) && $address !== null && $address['own'] && ! TurnstileHosts::covers($address['host']) && $seo->indexable();

        return array_values(array_filter([
            match (true) {
                $told && $seo->sitemapOn() => 'index_both',
                $told => 'index_now',
                $seo->sitemapOn() => 'index_sitemap',
                default => '',
            },
            'robots',
            // the `static` driver sends every picture as it was uploaded (MediaUrlResolver)
            config('media.driver') === 'static' ? '' : 'pictures',
        ]));
    }

    /** Whether a press on the checks counts: made at what is drawn now. A second click of one that counted is not told off. */
    private function isPress(mixed $mark): bool
    {
        if (! $this->isAtDraft() || $this->checked === null || ! is_string($mark) || $mark === '') {
            return false;
        }
        if ($mark === $this->checked['mark']) {
            $this->pressedAt = $mark;
            $this->checked['mark'] = '';   // one press, one act; the next drawing gives a new one

            return true;
        }
        if ($mark !== $this->pressedAt && $this->checked['busy'] === '') {
            $this->say(AiDraftCheck::sentence('changed'));
        }

        return false;
    }

    private function isAtDraft(): bool
    {
        return $this->shown && ! $this->asks && in_array($this->step, self::DRAFT_STEPS, true) && $this->isFinished();
    }

    private function isFinished(): bool
    {
        return ($this->seen['status'] ?? '') === AiPostDraftStatus::Done->value;
    }

    private static function isRunning(string $status): bool
    {
        return AiTextStatus::tryFrom($status)?->isActive() === true;
    }

    /**
     * @param  Applied  $done
     * @return array<array-key, string>
     */
    private static function whys(array $done): array
    {
        return array_column($done['left'], 'why', 'key');
    }

    private function checkForm(): AiDraftForm
    {
        $page = $this->page;

        return new AiDraftForm(
            ctype_digit($this->titleAt) ? (int) $this->titleAt : 0,
            Cast::string($page['seoTitle'] ?? ''), Cast::string($page['seoDescription'] ?? ''), Cast::string($page['address'] ?? ''),
            Cast::int($page['pictures'] ?? 0), isset($page['cover']) ? Cast::string($page['cover']) : null,
        );
    }

    private function checks(): AiDraftCheck
    {
        return app(AiDraftCheck::class);
    }

    private function runs(): AiTextRuns
    {
        return app(AiTextRuns::class);
    }
}
