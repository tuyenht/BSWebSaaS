<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Shared\Support\Cast;

/**
 * The website's own manner of writing: a few short notes for every post the AI writes, and whether they count
 * unless a person says otherwise for one post. One row of the website's settings (GROUP, KEY), `{on, notes, from,
 * made_at, made_by}`, written by SetWebsiteVoice and DeleteWebsiteVoice alone.
 *
 * Read by the writer only. The group is not in SiteSettings::READABLE_GROUPS, the list the modules of the public
 * website read from, and must not be added there: the notes are the staff's, never a visitor's. Holds no state.
 */
final readonly class AiSiteVoice
{
    public const string GROUP = 'ai';

    public const string KEY = 'voice';

    /** The most notes, and the most characters of one. */
    public const int NOTES = 10;

    public const int NOTE_CHARS = 120;

    public function __construct(private SettingsRepository $settings) {}

    /**
     * Whether the notes count, and the notes; null when the website has none.
     *
     * @return array{on: bool, notes: non-empty-list<string>}|null
     */
    public function current(): ?array
    {
        $stored = $this->settings->get(self::GROUP, self::KEY);
        $notes = self::notes($stored);

        return $notes === [] ? null : ['on' => ($stored['on'] ?? null) === true, 'notes' => $notes];
    }

    /**
     * The notes of a stored value, held to the limits whatever wrote it.
     *
     * @return list<string>
     */
    public static function notes(mixed $stored): array
    {
        $notes = array_filter(
            Cast::arr(Cast::arr($stored)['notes'] ?? null),
            static fn (mixed $note): bool => is_string($note) && trim($note) !== '' && mb_strlen($note) <= self::NOTE_CHARS,
        );

        return array_slice(array_values(array_map(Cast::string(...), $notes)), 0, self::NOTES);
    }
}
