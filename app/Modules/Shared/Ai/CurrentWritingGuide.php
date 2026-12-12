<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * The house writing guide (WritingGuide) for one request or one queued job: read from the database
 * the first time a translation asks for it, then kept for the rest of that request or job, so a
 * page's first call, its retry and its repair call cost one read between them. Bound scoped
 * (SharedServiceProvider): Octane and the queue worker drop it between requests and jobs, so a guide
 * set or cleared reaches every worker at its next request, and nothing outlives one.
 */
final class CurrentWritingGuide
{
    private bool $loaded = false;

    private ?WritingGuide $guide = null;

    public function get(): ?WritingGuide
    {
        if (! $this->loaded) {
            $this->guide = WritingGuide::stored();
            $this->loaded = true;
        }

        return $this->guide;
    }
}
