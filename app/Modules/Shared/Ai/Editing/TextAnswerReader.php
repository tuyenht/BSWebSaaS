<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use App\Modules\Shared\Ai\AiWords;
use App\Modules\Shared\Ai\Checks\TextMeasure;
use App\Modules\Shared\Ai\Content\PostAnswerReader;
use App\Modules\Shared\Ai\Content\PostReading;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\Writing\PostBriefLimits;
use App\Modules\Shared\Support\PlainText;

/**
 * Reads what a text editor's provider answered, trusting none of it. An edit: the exact shape; a passage nobody
 * asked for is dropped; a new text has the tags of its source and no other, holds no mark, link or address the
 * request does not, is in the language asked, names no AI service, is of a sensible length, by itself and with
 * all the others (a short answer: as long as its check asks), and keeps the source's figures where the instruction says so. A text that fails fails alone.
 * Figures the request does not hold, and those of the source that are gone, are listed beside the text; so is
 * every day, month or quarter in words that came or went, which is refused only in a date changed beyond doubt. A
 * verdict: closed codes and known numbers only. Deterministic, no AI. Pure and stateless.
 *
 * @phpstan-import-type KnownFigures from EditFigures
 */
final class TextAnswerReader
{
    /** A new text may be this much shorter or longer than its passage, or than the words asked. */
    private const float LEAST = 0.4;

    private const float MOST = 2.0;

    /** Words over MOST that any new text may have, and the words under which a passage may shrink freely. */
    private const int SLACK = 40;

    private const int SHORT = 20;

    /**
     * @param  list<int>  $numbers  the passages asked for in this call
     * @param  array<array-key, mixed>  $answer
     * @param  int  $written  the words of the texts taken from an earlier answer to the same request
     */
    public static function edits(EditRequest $request, array $numbers, array $answer, int $written = 0): EditReading
    {
        $adds = $request->instruction->adds();
        $name = $adds ? 'added' : 'passages';
        $list = self::fields($answer, [$name])[$name] ?? null;
        if (! is_array($list) || ! array_is_list($list)) {
            return new EditReading(misshapen: "Answer with `{$name}`, a list, and nothing else.");
        }
        $given = [];
        $dropped = 0;
        foreach ($list as $value) {
            $fields = self::fields($value, $adds ? ['number', 'kind', 'text'] : ['number', 'unchanged', 'text']);
            if ($fields === null || ! is_int($fields['number'])) {
                return new EditReading(misshapen: "Each of `{$name}` must have `number`, ".($adds ? '`kind`' : '`unchanged`').' and `text`, and nothing else.');
            }
            if (in_array($fields['number'], $numbers, true)) {
                $given[$fields['number']][] = $fields;
            } else {
                $dropped++;
            }
        }
        $asked = $request->asked();
        $known = $request->known();
        $figures = null; // read once, at the first passage that has an answer
        $edits = [];
        $unchanged = [];
        $problems = [];
        $headings = 0;
        $words = 0;
        $over = [];
        $most = (int) ($request->most() * self::MOST) + self::SLACK;
        $measure = new TextMeasure($request->language);
        if ($request->instruction === EditInstruction::ShortAnswer && $measure->inCharacters) {
            // a sign is a word there: the longest answer its check takes, under every heading
            $most = max($most, count($asked) * $measure->paragraphMost());
        }
        foreach ($numbers as $number) {
            $texts = $given[$number] ?? [];
            $passage = $asked[$number] ?? null;
            if ($texts === [] && $passage !== null && $request->instruction->writesAll()) {
                $problems[$number] = 'is missing from the answer: write it anew.';

                continue;
            }
            if ($texts === [] || $passage === null) {
                $unchanged[] = $number; // nothing to say of it: it stays as it is

                continue;
            }
            // a heading over the number asked is left out; one that is refused still has its place in it
            if ($request->instruction === EditInstruction::Headings && ++$headings > $request->instruction->headings($request->words)) {
                $unchanged[] = $number;

                continue;
            }
            $figures ??= EditFigures::read($known);
            $read = $adds ? self::added($request, $texts, $known, $figures) : self::changed($request, $passage, $texts, $known, $figures);
            if (is_string($read)) {
                $problems[$number] = $read;
            } elseif ($read === []) {
                $unchanged[] = $number;
            } elseif ($written + $words + ($more = AiWords::count(array_map(static fn (EditedPassage $edit): string => $edit->text, $read))) > $most) {
                $over[] = $number;
                $problems[$number] = '';
            } else {
                $edits[$number] = $read;
                $words += $more;
            }
        }
        // told once the room the others left is known
        $room = $most - $written - $words;
        $problems = array_replace($problems, array_fill_keys($over, "goes past the {$most} words the whole answer may have: ".($room > 0 ? "write at most {$room} for all the passages still to do." : 'leave it as it is.')));

        return new EditReading($edits, $unchanged, $problems, $words, $dropped);
    }

