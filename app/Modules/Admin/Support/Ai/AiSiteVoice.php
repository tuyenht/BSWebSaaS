<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigures;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * The website's own manner of writing: a few short notes for every post the AI writes, the choices AI once made from
 * posts the website named (VoiceManner, never a word of theirs), and whether they count unless a person says
 * otherwise for one post. One row of the website's settings (GROUP, KEY), written through
 * Settings\WebsiteVoiceRow alone: `on`; `notes`, with when and by whom they were made (`made_at`, `made_by`);
 * `from`, the ulids of the posts named; `learned` ({manner, posts, at}: the choices, from how many posts and when),
 * absent until something was learned; `run`, the learning under way or the one that failed last, absent after one
 * that ended well or was stopped. A row without the last two reads as before. The notes are free text a member who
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

    /** The most posts to learn from, and the least words of one: below that no manner can be told. */
    public const int SOURCES = 5;

    public const int SOURCE_WORDS = 600;

    /**
     * How long after its start a learning is taken for one whose worker died: it then reads as failed and lands
     * nothing. Longer than LearnSiteVoice waits for a turn and its one call lasts.
     */
    public const int RUN_SECONDS = 1800;

    public const string LEARNING = 'learning';

    public const string FAILED = 'failed';

    public function __construct(private SettingsRepository $settings) {}

    /**
     * The row as it is stored, to be read with the methods below; null when there is none.
     *
     * @return array<array-key, mixed>|null
     */
    public function stored(): ?array
    {
        return $this->settings->get(self::GROUP, self::KEY);
    }

    /**
     * Whether they count, the notes, and the learned choices a text in $language can follow; null when the website
     * has neither.
     *
     * @return array{on: bool, notes: list<string>, manner: list<VoiceManner>}|null
     */
    public function current(string $language): ?array
    {
        $stored = $this->stored();
        $notes = self::notes($stored);
        $manner = VoiceManner::read(self::learned($stored)['manner'] ?? [], $language);

        return $notes === [] && $manner === [] ? null : ['on' => ($stored['on'] ?? null) === true, 'notes' => $notes, 'manner' => $manner];
    }

    /**
     * The ulids of the posts named in a stored value.
     *
     * @return list<string>
     */
    public static function sources(mixed $stored): array
    {
        return array_slice(array_values(array_unique(array_filter(Cast::arr(Cast::arr($stored)['from'] ?? null), Str::isUlid(...)))), 0, self::SOURCES);
    }

    /**
     * What was learned, as stored: the codes of the choices, from how many posts and when; null: nothing yet.
     *
     * @return array{manner: non-empty-list<string>, posts: int, at: string}|null
     */
    public static function learned(mixed $stored): ?array
    {
        $learned = Cast::arr(Cast::arr($stored)['learned'] ?? null);
        $manner = array_values(array_filter(Cast::arr($learned['manner'] ?? null), is_string(...)));

        return $manner === [] ? null : ['manner' => $manner, 'posts' => Cast::int($learned['posts'] ?? null), 'at' => Cast::string($learned['at'] ?? null)];
    }

    /**
     * The learning under way, or the one that failed last with its reason (`post`: the ulid of the post it is about);
     * null: neither. `by`: the member who started it; `asked`: its one call was made or is being made.
     *
     * @return array{id: string, state: string, at: string, by: int, posts: list<string>, asked: bool, reason: string, post: string}|null
     */
    public static function run(mixed $stored): ?array
    {
        $run = Cast::arr(Cast::arr($stored)['run'] ?? null);
        $id = Cast::string($run['id'] ?? null);
        if ($id === '') {
            return null;
        }
        $at = Cast::string($run['at'] ?? null);
        $learning = ($run['state'] ?? null) === self::LEARNING;
        $died = $learning && self::isPast($at);

        return [
            'id' => $id,
            'state' => $learning && ! $died ? self::LEARNING : self::FAILED,
            'at' => $at,
            'by' => Cast::int($run['by'] ?? null),
            'posts' => array_values(array_filter(Cast::arr($run['posts'] ?? null), is_string(...))),
            'asked' => ($run['asked'] ?? null) === true,
            'reason' => $died ? 'fault' : Cast::string($run['reason'] ?? null),
            'post' => Cast::string($run['post'] ?? null),
        ];
    }

    /** Whether a learning started at $at ran out of time; one whose start cannot be read did. */
    private static function isPast(string $at): bool
    {
        try {
            return $at === '' || CarbonImmutable::parse($at)->addSeconds(self::RUN_SECONDS)->isPast();
        } catch (Throwable) {
            return true;
        }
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
