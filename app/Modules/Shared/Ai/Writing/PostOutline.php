<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Ai\Content\PostFigures;
use App\Modules\Shared\Ai\Content\PostText;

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
     * The outline with its words adding up to $asked: as it is when it fits and every row is inside MIN_WORDS
     * and MAX_WORDS already, else every row's share kept, held to those bounds, and what the bounds and
     * rounding leave over shared by the rows that still have room. Only when no row has any left does the
     * result not fit (too few or too many rows for the length); the caller asks fits().
     */
    public function fittedTo(int $asked): self
    {
        $sum = $this->words();
        $inBounds = array_filter($this->rows, static fn (PostOutlineRow $row): bool => $row->words !== self::bounded($row->words)) === [];
        if ($sum < 1 || ($inBounds && $this->fits($asked))) {
            return $this;
        }
        $words = array_map(static fn (PostOutlineRow $row): int => self::bounded((int) round($row->words * $asked / $sum)), $this->rows);
        while (($left = $asked - array_sum($words)) !== 0) {
            $open = array_filter($words, static fn (int $count): bool => $left > 0 ? $count < self::MAX_WORDS : $count > self::MIN_WORDS);
            if ($open === []) {
                break;
            }
            $total = array_sum($open);
            $shares = array_filter(array_map(static fn (int $count): int => intdiv($left * $count, $total), $open));
            if ($shares === []) {
                // less than a word for each: one word to the longest that has room
                $shares = [array_keys($open, max($open), true)[0] => $left <=> 0];
            }
            foreach ($shares as $i => $share) {
                $words[$i] = self::bounded($words[$i] + $share);
            }
        }

        return new self(array_map(static fn (PostOutlineRow $row, int $count): PostOutlineRow => $row->withWords($count), $this->rows, $words));
    }

    /**
     * The outline $now, as the customer left it, with the customer's own words marked in each row: every
     * heading, question or point that stands nowhere in $written, the outline as the AI answered it (always
     * that one, however often it was edited since). Out of such a text the figures, counts and number words
     * that $written holds are blanked, so an invented «30%» never becomes the customer's by a word added
     * beside it; the numbers among them that may be the customer's all the same are kept as unsure. A row
     * moved, or left as it was, has no own words.
     */
    public static function edited(self $written, self $now): self
    {
        $answered = array_merge(...array_map(static fn (PostOutlineRow $row): array => array_map(PostText::clean(...), $row->texts()), $written->rows));
        $material = implode("\n", $answered);
        $rows = [];
        foreach ($now->rows as $row) {
            $own = [];
            $unsure = [];
            foreach ($row->texts() as $text) {
                if (! in_array(PostText::clean($text), $answered, true)) {
                    $own[] = PostFigures::blanked($text, $material, $unsure);
                }
            }
            $rows[] = $row->withOwn($own, array_values(array_unique($unsure)));
        }

        return new self($rows);
    }

    /**
     * The rows as they are sent to the provider.
     *
     * @return list<array{heading: string, question: string, points: list<string>, words: int, part: string}>
     */
    public function payload(): array
    {
        return array_map(static fn (PostOutlineRow $row): array => $row->payload(), $this->rows);
    }

    /**
     * The outline as it is stored.
     *
     * @return array{rows: list<array{heading: string, question: string, points: list<string>, words: int, extra: string|null, own: list<string>, unsure: list<string>}>}
     */
    public function toStorage(): array
    {
        return ['rows' => array_map(static fn (PostOutlineRow $row): array => $row->toStorage(), $this->rows)];
    }

    /**
     * The outline toStorage() gave.
     *
     * @throws PostStorageException
     */
    public static function fromStorage(mixed $value): self
    {
        return new self(StoredValue::list(StoredValue::fields($value, 'the outline', ['rows'])['rows'], 'the outline', PostOutlineRow::fromStorage(...)));
    }

    /** What the customer wrote in the rows (PostOutlineRow::$own). */
    public function ownText(): string
    {
        return implode("\n", array_merge(...array_map(static fn (PostOutlineRow $row): array => $row->own, $this->rows)));
    }

    /**
     * The numbers in the customer's own texts that the AI wrote too (PostOutlineRow::$unsure).
     *
     * @return list<string>
     */
    public function unsureNumbers(): array
    {
        return array_merge(...array_map(static fn (PostOutlineRow $row): array => $row->unsure, $this->rows));
    }

    private static function bounded(int $words): int
    {
        return max(self::MIN_WORDS, min(self::MAX_WORDS, $words));
    }
}
