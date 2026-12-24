<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck;

/** What a check found. `solveMs` is the browser's own word: good for tuning, never for a decision. */
final readonly class BotCheckResult
{
    public function __construct(
        public BotCheckOutcome $outcome,
        /** The browser had started, and the visitor sent before it was done (only with Missing). */
        public bool $waiting = false,
        /** The page's script ran but got no answer: our address or the browser failed it (only with Missing). */
        public bool $failed = false,
        public ?float $solveMs = null,
    ) {}
}
