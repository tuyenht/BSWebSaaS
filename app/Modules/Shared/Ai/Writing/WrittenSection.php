<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostText;

/** The accepted blocks of one row, and the figures in them to be read again (PostFigure::$place is the block, from 0). */
final readonly class WrittenSection
{
    /**
     * @param  list<PostBlock>  $blocks
     * @param  list<PostFigure>  $toRead
     */
    public function __construct(public array $blocks, public array $toRead = []) {}

    /** Every text of the section, in order, one per line. */
    public function text(): string
    {
        return implode("\n", array_merge(...array_map(static fn (PostBlock $block): array => $block->texts(), $this->blocks)));
    }

    public function words(): int
    {
        return PostText::words($this->text());
    }

    /** The last $chars characters, from the start of a word: what the next section follows on from. */
    public function ending(int $chars): string
    {
        $text = $this->text();
        if (mb_strlen($text) <= $chars) {
            return $text;
        }
        $end = mb_substr($text, -$chars);

        return trim(preg_replace('/\A\S*\s+/u', '', $end) ?? $end);
    }
}
