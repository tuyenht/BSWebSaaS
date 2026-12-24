<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\TranslationContext;

/**
 * The boxes of one editor's form that AI translates from the source language into another one
 * (AiTranslationRun::fill), for an editor that keeps every language of an item in one form until
 * «Lưu»: a file of the media library (Media\MediaAiTexts), a category (Categories\CategoryAiTexts). A box is one text of one language, named
 * by a key of the editor's own; the same key is that text in every language. The run answers the
 * texts, the browser puts them in the boxes, and nothing is stored before the person saves.
 *
 * Made for one request from the form as it was sent, and read in the current site's tenant context.
 */
interface AiFormTexts
{
    /**
     * The texts of the source language as they stand in the form, by box: only boxes that hold text;
     * nothing at all while the one the others depend on is empty.
     *
     * @return array<string, string>
     */
    public function source(): array;

    /**
     * The boxes of $to the AI may fill now: empty in the form, and not filled in the stored item by
     * somebody since the form was opened. The stored item is read from the database at each call.
     *
     * @return list<string>
     *
     * @phpstan-impure
     */
    public function empty(string $to): array;

    /** The most characters $box holds (a longer translation is cut, AiTranslationRun::fit). */
    public function limit(string $box): int;

    /** Whether $box keeps its line breaks; every other box is one line. */
    public function keepsLines(string $box): bool;

    /** The name of the lock one part into $to holds: one part per item and language at a time. */
    public function partKey(string $to): string;

    /**
     * What the AI is told about the texts.
     *
     * @param  list<string>  $texts  the list sent, in order
     */
    public function context(string $from, string $to, array $texts): TranslationContext;

    /** Lock the stored item as every writer of it does; false when it is gone. An item never stored has nothing to lock: true. */
    public function lock(): bool;

    /** Why nothing can be translated while source() is empty, in plain words. */
    public function sourceMissing(): string;

    /** Why the source text of $box, longer than limit(), cannot be sent, in plain words. */
    public function tooLong(string $box): string;
}
