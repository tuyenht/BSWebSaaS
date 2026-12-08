<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Ai\AiUsageMeter;
use App\Modules\Shared\Ai\TranslationContext;

/**
 * Translates short texts of a page (block headings, labels, paragraphs, formatted text) from one
 * language to another. The swap point for the AI translator: the default binding
 * (Shared\Support\UntranslatedTextTranslator) translates nothing, so a caller never assumes an AI
 * service is installed. Called once per job with every text in one batch.
 */
interface TextTranslator
{
    /**
     * The translation of each text, in the same order; null for a text left untranslated (the caller
     * keeps it in the source language). A text may hold HTML (a formatted-text block): its markup must
     * come back as it went, apart from the values of its alt, title and aria-label attributes, which
     * are translated. $context, when given, says what the texts are (TranslationContext). $meter, when
     * given, is told every provider call made for these texts (a retry and a repair call included) and
     * the tokens each used, so the caller can record what the job cost.
     *
     * @param  list<string>  $texts
     * @param  string  $from  the source language code (e.g. `vi`)
     * @param  string  $to  the target language code (e.g. `en`)
     * @return list<string|null>
     */
    public function translate(array $texts, string $from, string $to, ?TranslationContext $context = null, ?AiUsageMeter $meter = null): array;
}
