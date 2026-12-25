<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Ai\AiEntryRights;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiTextOffer;
use App\Modules\Admin\Support\Ai\AiTextRuns;
use App\Modules\Admin\Support\Ai\AiTextSource;
use App\Modules\Admin\Support\Ai\AiTextSubject;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * «Nâng cấp bài viết / trang» in the post and page editor: the button's way into its box (AiTextUpgrade, mounted
 * at the first press), and the three moments that need the text as the form holds it now, unsaved typing included:
 * the offer with its prices, the start of a run, and the kept texts put into the form.
 *
 *  - The box names a run, its number, job keys and the state it was shown, never a text or a price. The offer is
 *    worked out here from the form (AiTextOffer) and handed over as a prop the browser cannot change; a start
 *    works it out again, and starts nothing when the text is another one than the one priced.
 *  - Only the form changes; the person's save stores it. AiTextRuns::take decides what goes in, so a passage typed
 *    over since the run began stays. A kept text goes in once, and one given back after it went in is taken out
 *    again as long as the body still stands as it was put.
 *  - The way back is the writer's: «Hoàn tác bản AI» at the body (PutsAiDraftIntoForm), to what stood before the box.
 *    An AI text of the writer that stood there keeps its own way back under it.
 *  - After «Xong» the box offers the jobs again, for exactly the state of the run that was closed (`passed`): a part
 *    that lands and is charged later is shown first, and so is the run when its texts leave the form as a whole
 *    (showUpgradeAgain) or when one is gone from it, taken back or deleted: the two look the same, and a text paid
 *    for is rather shown once more than lost. One the person went on with is theirs, and shown no more.
 *  - While the entry takes no text of AI the box opens all the same on the texts a run has written: they were charged,
 *    so they can be read and copied (AiTextUpgrade), and nothing starts or goes in.
 *
 * @phpstan-import-type Offer from AiTextOffer
 *
 * @phpstan-type RunState array{ulid: string, run: int, status: string, words_charged: int}
 * @phpstan-type Upgrade array{on: bool, no: int, code: string, said: string, offer: Offer, clash: list<string>, there: list<string>, state: RunState|null, settled: bool, passed: RunState|null, in: list<string>}
 */
trait UpgradesTextWithAi
{
    /**
     * Null until the first press. no: how often it was answered; code, said: why the last start or insert was not
     * done, and its sentence ('' when it was; `no`: the entry takes no text of AI); clash: the changes whose passage is another one in the form now; there: those the form
     * holds; settled: nothing of the run waits for the person, while it is still at state (AiTextRuns::state);
     * passed: the state the person closed with «Xong» here, null once one of its texts may be out of the form; in: those
     * the form held at that moment.
     *
     * @var Upgrade|null
     */
    #[Locked]
    public ?array $upgrade = null;

