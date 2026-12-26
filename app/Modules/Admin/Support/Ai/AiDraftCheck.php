<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Models\AiPostDraft;
use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Cms\Taxonomy\CategoryTemplates;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\AiWords;
use App\Modules\Shared\Ai\Checks\CheckCode;
use App\Modules\Shared\Ai\Checks\CheckCriterion;
use App\Modules\Shared\Ai\Checks\CheckFinding;
use App\Modules\Shared\Ai\Checks\CheckInput;
use App\Modules\Shared\Ai\Checks\CheckScore;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageKind;
use App\Modules\Shared\Ai\Checks\StockPhrases;
use App\Modules\Shared\Ai\Checks\TextChecks;
use App\Modules\Shared\Ai\Checks\TextMeasure;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostFigures;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\Content\SeoPairLint;
use App\Modules\Shared\Ai\Content\SeoTextCutter;
use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Shared\Ai\Editing\CallVerdict;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditLimits;
use App\Modules\Shared\Ai\Writing\PostBlock;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLink;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostStorageException;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Tenancy\Context\OwnHosts;
use App\Modules\Theme\Rendering\TemplateCatalog;
use Illuminate\Support\Str;

/**
 * The check of a finished draft of the panel: «Bảng kiểm» (lines) and «Kiểm định» (criteria), and what may be done
 * about them. Nothing here writes to an entry.
 *
 *  - A score is counted from what the rules find in the draft as it is now (TextChecks, CheckScore), again at every
 *    read: a fix changes it only by changing the text. The one question asked of the model (ask) brings what
 *    `intent` and the call to action are read from, and counts only for the text it was asked about.
 *  - What does not apply to the draft is absent: a figure's source in a text with no figure, the main keyword in a
 *    brief without one, a cover's description where there is no cover.
 *  - A fix by AI is a job of a run over the draft (AiTextRuns): held, charged and refused there. The key of a fix is
 *    that of its job (EditInstruction), so a line and a criterion that need the same work name one fix. A passage is
 *    written anew by one job of a run, the first that names it; what the others found there is found again after.
 *  - A run's texts go into the draft by apply(), and out again by undo(). Neither charges or gives back a word. One
 *    that went in once goes in again only when its own fix is asked for: the draft may have been written anew since.
 *  - Whose: a person's own draft only, by its ulid; any other is answered as one that is not there (null, `gone`).
 *  - View holds raw strings of the customer and of the AI: whoever prints them escapes them.
 *
 * Runs in the current site's tenant context. Holds no state.
 *
 * @phpstan-import-type View from AiTextRuns as RunView
 *
 * @phpstan-type Found array{code: string, passage: string|null, row: string, text: string, numbers: array<string, int|float>}
 * @phpstan-type Fix array{by: string, key: string, most: int, why: string, label: string, tip: string}
 * @phpstan-type Changed array{key: string, was: string, now: string, stands: bool, kept: bool, to_read: list<string>, lost: list<string>}
 * @phpstan-type Check array{key: string, label: string, term: string, state: string, score: int|null, was: int|null, said: string, found: list<Found>, fix: Fix, job: array{state: string, error: string, charged: int}|null, work: string, changes: list<Changed>}
 * @phpstan-type All array{keys: list<string>, most: int}
 * @phpstan-type Reading array{state: string, error: string, may_ask: bool, why: string, saw: array{ulid: string, run: int, status: string, words_charged: int}|null}
 * @phpstan-type Run array{saw: array{ulid: string, run: int, status: string, words_charged: int}, status: string, error: string, words_charged: int, coming: bool, to_apply: int, left: list<string>}
 * @phpstan-type View array{ulid: string, run: int, print: string, least: int, average: float|null, low: int, criteria: list<Check>, lines: list<Check>, all: All, all_lines: All, figures: array{count: int, to_read: list<array{words: string, passage: string, row: string}>}, data: list<array{key: string, label: string}>, reading: Reading|null, fixes: Run|null, refusal: string, words_left: int}
 * @phpstan-type Read array{draft: AiPostDraft, entry: Entry|null, brief: PostBrief, outline: PostOutline, titles: list<string>, excerpt: string, source: AiTextSource, passages: list<Passage>, material: string}
 * @phpstan-type Answer array{ok: bool, code: string, run: RunView|null}
 * @phpstan-type Applied array{ok: bool, code: string, put: list<string>, there: list<string>, left: list<array{key: string, why: string}>}
 */
