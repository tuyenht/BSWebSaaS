<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostOutline;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\PostWriterFailure;
use App\Modules\Shared\Ai\Writing\WrittenFinish;
use App\Modules\Shared\Ai\Writing\WrittenOutline;
use App\Modules\Shared\Ai\Writing\WrittenSection;
use App\Modules\Shared\Contracts\PostWriter;

/** The PostWriter while none is installed or the job is switched off: every step says so, no call is made. No state. */
final readonly class NoPostWriter implements PostWriter
{
    public function outline(PostBrief $brief, ?AiUsageMeter $meter = null): WrittenOutline
    {
        throw new PostWriterException(PostWriterFailure::Off);
    }

    public function section(PostBrief $brief, PostOutline $outline, int $index, string $endOfPrevious = '', string $digest = '', string $replaced = '', ?AiUsageMeter $meter = null): WrittenSection
    {
        throw new PostWriterException(PostWriterFailure::Off);
    }

    public function finish(PostBrief $brief, PostOutline $outline, string $digest, ?AiUsageMeter $meter = null): WrittenFinish
    {
        throw new PostWriterException(PostWriterFailure::Off);
    }
}
