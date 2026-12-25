<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;

/**
 * How much a brief, and what is sent beside it, may hold (config `bs-ai.write_post.limits`, characters
 * and counts). Over a limit is refused with the field and the numbers (PostBriefProblem); nothing is ever
 * shortened here. The writer asks before every call; a screen or a job may ask before it holds any words.
 * Holds values only.
 */
final readonly class PostBriefLimits
{
    /** A row's texts, whoever wrote them: a heading as long as a post's title may be, a question, a sub-point. */
    public const int HEADING = 200;

    public const int QUESTION = 300;

    public const int POINT = 200;

    public const int POINTS = 10;

    public function __construct(
        public int $topic = 300,
        public int $keyword = 100,
        public int $furtherKeywords = 10,
        public int $notes = 4000,
        public int $references = 3,
        public int $reference = 6000,
        public int $links = 10,
        public int $linkTitle = 200,
        public int $about = 5,
        public int $aboutLine = 400,
        public int $total = 16000,
        public int $previous = 1200,
        public int $digest = 8000,
    ) {}

    public static function configured(): self
    {
        $limits = Cast::arr(config('bs-ai.write_post.limits'));
        $of = static fn (string $key, int $default): int => max(1, Cast::int($limits[$key] ?? null, $default));

        return new self(
            topic: $of('topic', 300),
            keyword: $of('keyword', 100),
            furtherKeywords: $of('further_keywords', 10),
            notes: $of('notes', 4000),
            references: $of('references', 3),
            reference: $of('reference', 6000),
            links: $of('links', 10),
            linkTitle: $of('link_title', 200),
            about: $of('about', 5),
            aboutLine: $of('about_line', 400),
            total: $of('total', 16000),
            previous: $of('previous', 1200),
            digest: $of('digest', 8000),
        );
    }

    /** The first thing wrong with the brief, null when it may be sent. */
    public function problem(PostBrief $brief): ?PostBriefProblem
    {
        if (! PlainText::hasVisible($brief->topic)) {
            return new PostBriefProblem('topic', PostBriefFault::Missing);
        }
        // the code goes into the instructions, so nothing but a language code may stand there
        if (preg_match('/\A[a-z]{2,3}(?:-[A-Za-z]{2,4})?\z/', $brief->language) !== 1) {
            return new PostBriefProblem('language', PostBriefFault::Invalid);
        }
        foreach ($brief->extras as $extra) {
            if (! $brief->kind->offers($extra)) {
                return new PostBriefProblem('extras', PostBriefFault::Invalid);
            }
        }

        return self::tooMany('further_keywords', $brief->furtherKeywords, $this->furtherKeywords)
            ?? self::tooMany('links', $brief->links, $this->links)
            ?? self::tooMany('references', $brief->references, $this->references)
            ?? self::tooMany('about', $brief->about, $this->about)
            ?? self::tooMany('samples', $brief->samples, PostVoice::SAMPLES)
            ?? self::tooLong('topic', [$brief->topic], $this->topic)
            ?? self::tooLong('keyword', [$brief->keyword], $this->keyword)
            ?? self::tooLong('further_keywords', $brief->furtherKeywords, $this->keyword)
            ?? self::tooLong('notes', [$brief->notes], $this->notes)
            ?? self::tooLong('references', $brief->references, $this->reference)
            ?? self::tooLong('links', array_map(static fn (PostLink $link): string => $link->title, $brief->links), $this->linkTitle)
            ?? self::tooLong('about', [(string) $brief->brand, ...$brief->about], $this->aboutLine)
            ?? self::badLink($brief)
            ?? $this->total($brief);
    }

    /**
     * What is wrong with an outline handed back to write from: the AI's, or the one a customer edited (so
     * it may have fewer rows than the AI must answer, and any total). Null when it may be sent.
     */
    public function outlineProblem(PostBrief $brief, PostOutline $outline): ?PostBriefProblem
    {
        if ($outline->rows === []) {
            return new PostBriefProblem('outline', PostBriefFault::Missing);
        }
        $problem = self::tooMany('outline', $outline->rows, PostOutline::MAX_ROWS);
        foreach ($outline->rows as $i => $row) {
            $problem ??= self::rowProblem($brief, $row, $i);
        }

        return $problem;
    }

    /** What is wrong with row $index (from 0) of an outline, the row and the bound it broke named. */
    private static function rowProblem(PostBrief $brief, PostOutlineRow $row, int $index): ?PostBriefProblem
    {
        $problem = match (true) {
            ! PlainText::hasVisible($row->heading) => new PostBriefProblem('outline.heading', PostBriefFault::Missing),
            $row->words < PostOutline::MIN_WORDS => new PostBriefProblem('outline.words', PostBriefFault::Invalid, PostOutline::MIN_WORDS, $row->words),
            $row->words > PostOutline::MAX_WORDS => new PostBriefProblem('outline.words', PostBriefFault::Invalid, PostOutline::MAX_WORDS, $row->words),
            $row->extra !== null && ! in_array($row->extra, $brief->rowExtras(), true) => new PostBriefProblem('outline.part', PostBriefFault::Invalid),
            default => null,
        }
        ?? self::tooLong('outline.heading', [$row->heading], self::HEADING)
        ?? self::tooLong('outline.question', [$row->question], self::QUESTION)
        ?? self::tooMany('outline.points', $row->points, self::POINTS)
        ?? self::tooLong('outline.points', $row->points, self::POINT);

        return $problem === null ? null : new PostBriefProblem($problem->field, $problem->fault, $problem->limit, $problem->given, $index);
    }

    /** What is wrong with the end of the section before, sent so the next one follows on. */
    public function previousProblem(string $previous): ?PostBriefProblem
    {
        return self::tooLong('previous', [$previous], $this->previous);
    }

    /** What is wrong with the text a row is written anew from: it may hold as much as a digest. */
    public function replacedProblem(string $replaced): ?PostBriefProblem
    {
        return self::tooLong('replaced', [$replaced], $this->digest);
    }

    /** What is wrong with the digest of the written post, sent for its titles and excerpt or a row that sums it up. */
    public function digestProblem(string $digest): ?PostBriefProblem
    {
        return PlainText::hasVisible($digest)
            ? self::tooLong('digest', [$digest], $this->digest)
            : new PostBriefProblem('digest', PostBriefFault::Missing);
    }

    /** @param  list<mixed>  $values */
    private static function tooMany(string $field, array $values, int $limit): ?PostBriefProblem
    {
        return count($values) > $limit ? new PostBriefProblem($field, PostBriefFault::TooMany, $limit, count($values)) : null;
    }

    /** @param  list<string>  $texts */
    private static function tooLong(string $field, array $texts, int $limit): ?PostBriefProblem
    {
        foreach ($texts as $text) {
            if (mb_strlen($text) > $limit) {
                return new PostBriefProblem($field, PostBriefFault::TooLong, $limit, mb_strlen($text));
            }
        }

        return null;
    }

    private static function badLink(PostBrief $brief): ?PostBriefProblem
    {
        foreach ($brief->links as $link) {
            if (PostLink::key($link->url) === null) {
                return new PostBriefProblem('links', PostBriefFault::Invalid);
            }
        }

        return null;
    }

    /** Everything sent together: it goes with every call of the post, so its cost is paid once per row. */
    private function total(PostBrief $brief): ?PostBriefProblem
    {
        $length = 0;
        $payload = $brief->payload();
        array_walk_recursive($payload, static function (mixed $value) use (&$length): void {
            $length += mb_strlen(Cast::string($value));
        });

        return $length > $this->total ? new PostBriefProblem('total', PostBriefFault::TooLong, $this->total, $length) : null;
    }
}
