<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Ai\Content\PostFigure;

/**
 * An accepted outline, the figures in it to be read again (PostFigure::$place is the row, from 0), and the manner
 * of the posts it was to learn from, one choice of an axis at most: none when there were no such posts.
 */
final readonly class WrittenOutline
{
    /**
     * @param  list<PostFigure>  $toRead
     * @param  list<VoiceManner>  $voice
     */
    public function __construct(public PostOutline $outline, public array $toRead = [], public array $voice = []) {}
}
