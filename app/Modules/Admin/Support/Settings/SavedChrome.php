<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

/**
 * What a save of the header and footer rows says back. A warning never holds the save up: it names, by its
 * code, something a visitor will not see as the screen shows it.
 *
 *   item_on_no_screen  the item is for phones in a row for computers, or the other way round
 *   words_missing      the words are not written in `languages`, whose visitors read the default language's
 *   group_missing      the footer menu of `languages` has no such group of links: nothing shows there
 *   phone_gone         the phone number picked is gone: the main one shows
 *
 * @phpstan-type Warning array{code: 'item_on_no_screen'|'words_missing'|'group_missing'|'phone_gone', at: string, languages: list<string>}
 */
final readonly class SavedChrome
{
    /** @param  list<Warning>  $warnings  `at` is the place as in a RowsProblem, after the part it is in (footer.rows.0.cells.1.0) */
    public function __construct(public array $warnings = []) {}
}