final readonly class AiDraftCheck
{
    /** A criterion below this score is not reached. */
    public const int LEAST = 9;

    /**
     * The codes with a sentence of their own here, whoever answers them; any other is one of AiTextOffer::sentence. Of
     * this class alone: the draft is not written to its end, the texts of the last run are not in the draft yet, the
     * price is no longer the one the person saw, there is no such draft, the post's address may be known already. Of
     * `too_long` and `nothing` those of the upgrade box speak of a choice of jobs, and there is none here. The last
     * eight are why a text was not put in (PassageRefusal); of its `changed` see leftSentence().
     */
    public const array CODES = [
        'unfinished', 'unapplied', 'price', 'gone', 'published', 'room', 'changed', 'repeats', 'unreadable', 'too_long', 'nothing',
        'missing', 'twice', 'fixed', 'blank', 'links', 'not_text', 'malformed', 'too_large',
    ];

    /** The fixes by AI in the order in which they choose their passages. */
    private const array FIXES = [
        EditInstruction::AnswerReader, EditInstruction::CallToAction, EditInstruction::Keyword, EditInstruction::NameSource, EditInstruction::ShortSentences,
        EditInstruction::Rhythm, EditInstruction::LessRepetition, EditInstruction::Longer, EditInstruction::ShortAnswer,
    ];

    /** The fix of each criterion that has one. */
    private const array CRITERIA = [
        'intent' => EditInstruction::AnswerReader, 'trust' => EditInstruction::NameSource, 'cite' => EditInstruction::ShortAnswer,
        'read' => EditInstruction::ShortSentences, 'aivoice' => EditInstruction::Rhythm,
    ];

    /** The lines, each with what it is about and its fix by AI. */
    private const array LINES = [
        'keyword' => [[CheckCode::KeywordNotInOpening, CheckCode::KeywordNotInHeading], EditInstruction::Keyword],
        'depth' => [[CheckCode::TooThin], EditInstruction::Longer],
        'answers' => [[CheckCode::SectionWithoutAnswer], EditInstruction::ShortAnswer],
        'seo_title' => [[CheckCode::SeoTitleMissing, CheckCode::SeoTitleTooLong], null],
        self::DESCRIPTION => [[CheckCode::SeoDescriptionMissing, CheckCode::SeoDescriptionTooLong], null],
        self::ADDRESS => [[CheckCode::AddressTooLong, CheckCode::AddressHoldsYear], null],
        'links' => [[CheckCode::NoInnerLink], null],
        'figures' => [[CheckCode::FigureWithoutSource], EditInstruction::NameSource],
        'sentences' => [[CheckCode::LongSentence, CheckCode::LongParagraph], EditInstruction::ShortSentences],
        'repeated' => [[CheckCode::KeywordRepeated], EditInstruction::LessRepetition],
        'pictures' => [[CheckCode::TooFewPictures], null],
        'cover' => [[CheckCode::CoverWithoutDescription], null],
        'call' => [[CheckCode::CallGeneral, CheckCode::CallMissing], EditInstruction::CallToAction],
    ];

    /** The two lines code puts right by itself (tidy). */
    public const string DESCRIPTION = 'seo_description';

    public const string ADDRESS = 'address';

    public function __construct(
        private AiPostDrafts $drafts,
        private AiTextRuns $runs,
        private AiEntryRights $rights,
        private AiWordQuota $quota,
        private EntryPassages $passages,
        private CategoryTemplates $templates,
        private OwnHosts $hosts,
    ) {}

    /**
     * The checks of the draft; null when it is not there, not the person's, not theirs to edit any more, not finished
     * or not readable.
     *
     * @return View|null
     */
    public function view(User $user, string $ulid, AiDraftForm $form = new AiDraftForm): ?array
    {
        $read = $this->read($user, $ulid);
        if (is_string($read)) {
            return null;
        }
        ['draft' => $draft, 'entry' => $entry, 'passages' => $passages] = $read;
        $runs = $this->runs->overDraft($user, $draft);
        $verdict = $this->verdict($read, $runs[AiTextRun::CHECK] ?? null);
        $findings = $this->findings($read, $form, $verdict);
        $jobs = self::jobs($read, $findings);
        [$changes, $fixes, $before] = $this->made($read, $form, $runs[AiTextRun::EDIT] ?? null);
        $reading = $this->reading($read, $runs[AiTextRun::CHECK] ?? null, $verdict !== null);
        $figures = PostFigures::unsupported('', array_column($passages, 'text'));
        // a run over the draft this one took the place of says nothing about it
        $states = ($runs[AiTextRun::EDIT]['gone'] ?? true) ? [] : array_column($runs[AiTextRun::EDIT]['view']['jobs'], null, 'key');

        $check = function (string $key, string $label, array $codes, ?EditInstruction $by, bool $scored, bool $asked) use ($read, $form, $findings, $jobs, $changes, $states, $before, $reading): array {
            /** @var list<CheckCode> $codes */
            $found = self::ofCodes($findings, $codes);
            $waits = $asked && $reading !== null && $reading['state'] !== 'done' ? $reading['state'] : null;
            $score = $scored && $waits === null ? CheckScore::of($found) : null;
            $low = $scored ? $score !== null && $score < self::LEAST : $found !== [];
            $mine = $by === null ? [] : $changes[$by->value] ?? [];
            $stands = array_any($mine, static fn (array $change): bool => $change['stands']);
            $job = $by === null ? null : $states[$by->value] ?? null;
            $said = self::said($key, $found, $read['draft']->locale);

            return [
                'key' => $key, 'label' => $label, 'term' => $scored ? self::word('term_'.$key) : '',
                'state' => $state = match (true) {
                    ($job['state'] ?? '') === AiTextRun::WAITS => 'fixing',
                    $waits !== null => $waits,
                    $low => $stands ? 'fixed_low' : 'low',
                    default => $stands ? 'fixed' : 'ok',
                },
                'score' => $score,
                'was' => $score !== null && $stands && ! $asked ? CheckScore::of(self::ofCodes($before, $codes)) : null,
                'said' => match ($state) {
                    'looking', 'failed', 'unasked', 'too_long', 'refused' => self::word('reading_'.$state),
                    'fixed_low' => $scored ? self::word('fixed_low', ['least' => self::LEAST, 'why' => $said]) : self::word('fixed_low_line', ['why' => $said]),
                    default => $said,
                },
                'found' => array_map(static fn (CheckFinding $finding): array => self::found($finding, $read), $found),
                'fix' => ! $low || $waits !== null ? self::noFix() : $this->fix($key, $by === null ? null : $jobs[$by->value] ?? null, $read, $form),
                'job' => $job === null ? null : ['state' => $job['state'], 'error' => $job['error'], 'charged' => $job['charged']],
                'work' => (string) $by?->value,   // whose texts `changes` are, for apply() and undo()
                'changes' => $mine,
            ];
        };
        $criteria = [];
        foreach (CheckCriterion::cases() as $criterion) {
            $applies = match ($criterion) {
                CheckCriterion::Intent => $reading !== null,
                CheckCriterion::Trust, CheckCriterion::Fact => $figures !== [],
                default => true,
            };
            if ($applies) {
                $criteria[] = $check($criterion->value, self::word('c_'.$criterion->value), $criterion->codes(), self::CRITERIA[$criterion->value] ?? null, true, $criterion === CheckCriterion::Intent);
            }
        }
        $lines = [];
        foreach (self::linesOf($read['brief']) as $key) {
            $applies = match ($key) {
                'keyword', 'repeated' => trim($read['brief']->keyword) !== '',
                'figures' => $figures !== [],
                self::ADDRESS => self::address($read, $form) !== '',
                'cover' => $form->coverDescription !== null,
                'call' => $reading !== null,
                default => true,
            };
            if ($applies) {
                $lines[] = $check($key, self::word('l_'.$key), self::LINES[$key][0], self::LINES[$key][1], false, $key === 'call');
            }
        }
        $scores = array_values(array_filter(array_column($criteria, 'score'), is_int(...)));

        return [
            'ulid' => $draft->ulid, 'run' => $draft->run, 'print' => self::printOf($read), 'least' => self::LEAST,
            'average' => $scores === [] ? null : round(array_sum($scores) / count($scores), 1),
            'low' => count(array_filter($scores, static fn (int $score): bool => $score < self::LEAST)),
            'criteria' => $criteria, 'lines' => $lines,
            'all' => $this->all(array_filter($criteria, static fn (array $one): bool => $one['score'] !== null && $one['score'] < self::LEAST), $jobs, $read),
            'all_lines' => $this->all($lines, $jobs, $read),
            'figures' => ['count' => count($figures), 'to_read' => array_map(static fn (PostFigure $figure): array => [
                'words' => $figure->words, 'passage' => $passages[$figure->place]->place, 'row' => self::rowOf($passages[$figure->place]->place, $read),
            ], PostFigures::unsupported($read['material'], array_column($passages, 'text')))],
            'data' => array_map(static fn (string $key): array => ['key' => $key, 'label' => self::word('data_'.$key)], $this->data($entry)),
            'reading' => $reading, 'fixes' => $fixes,
            'refusal' => (string) $this->refusal($user, $read, AiTask::Rewrite), 'words_left' => $this->quota->state()['left'],
        ];
    }

    /**
     * Start the fixes $keys, one of a check or those of `all`: one run, a job each. $most is the price the person was
     * shown for them: a run that could cost more is not started (`price`). None starts while a row is written anew, or
     * was stopped and may still come in (`one`). $print is that of the view the person looks at: over a draft that moved on
     * since, in its run or in its text, nothing starts (`changed`).
     *
     * @param  array<array-key, mixed>  $keys  as the browser sends them
     * @param  mixed  $saw  `fixes.saw` of the view the person looks at, null when it had none
     * @return Answer
     */
    public function start(User $user, string $ulid, array $keys, int $most, string $print, mixed $saw = null): array
    {
        $read = $this->read($user, $ulid);
        if (is_string($read)) {
            return self::no($read);
        }
        $draft = $read['draft'];
        if ($draft->isLanding()) {
            return self::no('one');
        }
        $runs = $this->runs->overDraft($user, $draft);
        if (isset($runs[AiTextRun::EDIT]) && AiTextStatus::from($runs[AiTextRun::EDIT]['view']['status'])->isActive()) {
            return self::no('one');
        }
        if (($this->made($read, null, $runs[AiTextRun::EDIT] ?? null)[1]['to_apply'] ?? 0) > 0) {
            return self::no('unapplied');
        }
        if (! hash_equals(self::printOf($read), $print)) {
            return self::no('changed');
        }
        $all = self::jobs($read, $this->findings($read, new AiDraftForm, $this->verdict($read, $runs[AiTextRun::CHECK] ?? null)));
        $jobs = array_filter($all, static fn (string $key): bool => in_array($key, $keys, true), ARRAY_FILTER_USE_KEY);
        if ($jobs === [] || count($jobs) !== count($keys)) {
            return self::no($keys === [] ? 'nothing' : 'changed');
        }
        if ($this->runs->price($read['source'], array_values($jobs), $draft->locale)['most'] > $most) {
            return self::no('price');
        }
        $started = $this->runs->start($user, self::subject($draft), $read['source'], array_values($jobs), $saw, AiPostDrafts::stateOf($draft));

        return ['ok' => $started['ok'], 'code' => $started['code'], 'run' => $started['run']];
    }

    /**
     * The draft as it was read: its run and every text a fix works on and is priced by.
     *
     * @param  Read  $read
     */
    private static function printOf(array $read): string
    {
        return md5((string) json_encode([$read['draft']->ulid, $read['draft']->run, $read['source']->toStorage()]));
    }

    /**
     * Ask the model whether the text answers the reader's questions and calls to something real. Free; a text is asked
     * about once, and a draft as often a day as AiTextRuns allows.
     *
     * @param  mixed  $saw  `reading.saw` of the view the person looks at, null when it had none
     * @return Answer
     */
    public function ask(User $user, string $ulid, mixed $saw = null): array
    {
        $read = $this->read($user, $ulid);
        if (is_string($read)) {
            return self::no($read);
        }
        ['questions' => $questions, 'material' => $material] = self::question($read);
        $asked = $this->runs->check($user, self::subject($read['draft']), $read['source'], $questions, $material, $saw);

        return ['ok' => $asked['ok'], 'code' => $asked['code'], 'run' => $asked['run']];
    }

    /**
     * Put the texts of the run into the draft: all that are kept and never went in, or those of the fix $key alone (used
     * again after undo). `put`, the changes made; `there`, those the draft holds already, so doing it twice changes
     * nothing; `left`, those whose passage was changed since.
     *
     * @param  mixed  $saw  `fixes.saw` of the view the person looks at
     * @return Applied
     */
    public function apply(User $user, string $ulid, mixed $saw, ?string $key = null): array
    {
        return $this->settle($user, $ulid, $saw, $key, true);
    }

    /**
     * Give the draft its old texts back where those of the fix $key still stand (`put`); `left`, those that went in and
     * that somebody went on with. The run keeps its texts, so apply() puts them in again.
     *
     * @param  mixed  $saw  `fixes.saw` of the view the person looks at
     * @return Applied
     */
    public function undo(User $user, string $ulid, mixed $saw, string $key): array
    {
        return $this->settle($user, $ulid, $saw, $key, false);
    }

    /**
     * What code puts right by itself, free: the description Google is given cut to its length, the address made short and
     * without a year. The excerpt, where it is what Google is given, is cut in the draft (`stored`); the form's own
     * description and the address are the form's to hold, so `now` is for the screen to put there. An address is
     * changed only while the post was never published.
     *
     * @param  string  $line  self::DESCRIPTION or self::ADDRESS
     * @return array{ok: bool, code: string, was: string, now: string, stored: bool}
     */
    public function tidy(User $user, string $ulid, int $run, string $line, AiDraftForm $form = new AiDraftForm): array
    {
        $no = static fn (string $code): array => ['ok' => false, 'code' => $code, 'was' => '', 'now' => '', 'stored' => false];
        $read = $this->read($user, $ulid);
        $why = is_string($read) ? $read : $this->refusal($user, $read, AiTask::Rewrite) ?? ($read['draft']->run === $run ? null : 'changed');
        if (is_string($read) || $why !== null) {
            return $no((string) $why);
        }
        [$was, $now] = self::tidied($read, $line, $form);
        if ($now === '') {
            return $no('nothing');
        }
        if ($line === self::ADDRESS || trim($form->seoDescription) !== '') {
            return ['ok' => true, 'code' => '', 'was' => $was, 'now' => $now, 'stored' => false];
        }
        $isThat = false;
        $code = $this->drafts->applyChanges($user, $ulid, static function (AiPostDraft $draft) use ($run, $now, &$isThat): array {
            $isThat = $draft->run === $run;

            return $isThat ? ['excerpt' => $now] : [];
        });

        return $code !== '' || ! $isThat ? $no($code !== '' ? $code : 'changed') : ['ok' => true, 'code' => '', 'was' => $was, 'now' => $now, 'stored' => true];
    }

    /**
     * What tidy() makes of the line: as it is, and as it would be, «» when code can do nothing for it.
     *
     * @param  Read  $read
     * @return array{string, string}
     */
    private static function tidied(array $read, string $line, AiDraftForm $form): array
    {
        [$was, $now] = match ($line) {
            self::DESCRIPTION => [$was = self::description($read, $form), self::shortDescription($was, $read['draft']->locale)],
            self::ADDRESS => [$was = self::address($read, $form), self::isPublished($read['entry']) ? '' : TextChecks::shortAddress($was)],
            default => ['', ''],
        };

        return [$was, $now === $was ? '' : $now];
    }

    /** The sentence of a code an answer or a view holds; «» for none. $need: the AI words asked for, for `quota`. */
    public static function sentence(string $code, int $need = 0): string
    {
        return match (true) {
            $code === '' => '',
            in_array($code, self::CODES, true) => self::word('err_'.$code),
            default => AiTextOffer::sentence($code, 'post', $need),
        };
    }

    /**
     * The sentence of a `why` in `left` of apply(), or of undo() with $undone. `changed` says there that the passage
     * is another one now, not that the person looks at an old state.
     */
    public static function leftSentence(string $why, bool $undone = false): string
    {
        return $why === 'changed' ? self::word($undone ? 'left_undone' : 'left_changed') : self::sentence($why);
    }

    /** @return Applied */
    private function settle(User $user, string $ulid, mixed $saw, ?string $key, bool $kept): array
    {
        $done = ['ok' => false, 'code' => 'gone', 'put' => [], 'there' => [], 'left' => []];
        $code = $this->drafts->applyChanges($user, $ulid, function (AiPostDraft $draft, array $rows) use ($user, $saw, $key, $kept, &$done): array {
            // to give one's own text back asks less than to put a new one in
            $why = $kept ? $this->runs->refusal($user, self::subject($draft)) : $this->rights->editRefusal($user, $draft->entry_id);
            if ($why !== null) {
                $done['code'] = $why;

                return [];
            }
            /** @var list<array{heading: string, blocks: list<PostBlock>}> $rows */
            ['source' => $source] = $made = $this->runs->settle($user, $draft, AiTextSource::draft($rows), $saw, $key, $kept);
            unset($made['source']);
            $done = $made;

            return $made['ok'] ? ['rows' => $source->rows] : [];
        });

        return $code === '' ? $done : [...$done, 'ok' => false, 'code' => $code];
    }

    /**
     * The draft and all the checks read of it; a code when there is none to check.
     *
     * @return Read|string
     */
    private function read(User $user, string $ulid): array|string
    {
        $draft = Str::isUlid($ulid) ? AiPostDraft::query()->where('ulid', $ulid)->where('user_id', $user->id)->first() : null;
        $entry = $draft?->entry_id === null ? null : Entry::query()->whereKey($draft->entry_id)->withExists('routes')->first();
        if ($draft === null || ($draft->entry_id !== null && $entry === null)) {
            return 'gone';
        }
        $why = $this->rights->entryEditRefusal($user, $entry);
        if ($why !== null) {
            return $why;
        }
        if ($draft->isBusy()) {
            return 'one';
        }
        try {
            $brief = $draft->postBrief();
            $outline = $draft->postOutline();
            $finish = $draft->writtenFinish();
            if ($outline === null || $finish === null || ! AiPostDrafts::isFinished($draft)) {
                return 'unfinished';
            }
            $source = AiTextSource::draft(AiPostDrafts::rowsOf($draft));
        } catch (PostStorageException $e) {
            report($e);

            return 'unreadable';
        }

        return [
            'draft' => $draft, 'entry' => $entry, 'brief' => $brief, 'outline' => $outline, 'titles' => $finish->titles, 'excerpt' => $finish->excerpt,
            'source' => $source, 'passages' => $source->passages($this->passages), 'material' => AiPostDrafts::material($brief, $outline),
        ];
    }

    /** @param  Read  $read */
    private function refusal(User $user, array $read, AiTask $task): ?string
    {
        return $this->rights->siteRefusal($task) ?? $this->rights->entryRefusal($user, $read['entry'], $read['draft']->locale);
    }

    private static function subject(AiPostDraft $draft): AiTextSubject
    {
        return AiTextSubject::draft($draft->id, $draft->ulid, $draft->locale);
    }

    /**
     * @param  list<CheckFinding>  $findings
     * @param  list<CheckCode>  $codes
     * @return list<CheckFinding>
     */
    private static function ofCodes(array $findings, array $codes): array
    {
        return array_values(array_filter($findings, static fn (CheckFinding $finding): bool => in_array($finding->code, $codes, true)));
    }

    /**
     * What the rules, and the model's answer where there is one, find in the draft. A row that is a part of its own
     * (its sources, its questions, its summary) is not asked for a short answer.
     *
     * @param  Read  $read
     * @param  array<string, mixed>|null  $verdict
     * @param  list<Passage>|null  $passages  others than the draft's own: the text as it was
     * @return list<CheckFinding>
     */
    private function findings(array $read, AiDraftForm $form, ?array $verdict, ?array $passages = null): array
    {
        $passages ??= $read['passages'];
        $address = self::address($read, $form);
        $own = array_map(fn (Passage $passage): Passage => new Passage($passage->place, $passage->mark, $passage->kind, $passage->text, links: array_map($this->hosts->relative(...), $passage->links)), $passages);
        $findings = TextChecks::findings(new CheckInput(
            $read['draft']->locale, $passages, trim($read['brief']->keyword) === '' ? null : $read['brief']->keyword, $read['brief']->words(),
            trim($form->seoTitle) !== '' ? $form->seoTitle : ($read['titles'][$form->title] ?? $read['titles'][0] ?? ''), self::description($read, $form),
            $address === '' ? null : $address, TextChecks::innerLinks($own, []), $read['material'],
            $form->pictures + TextChecks::pictures($passages), $form->coverDescription, self::sources($read['brief']),
        ));
        $findings = array_values(array_filter($findings, static fn (CheckFinding $finding): bool => $finding->code !== CheckCode::SectionWithoutAnswer
            || ($read['outline']->rows[(int) $passages[(int) $finding->passage]->place] ?? null)?->isContent() !== false));

        return $verdict === null ? $findings : [...$findings, ...self::judged($read, $verdict)];
    }

    /**
     * @param  Read  $read
     * @param  array<string, mixed>  $verdict  as EditTextStep stores it
     * @return list<CheckFinding>
     */
    private static function judged(array $read, array $verdict): array
    {
        $places = array_flip(array_column($read['passages'], 'place'));
        $rows = array_keys(self::questions($read));
        $findings = [];
        foreach (Cast::arr($verdict['unanswered'] ?? null) as $number) {
            $row = $rows[Cast::int($number) - 1] ?? null;
            if ($row !== null) {
                $findings[] = new CheckFinding(CheckCode::QuestionUnanswered, $places[$row.'.h'] ?? null);
            }
        }
        foreach (Cast::arr($verdict['strays'] ?? null) as $stray) {
            $at = $places[Cast::string(Cast::arr($stray)['place'] ?? null)] ?? null;
            if ($at !== null) {
                $findings[] = new CheckFinding(CheckCode::PassageStrays, $at);
            }
        }
        $call = CallVerdict::tryFrom(Cast::string($verdict['call'] ?? null));
        if ($call === CallVerdict::General || $call === CallVerdict::None) {
            $findings[] = new CheckFinding($call === CallVerdict::None ? CheckCode::CallMissing : CheckCode::CallGeneral, $places[Cast::string(Cast::arr($verdict['call_passage'] ?? null)['place'] ?? null)] ?? null);
        }

        return $findings;
    }

    /**
     * The jobs that go about what was found, by key, in the order in which they choose their passages; none for a
     * finding no job can change: a figure when the customer gave no source, a text with no call to action, a long
     * paragraph (a passage is written anew as one, so only the person can split it).
     *
     * @param  Read  $read
     * @param  list<CheckFinding>  $findings
     * @return array<string, AiTextJob>
     */
    private static function jobs(array $read, array $findings): array
    {
        $passages = $read['passages'];
        $brief = $read['brief'];
        $places = static function (CheckCode ...$codes) use ($findings, $passages): array {
            $places = [];
            foreach ($findings as $finding) {
                if ($finding->passage !== null && in_array($finding->code, $codes, true)) {
                    $places[] = $passages[$finding->passage]->place;
                }
            }

            return array_values(array_unique($places));
        };
        $has = static fn (CheckCode $code): bool => array_any($findings, static fn (CheckFinding $finding): bool => $finding->code === $code);
        $business = self::business($brief);
        $questions = self::questions($read);
        // an open question is answered in the first text of its row
        $open = array_map(static fn (string $place): string => self::firstText($passages, (int) $place), $places(CheckCode::QuestionUnanswered));
        $strays = $places(CheckCode::PassageStrays);
        $answer = array_values(array_unique(array_filter([...$open, ...$strays], static fn (string $place): bool => $place !== '')));
        $asked = array_values(array_filter(array_map(static fn (string $place): string => $questions[(int) $place] ?? '', $answer), static fn (string $question): bool => $question !== ''));
        $heading = array_find($passages, static fn (Passage $passage): bool => $passage->kind === PassageKind::Heading);
        $keyword = [...$places(CheckCode::KeywordNotInOpening), ...($has(CheckCode::KeywordNotInHeading) && $heading !== null ? [$heading->place] : [])];
        $sources = self::sources($brief);

        $jobs = [
            EditInstruction::AnswerReader->value => $asked === [] ? null : new AiTextJob(EditInstruction::AnswerReader, places: $answer, questions: array_values(array_unique($asked)), material: $business, brand: $brief->brand),
            EditInstruction::CallToAction->value => new AiTextJob(EditInstruction::CallToAction, places: $places(CheckCode::CallGeneral), material: $business, brand: $brief->brand),
            EditInstruction::Keyword->value => new AiTextJob(EditInstruction::Keyword, places: $keyword, keyword: trim($brief->keyword)),
            EditInstruction::NameSource->value => $sources === [] ? null : new AiTextJob(EditInstruction::NameSource, places: $places(CheckCode::FigureWithoutSource), sources: $sources),
            EditInstruction::ShortSentences->value => new AiTextJob(EditInstruction::ShortSentences, places: $places(CheckCode::LongSentence)),
            EditInstruction::Rhythm->value => new AiTextJob(EditInstruction::Rhythm, places: $places(CheckCode::StockPhrase, CheckCode::EvenRhythm)),
            EditInstruction::LessRepetition->value => new AiTextJob(EditInstruction::LessRepetition, places: $places(CheckCode::KeywordRepeated), keyword: trim($brief->keyword)),
            EditInstruction::Longer->value => $has(CheckCode::TooThin) ? self::longer($read) : null,
            // the words of one answer are set by AiTextPlan
            EditInstruction::ShortAnswer->value => new AiTextJob(EditInstruction::ShortAnswer, places: $places(CheckCode::SectionWithoutAnswer)),
        ];
        $made = [];
        foreach (self::FIXES as $fix) {
            $job = $jobs[$fix->value];
            if ($job !== null && $job->places !== []) {
                $made[$fix->value] = $job;
            }
        }

        return $made;
    }

    /**
     * The row furthest under the words planned for it, its paragraphs written out by what the whole text lacks, as far
     * as one call goes.
     *
     * @param  Read  $read
     */
    private static function longer(array $read): ?AiTextJob
    {
        $lacks = [];
        $texts = [];
        foreach ($read['passages'] as $passage) {
            $row = (int) $passage->place;
            $plan = $read['outline']->rows[$row] ?? null;
            if ($plan === null || ! $plan->isContent()) {
                continue;
            }
            $lacks[$row] = ($lacks[$row] ?? $plan->words) - ($passage->kind === PassageKind::Heading && str_ends_with($passage->place, '.h') ? 0 : PostText::words($passage->text));
            if ($passage->editable && $passage->kind === PassageKind::Paragraph) {
                $texts[$row][] = $passage;
            }
        }
        $lacks = array_intersect_key($lacks, $texts);
        if ($lacks === []) {
            return null;
        }
        $thin = (int) array_search(max($lacks), $lacks, true);
        $now = AiWords::count(array_column($texts[$thin], 'text'));
        $short = $read['brief']->words() - array_sum(array_map(static fn (Passage $passage): int => PostText::words($passage->text), $read['passages']));

        return new AiTextJob(EditInstruction::Longer, words: min(EditLimits::configured(AiTask::Rewrite)->words, $now + max(1, $short)), places: array_column($texts[$thin], 'place'));
    }

    /**
     * @param  Read  $read
     * @return Fix
     */
    private function fix(string $check, ?AiTextJob $job, array $read, AiDraftForm $form): array
    {
        if (($check === self::ADDRESS || $check === self::DESCRIPTION) && self::tidied($read, $check, $form)[1] !== '') {
            return ['by' => 'code', 'key' => $check, 'most' => 0, 'why' => '', 'label' => self::word('fix_'.$check), 'tip' => self::word('tip_'.$check)];
        }
        if ($check === self::ADDRESS) {
            return self::noFix(self::isPublished($read['entry']) ? 'published' : '');
        }
        if ($check === 'seo_title' || $check === self::DESCRIPTION) {
            return ['by' => 'suggest', 'key' => $check, 'most' => 0, 'why' => '', 'label' => self::word('fix_seo_title'), 'tip' => self::word('tip_seo_title')];
        }
        // whether the figures are true is the person's to check: no text of the AI makes them so
        if ($job === null || $check === CheckCriterion::Fact->value) {
            return self::noFix();
        }
        $price = $this->runs->price($read['source'], [$job], $read['draft']->locale);
        if ($price['most'] === 0) {
            return self::noFix($price['why'][$job->key()] ?? '');
        }
        $measure = new TextMeasure($read['draft']->locale);

        return ['by' => 'ai', 'key' => $job->key(), 'most' => $price['most'], 'why' => '', 'label' => self::word('fix_'.$job->key()), 'tip' => self::word('tip_'.$job->key(), [
            'most' => AiSeoRun::number($price['most']), 'least' => $measure->answerLeast(), 'upto' => $measure->paragraphMost(), 'unit' => self::word('unit_'.$measure->unit()),
        ])];
    }

    /** @return Fix */
    private static function noFix(string $why = ''): array
    {
        return ['by' => 'none', 'key' => '', 'most' => 0, 'why' => $why, 'label' => '', 'tip' => ''];
    }

    /**
     * The fixes by AI of the checks, started together: those that have a passage left, and the most they cost.
     *
     * @param  array<array-key, Check>  $checks
     * @param  array<string, AiTextJob>  $jobs
     * @param  Read  $read
     * @return All
     */
    private function all(array $checks, array $jobs, array $read): array
    {
        $keys = array_column(array_filter(array_column($checks, 'fix'), static fn (array $fix): bool => $fix['by'] === 'ai'), 'key');
        $jobs = array_values(array_filter($jobs, static fn (string $key): bool => in_array($key, $keys, true), ARRAY_FILTER_USE_KEY));
        $price = $this->runs->price($read['source'], $jobs, $read['draft']->locale);

        return ['keys' => array_values(array_diff(array_map(static fn (AiTextJob $job): string => $job->key(), $jobs), array_keys($price['why']))), 'most' => $price['most']];
    }

    /**
     * What the run over the draft made: its changes by job, each with whether it stands in the draft now; the run as the
     * screen needs it; and what the rules find in the text it was started from. Of a run over a draft since started over
     * only `saw` is told, for start(): its status and error are «», its words 0.
     *
     * @param  Read  $read
     * @param  AiDraftForm|null  $form  null: the findings are not asked for
     * @param  array{view: RunView, row: AiTextRun, gone: bool}|null  $run
     * @return array{array<string, list<Changed>>, Run|null, list<CheckFinding>}
     */
    private function made(array $read, ?AiDraftForm $form, ?array $run): array
    {
        if ($run === null) {
            return [[], null, []];
        }
        ['view' => $view, 'row' => $row] = $run;
        $fixes = ['saw' => AiTextRuns::state($view), 'status' => $view['status'], 'error' => $view['error'], 'words_charged' => $view['words_charged'],
            'coming' => array_any($view['jobs'], static fn (array $job): bool => $job['coming']), 'to_apply' => 0, 'left' => []];
        if ($run['gone']) {
            return [[], [...$fixes, 'status' => '', 'error' => '', 'words_charged' => 0], []];
        }
        if ($view['changes'] === []) {
            return [[], $fixes, []];
        }
        try {
            $source = AiTextSource::fromStorage($row->source);
        } catch (PostStorageException $e) {
            report($e);

            return [[], [...$fixes, 'error' => 'unreadable'], []];
        }
        $put = AiTextPlacing::of($this->passages, $source, $read['source'])->put(AiTextPlacing::asked($row->results));
        $changes = [];
        foreach ($view['changes'] as $change) {
            $changes[$change['job']][] = [
                'key' => $change['key'], 'was' => $change['was'], 'now' => $change['now'], 'stands' => in_array($change['key'], $put['there'], true), 'kept' => $change['kept'],
                'to_read' => $change['to_read'], 'lost' => $change['lost'],
            ];
        }

        return [$changes, [...$fixes, 'to_apply' => count($put['put']), 'left' => array_column($put['left'], 'key')], $form === null ? [] : $this->findings($read, $form, null, $source->passages($this->passages))];
    }

    /**
     * The model's answer about the text as it is now; null when it has none.
     *
     * @param  Read  $read
     * @param  array{view: RunView, row: AiTextRun, gone: bool}|null  $run
     * @return array<string, mixed>|null
     */
    private function verdict(array $read, ?array $run): ?array
    {
        return $run !== null && $run['view']['status'] === AiTextStatus::Done->value && $this->isAbout($read, $run) ? $run['view']['verdict'] : null;
    }

    /**
     * Whether the question was asked of the text and the questions as they are now.
     *
     * @param  Read  $read
     * @param  array{view: RunView, row: AiTextRun, gone: bool}  $run
     */
    private function isAbout(array $read, array $run): bool
    {
        if ($run['gone']) {
            return false;
        }
        try {
            // read and written once more, so that the order of its keys is the same
            $stored = AiTextSource::fromStorage($run['row']->source)->toStorage();
        } catch (PostStorageException) {
            return false;
        }
        $ask = $run['row']->jobs[0]['ask'] ?? [];
        ['questions' => $questions, 'material' => $material] = self::question($read);

        return $stored === $read['source']->toStorage() && ($ask['questions'] ?? null) === $questions && ($ask['material'] ?? null) === $material;
    }

    /**
     * How the question stands: `unasked` (of this text), `looking`, `failed` (it may be asked again), `done`,
     * `too_long` for one call, or `refused` (it cannot be asked of this text). Null while the check by AI is off.
     *
     * @param  Read  $read
     * @param  array{view: RunView, row: AiTextRun, gone: bool}|null  $run
     * @return Reading|null
     */
    private function reading(array $read, ?array $run, bool $done): ?array
    {
        if (! AiGateway::enabled(AiTask::Check)) {
            return null;
        }
        $error = $run['view']['error'] ?? '';
        $state = match (true) {
            $done => 'done',
            $run !== null && ! $run['gone'] && AiTextStatus::from($run['view']['status'])->isActive() => 'looking',
            ($fault = AiTextRuns::checkFault($read['passages'], self::question($read), $read['draft']->locale)) !== null => $fault,
            $run !== null && $this->isAbout($read, $run) => 'failed',
            default => 'unasked',
        };
        $why = $state === 'failed' || $state === 'unasked' ? (string) $this->runs->tooOften(self::subject($read['draft']), AiTextRun::CHECK) : '';

        return ['state' => $state, 'error' => $state === 'failed' ? $error : '', 'may_ask' => $why === '' && ($state === 'failed' || $state === 'unasked'), 'why' => $why, 'saw' => $run === null ? null : AiTextRuns::state($run['view'])];
    }

    /**
     * What is asked of the model: the questions of the rows, and what the customer says of the business.
     *
     * @param  Read  $read
     * @return array{questions: list<string>, material: string}
     */
    private static function question(array $read): array
    {
        return ['questions' => array_values(self::questions($read)), 'material' => self::business($read['brief'])];
    }

    /**
     * The question each content row is to answer, by row; its heading where it has none.
     *
     * @param  Read  $read
     * @return array<int, string>
     */
    private static function questions(array $read): array
    {
        $questions = [];
        foreach ($read['outline']->rows as $i => $row) {
            if ($row->isContent()) {
                $questions[$i] = trim($row->question) !== '' ? trim($row->question) : trim($row->heading);
            }
        }

        return array_slice(array_filter($questions, static fn (string $question): bool => $question !== ''), 0, EditLimits::configured(AiTask::Check)->lines, preserve_keys: true);
    }

    private static function business(PostBrief $brief): string
    {
        return trim(implode("\n", array_filter([(string) $brief->brand, ...$brief->about, $brief->notes], static fn (string $line): bool => trim($line) !== '')));
    }

    /** @return list<string> the titles of the customer's own links that name a source */
    private static function sources(PostBrief $brief): array
    {
        $titles = array_map(static fn (PostLink $link): string => trim($link->title), $brief->links);

        return array_slice(array_values(array_unique(array_filter($titles, static fn (string $title): bool => TextChecks::namesSource($title, $brief->language)))), 0, EditLimits::configured(AiTask::Rewrite)->lines);
    }

    /**
     * The first text of row $row that may be written anew; «» for none.
     *
     * @param  list<Passage>  $passages
     */
    private static function firstText(array $passages, int $row): string
    {
        return array_find($passages, static fn (Passage $passage): bool => (int) $passage->place === $row && $passage->editable && $passage->kind === PassageKind::Paragraph)->place ?? '';
    }

    /** @param  Read  $read */
    private static function description(array $read, AiDraftForm $form): string
    {
        return trim($form->seoDescription) !== '' ? trim($form->seoDescription) : Str::squish($read['excerpt']);
    }

    private static function shortDescription(string $text, string $language): string
    {
        return mb_strlen(TextMeasure::composed($text)) <= SeoPairLint::DESCRIPTION_MAX ? $text : SeoTextCutter::fit($text, [SeoPairLint::DESCRIPTION_MIN, SeoPairLint::DESCRIPTION_MAX], $language, false);
    }

    /**
     * The address the form holds, else the one a form makes of the title; «» when none can be made.
     *
     * @param  Read  $read
     */
    private static function address(array $read, AiDraftForm $form): string
    {
        return trim($form->address) !== '' ? trim($form->address)
            : Slugger::fromTitle($read['titles'][$form->title] ?? $read['titles'][0] ?? '', $read['draft']->locale, static fn (): array => []);
    }

    /** Whether the post is, was or is about to be on the website: its address may be known to somebody. */
    private static function isPublished(?Entry $entry): bool
    {
        return $entry !== null && ($entry->published_at !== null || $entry->getAttribute('routes_exists') !== false);
    }

    /**
     * What the storefront tells machines of such a post whatever its text is (Storefront\Rendering\EntryPage): the
     * article and the way to it. A post on a job layout is no article; its own data turns on more than the draft, so it
     * is not promised here.
     *
     * @return list<string>
     */
    private function data(?Entry $entry): array
    {
        $category = $entry?->primaryCategory();
        $template = $entry?->template_override !== null && TemplateCatalog::fits($entry->template_override, TemplateCatalog::ROLE_POST)
            ? $entry->template_override : ($category === null ? null : $this->templates->detail($category));

        return TemplateCatalog::isJob($template) ? ['breadcrumb'] : ['article', 'breadcrumb'];
    }

    /** @return list<string> the lines a post of its kind is held to, in their order */
    private static function linesOf(PostBrief $brief): array
    {
        $not = match ($brief->kind) {
            PostKind::Guide => [],
            PostKind::News => ['answers', 'repeated', 'call'],
            PostKind::Product, PostKind::Page => ['figures', 'repeated'],
            PostKind::Landing => ['keyword', 'seo_title', self::DESCRIPTION, self::ADDRESS, 'links', 'figures', 'repeated'],
            PostKind::Blog => ['keyword', 'seo_title', self::DESCRIPTION, self::ADDRESS, 'links', 'repeated', 'call'],
            PostKind::Social => ['keyword', 'answers', 'seo_title', self::DESCRIPTION, self::ADDRESS, 'links', 'figures', 'repeated', 'pictures', 'cover'],
            PostKind::Deep => ['pictures', 'cover', 'call'],
        };

        return array_values(array_diff(array_keys(self::LINES), $not));
    }

    /**
     * What was found, in one sentence per kind; that nothing was, for a check with none.
     *
     * @param  list<CheckFinding>  $found
     */
    private static function said(string $check, array $found, string $language): string
    {
        if ($found === []) {
            // a language with no list of stock phrases was not read for them
            return self::word('ok_'.$check.($check === CheckCriterion::AiVoice->value && StockPhrases::in($language) === [] ? '_rhythm' : ''));
        }
        $kinds = [];
        foreach ($found as $finding) {
            $kinds[$finding->code->value][] = $finding->numbers;
        }
        $unit = (new TextMeasure($language))->unit();
        $lines = [];
        foreach ($kinds as $code => $numbers) {
            $first = $numbers[0];
            $counts = array_map(static fn (array $one): int|float => $one['figures'] ?? $one['sentences'] ?? $one['paragraphs'] ?? $one['phrases'] ?? 1, $numbers);
            $lines[] = self::word('f_'.$code, [
                ...$first, 'n' => count($numbers), 'sum' => array_sum($counts), 'longest' => max(array_map(static fn (array $one): int|float => $one[$unit] ?? 0, $numbers)),
                // the words of a whole text are signs in Japanese and Chinese (PostText::words)
                'unit' => self::word('unit_'.($code === CheckCode::TooThin->value ? (in_array(TranslationRules::base($language), ['ja', 'zh'], true) ? 'characters' : 'words') : $unit)),
            ]);
        }

        return implode(' ', $lines);
    }

    /**
     * @param  Read  $read
     * @return Found
     */
    private static function found(CheckFinding $finding, array $read): array
    {
        $passage = $finding->passage === null ? null : $read['passages'][$finding->passage];

        return ['code' => $finding->code->value, 'passage' => $passage?->place, 'row' => $passage === null ? '' : self::rowOf($passage->place, $read), 'text' => Str::limit($passage->text ?? '', 160, '…'), 'numbers' => $finding->numbers];
    }

    /**
     * The heading of the row a passage stands in.
     *
     * @param  Read  $read
     */
    private static function rowOf(string $place, array $read): string
    {
        return $read['source']->rows[(int) $place]['heading'] ?? '';
    }

    /** @param  array<string, int|float|string>  $with */
    private static function word(string $key, array $with = []): string
    {
        return Cast::string(__('entries.ai_check.'.$key, $with));
    }

    /** @return Answer */
    private static function no(string $code): array
    {
        return ['ok' => false, 'code' => $code, 'run' => null];
    }
}
