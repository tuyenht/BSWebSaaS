<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\Checks\Passage;
use App\Modules\Shared\Ai\Checks\PassageKind;
use App\Modules\Shared\Ai\Editing\EditInstruction;
use App\Modules\Shared\Ai\Editing\EditLimits;
use App\Modules\Shared\Ai\Editing\EditRequest;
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
 *    is left out.
 *
 * Passages are numbered from 1, in the order of the text. Pure; holds no state.
 *
 * @phpstan-type Part array{read: list<int>, change: list<int>, words: int, held: int}
 */
final class AiTextPlan
{
    /** The words of one short answer under a heading (EditInstruction::ShortAnswer). */
    private const int ANSWER_WORDS = 60;

    /** The most paragraphs that are the opening. */
    private const int OPENING = 2;

    /**
     * @param  list<AiTextJob>  $jobs
     * @param  list<Passage>  $passages
     * @return list<list<Part>> the parts of each job, in the order of $jobs; none: there is nothing for that job to do
     */
    public static function of(array $jobs, array $passages, string $shape, string $language, EditLimits $limits): array
    {
        $order = array_keys($jobs);
        usort($order, static fn (int $a, int $b): int => [self::turn($jobs[$a]), $a] <=> [self::turn($jobs[$b]), $b]);
        $taken = [];
        $parts = [];
        foreach ($order as $at) {
            $job = $jobs[$at];
            $targets = self::targets($job, $passages, $shape, $taken);
            $parts[$at] = $targets === [] ? [] : self::parts($job, $targets, $passages, $language, $limits);
            if (! $job->instruction->adds()) {
                foreach ($parts[$at] as $part) {
                    $taken += array_fill_keys($part['change'], true);
                }
            }
        }
        ksort($parts);

        return array_values($parts);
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
     * @param  array<int, true>  $taken
     * @return list<int>
     */
    private static function targets(AiTextJob $job, array $passages, string $shape, array $taken): array
    {
        $instruction = $job->instruction;
        $targets = [];
        foreach ($passages as $i => $passage) {
            $number = $i + 1;
            if (! EditText::hasWords($passage->text) || ($job->places !== [] && ! in_array($passage->place, $job->places, true))) {
                continue;
            }
            $sent = self::sent($number, $passage)->kind;
            $fits = $instruction->adds() ? match ($instruction) {
                EditInstruction::Headings => $sent === SentKind::Text && $i > 0 && $passages[$i - 1]->kind !== PassageKind::Heading && self::mayFollow($passages, $i - 1, $shape),
                EditInstruction::ShortAnswer => $sent === SentKind::Heading && self::mayFollow($passages, $i, $shape),
                // a part goes where another ends
                default => self::mayFollow($passages, $i, $shape) && (! isset($passages[$i + 1]) || $passages[$i + 1]->kind === PassageKind::Heading),
            } : $passage->editable && ! isset($taken[$number]) && $instruction->takes($sent);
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
     * @param  list<int>  $targets
     * @param  list<Passage>  $passages
     * @return list<Part>
     */
    private static function parts(AiTextJob $job, array $targets, array $passages, string $language, EditLimits $limits): array
    {
        $make = static function (array $change) use ($job, $passages, $language, $limits): ?array {
            /** @var list<int> $change */
            $part = [
                'read' => self::read($job, $change, $passages, $limits), 'change' => $change, 'held' => 0,
                'words' => $job->instruction === EditInstruction::ShortAnswer ? count($change) * self::ANSWER_WORDS : $job->words,
            ];
            $request = self::request($job, $part, $passages, $language);

            return $request->fault($limits) === null ? [...$part, 'held' => AiGateway::editWords($request)] : null;
        };
        if ($job->instruction->needsWords() && $job->instruction !== EditInstruction::ShortAnswer) {
            $whole = $make($targets);

            return $whole === null ? [] : [$whole];
        }
        $parts = [];
        $open = null;
        foreach ($targets as $number) {
            $more = $make([...$open['change'] ?? [], $number]);
            if ($more === null && $open !== null) {
                $parts[] = $open;
                $more = $make([$number]);
            }
            $open = $more;
        }

        return $open === null ? $parts : [...$parts, $open];
    }

    /**
     * What a part reads: the passages it changes and the ones beside them; what stands under a heading to be
     * answered; for an ending, as much of the end as one call takes; for what the text lacks, all of it.
     *
     * @param  list<int>  $change
     * @param  list<Passage>  $passages
     * @return list<int>
     */
    private static function read(AiTextJob $job, array $change, array $passages, EditLimits $limits): array
    {
        $words = array_filter($passages, static fn (Passage $passage): bool => EditText::hasWords($passage->text));
        if ($job->instruction === EditInstruction::Outro) {
            $room = $limits->characters - mb_strlen(implode('', [$job->keyword, ...$job->questions, ...$job->sources, $job->material, (string) $job->brand]));
            $read = [];
            foreach (array_reverse($words, true) as $i => $passage) {
                $room -= mb_strlen(self::sent($i + 1, $passage)->text);
                if ($room < 0 || count($read) === $limits->passages) {
                    break;
                }
                array_unshift($read, $i + 1);
            }

            return $read;
        }
        if ($job->instruction === EditInstruction::Sections || $job->instruction === EditInstruction::Headings) {
            return array_map(static fn (int $i): int => $i + 1, array_keys($words));
        }
        $read = [];
        foreach ($change as $number) {
            $read += [$number - 1 => true, $number => true, $number + 1 => true];
            for ($n = $number + 1; $job->instruction === EditInstruction::ShortAnswer && isset($passages[$n - 1]) && $passages[$n - 1]->kind !== PassageKind::Heading; $n++) {
                $read[$n] = true;
            }
        }
        ksort($read);

        return array_values(array_filter(array_keys($read), static fn (int $number): bool => isset($words[$number - 1])));
    }
}
