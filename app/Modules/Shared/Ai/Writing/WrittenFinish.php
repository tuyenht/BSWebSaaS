<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Ai\Content\PostFigure;

/** Three titles to choose from and one excerpt, and the figures in them to be read again (PostFigure::$place: 0 to 2 the titles, 3 the excerpt). */
final readonly class WrittenFinish
{
    /**
     * @param  list<string>  $titles
     * @param  list<PostFigure>  $toRead
     */
    public function __construct(public array $titles, public string $excerpt, public array $toRead = []) {}
}
