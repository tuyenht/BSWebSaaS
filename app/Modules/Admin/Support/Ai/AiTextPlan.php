<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageKind;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditLimits;
use App\Modules\Shared\Ai\Editing\EditRequest;
use App\Modules\Shared\Ai\Editing\EditRequestFault;
use App\Modules\Shared\Ai\Editing\EditText;
use App\Modules\Shared\Ai\Editing\Passage as SentPassage;
use App\Modules\Shared\Ai\Editing\PassageKind as SentKind;

/**
 * The parts of a job, one call each: which passages it reads, which it may change, and the most words it costs.
 *
 *  - A passage is written anew by one job of a run at most: the jobs that name their passages choose first, then
 *    the opening, then the jobs over the whole text. So giving one text back never has another on top of it.
 *  - A text is added only where it can be put later: behind a passage that is sound, and in a layout behind the
 *    last text of a block, since what is added there stands as a block of its own.
 *  - A long job over passages is cut where one call is full. One that has to read the whole text at once
 *    (headings, parts the text lacks) is refused when it does not fit. A passage too long for one call by itself
 *    is left out and named. A job with no part says why: TOO_LONG when its passages, or its whole text, are over
 *    what one call takes, else NOTHING.
 *  - The time it takes grows with the text and not with its square: what a passage is and whether it has words is
 *    worked out once, and a call is measured a few times, never once for each passage it holds.
 *
 * Passages are numbered from 1, in the order of the text. Pure; holds no state.
 *
 * @phpstan-type Part array{read: list<int>, change: list<int>, words: int, held: int}
 * @phpstan-type Plan array{parts: list<Part>, too_long: list<int>, why: string}
 */
final class AiTextPlan
{
    /** Why a job has no part: there is nothing for it to do. */
    public const string NOTHING = 'nothing';

    /** Why a job has no part: what it is for is longer than one call takes. */
    public const string TOO_LONG = 'too_long';

    /** The words of one short answer under a heading (EditInstruction::ShortAnswer). */
    private const int ANSWER_WORDS = 60;

    /** The most paragraphs that are the opening. */
    private const int OPENING = 2;

    /**
     * @param  list<AiTextJob>  $jobs
     * @param  list<Passage>  $passages
     * @return list<Plan> of each job, in the order of $jobs: its parts, the numbers of the passages it leaves out as too long, and, with no part, why
     */
    public static function of(array $jobs, array $passages, string $shape, string $language, EditLimits $limits): array
    {
        $order = array_keys($jobs);
        usort($order, static fn (int $a, int $b): int => [self::turn($jobs[$a]), $a] <=> [self::turn($jobs[$b]), $b]);
        $sent = [];
        foreach ($passages as $i => $passage) {
            if (EditText::hasWords($passage->text)) {
                $sent[$i + 1] = self::sent($i + 1, $passage);
            }
        }
        $taken = [];
        $plans = [];
        foreach ($order as $at) {
            $job = $jobs[$at];
            $targets = self::targets($job, $passages, $sent, $shape, $taken);
            ['parts' => $parts, 'too_long' => $tooLong, 'fits' => $fits] = $targets === []
                ? ['parts' => [], 'too_long' => [], 'fits' => true] : self::parts($job, $targets, $passages, $sent, $language, $limits);
            $plans[$at] = ['parts' => $parts, 'too_long' => $tooLong, 'why' => match (true) {
                $parts !== [] => '',
                $tooLong !== [], ! $fits => self::TOO_LONG,
                default => self::NOTHING,
            }];
            if (! $job->instruction->adds()) {
                foreach ($parts as $part) {
                    $taken += array_fill_keys($part['change'], true);
                }
            }
        }
        ksort($plans);

        return array_values($plans);
    }

    /**
     * @param  array{read: list<int>, change: list<int>, words: int, ...}  $part
     * @param  list<Passage>  $passages
     */
    public static function request(AiTextJob $job, array $part, array $passages, string $language): EditRequest
    {
        $read = [];
        foreach ($part['read'] as $number) {
            if (isset($passages[$number - 1])) {
                $read[] = self::sent($number, $passages[$number - 1]);
            }
        }

        return self::asking($job, $part, $read, $language);
    }

