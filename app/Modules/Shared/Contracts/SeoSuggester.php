<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\SeoPair;
use App\Modules\Shared\Ai\SeoSource;

/**
 * Writes the title and description Google shows for one post or page, from its own text. The swap point
 * for the AI behind «Gợi ý tiêu đề & mô tả»: the default binding (Shared\Support\NoSeoSuggester) writes
 * nothing, so a caller never assumes an AI service is installed.
 */
interface SeoSuggester
{
    /**
     * One accepted pair in $language (a code such as `vi`): plain text, one line each, within the length
     * limits, holding no number $source lacks (Shared\Ai\Content\SeoPairLint); null when none could be
     * had. $meter, when given, is told every provider call made and the tokens it used.
     */
    public function suggest(SeoSource $source, string $language, ?AiUsageMeter $meter = null): ?SeoPair;
}