    /**
     * The new text of a passage, nothing when it is the old one, or what is wrong with it.
     *
     * @param  non-empty-list<array<string, mixed>>  $texts
     * @param  KnownFigures  $figures  of $known
     * @return list<EditedPassage>|string
     */
    private static function changed(EditRequest $request, Passage $passage, array $texts, string $known, array $figures): array|string
    {
        if (count($texts) > 1) {
            return 'is given twice: write it once.';
        }
        if ($texts[0]['unchanged'] === true) {
            return [];
        }
        $text = $texts[0]['text'];
        if ($texts[0]['unchanged'] !== false || ! is_string($text)) {
            return 'must have `unchanged`, true or false, and `text`, a text.';
        }
        $lines = str_contains(trim($passage->text), "\n");
        $source = EditText::plain($passage->text);
        $kept = EditText::keepTags($passage->text, EditText::tidy($text, $lines));
        if ($kept === null) {
            return 'must hold exactly the HTML tags of its source, unchanged and in the same order, around words of its own.';
        }
        if ($kept === EditText::tidy($passage->text, $lines)) {
            return [];
        }
        // an entity is a character only where the passage is formatted text; elsewhere it would be shown as it is
        $plain = EditText::isFormatted($passage->text) ? EditText::plain($kept) : $kept;
        $words = AiWords::count([$passage->text]);
        $new = AiWords::count([$kept]);
        $most = (int) (max($words, $request->wanted()) * self::MOST) + self::SLACK;
        // before anything is compared: how long an answer is, no limit of the request says
        if ($passage->kind->isShort() && mb_strlen($plain) > ($longest = max(PostBriefLimits::HEADING, mb_strlen($source)))) {
            return "is a short text: write at most {$longest} characters.";
        }
        if ($new > $most) {
            return "has {$new} words: write at most {$most}.";
        }
        $flaw = PostText::flaw($plain, $known, $source);
        // a cut text is told by what a reader sees: tags would make it up again
        $seen = self::read([$source]);
        $sees = self::read([$plain]);
        $least = (int) ceil($seen * self::LEAST * self::share($request));
        $lost = EditFigures::lost($source, $plain);

        $problem = match (true) {
            ! PlainText::hasVisible($plain) => 'is empty.',
            $flaw !== null => "holds {$flaw} its source does not have.",
            $seen >= self::SHORT && $sees < $least => "has {$sees} words: write at least {$least} and leave out nothing it says.",
            $request->instruction->keepsFigures() && ! EditFigures::mayLose($lost, $source, $plain) => 'leaves out a figure, certificate, standard or blank to fill in of its source: keep every one as it is written there.',
            default => self::said($request, $plain, $known, $source),
        };

        return $problem ?? [new EditedPassage($passage->number, EditPlace::Instead, $passage->kind, $kept, EditFigures::added($known, $plain, $source, $figures), $lost)];
    }

    /** The part of its words a passage may keep: an opening is written down to the words wanted when it has more. */
    private static function share(EditRequest $request): float
    {
        $wanted = $request->wanted();
        if ($request->instruction !== EditInstruction::Intro || $wanted === 0) {
            return 1.0;
        }
        $now = self::read(array_values(array_map(static fn (Passage $passage): string => EditText::plain($passage->text), $request->asked())));

        return min(1.0, $wanted / max(1, $now));
    }

    /**
     * The words a reader sees in texts already plain. Their «<» and «&» are characters («a <b và c> d»):
     * written as entities again, for the word count takes out what looks like a tag.
     *
     * @param  list<string>  $plain
     */
    private static function read(array $plain): int
    {
        return AiWords::count(array_map(static fn (string $text): string => strtr($text, ['&' => '&amp;', '<' => '&lt;']), $plain));
    }

