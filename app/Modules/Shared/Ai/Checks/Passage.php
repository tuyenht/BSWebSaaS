<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * One passage of a text: a top-level element of a written body, one text of a layout block, or one block of a
 * draft row. `place` says where it stands, `mark` what stood there when it was read: a change names both.
 * Holds values only.
 */
final readonly class Passage
{
    /**
     * @param  string  $text  what a visitor reads, without markup, one line per paragraph, entry or cell
     * @param  string  $markup  the inside of the element as HTML («» where the passage is plain text)
     * @param  bool  $editable  false: a picture, a table, an unknown element; it is read and never replaced
     * @param  int  $level  of a heading, from 1; 0 for anything else
     * @param  list<string>  $links  the addresses of its links
     * @param  list<Passage>  $pieces  of a formatted text of a layout: its elements, which the checks read while
     *                                 the passage is changed as a whole
     * @param  string|null  $block  of a plain text of a layout: the block it belongs to
     */
    public function __construct(
        public string $place,
        public string $mark,
        public PassageKind $kind,
        public string $text,
        public string $markup = '',
        public bool $editable = true,
        public int $level = 0,
        public array $links = [],
        public int $pictures = 0,
        public array $pieces = [],
        public ?string $block = null,
    ) {}

    /** The mark of a passage's content: the same for the same content, whatever run reads it. */
    public static function markOf(string $kind, string $content): string
    {
        return hash('xxh128', $kind."\0".$content);
    }
}
