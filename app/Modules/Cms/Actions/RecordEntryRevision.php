<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryRevision;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The one place a revision is written (design.md §8). Every road that puts an entry live
 * (PublishEntry, PublishScheduledEntry, ApplyEntryWorkflowTransition), a save while it is live,
 * a pending change put on the website (ApplyEntryDraftTransition, ApplyEntryDraft) and a restore
 * call it — an arch test holds those roads to it.
 *
 * What a snapshot holds: the locale's title, slug, body, excerpt, SEO fields, OG image and author
 * name (the byline readers see, free text; a snapshot from before it existed has no such key), plus
 * the entry's shared template_override, cover_media_id and meta, and a page's kind (page_kind, null for
 * a plain page; a post's snapshot has no such key, nor has one taken before pages had a kind). NOT status / workflow_state /
 * published_at (restoring content is not a change of status), categories (a category can move
 * the entry into another section and so under another approval workflow — that stays the job of
 * the category write path), author or position. `v` is the snapshot format, so a reader can tell
 * an older shape apart once the format grows.
 *
 * A snapshot identical to the newest revision of the same (entry, locale) is not written again:
 * a save that changed nothing, or a publish right after a save, leaves one row. The comparison is
 * jsonb equality in the database (key order and number spelling do not matter), in the same query
 * that finds the newest row. It runs in the caller's transaction, so a publish or save that rolls
 * back leaves no revision behind; site_id is written explicitly, never inferred.
 *
 * by_platform keeps what the actor was at that moment, a member of the website or the platform's staff
 * (SitePersonName): their roles may change later, what the history says of the version does not. In a
 * support session the staff member is the one at the keyboard, as for who is editing (EditPresence): true.
 */
final readonly class RecordEntryRevision
{
    public const int FORMAT = 1;

    public function __construct(private SupportSession $support) {}

    /** Record every locale the entry has (a publish makes the whole entry public); returns how many rows were written. */
    public function forAllLocales(Entry $entry, RevisionKind $kind, ?User $actor): int
    {
        $written = 0;
        $capacity = null;

        foreach ($entry->translations()->orderBy('locale')->get() as $translation) {
            [$new, $capacity] = $this->record($entry, $translation, $kind, $actor, $capacity);
            $written += $new ? 1 : 0;
        }

        return $written;
    }

    /** Record one locale; false when it matches the newest revision and nothing was written. */
    public function forLocale(Entry $entry, EntryTranslation $translation, RevisionKind $kind, ?User $actor): bool
    {
        return $this->record($entry, $translation, $kind, $actor, null)[0];
    }

    /**
     * Compares with the newest revision and writes one that differs. In what capacity the actor saves is read
     * in the comparison's own statement, for the first language of a call, and handed on to the next.
     *
     * @param  array{by_platform: bool|null}|null  $capacity  null while this call has not read it
     * @return array{bool, array{by_platform: bool|null}} whether a row was written, and the capacity read
     */
    private function record(Entry $entry, EntryTranslation $translation, RevisionKind $kind, ?User $actor, ?array $capacity): array
    {
        $snapshot = self::snapshot($entry, $translation);
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);

        $newest = DB::table('entry_revisions')
            ->where('site_id', $entry->site_id)
            ->where('entry_id', $entry->id)
            ->where('locale', $translation->locale)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(1)
            ->selectRaw('snapshot = ?::jsonb', [$encoded]);
        $read = DB::query()->selectSub($newest, 'same');
        if ($actor !== null && $capacity === null) {
            $read->selectSub(SitePersonName::standingOf($actor->id, $entry->site_id), SitePersonName::STANDING);
        }
        $row = (array) $read->first();
        $capacity ??= ['by_platform' => $actor !== null && Auth::id() === $actor->id && $this->support->active()
            ? true
            : SitePersonName::byPlatform($row[SitePersonName::STANDING] ?? null)];

        if ((bool) ($row['same'] ?? false)) {
            return [false, $capacity];
        }

        EntryRevision::query()->create([
            'site_id' => $entry->site_id,
            'entry_id' => $entry->id,
            'locale' => $translation->locale,
            'kind' => $kind,
            'snapshot' => $snapshot,
            'created_by' => $actor?->id,
            ...$capacity,
        ]);

        return [true, $capacity];
    }

    /**
     * The content of one locale as it stands now.
     *
     * @return array{v: int, title: string, slug: string, body: array<array-key, mixed>, excerpt: string|null, seo_title: string|null, seo_description: string|null, og_image_id: int|null, author_name: string|null, cover_alt: string|null, focus_keyword: string|null, template_override: string|null, cover_media_id: int|null, meta: array<array-key, mixed>, page_kind?: string|null}
     */
    public static function snapshot(Entry $entry, EntryTranslation $translation): array
    {
        $body = $translation->getAttribute('body');
        $meta = $entry->getAttribute('meta');

        return [
            'v' => self::FORMAT,
            'title' => (string) $translation->title,
            'slug' => (string) $translation->slug,
            'body' => is_array($body) ? $body : [],
            'excerpt' => self::stringOrNull($translation->getAttribute('excerpt')),
            'seo_title' => self::stringOrNull($translation->getAttribute('seo_title')),
            'seo_description' => self::stringOrNull($translation->getAttribute('seo_description')),
            'og_image_id' => self::intOrNull($translation->getAttribute('og_image_id')),
            'author_name' => self::stringOrNull($translation->getAttribute('author_name')),
            'cover_alt' => self::stringOrNull($translation->getAttribute('cover_alt')),
            'focus_keyword' => self::stringOrNull($translation->getAttribute('focus_keyword')),
            'template_override' => self::stringOrNull($entry->getAttribute('template_override')),
            'cover_media_id' => self::intOrNull($entry->getAttribute('cover_media_id')),
            'meta' => is_array($meta) ? $meta : [],
        ] + ($entry->type === 'page' ? ['page_kind' => PageKind::stored($entry->page_kind)?->value] : []);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
