<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

use App\Modules\Notifications\Contracts\NoticeWording;
use App\Modules\Shared\Support\VietnameseFold;

/**
 * What the Notifications page's search box finds a notice by: its facts, folded once when the notice
 * is written (site_notifications.search_text, migration 2063_01_01_000000), never the fixed wording of
 * its sentence (built when shown, in the reader's language, so "đang chờ bạn duyệt" finds nothing; the
 * tabs cover the kinds).
 *
 * The facts, in this order: who acted (actor), the roles given, the screen or the plan feature asked for, the post's title, the lead's name (or the phone or
 * email it falls back to), the customer and the code of a request for more AI words or images, the domains, the support person, the member they signed in as and why,
 * then the return note or the result staff wrote, so that the 512-character cut eats the end of a long note first. A search
 * matches when every typed word is found somewhere in the line, in any order, accents and case
 * ignored ("ay" finds "phay"; "nam nguyen" finds "Nguyễn Văn Nam"). A fact stored as a code (a role, a
 * screen, a plan feature) is written in every language the admin is offered in (NoticeWording), so that each reader
 * finds it by the word they see.
 *
 * Derived only: for() rebuilds it from `data` at any time, so whatever rewrites or clears a notice's
 * data (a customer's personal data deleted or exported) has the same keys to work with here.
 */
final class NotificationSearchText
{
    /** The facts that are searched (data keys), in the order they are written. */
    public const array FACTS = ['actor', 'roles', 'screen', 'feature', 'title', 'name', 'customer', 'code', 'domains', 'staff', 'member', 'reason', 'note', 'result'];

    /**
     * The stored line is cut here. It is also an INCLUDE column of both feed indexes (2071), and a
     * btree entry must stay under about 2.7 KB or the insert of a new notice fails: 512 characters of
     * at most 4 bytes each stay below that. Raise it only with that limit in mind.
     */
    public const int MAX = 512;

    /** What the box takes: longer input is cut, and words past the eighth are ignored. */
    public const int QUERY_MAX = 100;

    public const int WORDS_MAX = 8;

    /**
     * The folded line for a notice's facts ('' when it has none to search).
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function for(array $data): string
    {
        $data = [...$data, ...app(NoticeWording::class)->wordsInEveryLanguage($data)];
        $parts = [];
        foreach (self::FACTS as $key) {
            $value = $data[$key] ?? null;
            if (is_string($value) || is_int($value)) {
                $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
                if ($value !== '') {
                    $parts[] = $value;
                }
            }
        }

        return mb_substr(VietnameseFold::text(implode(' ', $parts)), 0, self::MAX);
    }

    /**
     * The words a typed query searches for, folded like the stored line: none for a blank query.
     *
     * @return list<string>
     */
    public static function words(string $query): array
    {
        // Control characters split words like a space: PostgreSQL refuses a NUL in a bound string.
        $plain = preg_replace('/[\x00-\x1F\x7F]/u', ' ', mb_substr($query, 0, self::QUERY_MAX)) ?? '';
        $folded = VietnameseFold::text($plain);
        $words = preg_split('/\s+/u', trim($folded), -1, PREG_SPLIT_NO_EMPTY);
        // a list copied from a notice ("Biên tập, Kho vận") is searched without the commas between its items
        $words = array_filter(array_map(static fn (string $word): string => trim($word, ','), $words === false ? [] : $words), static fn (string $word): bool => $word !== '');

        return array_slice(array_values(array_unique($words)), 0, self::WORDS_MAX);
    }
}
