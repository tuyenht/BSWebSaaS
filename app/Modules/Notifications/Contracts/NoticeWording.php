<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Contracts;

/**
 * The words for the facts a notice stores as codes (a role's name, a screen's route), so that the
 * sentence is wholly in its reader's language and not in the one of whoever caused the notice.
 * The admin, which owns those names, implements it.
 */
interface NoticeWording
{
    /**
     * Placeholder => words, in the current language, for the coded facts in $data only: a fact
     * stored as text is not answered and reads as it was stored.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    public function words(array $data): array;

    /**
     * The same words in every language the admin is offered in, for the line the search walks: it is
     * written once and read by people of any language.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<string, string>
     */
    public function wordsInEveryLanguage(array $data): array;
}
