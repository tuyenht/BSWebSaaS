<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigures;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;

/**
 * The website's own manner of writing: a few short notes for every post the AI writes, and whether they count
 * unless a person says otherwise for one post. One row of the website's settings (GROUP, KEY), `{on, notes, from,
 * made_at, made_by}`, written by SetWebsiteVoice and DeleteWebsiteVoice alone. The notes are free text a member who
 * may manage the settings wrote about their own website, held to what can be told for certain (note()) at the save
 * and again at every read. A name in a note is not looked for: it stays, as its writer meant it.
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
        $notes = $stored === null ? [] : self::notes($stored);

        return $notes === [] ? null : ['on' => ($stored['on'] ?? null) === true, 'notes' => $notes];
    }

    /**
     * The notes of a stored value, held to the limits and to what a note may hold, whatever wrote it.
     *
     * @return list<string>
     */
    public static function notes(mixed $stored): array
    {
        $notes = [];
        foreach (Cast::arr(Cast::arr($stored)['notes'] ?? null) as $note) {
            $text = is_string($note) && mb_strlen($note) <= self::NOTE_CHARS ? self::note($note) : null;
            if ($text !== null) {
                $notes[] = $text;
            }
        }

        return array_slice($notes, 0, self::NOTES);
    }

    /**
     * A note as it is kept, on one line; null for one that shows nothing, is no plain text, or holds a link, an
     * e-mail address, a phone number, a figure or the name of an AI service. In words a figure is what PostFigures
     * reads as one: a small count of things passes («hai câu»); a larger one, a price, a share, a length of time or
     * any amount with a unit («hai lần», «hai mét») does not. Its length is the caller's to ask.
     */
    public static function note(string $note): ?string
    {
        $text = PostText::clean($note);
        if (! PlainText::hasVisible($text) || PostText::flaw($note) !== null || preg_match('/[\p{N}@＠]/u', $text) === 1 || PostText::namesService($text, '')) {
            return null;
        }
        foreach (PostFigures::unsupported('', [$text]) as $figure) {
            // without a digit, the name of a standard or a certificate is a word like any other here
            if (! in_array($figure->kind, [FigureKind::Standard, FigureKind::Certificate], true)) {
                return null;
            }
        }

        return $text;
    }
}
