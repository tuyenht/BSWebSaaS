<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Ai\Content\PostFigure;

/** An accepted outline, and the figures in it to be read again (PostFigure::$place is the row, from 0). */
final readonly class WrittenOutline
{
    /** @param  list<PostFigure>  $toRead */
    public function __construct(public PostOutline $outline, public array $toRead = []) {}
}
