<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * One top-level piece of an HTML text and its bytes in it: [start, end) with its tags, [from, to) inside them.
 * `tag` is «» for a run of loose text (words and inline elements with no block around them) and for what
 * stands from an element that is never closed to the end (`sound` false).
 */
final readonly class HtmlPart
{
    /**
     * @param  array<string, true>  $holds  the names of the elements inside
     * @param  list<string>  $links
     */
    public function __construct(
        public string $tag,
        public int $start,
        public int $end,
        public int $from,
        public int $to,
        public bool $sound,
        public array $holds,
        public array $links,
        public int $pictures,
        public string $text,
        public string $mark,
    ) {}

    /** Whether only text stands in it: a heading, paragraph, list or quote with inline elements and lists alone. */
    public function isText(): bool
    {
        return $this->sound && isset(HtmlParts::TEXT[$this->tag]) && array_diff_key($this->holds, HtmlParts::TEXT, HtmlParts::INLINE, ['li' => true]) === [];
    }
}
