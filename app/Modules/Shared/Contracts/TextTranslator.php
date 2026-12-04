<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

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
     * come back as it went.
     *
     * @param  list<string>  $texts
     * @param  string  $from  the source language code (e.g. `vi`)
     * @param  string  $to  the target language code (e.g. `en`)
     * @return list<string|null>
     */
    public function translate(array $texts, string $from, string $to): array;
}
