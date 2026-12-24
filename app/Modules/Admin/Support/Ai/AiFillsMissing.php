<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

/**
 * An item whose versions are filled text by text (a form, Forms\FormAiItem), where a version may hold
 * some of its texts and miss others: only the missing ones are sent, charged and written, and a text
 * that is there is never written over. AiTranslationRun asks missing() for what a part sends, and again
 * under the item's lock (lock()) for what may still be written: a text filled, changed or removed while
 * the AI worked is then neither written nor charged.
 *
 * For such an item filled() counts a version as filled only once nothing is missing in it (0 until
 * then), and words() also knows `filled` (nothing is missing in any version asked for, no parameter) and
 * `left` (texts that did not come back, :count and the source's :lang); its `long` and `size` also take
 * :lang, the version whose texts are too many.
 *
 * A version may be filled by several runs before anybody reads it: its mark then says how many texts were
 * shortened in all of them (write()'s `cut`), and of the empty ones what the last run found.
 *
 * @phpstan-import-type Saved from AiTranslatable
 */
interface AiFillsMissing extends AiTranslatable
{
    /**
     * What each version of $codes still misses of the saved version in $from, by language, read from
     * the database at each call in the same number of queries whatever their number: the texts of $from
     * the version has none of (no text when it misses nothing). Empty when $from has nothing to send.
     *
     * @param  list<string>  $codes
     * @return array<string, Saved>
     *
     * @phpstan-impure
     */
    public function missing(string $from, array $codes): array;

    /**
     * The versions of $codes that already hold a text longer than its box stores, so nothing can be written
     * into them until the member shortens it: by language, the refusal in plain words. Read from the
     * database at each call, before the AI is called, in the same number of queries whatever their number.
     *
     * @param  list<string>  $codes
     * @return array<string, string>
     *
     * @phpstan-impure
     */
    public function unstorable(string $from, array $codes): array;
}
