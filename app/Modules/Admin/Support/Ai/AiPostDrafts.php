<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Jobs\WritePostStep;
use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostFigures;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Ai\Writing\PostBriefProblem;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostOutlineRow;
use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one door to the posts AI writes for a person («Trợ lý viết bài»): starting a draft from a brief, its
 * outline, writing it, stopping, continuing, writing one row anew, clearing it, and what the panel shows.
 * The writing itself is Admin\Jobs\WritePostStep, one queued job per step. Nothing here changes a post;
 * the editor puts a resting draft into its form (resting(), Concerns\PutsAiDraftIntoForm).
 *
 *  - Whose: a person's own drafts only, found by ulid with their id beside it; another person's, or another
 *    website's, is answered as one that is not there. Starting and continuing ask refusal(): the AI is on,
 *    the website is open, its plan has the feature, the person may edit that post (or create one), and the
 *    post takes a text now (its language, its plan's section or one more post, its schedule, its change waiting
 *    for review). It is asked again before every step, and the post's form asks the same before it takes the
 *    text in: words are never spent on a text the form would refuse. Stopping and clearing one's own draft are
 *    always allowed.
 *  - One draft of a person is written at a time on a website, and none while a run edits its texts (AiTextRuns), or
 *    was stopped and its last part may still come in: the new texts would find no place in rows written anew.
 *  - Every change is made in one transaction under two locks, in this order: one per person and website, then
 *    the draft's row. It names the draft and the run the person was looking at; when another tab has changed
 *    the draft since, or put another in its place, nothing is done and the answer says so. No website or
 *    billing row is locked.
 *  - What it costs, in AI words: the outline, a flat number; a row, the words written times wordsPerWord(),
 *    at most what was planned; the titles and the excerpt, nothing. Writing starts only when what is left of
 *    the quota covers every row still to write (estimate()). Charged by the job, with the text.
 *  - The words of an outline that count as the person's own are worked out here, from the AI's stored outline
 *    (PostOutline::edited); what a caller sends as own is never kept.
 *  - View holds raw strings: the texts of its blocks, rows, titles and brief, and the addresses of its links,
 *    stand as the customer or the AI wrote them. Whoever prints them escapes them.
 *  - Texts stored in another shape than this code writes are answered as a draft to start again.
 *
 * Runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-type Figure array{kind: string, words: string, place: int}
 * @phpstan-type Row array{heading: string, question: string, points: list<string>, words: int, part: string|null, written: bool, blocks: list<array<string, mixed>>, to_read: list<Figure>}
 * @phpstan-type View array{ulid: string, run: int, status: string, step: string, locale: string, message: string, brief: array<string, mixed>|null, rows: list<Row>, outline_to_read: list<Figure>, titles: list<string>, excerpt: string, finish_to_read: list<Figure>, words_charged: int, estimate: int, expires_at: string}
 * @phpstan-type Result array{ok: bool, message: string, problem: PostBriefProblem|null, draft: View|null}
 */
