<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** The three kinds of call a post is written with (Shared\Contracts\PostWriter). */
enum PostStep: string
{
    case Outline = 'outline';
    case Section = 'section';
    case Finish = 'finish';
}
