<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Contracts\TextTranslator;

/**
 * The default TextTranslator while no AI translator is installed: it translates nothing, so every
 * text stays in the source language and is reported as still to translate. No state.
 */
final readonly class UntranslatedTextTranslator implements TextTranslator
{
    public function translate(array $texts, string $from, string $to, ?TranslationContext $context = null, ?AiUsageMeter $meter = null): array
    {
        return array_map(static fn (string $text): ?string => null, $texts);
    }
}
