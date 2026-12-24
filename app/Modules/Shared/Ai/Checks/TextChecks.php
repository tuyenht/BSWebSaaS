<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

use App\Modules\Shared\Ai\Content\PostFigures;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\Content\SeoPairLint;
use App\Modules\Shared\Support\OwnHostLinks;
use App\Modules\Shared\Support\PlainText;

/**
 * The checks of a text that need no model: the same text always gives the same findings, in the order of the
 * rules here, each rule's in the order of the passages. A finding is a code, a passage number and numbers.
 * Nothing here stops a text from being saved or published. Pure; holds no state.
 *
 * Read: Vietnamese and English in words, Japanese and Chinese in characters (TextMeasure); stock phrases are
 * known in Vietnamese and English only. A picture, a table and an unknown element have no sentences.
 */
final class TextChecks
{
    /** Below this share of the words asked for, in percent, a text is thin. */
    public const int THIN_BELOW = 80;

    /** The most characters of an address. */
    public const int ADDRESS_MOST = 45;

    /** The share of the words, in percent, the main keyword may take. */
    public const float KEYWORD_SHARE = 2.5;

    /** What the opening and one heading ask for is never too much, however short the text. */
    public const int KEYWORD_LEAST = 2;

    /** One picture for about so many words. */
    public const int WORDS_PER_PICTURE = 400;

    /** So many sentences in a row of one length are a rhythm. */
    public const int RHYTHM_SENTENCES = 4;

    /** @return list<CheckFinding> */
    public static function findings(CheckInput $input): array
    {
        $measure = new TextMeasure($input->language);
        $words = 0;
        foreach ($input->passages as $passage) {
            $words += PostText::words($passage->text);
        }

        return [
            ...self::keyword($input, $words),
            ...self::depth($input, $words),
            ...self::answers($input->passages, $measure),
            ...self::seoPair($input),
            ...self::address($input->address),
            ...$input->innerLinks === 0 ? [new CheckFinding(CheckCode::NoInnerLink)] : [],
            ...self::figures($input),
            ...self::lengths($input->passages, $measure),
            ...self::stockPhrases($input),
            ...self::rhythm($input->passages, $measure),
            ...self::pictureNeeds($input, $words),
        ];
    }

    /** @param  list<Passage>  $passages */
    public static function pictures(array $passages): int
    {
        return array_sum(array_map(static fn (Passage $passage): int => $passage->pictures, $passages));
    }

