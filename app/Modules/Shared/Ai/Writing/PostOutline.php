<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** The rows a post is written from, in order. Holds values only. */
final readonly class PostOutline
{
    /** The fewest and most rows the AI may answer; a customer who edits an outline may leave fewer. */
    public const int MIN_ROWS = 3;

    public const int MAX_ROWS = 12;

    /** The fewest words planned for a row (a list of sources, one invitation). */
    public const int MIN_WORDS = 20;

    /** The most words planned for a row: one call writes one row, inside its time and its token limit. */
    public const int MAX_WORDS = 1200;

    /** How far the words of the rows together may be from the length asked: a tenth of it, either way. */
    public const float TOLERANCE = 0.1;

    /** @param  list<PostOutlineRow>  $rows */
    public function __construct(public array $rows) {}

    public function words(): int
    {
        return array_sum(array_map(static fn (PostOutlineRow $row): int => $row->words, $this->rows));
    }

    /** Whether the words of the rows add up to $asked, give or take TOLERANCE. */
    public function fits(int $asked): bool
    {
        return abs($this->words() - $asked) <= $asked * self::TOLERANCE;
    }

    /**
     * The outline with its words adding up to $asked: as it is when it fits already, else every row's
     * share kept and the total set right, each row inside MIN_WORDS and MAX_WORDS. With too few or too
     * many rows for the length the result still does not fit; the caller asks fits().
     */
    public function fittedTo(int $asked): self
    {
        $sum = $this->words();
        if ($sum < 1 || $this->fits($asked)) {
            return $this;
        }
        $words = array_map(static fn (PostOutlineRow $row): int => self::bounded(intdiv($row->words * $asked, $sum)), $this->rows);
        // what rounding and the bounds left over goes to the longest row
        $longest = 0;
        foreach ($words as $i => $count) {
            if ($count > $words[$longest]) {
                $longest = $i;
            }
        }
        $words[$longest] = self::bounded($words[$longest] + $asked - array_sum($words));

        return new self(array_map(static fn (PostOutlineRow $row, int $count): PostOutlineRow => $row->withWords($count), $this->rows, $words));
    }

    /** @return list<array{heading: string, question: string, points: list<string>, words: int, part: string}> */
    public function toArray(): array
    {
        return array_map(static fn (PostOutlineRow $row): array => $row->toArray(), $this->rows);
    }

    /** The words of the rows the customer wrote or changed. */
    public function ownText(): string
    {
        $texts = [];
        foreach ($this->rows as $row) {
            if ($row->edited) {
                array_push($texts, ...$row->texts());
            }
        }

        return implode("\n", $texts);
    }

    private static function bounded(int $words): int
    {
        return max(self::MIN_WORDS, min(self::MAX_WORDS, $words));
    }
}
