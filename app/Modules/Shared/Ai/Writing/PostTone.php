<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** The voice of a post: the writing panel's closed list. */
enum PostTone: string
{
    case Professional = 'pro';
    case Warm = 'warm';
    case Selling = 'sell';
    case Plain = 'plain';

    /** The voice as the instructions name it. */
    public function guidance(): string
    {
        return match ($this) {
            self::Professional => 'professional and approachable',
            self::Warm => 'friendly, as if advising the reader in person',
            self::Selling => 'selling: stress what the reader gains and what to do next, without exaggeration',
            self::Plain => 'short and dry: facts only, no figures of speech',
        };
    }
}
