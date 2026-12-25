<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Shared\Ai\Content\VoiceNotes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * The website's own manner of writing: a few short notes for every post the AI writes, and whether they count
 * unless a person says otherwise for one post. One row of the website's settings (GROUP, KEY), `{on, notes, from,
 * made_at, made_by}`, written by SetWebsiteVoice and DeleteWebsiteVoice alone. A note says how to write and nothing
 * else (VoiceNotes::isManner): asked at the save and again at every read, so one that says more is never used.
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

    public function __construct(
        private SettingsRepository $settings,
        private SiteTranslationBrief $site,
        private SiteLocale $locales,
    ) {}

    /**
     * Whether the notes count, and the notes; null when the website has none.
     *
     * @return array{on: bool, notes: non-empty-list<string>}|null
     */
    public function current(): ?array
    {
        $stored = $this->settings->get(self::GROUP, self::KEY);
        $notes = $stored === null ? [] : self::notes($stored, $this->brand());

        return $notes === [] ? null : ['on' => ($stored['on'] ?? null) === true, 'notes' => $notes];
    }

    /** The one name a note may hold: the website's own, in its default language. */
    public function brand(): ?string
    {
        $locale = $this->locales->default();

        return $this->site->site($locale, $locale)['brand'];
    }

    /**
     * The notes of a stored value, held to the limits and to what a note may say, whatever wrote it.
     *
     * @return list<string>
     */
    public static function notes(mixed $stored, ?string $brand = null): array
    {
        $notes = array_filter(
            Cast::arr(Cast::arr($stored)['notes'] ?? null),
            static fn (mixed $note): bool => is_string($note) && trim($note) !== '' && mb_strlen($note) <= self::NOTE_CHARS && VoiceNotes::isManner($note, $brand),
        );

        return array_slice(array_values(array_map(Cast::string(...), $notes)), 0, self::NOTES);
    }
}