    /**
     * The texts added beside a passage, or what is wrong with one of them.
     *
     * @param  non-empty-list<array<string, mixed>>  $texts
     * @param  KnownFigures  $figures  of $known
     * @return list<EditedPassage>|string
     */
    private static function added(EditRequest $request, array $texts, string $known, array $figures): array|string
    {
        $instruction = $request->instruction;
        if (count($texts) > $instruction->mostTexts()) {
            return 'has '.count($texts).' texts: write at most '.$instruction->mostTexts().'.';
        }
        $measure = new TextMeasure($request->language);
        $added = [];
        $total = 0;
        foreach ($texts as $fields) {
            $kind = is_string($fields['kind']) ? PassageKind::tryFrom($fields['kind']) : null;
            if ($kind === null || ! in_array($kind, $instruction->kinds(), true) || ! is_string($fields['text']) || ! is_int($fields['number'])) {
                return 'has a text of a kind this task does not add: use only '.implode(', ', array_column($instruction->kinds(), 'value')).'.';
            }
            $text = PostText::clean($fields['text']);
            $most = $kind === PassageKind::Heading ? PostBriefLimits::HEADING : PostAnswerReader::TEXT;
            if (mb_strlen($text) > $most) {
                return 'has a text of '.mb_strlen($text)." characters: write at most {$most}.";
            }
            $flaw = PostText::flaw($fields['text'], $known);
            $total += AiWords::count([$text]);
            $length = $measure->length($text);
            $problem = match (true) {
                ! PlainText::hasVisible($text) => 'has an empty text.',
                $flaw !== null => "holds {$flaw}: plain text only.",
                $instruction === EditInstruction::ShortAnswer && ! $measure->isAnswer($length) => "has {$length} {$measure->unit()}: write {$measure->answerLeast()} to {$measure->paragraphMost()}.",
                $total > $request->words * self::MOST + self::SLACK => "has {$total} words: write about {$request->words} in all.",
                default => self::said($request, $text, $known),
            };
            if ($problem !== null) {
                return $problem;
            }
            $added[] = new EditedPassage($fields['number'], $instruction->place(), $kind, $text, EditFigures::added($known, $text, read: $figures));
        }
        if (end($added)->kind === PassageKind::Heading && $instruction !== EditInstruction::Headings) {
            return 'ends with a heading that has no text below it.';
        }

        return $added;
    }

    /** What is wrong with the words themselves; a source that is no better (a quotation in another language) excuses the language. */
    private static function said(EditRequest $request, string $text, string $known, string $source = ''): ?string
    {
        return match (true) {
            PostText::wrongLanguage([$text], $request->language, $request->brand, $known)
                && ! ($source !== '' && PostText::wrongLanguage([$source], $request->language, $request->brand, $known)) => 'is not in the language of the text.',
            PostText::namesService($text, $known) => 'names an AI service or speaks as an AI: write as the website.',
            default => null,
        };
    }

    /**
     * @param  array<array-key, mixed>  $answer
     * @return PostReading<TextVerdict>
     */
    public static function verdict(CheckRequest $request, array $answer): PostReading
    {
        $fields = self::fields($answer, ['unanswered', 'strays', 'call', 'call_passage']);
        $call = $fields !== null && is_string($fields['call']) ? CallVerdict::tryFrom($fields['call']) : null;
        if ($fields === null || $call === null || ! is_int($fields['call_passage'])) {
            return PostReading::refused(['Answer with `unanswered` and `strays`, lists of numbers, `call`, one of its three words, and `call_passage`, a number, and nothing else.']);
        }
        $passages = array_map(static fn (Passage $passage): int => $passage->number, $request->passages);
        $unanswered = self::numbers($fields['unanswered'], array_keys(array_fill(1, max(1, count($request->questions)), true)));
        $strays = self::numbers($fields['strays'], $passages);
        if ($unanswered === null || $strays === null) {
            return PostReading::refused(['`unanswered` and `strays` must be lists of whole numbers.']);
        }
        $place = in_array($fields['call_passage'], $passages, true) ? $fields['call_passage'] : null;
        if ($call !== CallVerdict::None && $place === null) {
            return PostReading::refused(['`call_passage` must be the number of the passage the call to action stands in.']);
        }

        return new PostReading(new TextVerdict($request->questions === [] ? [] : $unanswered, $strays, $call, $call === CallVerdict::None ? null : $place));
    }

    /**
     * The numbers of a list that are known, each once and in order; null when it is no list of whole numbers.
     *
     * @param  list<int>  $known
     * @return list<int>|null
     */
    private static function numbers(mixed $value, array $known): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || array_filter($value, is_int(...)) !== $value) {
            return null;
        }

        return array_values(array_filter($known, static fn (int $number): bool => in_array($number, $value, true)));
    }

    /**
     * The value when it is an object of exactly these fields, else null.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>|null
     */
    private static function fields(mixed $value, array $names): ?array
    {
        if (! is_array($value) || count($value) !== count($names)) {
            return null;
        }
        $fields = [];
        foreach ($names as $name) {
            if (! array_key_exists($name, $value)) {
                return null;
            }
            $fields[$name] = $value[$name];
        }

        return $fields;
    }
}