final readonly class AiPostDrafts
{
    public const string FEATURE = AiEntryRights::FEATURE;

    /** The codes whose sentence is the one the editor's own save says. */
    private const array SAID_BY_THE_SAVE = [
        'approved_later' => 'entries.err_approved_later',
        'language' => 'entries.change_err_locale_disabled',
    ];

    public function __construct(
        private AiWordQuota $quota,
        private SiteLocale $locales,
        private AiEntryRights $rights,
    ) {}

    /** AI words one written word costs. */
    public static function wordsPerWord(): int
    {
        return max(1, Cast::int(config('bs-ai.write_post.words_per_word'), 6));
    }

    /** AI words an outline costs. */
    public static function outlineWords(): int
    {
        return max(1, Cast::int(config('bs-ai.write_post.outline_words'), 120));
    }

    /**
     * The most AI words a post still costs: with no outline yet, the outline and the length asked; with one,
     * its rows not written yet.
     *
     * @param  array<int, mixed>  $written  the rows written, by row (from 0)
     */
    public static function estimate(PostBrief $brief, ?PostOutline $outline = null, array $written = []): int
    {
        if ($outline === null) {
            return self::outlineWords() + $brief->words() * self::wordsPerWord();
        }

        return new PostOutline(array_values(array_diff_key($outline->rows, $written)))->words() * self::wordsPerWord();
    }

    /**
     * Why $user may not have AI write the post (null $entryId: a post not saved yet) in $locale, as a code of
     * sentence(); null when they may. The category a form holds is asked apart (filingRefusal).
     */
    public function refusal(User $user, ?int $entryId, ?string $locale = null): ?string
    {
        return $this->rights->refusal(AiTask::WritePost, $user, $entryId, $locale);
    }

    /** The part of refusal() that is the same for every post of the website; no post is read. */
    public function siteRefusal(): ?string
    {
        return $this->rights->siteRefusal(AiTask::WritePost);
    }

    /** The rest of refusal(), for the post a screen has read already (null: a post not saved yet). */
    public function postRefusal(User $user, ?Entry $entry, ?string $locale = null): ?string
    {
        return $this->rights->entryRefusal($user, $entry, $locale);
    }

    /** Why the category (its ulid) a form holds now takes no text of the writer, as a sentence (AiEntryRights::filingRefusal). */
    public function filingRefusal(User $user, ?Entry $entry, ?string $category): ?string
    {
        return $this->rights->filingRefusal($user, $entry, $category);
    }

    /**
     * The person's draft for the post and language; null when there is none, or the post is no longer theirs to edit.
     *
     * @return View|null
     */
    public function open(User $user, ?int $entryId, string $locale): ?array
    {
        if ($this->rights->editRefusal($user, $entryId) !== null) {
            return null;
        }
        $draft = $this->find($user, $entryId, $locale);

        return $draft === null ? null : $this->view($draft);
    }

    /**
     * The person's draft that belongs to no post. None is said only once no start of theirs is under way: its draft
     * is seen when it commits, and it holds their turn until then.
     *
     * @return View|null
     */
    public function waiting(User $user, string $locale): ?array
    {
        return $this->open($user, null, $locale) ?? $this->alone($user, fn (): ?array => $this->open($user, null, $locale));
    }

    /**
     * The person's draft for the post and language, to be put into the post's form: only while it rests in the
     * state $saw, the one its texts were handed over at. Null: none, another one, or it went on since.
     *
     * @param  mixed  $saw  a state(), as the browser sends it
     * @return View|null
     */
    public function resting(User $user, ?int $entryId, string $locale, mixed $saw): ?array
    {
        $view = $this->open($user, $entryId, $locale);

        return $view !== null && AiPostDraftStatus::tryFrom($view['status'])?->isActive() === false && self::isAt($saw, $view) ? $view : null;
    }

    /**
     * The draft the person had made for a post not saved yet is now $entry's, saved for the first time. Any other
     * draft (another person's, one of a saved post or of another language) stays as it is, and so does this one
     * where the post has a draft of theirs already, or where the draft was started over since: it has another ulid
     * then (start()), and is the post's it was started over for. The save calls it inside its transaction, so a save
     * undone leaves the draft with no post; the panel calls it for a draft that save could not name. In a savepoint
     * of its own: whatever goes wrong here is reported, the request goes on, and the draft stays with no post.
     *
     * @param  mixed  $ulid  the draft its panel stood on, as the browser may send it
     */
    public function tie(User $user, mixed $ulid, Entry $entry, string $locale): void
    {
        if (! is_string($ulid) || ! Str::isUlid($ulid) || $entry->type !== 'post') {
            return;
        }
        $db = $entry->getConnection();
        $level = $db->transactionLevel();
        try {
            $db->beginTransaction();
            $this->alone($user, function () use ($user, $ulid, $entry, $locale): null {
                $draft = AiPostDraft::query()->where('ulid', $ulid)->where('user_id', $user->id)->whereNull('entry_id')->where('locale', $locale)
                    ->lockForUpdate()->first();
                if ($this->find($user, $entry->id, $locale) === null) {
                    $draft?->put(['entry_id' => $entry->id]);
                }

                return null;
            });
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack($level);
            report($e);
        }
    }

    /**
     * Start a draft: its outline is written first. It takes the place of the post's draft in that language:
     * $saw, the view the person has before them (null: they saw none). Any other there, none any more, or one
     * that went on meanwhile (written out behind a tab that still says it waits, or a row that came back after
     * the stop), and nothing starts: words paid for are never cleared unseen. Every start has a ulid of its own, in
     * the same row too: what names the draft before it (a panel, a save) never reaches the new one.
     *
     * @param  array{ulid: string, run: int, status: string, words_charged: int, ...}|null  $saw
     * @return Result
     */
    public function start(User $user, PostBrief $brief, ?int $entryId, ?array $saw = null): array
    {
        $why = $this->refusal($user, $entryId);
        if ($why !== null) {
            return self::refuse(self::sentence($why));
        }
        $problem = PostBriefLimits::configured()->problem($brief);
        if ($problem !== null || ! $this->locales->isEnabled($brief->language) || ! self::storable($brief->toStorage())) {
            return self::refuse(self::sentence('refused'), problem: $problem);
        }

        return $this->alone($user, function () use ($user, $brief, $entryId, $saw): array {
            $draft = $this->find($user, $entryId, $brief->language, lock: true);
            if ($draft?->isBusy() !== true && ! self::isAt($saw, $draft === null ? null : $this->view($draft))) {
                return $this->changed($draft, $saw);
            }
            if ($draft?->isBusy() === true || $this->writesAnother($user, $draft)) {
                return self::refuse(self::sentence('one'), $draft === null ? null : $this->view($draft));
            }
            if ($draft !== null && self::isBeingEdited($draft)) {
                return self::refuse(self::sentence('editing'), $this->view($draft));
            }
            $short = $this->short(self::outlineWords());
            if ($short !== null) {
                return self::refuse($short, $draft === null ? null : $this->view($draft));
            }
            $draft ??= new AiPostDraft(['site_id' => app(CurrentSite::class)->id(), 'user_id' => $user->id, 'entry_id' => $entryId, 'locale' => $brief->language]);
            $draft->put([
                'ulid' => Str::ulid()->toString(), 'status' => AiPostDraftStatus::OutlineQueued, 'run' => ($saw['run'] ?? 0) + 1, 'step' => 'outline', 'step_started_at' => CarbonImmutable::now(),
                'error_code' => null, 'words_charged' => 0, 'brief' => $brief->toStorage(), 'outline_written' => null, 'outline' => null, 'sections' => [], 'finish' => null,
            ]);
            WritePostStep::send($draft);

            return $this->ok($draft);
        });
    }

    /**
     * Keep the outline as the person left it; only while no row is written and no step runs.
     *
     * @param  list<PostOutlineRow>  $rows
     * @return Result
     */
    public function editOutline(User $user, string $ulid, int $run, array $rows): array
    {
        return $this->change($user, $ulid, $run, function (AiPostDraft $draft) use ($user, $rows): array {
            $why = $this->refusal($user, $draft->entry_id, $draft->locale);
            if ($why !== null) {
                return self::refuse(self::sentence($why), $this->view($draft));
            }
            $answered = $draft->answeredOutline();
            if ($answered === null || $draft->isBusy() || $draft->sections !== []) {
                return self::refuse(self::sentence('outline_fixed'), $this->view($draft));
            }
            $now = new PostOutline($rows);
            $problem = PostBriefLimits::configured()->outlineProblem($draft->postBrief(), $now);
            if ($problem !== null || ! self::storable($now->toStorage())) {
                return self::refuse(self::sentence('outline_refused'), $this->view($draft), $problem);
            }
            $draft->outline = PostOutline::edited($answered->outline, $now)->toStorage();
            $draft->put(['run' => $draft->run + 1, 'step' => $draft->nextStep() ?? $draft->step, 'status' => AiPostDraftStatus::Outlined, 'step_started_at' => null, 'error_code' => null]);

            return $this->ok($draft);
        });
    }

    /**
     * Write the post from its outline, or go on where it stopped: at the first row not written.
     *
     * @param  array{ulid: string, run: int, status: string, words_charged: int, ...}|null  $saw  the view the person has before them: a draft that is not that one any more is not written
     * @return Result
     */
    public function write(User $user, string $ulid, int $run, ?array $saw = null): array
    {
        return $this->change($user, $ulid, $run, fn (AiPostDraft $draft): array => $this->go($user, $draft, $draft->nextStep()), $saw);
    }

    /**
     * write() under the name of what the person does after a stop or a fault.
     *
     * @param  array{ulid: string, run: int, status: string, words_charged: int, ...}|null  $saw
     * @return Result
     */
    public function resume(User $user, string $ulid, int $run, ?array $saw = null): array
    {
        return $this->write($user, $ulid, $run, $saw);
    }

    /**
     * Write row $row (from 0) anew. Its text stays until the new one is there, and stays when that fails.
     *
     * @param  array{ulid: string, run: int, status: string, words_charged: int, ...}|null  $saw  as in write()
     * @return Result
     */
    public function rewriteRow(User $user, string $ulid, int $run, int $row, ?array $saw = null): array
    {
        return $this->change($user, $ulid, $run, function (AiPostDraft $draft) use ($user, $row): array {
            return isset($draft->sections[$row], $draft->postOutline()->rows[$row])
                ? $this->go($user, $draft, 'again:'.$row)
                : self::refuse(self::sentence('no_row'), $this->view($draft));
        }, $saw);
    }

    /**
     * Stop writing. The row being written at that moment still comes in and is charged, unless the person
     * does something else with the draft first; nothing after it is written. Its start stays stored, so that no
     * fix is started over a text that may still change (AiPostDraft::isLanding).
     *
     * @return Result
     */
    public function stop(User $user, string $ulid, int $run): array
    {
        return $this->change($user, $ulid, $run, function (AiPostDraft $draft): array {
            if ($draft->status->isActive()) {
                // a row being written anew that no worker has taken yet: the whole post is there already
                $whole = ! $draft->status->isRunning() && $draft->nextStep() === null;
                $draft->put(['run' => $draft->run + 1, 'status' => $whole ? AiPostDraftStatus::Done : AiPostDraftStatus::Stopped, 'step_started_at' => $draft->status->isRunning() ? $draft->step_started_at : null, 'error_code' => null]);
            }

            return $this->ok($draft);
        });
    }

    /**
     * Clear the draft for good; a row being written is then neither kept nor charged.
     *
     * @return Result
     */
    public function discard(User $user, string $ulid, int $run): array
    {
        return $this->change($user, $ulid, $run, function (AiPostDraft $draft): array {
            $draft->delete();

            return ['ok' => true, 'message' => '', 'problem' => null, 'draft' => null];
        });
    }

    /**
     * Change the texts of a finished draft (isFinished), under the draft's own lock: $make is given the draft and its
     * rows and answers the rows and the excerpt as they are to be (null: as they are). What it answers is stored in the
     * same transaction, so what $make itself stores stands or falls with it, and it may lock only what comes behind
     * the draft's row. The figures to read again are read anew for a row that changed. A text that stays as it was
     * changes nothing; any other makes a new run of the draft. No word is charged. May the person: the caller asks.
     *
     * @param  callable(AiPostDraft, list<array{heading: string, blocks: list<PostBlock>}>): array{rows?: list<array{heading: string, blocks: list<PostBlock>}>|null, excerpt?: string|null}  $make
     * @return string '' when it is done, else a code: `gone` (also for what is no ulid), `one` (it is being written), `unfinished`, `unreadable`
     */
    public function applyChanges(User $user, string $ulid, callable $make): string
    {
        if (! Str::isUlid($ulid)) {
            return 'gone';
        }

        return $this->alone($user, function () use ($user, $ulid, $make): string {
            $draft = AiPostDraft::query()->where('ulid', $ulid)->where('user_id', $user->id)->lockForUpdate()->first();
            if ($draft === null || $draft->isBusy()) {
                return $draft === null ? 'gone' : 'one';
            }
            try {
                if (! self::isFinished($draft)) {
                    return 'unfinished';
                }
                $was = self::rowsOf($draft);
                $outline = $draft->postOutline();
                $finish = $draft->writtenFinish();
                $material = self::material($draft->postBrief(), $outline);
            } catch (PostStorageException $e) {
                report($e);

                return 'unreadable';
            }
            $made = $make($draft, $was);
            $sections = $draft->sections;
            $rows = $outline->rows ?? [];
            $values = [];
            foreach ($made['rows'] ?? [] as $i => $row) {
                if (! isset($rows[$i], $was[$i]) || serialize($row) === serialize($was[$i])) {
                    continue;
                }
                $old = $rows[$i];
                // the words that count as the customer's own stay those they wrote
                $rows[$i] = new PostOutlineRow($row['heading'], $old->question, $old->points, $old->words, $old->extra, $old->own);
                $texts = array_map(static fn (PostBlock $block): string => implode("\n", $block->texts()), $row['blocks']);
                $sections[$i] = (new WrittenSection($row['blocks'], PostFigures::unsupported($material, $texts)))->toStorage();
                $values = ['sections' => $sections, 'outline' => (new PostOutline($rows))->toStorage()];
            }
            $excerpt = $made['excerpt'] ?? null;
            if ($finish !== null && $excerpt !== null && $excerpt !== $finish->excerpt) {
                $values['finish'] = (new WrittenFinish($finish->titles, $excerpt, PostFigures::unsupported($material, [...$finish->titles, $excerpt])))->toStorage();
            }
            if ($values !== []) {
                $draft->put([...$values, 'run' => $draft->run + 1]);
            }

            return '';
        });
    }

    /**
     * Whether every row, the titles and the excerpt are written and no step runs.
     *
     * @throws PostStorageException
     */
    public static function isFinished(AiPostDraft $draft): bool
    {
        return ! $draft->isBusy() && $draft->postOutline() !== null && $draft->nextStep() === null;
    }

    /**
     * The rows of a finished draft, as its passages are read (AiTextSource::draft).
     *
     * @return list<array{heading: string, blocks: list<PostBlock>}>
     *
     * @throws PostStorageException
     */
    public static function rowsOf(AiPostDraft $draft): array
    {
        $sections = $draft->writtenSections();

        return array_map(static fn (PostOutlineRow $row, int $i): array => ['heading' => $row->heading, 'blocks' => $sections[$i]->blocks ?? []], $draft->postOutline()->rows ?? [], array_keys($draft->postOutline()->rows ?? []));
    }

    /** All a figure of the post may come from: what the customer gave, and their own words in the outline. */
    public static function material(PostBrief $brief, ?PostOutline $outline): string
    {
        return $brief->material()."\n".($outline?->ownText() ?? '');
    }

    /** The sentence of a code: of a refusal, or of what stopped a draft (`ai_post_drafts.error_code`). */
    public static function sentence(string $code): string
    {
        return Cast::string(__(self::SAID_BY_THE_SAVE[$code] ?? 'entries.write_ai.err_'.$code));
    }

    /**
     * How the draft $now is another one than the person $saw, as a code of sentence(): there is none any more
     * (gone), the step under way ended in the run they know (landed), or it was changed elsewhere (changed).
     *
     * @param  array<array-key, mixed>|null  $saw
     * @param  array{ulid: string, run: int, ...}|null  $now
     */
    public static function parted(?array $saw, ?array $now): string
    {
        return match (true) {
            $now === null => 'gone',
            ($saw['ulid'] ?? null) === $now['ulid'] && ($saw['run'] ?? null) === $now['run'] => 'landed',
            default => 'changed',
        };
    }

    /**
     * The draft as the panel shows it: raw strings, to be escaped on output; no number of the database in it.
     *
     * @return View
     */
    private function view(AiPostDraft $draft): array
    {
        $stalled = $draft->isStalled();
        $view = [
            'ulid' => $draft->ulid, 'run' => $draft->run, 'locale' => $draft->locale, 'step' => $draft->step,
            'status' => ($stalled ? AiPostDraftStatus::Failed : $draft->status)->value,
            'message' => match (true) {
                $stalled => self::sentence('fault'),
                $draft->error_code !== null => self::sentence($draft->error_code),
                default => '',
            },
            'brief' => null, 'rows' => [], 'outline_to_read' => [], 'titles' => [], 'excerpt' => '', 'finish_to_read' => [],
            'words_charged' => $draft->words_charged, 'estimate' => 0, 'expires_at' => $draft->expires_at->toIso8601String(),
        ];
        try {
            $brief = $draft->postBrief();
            $answered = $draft->answeredOutline();
            $outline = $draft->postOutline();
            $sections = $draft->writtenSections();
            $finish = $draft->writtenFinish();
        } catch (PostStorageException $e) {
            report($e);

            return [...$view, 'status' => AiPostDraftStatus::Failed->value, 'message' => self::sentence('unreadable')];
        }

        return [
            ...$view,
            'brief' => $brief->toStorage(),
            'rows' => array_map(static fn (PostOutlineRow $row, int $i): array => self::row($row, $sections[$i] ?? null), $outline->rows ?? [], array_keys($outline->rows ?? [])),
            // the places are the answered rows', so they are named only while the outline is still that one
            'outline_to_read' => $draft->outline == ($draft->outline_written['outline'] ?? null) ? self::figures($answered->toRead ?? []) : [],
            'titles' => $finish->titles ?? [],
            'excerpt' => $finish->excerpt ?? '',
            'finish_to_read' => self::figures($finish->toRead ?? []),
            'estimate' => self::estimate($brief, $outline, $sections),
        ];
    }

    /** @return Row */
    private static function row(PostOutlineRow $row, ?WrittenSection $section): array
    {
        return [
            'heading' => $row->heading, 'question' => $row->question, 'points' => $row->points, 'words' => $row->words, 'part' => $row->extra?->value,
            'written' => $section !== null,
            'blocks' => array_map(static fn (PostBlock $block): array => $block->toStorage(), $section->blocks ?? []),
            'to_read' => self::figures($section->toRead ?? []),
        ];
    }

    /**
     * @param  list<PostFigure>  $toRead
     * @return list<Figure>
     */
    private static function figures(array $toRead): array
    {
        return array_map(static fn (PostFigure $figure): array => $figure->toStorage(), $toRead);
    }

    /**
     * Queue $step of a draft that rests: refused when the person may not, when a draft of theirs is being
     * written, when a run edits the texts of this one, or when the words left do not cover what this starts.
     *
     * @return Result
     */
    private function go(User $user, AiPostDraft $draft, ?string $step): array
    {
        $why = $this->refusal($user, $draft->entry_id, $draft->locale)
            ?? ($draft->isBusy() || $this->writesAnother($user, $draft) ? 'one' : null)
            ?? (self::isBeingEdited($draft) ? 'editing' : null);
        if ($why !== null) {
            return self::refuse(self::sentence($why), $this->view($draft));
        }
        if ($step === null) {
            // nothing is left to write
            $draft->put(['status' => AiPostDraftStatus::Done, 'run' => $draft->run + 1, 'step_started_at' => null, 'error_code' => null]);

            return $this->ok($draft);
        }
        $outline = $draft->postOutline();
        $short = $this->short(match (true) {
            $outline === null => self::outlineWords(),
            str_starts_with($step, 'again:') => $outline->rows[(int) substr($step, 6)]->words * self::wordsPerWord(),
            default => self::estimate($draft->postBrief(), $outline, $draft->sections),
        });
        if ($short !== null) {
            return self::refuse($short, $this->view($draft));
        }
        $draft->put([
            'status' => $step === 'outline' ? AiPostDraftStatus::OutlineQueued : AiPostDraftStatus::Queued,
            'run' => $draft->run + 1, 'step' => $step, 'step_started_at' => CarbonImmutable::now(), 'error_code' => null,
        ]);
        WritePostStep::send($draft);

        return $this->ok($draft);
    }

    /**
     * $do with the person's own draft $ulid, its row locked, when it is still at $run and, where $saw is given,
     * still in that state: a step that came back after a stop changes the draft within its run. A text that is no
     * ulid names no draft, and the database is not asked.
     *
     * @param  callable(AiPostDraft): Result  $do
     * @param  array{ulid: string, run: int, status: string, words_charged: int, ...}|null  $saw
     * @return Result
     */
    private function change(User $user, string $ulid, int $run, callable $do, ?array $saw = null): array
    {
        if (! Str::isUlid($ulid)) {
            return $this->changed(null, null);
        }

        return $this->alone($user, function () use ($user, $ulid, $run, $do, $saw): array {
            $draft = AiPostDraft::query()->where('ulid', $ulid)->where('user_id', $user->id)->lockForUpdate()->first();
            if ($draft?->run !== $run || ($saw !== null && ! self::isAt($saw, $this->view($draft)))) {
                return $this->changed($draft, ['ulid' => $ulid, 'run' => $run]);
            }
            try {
                return $do($draft);
            } catch (PostStorageException $e) {
                report($e);

                return self::refuse(self::sentence('unreadable'), $this->view($draft->refresh()));
            }
        });
    }

    /**
     * $do in one transaction, one at a time per person and website: two tabs never start two drafts at once.
     *
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    private function alone(User $user, callable $do): mixed
    {
        return DB::transaction(static function () use ($user, $do): mixed {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['ai-post-drafts:'.app(CurrentSite::class)->id().':'.$user->id]);

            return $do();
        });
    }

    private function find(User $user, ?int $entryId, string $locale, bool $lock = false): ?AiPostDraft
    {
        $query = AiPostDraft::query()->where('user_id', $user->id)->where('entry_id', $entryId)->where('locale', $locale);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /** Whether another draft of the person is being written on this website. */
    private function writesAnother(User $user, ?AiPostDraft $draft): bool
    {
        return AiPostDraft::query()->where('user_id', $user->id)->whereIn('status', AiPostDraftStatus::active())
            ->when($draft !== null, static fn ($query) => $query->whereKeyNot($draft?->id))
            ->get(['id', 'status', 'step_started_at'])
            ->contains(static fn (AiPostDraft $other): bool => $other->isBusy());
    }

    /**
     * Whether a run that edits the draft's texts waits or runs, and has not died, or was stopped and its last part may
     * still come in. Asked behind the lock of the draft's row, which the start of such a run takes too.
     */
    private static function isBeingEdited(AiPostDraft $draft): bool
    {
        $run = AiTextRun::query()->where('user_id', $draft->user_id)->whereNull('entry_id')->where('draft_id', $draft->id)->where('draft_ulid', $draft->ulid)
            ->where('locale', $draft->locale)->where('kind', AiTextRun::EDIT)->first(['id', 'kind', 'status', 'step_started_at']);

        return $run !== null && ($run->isBusy() || $run->isLanding());
    }

    /** The sentence when fewer than $words AI words are left; null when there are enough. */
    private function short(int $words): ?string
    {
        $state = $this->quota->state();

        return match (true) {
            $state['left'] >= $words => null,
            $state['left'] === 0 => AiWordsShort::out(),
            default => AiWordsShort::tooFew($words, $state),
        };
    }

    /**
     * Whether PostgreSQL can store the texts, keys and values: what JSON can hold (UTF-8, no endless number), and no
     * NUL character, which JSONB refuses. A backslash the customer wrote is a pair in JSON, so what follows one is
     * no code of a character.
     *
     * @param  array<array-key, mixed>  $texts
     */
    public static function storable(array $texts): bool
    {
        $json = json_encode($texts);

        return $json !== false && ! str_contains(str_replace('\\\\', '', $json), '\u0000');
    }

    /** @return Result */
    private function ok(AiPostDraft $draft): array
    {
        return ['ok' => true, 'message' => '', 'problem' => null, 'draft' => $this->view($draft)];
    }

    /**
     * What tells one state of a draft from the next: a step that comes back changes its status or its words. The
     * one form of it, for the panel, the browser and the editor alike; isAt() compares it.
     *
     * @param  array{ulid: string, run: int, status: string, words_charged: int, ...}  $view
     * @return array{ulid: string, run: int, status: string, words_charged: int}
     */
    public static function state(array $view): array
    {
        return ['ulid' => $view['ulid'], 'run' => $view['run'], 'status' => $view['status'], 'words_charged' => $view['words_charged']];
    }

    /**
     * The state() of the draft as it is stored.
     *
     * @return array{ulid: string, run: int, status: string, words_charged: int}
     */
    public static function stateOf(AiPostDraft $draft): array
    {
        return self::state(['ulid' => $draft->ulid, 'run' => $draft->run, 'status' => $draft->status->value, 'words_charged' => $draft->words_charged]);
    }

    /**
     * Whether $saw, a state() that may have come through the browser, names $view as it stands, part by part and
     * whatever their order; null names no draft.
     *
     * @param  array{ulid: string, run: int, status: string, words_charged: int, ...}|null  $view
     */
    public static function isAt(mixed $saw, ?array $view): bool
    {
        if ($view === null || ! is_array($saw)) {
            return $view === null && $saw === null;
        }

        return array_all(self::state($view), static fn (int|string $value, string $part): bool => ($saw[$part] ?? null) === $value);
    }

    /**
     * @param  array<array-key, mixed>|null  $saw
     * @return Result
     */
    private function changed(?AiPostDraft $draft, ?array $saw): array
    {
        $now = $draft === null ? null : $this->view($draft);

        return self::refuse(self::sentence(self::parted($saw, $now)), $now);
    }

    /**
     * @param  View|null  $draft
     * @return Result
     */
    private static function refuse(string $message, ?array $draft = null, ?PostBriefProblem $problem = null): array
    {
        return ['ok' => false, 'message' => $message, 'problem' => $problem, 'draft' => $draft];
    }
}