    /**
     * @param  array{change: list<int>, words: int, ...}  $part
     * @param  list<SentPassage>  $read
     */
    private static function asking(AiTextJob $job, array $part, array $read, string $language): EditRequest
    {
        return new EditRequest($job->instruction, $read, $language, $part['change'], $part['words'], $job->keyword, $job->questions, $job->sources, $job->material, $job->brand);
    }

    /** A passage as it is sent: with its inline tags where it is formatted. */
    public static function sent(int $number, Passage $passage): SentPassage
    {
        return new SentPassage($number, self::isFormatted($passage) ? $passage->markup : $passage->text, match ($passage->kind) {
            PassageKind::Heading => SentKind::Heading,
            PassageKind::Label => SentKind::Label,
            default => SentKind::Text,
        });
    }

    /** Whether the new text of a passage is markup, as its text was sent. */
    public static function isFormatted(Passage $passage): bool
    {
        return $passage->markup !== '' && EditText::isFormatted($passage->markup);
    }

    private static function turn(AiTextJob $job): int
    {
        return match (true) {
            $job->places !== [] => 0,
            $job->instruction === EditInstruction::Intro => 1,
            default => 2,
        };
    }

    /**
     * @param  list<Passage>  $passages
     * @param  array<int, SentPassage>  $sent
     * @param  array<int, true>  $taken
     * @return list<int>
     */
    private static function targets(AiTextJob $job, array $passages, array $sent, string $shape, array $taken): array
    {
        $instruction = $job->instruction;
        $targets = [];
        foreach ($passages as $i => $passage) {
            $number = $i + 1;
            if (! isset($sent[$number]) || ($job->places !== [] && ! in_array($passage->place, $job->places, true))) {
                continue;
            }
            $kind = $sent[$number]->kind;
            $fits = $instruction->adds() ? match ($instruction) {
                EditInstruction::Headings => $kind === SentKind::Text && $i > 0 && $passages[$i - 1]->kind !== PassageKind::Heading && self::mayFollow($passages, $i - 1, $shape),
                EditInstruction::ShortAnswer => $kind === SentKind::Heading && self::mayFollow($passages, $i, $shape),
                // a part goes where another ends
                default => self::mayFollow($passages, $i, $shape) && (! isset($passages[$i + 1]) || $passages[$i + 1]->kind === PassageKind::Heading),
            } : $passage->editable && ! isset($taken[$number]) && $instruction->takes($kind);
            // a draft of the panel has its headings in its rows, so none is added inside one
            if ($fits && ! ($shape === AiTextSource::DRAFT && in_array(SentKind::Heading, $instruction->kinds(), true))) {
                $targets[] = $number;
            }
        }
        if ($job->places !== []) {
            return $targets;
        }

        return match ($instruction) {
            EditInstruction::Intro => array_slice(self::firstParagraphs($targets, $passages), 0, self::OPENING),
            EditInstruction::Polish, EditInstruction::Rewrite, EditInstruction::Headings, EditInstruction::ShortAnswer, EditInstruction::Sections => $targets,
            EditInstruction::Outro => array_slice($targets, -1),
            // every other one is about passages a check named
            default => [],
        };
    }

    /** @param  list<Passage>  $passages */
    private static function mayFollow(array $passages, int $at, string $shape): bool
    {
        $passage = $passages[$at];
        $next = $passages[$at + 1] ?? null;

        return ($passage->kind !== PassageKind::Other || $passage->editable)
            && ($shape !== AiTextSource::LAYOUT || $next === null || explode('.', $next->place)[0] !== explode('.', $passage->place)[0]);
    }

    /**
     * The paragraphs that stand together where the text begins: up to the first heading after one of them.
     *
     * @param  list<int>  $targets
     * @param  list<Passage>  $passages
     * @return list<int>
     */
    private static function firstParagraphs(array $targets, array $passages): array
    {
        $first = [];
        foreach ($passages as $i => $passage) {
            if ($passage->kind === PassageKind::Heading && $first !== []) {
                break;
            }
            if ($passage->kind === PassageKind::Paragraph && in_array($i + 1, $targets, true)) {
                $first[] = $i + 1;
            }
        }

        return $first;
    }