    /**
     * How many links lead to another place of the same website: a path, or an address on one of its hosts. A
     * link within the page («#…») is none.
     *
     * @param  list<Passage>  $passages
     * @param  list<string>  $hosts  the website's own, in small letters
     */
    public static function innerLinks(array $passages, array $hosts): int
    {
        $count = 0;
        foreach ($passages as $passage) {
            foreach ($passage->links as $link) {
                $path = OwnHostLinks::relative(trim($link), $hosts);
                $count += preg_match('~\A(?![/\\\\]{2})(?![a-z][a-z0-9+.\-]*+:)[^#]~i', $path) === 1 ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * The whole phrase stands in the opening (the first passage of sentences) and in one heading, and it does
     * not take more than KEYWORD_SHARE of the words. What is too much is named where it stands: the first ones
     * may stay, each later passage says how many of its own are to go.
     *
     * @return list<CheckFinding>
     */
    private static function keyword(CheckInput $input, int $words): array
    {
        $keyword = TextMeasure::plain($input->keyword ?? '');
        $size = PostText::words($keyword);
        if ($size === 0) {
            return [];
        }
        $times = [];
        $opening = null;
        $inHeading = false;
        foreach ($input->passages as $i => $passage) {
            $times[$i] = TextMeasure::times($keyword, TextMeasure::plain($passage->text));
            if ($opening === null && $passage->text !== '' && in_array($passage->kind, [PassageKind::Paragraph, PassageKind::List], true)) {
                $opening = $i;
            }
            $inHeading = $inHeading || ($passage->kind === PassageKind::Heading && $times[$i] > 0);
        }

        $findings = [];
        if ($opening === null || $times[$opening] === 0) {
            $findings[] = new CheckFinding(CheckCode::KeywordNotInOpening, $opening);
        }
        if (! $inHeading) {
            $findings[] = new CheckFinding(CheckCode::KeywordNotInHeading);
        }
        $all = array_sum($times);
        $left = max(self::KEYWORD_LEAST, (int) floor(self::KEYWORD_SHARE * $words / 100 / $size));
        if ($all > $left) {
            $share = round(100 * $all * $size / $words, 1);
            foreach ($times as $i => $here) {
                $extra = $here - min($here, $left);
                $left -= $here - $extra;
                if ($extra > 0) {
                    $findings[] = new CheckFinding(CheckCode::KeywordRepeated, $i, ['times' => $all, 'extra' => $extra, 'share' => $share]);
                }
            }
        }

        return $findings;
    }

    /** @return list<CheckFinding> */
    private static function depth(CheckInput $input, int $words): array
    {
        return $input->asked !== null && $words * 100 < $input->asked * self::THIN_BELOW
            ? [new CheckFinding(CheckCode::TooThin, null, ['words' => $words, 'asked' => $input->asked])]
            : [];
    }

    /**
     * The first passage after a heading of the text's highest level is a short answer. A heading or a picture
     * right behind it is none; a passage that shows nothing is passed over.
     *
     * @param  list<Passage>  $passages
     * @return list<CheckFinding>
     */
    private static function answers(array $passages, TextMeasure $measure): array
    {
        $levels = array_map(static fn (Passage $passage): int => $passage->level, array_filter($passages, self::isHeading(...)));
        if ($levels === []) {
            return [];
        }
        $top = min($levels);
        $shown = array_filter($passages, static fn (Passage $passage): bool => $passage->text !== '' || $passage->pictures > 0);
        $order = array_keys($shown);
        $findings = [];
        foreach ($order as $nth => $i) {
            if (! self::isHeading($shown[$i]) || $shown[$i]->level !== $top) {
                continue;
            }
            $next = isset($order[$nth + 1]) ? $shown[$order[$nth + 1]] : null;
            $length = $next !== null && in_array($next->kind, [PassageKind::Paragraph, PassageKind::List], true) ? $measure->length($next->text) : 0;
            if ($length < $measure->answerLeast() || $length > $measure->paragraphMost()) {
                $findings[] = new CheckFinding(CheckCode::SectionWithoutAnswer, $i, [$measure->unit() => $length, 'least' => $measure->answerLeast(), 'most' => $measure->paragraphMost()]);
            }
        }

        return $findings;
    }

    private static function isHeading(Passage $passage): bool
    {
        return $passage->kind === PassageKind::Heading && $passage->text !== '';
    }

    /** @return list<CheckFinding> */
    private static function seoPair(CheckInput $input): array
    {
        $findings = [];
        foreach ([
            [$input->seoTitle, SeoPairLint::TITLE_MAX, CheckCode::SeoTitleMissing, CheckCode::SeoTitleTooLong],
            [$input->seoDescription, SeoPairLint::DESCRIPTION_MAX, CheckCode::SeoDescriptionMissing, CheckCode::SeoDescriptionTooLong],
        ] as [$text, $most, $missing, $tooLong]) {
            if ($text === null) {
                continue;
            }
            if (! PlainText::hasVisible($text)) {
                $findings[] = new CheckFinding($missing);
            } elseif (($length = mb_strlen(trim($text))) > $most) {
                $findings[] = new CheckFinding($tooLong, null, ['characters' => $length, 'most' => $most]);
            }
        }

        return $findings;
    }

    /**
     * An address is short and holds no year: a part of four digits, 1990 to 2099, unless the part before it is
     * a number of three digits or more («iso-9001-2015» is the name of a standard).
     *
     * @return list<CheckFinding>
     */
    private static function address(?string $address): array
    {
        $findings = [];
        if ($address !== null && ($length = mb_strlen($address)) > self::ADDRESS_MOST) {
            $findings[] = new CheckFinding(CheckCode::AddressTooLong, null, ['characters' => $length, 'most' => self::ADDRESS_MOST]);
        }
        if ($address !== null && preg_match('/(?<![^\-_])(?<!\d{3}[\-_])(199\d|20\d\d)(?![^\-_])/', $address, $year) === 1) {
            $findings[] = new CheckFinding(CheckCode::AddressHoldsYear, null, ['year' => (int) $year[1]]);
        }

        return $findings;
    }

    /**
     * The passages with a figure the customer's material does not hold. Which figures they are is read by
     * PostFigures::unsupported() from the same texts.
     *
     * @return list<CheckFinding>
     */
    private static function figures(CheckInput $input): array
    {
        if ($input->material === null) {
            return [];
        }
        $count = [];
        foreach (PostFigures::unsupported($input->material, array_map(static fn (Passage $passage): string => $passage->text, $input->passages)) as $figure) {
            $count[$figure->place] = ($count[$figure->place] ?? 0) + 1;
        }
        ksort($count);

        return array_map(static fn (int $passage, int $figures): CheckFinding => new CheckFinding(CheckCode::FigureWithoutSource, $passage, ['figures' => $figures]), array_keys($count), $count);
    }

    /**
     * Long sentences and long paragraphs, one finding of each per passage.
     *
     * @param  list<Passage>  $passages
     * @return list<CheckFinding>
     */
    private static function lengths(array $passages, TextMeasure $measure): array
    {
        $findings = [];
        foreach ($passages as $i => $passage) {
            if (! in_array($passage->kind, [PassageKind::Paragraph, PassageKind::List], true)) {
                continue;
            }
            foreach ([
                [CheckCode::LongSentence, 'sentences', TextMeasure::sentences($passage->text), $measure->sentenceMost()],
                [CheckCode::LongParagraph, 'paragraphs', explode("\n", $passage->text), $measure->paragraphMost()],
            ] as [$code, $name, $texts, $most]) {
                $long = array_filter(array_map($measure->length(...), $texts), static fn (int $length): bool => $length > $most);
                if ($long !== []) {
                    $findings[] = new CheckFinding($code, $i, [$name => count($long), $measure->unit() => max($long), 'most' => $most]);
                }
            }
        }

        return $findings;
    }

    /**
     * Phrases that say nothing. One that the main keyword itself holds is the customer's subject.
     *
     * @return list<CheckFinding>
     */
    private static function stockPhrases(CheckInput $input): array
    {
        $keyword = TextMeasure::plain($input->keyword ?? '');
        $phrases = array_filter(StockPhrases::in($input->language), static fn (string $phrase): bool => ! str_contains($keyword, $phrase));
        $findings = [];
        foreach ($phrases === [] ? [] : $input->passages as $i => $passage) {
            $text = TextMeasure::plain($passage->text);
            $count = array_sum(array_map(static fn (string $phrase): int => str_contains($text, $phrase) ? TextMeasure::times($phrase, $text) : 0, $phrases));
            if ($count > 0) {
                $findings[] = new CheckFinding(CheckCode::StockPhrase, $i, ['phrases' => $count]);
            }
        }

        return $findings;
    }

    /**
     * Sentences in a row whose lengths all lie within 10% of one length, read across paragraphs that follow each
     * other. The finding names the passage that holds the most of them. A very short sentence, a heading, a
     * list and a table end a row.
     *
     * @param  list<Passage>  $passages
     * @return list<CheckFinding>
     */
    private static function rhythm(array $passages, TextMeasure $measure): array
    {
        /** @var list<array{int, int}> $rows a sentence's length and passage; a length of 0 ends a row */
        $rows = [];
        foreach ($passages as $i => $passage) {
            if ($passage->text === '' && $passage->pictures === 0) {
                continue;
            }
            if ($passage->kind !== PassageKind::Paragraph) {
                $rows[] = [0, $i];

                continue;
            }
            foreach (TextMeasure::sentences($passage->text) as $sentence) {
                $length = $measure->length($sentence);
                $rows[] = [$length < $measure->rhythmLeast() ? 0 : $length, $i];
            }
        }

        $findings = [];
        $count = count($rows);
        for ($start = 0; $start < $count; $start = $next) {
            $next = $start + 1;
            $least = $most = $rows[$start][0];
            if ($least === 0) {
                continue;
            }
            $holds = [$rows[$start][1] => 1];
            for ($end = $start + 1; $end < $count && $rows[$end][0] > 0; $end++) {
                [$length, $passage] = $rows[$end];
                // both within a tenth of one length: the longest is at most 11/9 of the shortest
                if (9 * max($most, $length) > 11 * min($least, $length)) {
                    break;
                }
                $least = min($least, $length);
                $most = max($most, $length);
                $holds[$passage] = ($holds[$passage] ?? 0) + 1;
            }
            if ($end - $start >= self::RHYTHM_SENTENCES) {
                $findings[] = new CheckFinding(CheckCode::EvenRhythm, array_search(max($holds), $holds, true) ?: 0, ['sentences' => $end - $start]);
                $next = $end;
            }
        }

        return $findings;
    }

    /** @return list<CheckFinding> */
    private static function pictureNeeds(CheckInput $input, int $words): array
    {
        $findings = [];
        $wanted = max(1, (int) round($words / self::WORDS_PER_PICTURE));
        if ($input->pictures !== null && $input->pictures < $wanted) {
            $findings[] = new CheckFinding(CheckCode::TooFewPictures, null, ['pictures' => $input->pictures, 'wanted' => $wanted]);
        }
        if ($input->coverDescription !== null && ! PlainText::hasVisible($input->coverDescription)) {
            $findings[] = new CheckFinding(CheckCode::CoverWithoutDescription);
        }

        return $findings;
    }
}
