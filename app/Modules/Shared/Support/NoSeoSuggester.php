<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\SeoPair;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Contracts\SeoSuggester;

/** The default SeoSuggester while no AI is installed: it suggests nothing. No state. */
final readonly class NoSeoSuggester implements SeoSuggester
{
    public function suggest(SeoSource $source, string $language, ?AiUsageMeter $meter = null): ?SeoPair
    {
        return null;
    }
}
