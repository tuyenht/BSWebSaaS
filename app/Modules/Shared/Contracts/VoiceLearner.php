<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\VoiceManner;

/**
 * Reads a website's posts and says how they are written, as choices of a closed list. The swap point for the AI
 * behind it. One provider call, no repair. The posts go to the provider as material that gives no instructions, and
 * nothing of their words comes back. $meter, when given, is told a call that answered and the tokens it used,
 * whether learn() returned or threw.
 */
interface VoiceLearner
{
    /**
     * At most one choice of each axis, for texts in $language. Throws when it is switched off, when there is no text,
     * when the call broke, and when the answer holds no choice that can be used.
     *
     * @param  list<string>  $texts
     * @return non-empty-list<VoiceManner>
     *
     * @throws PostWriterException
     */
    public function learn(array $texts, string $language, ?AiUsageMeter $meter = null): array;
}