    /**
     * The parts of a job over $targets, and the numbers of those too long for a call of their own; `fits` is false
     * for a job that reads the whole text at once and finds it too long.
     *
     * @param  list<int>  $targets
     * @param  list<Passage>  $passages
     * @param  array<int, SentPassage>  $sent  those with words, by number
     * @return array{parts: list<Part>, too_long: list<int>, fits: bool}
     */
    private static function parts(AiTextJob $job, array $targets, array $passages, array $sent, string $language, EditLimits $limits): array
    {
        $large = false;
        $make = static function (array $change) use ($job, $passages, $sent, $language, $limits, &$large): ?array {
            /** @var list<int> $change */
            $part = [
                'read' => self::read($job, $change, $passages, $sent, $limits), 'change' => $change, 'held' => 0,
                'words' => $job->instruction === EditInstruction::ShortAnswer ? count($change) * self::ANSWER_WORDS : $job->words,
            ];
            $request = self::asking($job, $part, array_map(static fn (int $number): SentPassage => $sent[$number], $part['read']), $language);
            $fault = $request->fault($limits);
            $large = $fault === EditRequestFault::TooLong || $fault === EditRequestFault::Passages || ($fault === EditRequestFault::Words && $request->most() > $limits->words);

            return $fault === null ? [...$part, 'held' => AiGateway::editWords($request)] : null;
        };
        if ($job->instruction->needsWords() && $job->instruction !== EditInstruction::ShortAnswer) {
            $whole = $make($targets);

            return ['parts' => $whole === null ? [] : [$whole], 'too_long' => [], 'fits' => ! $large];
        }
        $parts = [];
        $tooLong = [];
        for ($from = 0, $count = count($targets); $from < $count; $from += max(1, $fits)) {
            // the most passages from here that one call takes: twice as many until they are too many, then between the
            // two. What takes some of them takes fewer, so this is where adding them one by one would stop
            [$fits, $over, $open] = [0, $count - $from + 1, null];
            for ($try = 1; $over - $fits > 1; $try = $grown ? min($fits * 2, $over - 1) : intdiv($fits + $over, 2)) {
                $part = $make(array_slice($targets, $from, $try));
                [$fits, $over, $open] = $part === null ? [$fits, $try, $open] : [$try, $over, $part];
                $grown = $over > $count - $from;
            }
            if ($open !== null) {
                $parts[] = $open;
            } elseif ($large) {
                $tooLong[] = $targets[$from];
            }
        }

        return ['parts' => $parts, 'too_long' => $tooLong, 'fits' => true];
    }

    /**
     * What a part reads: the passages it changes and the ones beside them; what stands under a heading to be
     * answered; for an ending, as much of the end as one call takes; for what the text lacks, all of it.
     *
     * @param  list<int>  $change
     * @param  list<Passage>  $passages
     * @param  array<int, SentPassage>  $sent
     * @return list<int>
     */
    private static function read(AiTextJob $job, array $change, array $passages, array $sent, EditLimits $limits): array
    {
        if ($job->instruction === EditInstruction::Outro) {
            $room = $limits->characters - mb_strlen(implode('', [$job->keyword, ...$job->questions, ...$job->sources, $job->material, (string) $job->brand]));
            $read = [];
            foreach (array_reverse($sent, true) as $number => $passage) {
                $room -= mb_strlen($passage->text);
                if ($room < 0 || count($read) === $limits->passages) {
                    break;
                }
                array_unshift($read, $number);
            }

            return $read;
        }
        if ($job->instruction === EditInstruction::Sections || $job->instruction === EditInstruction::Headings) {
            return array_keys($sent);
        }
        $read = [];
        foreach ($change as $number) {
            $read += [$number - 1 => true, $number => true, $number + 1 => true];
            for ($n = $number + 1; $job->instruction === EditInstruction::ShortAnswer && isset($passages[$n - 1]) && $passages[$n - 1]->kind !== PassageKind::Heading; $n++) {
                $read[$n] = true;
            }
        }
        ksort($read);

        return array_values(array_filter(array_keys($read), static fn (int $number): bool => isset($sent[$number])));
    }
}
