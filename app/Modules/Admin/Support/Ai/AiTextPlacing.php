<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Models\AiTextRun;
use App\Modules\Cms\Support\EntryPassages;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageChange;
use App\Modules\Shared\Ai\Checks\PassageKind;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditText;
use App\Modules\Shared\Support\ScriptSigns;

/**
 * Where the texts of a run go in a form that went on since the run read it, as often as they are asked for.
 *
 *  - A passage is found at its place with its mark, or at the only place its mark stands now. The run's own new
 *    text at that place is that passage too, so what goes behind it still does after it was put in.
 *  - A new text is in the form already only where it belongs: at the place of its passage or NEAR it, as far more
 *    as the text grew or shrank, and never in a passage that stood in the text before. Texts are compared by what
 *    a reader sees, since a form may write the markup anew.
 *  - An added text that a person went on with is theirs from then on: left alone like any passage typed over, never
 *    put in a second time. One that is gone goes in again: taken back and deleted look the same here.
 *
 * Holds values only.
 *
 * @phpstan-import-type Change from AiTextRun
 */
final readonly class AiTextPlacing
{
    /** How many passages a text may have moved by itself. */
    private const int NEAR = 3;

    /** Up to how many words a text is short: one of them changed leaves few of the others side by side. */
    private const int FEW = 8;

    /**
     * @param  list<Passage>  $now
     * @param  array<array-key, int>  $standing  their numbers by place
     * @param  array<string, int>  $marked  and by mark, the last of several alike
     * @param  array<array-key, int>  $places  the numbers of the passages the run read, by place
     * @param  array<string, int>  $before  how often each mark stood in the text the run read
     * @param  array<string, int>  $marks  how often each stands now
     */
    private function __construct(private EntryPassages $reader, private AiTextSource $form, private array $now, private array $standing, private array $marked, private array $places, private array $before, private array $marks) {}

    /** @param  AiTextSource  $source  the text the run read */
    public static function of(EntryPassages $reader, AiTextSource $source, AiTextSource $form): self
    {
        $read = $source->passages($reader);
        $now = $form->passages($reader);
        $marks = array_column($now, 'mark');

        return new self($reader, $form, $now, array_flip(array_column($now, 'place')), array_flip($marks), array_flip(array_column($read, 'place')), array_count_values(array_column($read, 'mark')), array_count_values($marks));
    }

    /**
     * The form's text with the kept ones of $results put in: `put`, what went in; `there`, what it holds already,
     * a text given back since included; `left`, what was not touched and why. By the key of the change.
     *
     * @param  list<Change>  $results
     * @return array{source: AiTextSource, put: list<string>, there: list<string>, left: list<array{key: string, why: string}>}
     */
    public function put(array $results): array
    {
        $changes = $keys = $there = $left = [];
        foreach (self::inOrder($results) as $key => $change) {
            $adds = $change['action'] !== 'replace';
            if ($adds) {
                [$at, $is] = $this->behind($key, $change, $results);
            } else {
                [$at, $new] = $this->stands($change['place'], $change['mark'], $change);
                $is = $new !== null;
            }
            if ($is) {
                $there[] = (string) $key;
            } elseif ($change['kept'] && $at === null) {
                $left[] = ['key' => (string) $key, 'why' => 'changed'];
            } elseif ($change['kept']) {
                $passage = $this->now[$at];
                $changes[] = $adds
                    ? PassageChange::insertAfter($passage->place, $passage->mark, $change['text'], $change['markup'])
                    : PassageChange::replace($passage->place, $passage->mark, $change['text'], $change['markup']);
                $keys[] = (string) $key;
            }
        }
        [$source, $result] = $this->form->change($this->reader, $changes);
        foreach ($result->refused as $refused) {
            $left[] = ['key' => $keys[$refused['change']], 'why' => $refused['why']->value];
            unset($keys[$refused['change']]);
        }

        return ['source' => $source, 'put' => array_values($keys), 'there' => $there, 'left' => $left];
    }

    /**
     * The changes as they are asked for: those of the job $job, else all that never went into the draft. The others
     * are not kept here, so put() names those that stand and puts none in.
     *
     * @param  list<Change>  $results
     * @return list<Change>
     */
    public static function asked(array $results, ?string $job = null): array
    {
        return array_map(static fn (array $change): array => [...$change, 'kept' => $change['kept'] && ($job === null ? ! ($change['applied'] ?? false) : $change['job'] === $job)], $results);
    }

    /**
     * A draft's text with those texts of the job $job that still stand in it taken back: what $source, the text
     * the run read, holds there stands again, and a text added goes. `back`, their keys; `left`, those that
     * somebody went on with since, which stay as they are. One that is not in the text is in neither.
     *
     * @param  list<Change>  $results
     * @return array{source: AiTextSource, back: list<string>, left: list<string>}
     */
    public function giveBack(AiTextSource $source, array $results, string $job): array
    {
        $headings = array_column($this->form->rows, 'heading');
        $blocks = array_column($this->form->rows, 'blocks');
        $back = $left = [];
        foreach (array_filter($results, static fn (array $change): bool => $change['job'] === $job) as $key => $change) {
            $adds = $change['action'] !== 'replace';
            if ($adds) {
                [$old, $is] = $this->behind($key, $change, $results);
                $at = $is ? $this->added($old, $change) : [];
            } else {
                [$old, $new] = $this->stands($change['place'], $change['mark'], $change);
                $at = $new === null ? [] : [$new];
            }
            if ($at === []) {
                if ($old === null) {
                    $left[] = (string) $key;
                }

                continue;
            }
            [$fromRow, $from] = explode('.', $change['place']);
            foreach ($at as $i) {
                [$row, $block] = explode('.', $this->now[$i]->place);
                if ($adds) {
                    unset($blocks[(int) $row][(int) $block]);
                } elseif ($block === 'h' && $from === 'h') {
                    $headings[(int) $row] = $source->rows[(int) $fromRow]['heading'];
                } elseif ($block !== 'h' && $from !== 'h') {
                    $blocks[(int) $row][(int) $block] = $source->rows[(int) $fromRow]['blocks'][(int) $from];
                }
            }
            $back[] = (string) $key;
        }

        return ['source' => AiTextSource::draft(array_map(static fn (string $heading, array $row): array => ['heading' => $heading, 'blocks' => array_values($row)], $headings, $blocks)), 'back' => $back, 'left' => $left];
    }

    /**
     * The passages, side by side, that are the added text $change, looked for behind passage $behind, or near where
     * it was to go when that one is not found.
     *
     * @param  Change  $change
     * @return list<int>
     */
    private function added(?int $behind, array $change): array
    {
        $lines = self::linesOf($change['now']);
        $near = $behind !== null ? array_slice($this->now, $behind + 1, preserve_keys: true) : $this->around($this->places[$change['place']] ?? 0, count($lines));
        foreach (array_keys($near) as $from) {
            $held = $at = [];
            for ($i = $from; isset($near[$i]) && $this->isNew($near[$i]) && count($held) < count($lines); $i++) {
                array_push($held, ...self::linesOf($near[$i]->text));
                $at[] = $i;
            }
            if ($held === $lines) {
                return $at;
            }
        }

        return [];
    }

    /**
     * The lines a reader sees of a text, each with single spaces.
     *
     * @return list<string>
     */
    public static function linesOf(string $text): array
    {
        $lines = array_map(static fn (string $line): string => EditText::tidy(preg_replace('/\p{Z}+/u', ' ', $line) ?? $line, false), explode("\n", $text));

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    /**
     * Where the passage read as $place and $mark stands now: as it was, or as $rewritten, the run's new text of it.
     *
     * @param  Change|null  $rewritten
     * @return array{int|null, int|null}
     */
    private function stands(string $place, string $mark, ?array $rewritten): array
    {
        $at = $this->standing[$place] ?? null;
        if ($at !== null && $this->now[$at]->mark === $mark) {
            return [$at, null];
        }
        if ($at !== null && $rewritten !== null && self::says($this->now[$at], $rewritten)) {
            return [null, $at];
        }
        // one of several alike cannot be told from the others
        if (($this->marks[$mark] ?? 0) === 1 && ($this->before[$mark] ?? 0) === 1) {
            return [$this->marked[$mark], null];
        }
        $near = null;
        $from = $this->places[$place] ?? null;
        if ($rewritten === null || $from === null) {
            return [null, null];
        }
        foreach ($this->around($from) as $i => $passage) {
            if ($this->isNew($passage) && self::says($passage, $rewritten) && ($near === null || abs($i - $from) < abs($near - $from))) {
                $near = $i;
            }
        }

        return [null, $near];
    }

    /**
     * Behind which passage the added text $change goes, and whether it is there; null when its passage is not found,
     * or a person went on with the text.
     *
     * @param  Change  $change
     * @param  list<Change>  $results
     * @return array{int|null, bool}
     */
    private function behind(int $key, array $change, array $results): array
    {
        $beside = array_filter($results, static fn (array $other): bool => $other['place'] === $change['place'] && $other['mark'] === $change['mark']);
        $rewritten = array_find($beside, static fn (array $other): bool => $other['action'] === 'replace');
        [$old, $new] = $this->stands($change['place'], $change['mark'], $rewritten);
        $at = $old ?? $new;
        // the texts of the run that go behind the same passage, and of them those that go before this one
        $adds = array_filter($beside, static fn (array $other): bool => $other['action'] !== 'replace');
        $most = count(array_merge(...array_map(static fn (array $other): array => self::linesOf($other['now']), array_values($adds))));
        $news = self::linesOf($change['now']);
        if ($at === null) {
            $from = $this->places[$change['place']] ?? null;

            return [null, $from !== null && $this->holds($this->around($from, $most), $news)];
        }
        $first = [];
        foreach (self::inOrder($adds) as $other => $add) {
            if ($other === $key) {
                break;
            }
            array_push($first, ...self::linesOf($add['now']));
        }
        while (isset($this->now[$at + 1]) && $this->isNew($this->now[$at + 1]) && array_diff(self::linesOf($this->now[$at + 1]->text), $first) === []) {
            $at++;
        }

        $next = array_slice($this->now, $at + 1, $most + self::NEAR);
        if ($this->holds($next, $news)) {
            return [$at, true];
        }
        unset($results[$key]);

        return [$this->wentOn($next, $news, $change['heading'], $results) ? null : $at, false];
    }

    /**
     * Whether a person went on with an added text of $lines, told by its words that stand side by side: the new
     * passages among $passages hold most of it between them, or one of their lines is made of it for the most part or
     * begins with a whole line of it. A heading, looked for in headings alone, and a text of a few words are known
     * too when half the words of the longer of the two are in both, wherever these stand. The other texts of the run
     * are not taken for it, and one word alone that begins a line is a line of it only in a heading or a short text.
     *
     * A text of which less is left, as one sentence of it in a long paragraph of the person's own, counts as gone.
     *
     * @param  list<Passage>  $passages
     * @param  list<string>  $lines
     * @param  array<int, Change>  $others
     */
    private function wentOn(array $passages, array $lines, bool $heading, array $others): bool
    {
        $known = array_merge(...array_map(static fn (array $other): array => self::linesOf($other['now']), array_values($others)));
        $each = array_map(self::wordsOf(...), $lines);
        $words = array_merge(...$each);
        $few = $heading || count($words) <= self::FEW;
        $own = array_merge(...array_map(self::pairsOf(...), $each));
        $held = [];
        foreach ($passages as $passage) {
            if (! $this->isNew($passage) || ($heading && $passage->kind !== PassageKind::Heading)) {
                continue;
            }
            foreach (array_diff(self::linesOf($passage->text), $known) as $line) {
                $has = self::wordsOf($line);
                $pairs = self::pairsOf($has);
                $of = array_intersect_key($pairs, $own);
                if ((count($of) > 1 && 2 * count($of) >= count($pairs))
                    || array_any($each, static fn (array $whole): bool => count($whole) > ($few ? 0 : 1) && array_slice($has, 0, count($whole)) === $whole)
                    || ($few && $has !== [] && 2 * count(array_unique(array_intersect($has, $words))) >= max(count(array_unique($has)), count(array_unique($words))))) {
                    return true;
                }
                $held += $of;
            }
        }

        return 2 * count($held) > count($own);
    }

    /**
     * The words of a line; a sign of a language written without spaces is a word.
     *
     * @return list<string>
     */
    private static function wordsOf(string $line): array
    {
        $signs = ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.'\p{sc:Thai}\p{sc:Lao}\p{sc:Khmer}\p{sc:Myanmar}\x{A92E}';
        preg_match_all("/[{$signs}]|(?:(?![{$signs}])[\\p{L}\\p{M}\\p{N}])+/u", mb_strtolower($line), $found);

        return $found[0];
    }

    /**
     * Words by twos, as keys.
     *
     * @param  list<string>  $words
     * @return array<string, true>
     */
    private static function pairsOf(array $words): array
    {
        $pairs = [];
        foreach (array_slice($words, 1) as $i => $word) {
            $pairs[$words[$i].' '.$word] = true;
        }

        return $pairs;
    }

    /**
     * The passages near the one read as number $from, by their number now; $more behind them too.
     *
     * @return array<int, Passage>
     */
    private function around(int $from, int $more = 0): array
    {
        $reach = self::NEAR + abs(count($this->now) - count($this->places));
        $first = max(0, $from - $reach);

        return array_slice($this->now, $first, $from + $reach + $more - $first + 1, preserve_keys: true);
    }

    /**
     * Whether new passages among $passages hold all of the lines.
     *
     * @param  array<int, Passage>  $passages
     * @param  list<string>  $lines
     */
    private function holds(array $passages, array $lines): bool
    {
        $held = array_map(static fn (Passage $passage): array => self::linesOf($passage->text), array_values(array_filter($passages, $this->isNew(...))));

        return $lines !== [] && array_diff($lines, array_merge(...$held)) === [];
    }

    /** Whether a passage came in since the run read the text: its mark stands more often than it did. */
    private function isNew(Passage $passage): bool
    {
        return ($this->marks[$passage->mark] ?? 0) > ($this->before[$passage->mark] ?? 0);
    }

    /** @param  Change  $change */
    private static function says(Passage $passage, array $change): bool
    {
        return ($passage->kind === PassageKind::Heading) === $change['heading'] && self::linesOf($passage->text) === self::linesOf($change['now']);
    }

    /**
     * The changes, those behind one passage in the order they are read: an answer, a part, the ending, and last
     * the heading of what follows.
     *
     * @param  array<int, Change>  $results
     * @return array<int, Change>
     */
    private static function inOrder(array $results): array
    {
        $order = [EditInstruction::Sections->value => 1, EditInstruction::Outro->value => 2, EditInstruction::Headings->value => 3];
        uksort($results, static fn (int $a, int $b): int => [$order[$results[$a]['job']] ?? 0, $a] <=> [$order[$results[$b]['job']] ?? 0, $b]);

        return $results;
    }
}