    /** The bar's button: an entry with text opens the box, one without the writer. Refused, the box opens on the texts there are to read. */
    public function openBodyAi(): void
    {
        if (! $this->canUpgrade()) {
            $this->openWriter();

            return;
        }
        $this->authorizeEditing();
        $why = $this->upgradeRefusal();
        $reads = $why !== null && $this->hasUpgradeTexts();
        if (! $reads && $this->type === 'post' && AiTextOffer::words($this->bodySource()->passages(app(EntryPassages::class))) === 0) {
            $this->openWriter();

            return;
        }
        if ($why !== null && ! $reads) {
            $this->dispatch('bs-toast', text: $why, icon: 'error', stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        if ($this->upgrade !== null) {
            $this->dispatch('ai-upgrade-open');
        }
        $this->answerUpgrade($why === null ? '' : 'no', $why ?? '', look: true);
    }

    /** The chosen jobs on the text as it is now. $at: the offer the person chose from; $saw: the state of the run shown to them. */
    public function startUpgrade(mixed $jobs = null, mixed $at = null, mixed $saw = null): void
    {
        if ($this->upgrade === null || ! $this->canUpgrade()) {
            return;
        }
        $why = $this->upgradeRefusal();
        if ($why !== null) {
            $this->answerUpgrade('no', $why, look: true);
            $this->dispatch('ai-upgrade-answered');

            return;
        }
        $offer = $this->upgradeOffer();
        $chosen = array_values(array_unique(array_filter(Cast::arr($jobs), is_string(...))));
        $asked = AiTextOffer::jobs($offer, $chosen);
        $code = match (true) {
            $at !== $offer['mark'] => 'text',
            $asked === null => 'nothing',
            default => '',
        };
        [$job, $need] = ['', 0];
        if ($asked !== null && $code === '') {
            $source = $this->bodySource();
            $result = app(AiTextRuns::class)->start($this->user(), $this->upgradeSubject(), $source, $asked, $saw);
            [$code, $job] = [$result['code'], $result['job'] ?? ''];
            $need = $code === 'quota' ? app(AiTextRuns::class)->price($source, $asked, $this->locale)['most'] : 0;
        }
        $this->answerUpgrade($code, $code === '' ? '' : AiTextOffer::sentence($code, $this->type, $need, $job), look: $code !== '');
        $this->dispatch('ai-upgrade-answered');
    }

    /** A run ended while the box was open: which of its passages were typed over since is told before the person decides. */
    #[On('ai-upgrade-landed')]
    public function lookAtUpgrade(): void
    {
        $this->authorizeEditing();
        if ($this->upgrade !== null && $this->canUpgrade()) {
            $why = $this->upgradeRefusal();   // what ended the run may be that the entry takes no more
            $this->answerUpgrade($why === null ? '' : 'no', $why ?? '', look: true);
        }
    }

    /**
     * «Xong»: the kept texts of the run into the form. The box closes on `ai-upgrade-put`; it stays open when a
     * passage turns out to be another one now, so that the person reads which. $saw: the state of the run shown to
     * them; a text that came in since (the part under way at a stop) is shown first and not put in unread.
     */
    public function putUpgrade(mixed $saw = null): void
    {
        if ($this->upgrade === null || ! $this->canUpgrade()) {
            return;
        }
        $why = $this->upgradeRefusal();
        if ($why !== null) {
            $this->dispatch('bs-toast', text: $why, icon: 'error', stay: true, close: Cast::string(__('admin.close')));
            $this->answerUpgrade('no', $why, look: true);
            $this->dispatch('ai-upgrade-answered');

            return;
        }
        $runs = app(AiTextRuns::class);
        $view = $runs->open($this->user(), $this->upgradeSubject());
        if ($view === null || ! AiPostDrafts::isAt($saw, $view)) {
            $this->answerUpgrade('changed', AiTextOffer::sentence('changed', $this->type), look: true);
            $this->dispatch('ai-upgrade-answered');

            return;
        }
        [$ulid, $run] = [$view['ulid'], $view['run']];
        $of = 'run:'.$ulid;
        $last = $this->aiPartStands('body') ? ($this->writer['undo']['body'] ?? null) : null;
        $again = $last !== null && $last['of'] === $of;
        // put in from here and still standing: the texts kept now go into what stood before, so one given back leaves
        $form = $again ? $this->sourceOf($last['was']) : $this->bodySource();
        $taken = $runs->take($this->user(), $ulid, $run, $form);
        // a part that landed since the run was read above was not shown either
        $unseen = array_diff([...$taken['put'], ...$taken['there'], ...array_column($taken['left'], 'key')], array_column($view['changes'], 'key')) !== [];
        if (! $taken['ok'] || $unseen) {
            $code = $taken['ok'] ? 'changed' : $taken['code'];
            $this->answerUpgrade($code, AiTextOffer::sentence($code, $this->type), look: true);
            $this->dispatch('ai-upgrade-answered');

            return;
        }
        $known = $this->upgrade['clash'];
        $clash = array_column($taken['left'], 'key');
        $full = $taken['put'] === [] && ! $again ? null : $this->putUpgradedBody($taken['source'], $of, $again ? $last : null, $taken['put'] !== []);
        $back = array_column(array_filter($view['changes'], static fn (array $change): bool => ! $change['kept']), 'key');
        // given back, yet the body was edited since they went in: only the person can take them out
        $stuck = array_intersect($taken['there'], array_map(strval(...), $back)) !== [];
        $said = $full ?? ($stuck ? Cast::string(__('entries.write_ai.undo_edited')) : null);
        if ($said !== null) {
            $this->dispatch('bs-toast', text: $said, icon: 'error', stay: true, close: Cast::string(__('admin.close')));
        } elseif ($taken['put'] !== []) {
            $this->dispatch('bs-toast', text: Cast::string(__('entries.write_ai.toast_in', ['parts' => self::aiPartNames(['body'])])));
        }
        $new = array_diff($clash, $known) !== [];
        $there = [...$taken['there'], ...($full === null ? $taken['put'] : [])];
        $state = AiTextRuns::state($view);
        $this->upgrade = [...$this->upgrade, 'no' => $this->upgrade['no'] + 1, 'code' => '', 'said' => '', 'clash' => $clash, 'there' => $there, 'state' => $state, 'settled' => false, 'passed' => $full === null && ! $new ? $state : null, 'in' => $there];
        $this->dispatch($full === null && ! $new ? 'ai-upgrade-put' : 'ai-upgrade-answered');
    }

    /** The body was put back or replaced as a whole: what «Xong» closed is shown again, unless the form still holds its texts. */
    private function showUpgradeAgain(): void
    {
        if ($this->upgrade !== null) {
            $this->upgrade['passed'] = null;
        }
    }

    /** Whether this form can have a box at all: the text of a saved post or page, where AI edits texts. No query. */
    private function canUpgrade(): bool
    {
        return $this->ulid !== null && in_array($this->type, ['post', 'page'], true) && $this->writer !== null && AiGateway::enabled(AiTask::Rewrite);
    }

    /** Why the entry takes no text of AI now, as the bar says it; null when it does. Asked anew. */
    private function upgradeRefusal(): ?string
    {
        try {
            $this->authorizeEditing();
        } catch (AuthorizationException|ModelNotFoundException) {
            return AiTextOffer::sentence('right', $this->type);
        }
        if ($this->writer === null) {
            return AiTextOffer::sentence('off', $this->type);
        }
        $writer = $this->writer = $this->askWriter($this->writer);

        return $this->writerWhy($writer);
    }

    /** Whether the person has a run over this entry and language with texts to read. */
    private function hasUpgradeTexts(): bool
    {
        $view = app(AiTextRuns::class)->open($this->user(), $this->upgradeSubject());

        return $view !== null && $view['changes'] !== [];
    }

    /** Why a page takes no text of AI, as a code; '' when it does. */
    private function pageRefusal(): string
    {
        $rights = app(AiEntryRights::class);
        $why = $rights->siteRefusal(AiTask::Rewrite);
        if ($why !== null) {
            return $why;
        }
        $entry = $this->aiStoredPost();

        return $entry === null ? 'right' : ($rights->entryRefusal($this->user(), $entry, $this->locale, ['page']) ?? '');
    }

    private function upgradeSubject(): AiTextSubject
    {
        return AiTextSubject::entry($this->aiStoredPost()->id ?? 0, $this->locale);
    }

    /** The body as the form holds it now. */
    private function bodySource(): AiTextSource
    {
        return $this->sourceOf($this->prose ? $this->bodyHtml : $this->blocks);
    }

    private function sourceOf(mixed $body): AiTextSource
    {
        if ($this->prose) {
            return AiTextSource::written(Cast::string($body));
        }
        /** @var list<array<string, mixed>> $blocks the form's own */
        $blocks = array_values(Cast::arr($body));

        return AiTextSource::layout($blocks);
    }

    /** @return Offer */
    private function upgradeOffer(): array
    {
        return AiTextOffer::of($this->bodySource(), $this->locale, $this->type);
    }

    /** The box's next answer: the offer of the text as it is now, and with $look what the form makes of the run that rests. */
    private function answerUpgrade(string $code, string $said = '', bool $look = false): void
    {
        $was = $this->upgrade;
        $next = ['on' => true, 'no' => ($was['no'] ?? 0) + 1, 'code' => $code, 'said' => $said, 'offer' => $this->upgradeOffer(), 'clash' => [], 'there' => [], 'state' => null, 'settled' => false, 'passed' => $was['passed'] ?? null, 'in' => $was['in'] ?? []];
        $runs = app(AiTextRuns::class);
        $view = $look ? $runs->open($this->user(), $this->upgradeSubject()) : null;
        if ($view !== null && $view['changes'] !== [] && $code !== 'no') {   // refused, nothing is taken
            $taken = $runs->take($this->user(), $view['ulid'], $view['run'], $this->bodySource());
            if ($taken['ok']) {
                $next['clash'] = array_column($taken['left'], 'key');
                $next['there'] = $taken['there'];
                if (array_intersect($taken['put'], $next['in']) !== []) {
                    $next['passed'] = null;   // it was in the form and is gone
                }
                $next['settled'] = array_all($view['changes'], static fn (array $change): bool => ! $change['kept'] || in_array($change['key'], $taken['there'], true));
            }
        }
        if ($view !== null) {
            $next['state'] = AiTextRuns::state($view);
            $next['settled'] = $next['settled'] || AiPostDrafts::isAt($next['passed'], $view);
        }
        $this->upgrade = $next;
    }

    /**
     * The body with the kept texts in it, and the way back. Not done, with its sentence, when it no longer fits an
     * entry. $last: the way back of the same run's texts that stand there; $any: whether a text of the run stays.
     *
     * @param  array{was: mixed, put: string, of: string, under: bool, prior?: array<string, mixed>|null}|null  $last
     */
    private function putUpgradedBody(AiTextSource $body, string $of, ?array $last, bool $any): ?string
    {
        $html = $this->prose ? app(EntryProseBody::class)->forStorage($body->html)['html'] : '';
        $layout = $this->prose ? $this->proseLayout($html) : $body->blocks;
        if (count($layout) > ValidPageJson::MAX_BLOCKS) {
            return Cast::string(__('entries.pb.err_full', ['max' => ValidPageJson::MAX_BLOCKS]));
        }
        if (mb_strlen($html) > ValidPageJson::MAX_HTML_CHARS || ! $this->fitsSave($layout)) {
            return Cast::string(__('entries.pb.err_big', ['max' => intdiv(ValidPageJson::MAX_BYTES, 1024)]));
        }
        $prior = $last !== null ? ($last['prior'] ?? null) : ($this->aiPartStands('body') ? ($this->writer['undo']['body'] ?? null) : null);
        $was = $last !== null ? $last['was'] : ($this->prose ? $this->bodyHtml : $this->blocks);
        if ($this->prose) {
            $this->showAiBody($any ? $html : Cast::string($was));
        } else {
            $this->blocks = $body->blocks;
            $this->lookSplit = [];
            $this->openBlock = null;
        }
        if ($this->writer !== null) {
            $undo = $any ? ['was' => $was, 'put' => $this->aiBodyPrint(), 'of' => $of, 'under' => false, 'prior' => $prior] : $prior;
            unset($this->writer['undo']['body']);
            if ($undo !== null) {
                /** @var array{was: mixed, put: string, of: string, under: bool, prior?: array<string, mixed>|null} $undo a way back this form kept */
                $this->writer['undo']['body'] = $undo;
            }
        }
        $this->resetErrorBag(['bodyHtml', 'blocks']);

        return null;
    }
}
