<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The scheduled pages under a page. Where the site nests page addresses, a page under it goes live at an
 * address that starts with this page's own link, so the link of a page above scheduled content is part of
 * what was scheduled: it is changed only by a member the scheduled page is not locked for
 * (SaveEntryDraft::scheduleLock). Asked by every direct write of a page's link (the editor, the list, a
 * restored version, a first version made by AI, a pending change put on the website) and by a move in the
 * page tree (MovePage).
 */
final readonly class ScheduledSubPages
{
    public function __construct(
        private SaveEntryDraft $changes,
        private PermalinkConfig $permalinks,
        private SiteLocale $locales,
    ) {}

    /**
     * The name of a scheduled page under $page, locked for $actor, whose address these links would change;
     * null when there is none. Nothing to hold when the site does not nest page addresses, or when each
     * link is the one stored already. Asked under $page's row lock, which every writer of its link takes.
     *
     * @param  array<string, string|null>  $slugs  the link to write by language; null: one is made where the language has none
     */
    public function heldBy(Entry $page, User $actor, array $slugs): ?string
    {
        if ($page->type !== 'page' || ! $page->exists || $slugs === [] || ! $this->permalinks->pagesNested()) {
            return null;
        }
        $stored = EntryTranslation::query()->where('entry_id', $page->id)->whereIn('locale', array_keys($slugs))->pluck('slug', 'locale');
        $changed = [];
        foreach ($slugs as $locale => $slug) {
            $now = Cast::string($stored->get($locale));
            if ($slug === null ? trim($now) === '' : $slug !== $now) {
                $changed[] = $locale;
            }
        }
        if ($changed === []) {
            return null;
        }
        $levels = PageRules::subPages($page, PageRules::WALK_SIZE);
        if ($levels === []) {
            return null;
        }
        $scheduled = Entry::query()->where('type', 'page')->where('status', 'scheduled')->whereKeyNot($page->id)
            ->whereHas('translations', static fn (Builder $version) => $version->whereIn('locale', $changed)); // it has an address in no other language
        if ($levels !== null) {
            $scheduled->whereKey(array_map(static fn (Entry $sub): int => $sub->id, array_merge(...$levels)));
        } // a branch too big to read: any scheduled page of the site may be under it

        return $this->firstLocked($scheduled->orderBy('id')->get(), $actor);
    }

    /**
     * The name of the first of these scheduled pages that is locked for $actor, or null. The right to
     * publish is asked once per author, the only thing about a page it turns on (`entries.edit.own`), apart
     * for those approved for later, which nobody writes to; the name is read for the one found only.
     *
     * @param  Collection<int, Entry>  $scheduled
     */
    public function firstLocked(Collection $scheduled, User $actor): ?string
    {
        $locked = [];
        foreach ($scheduled as $sub) {
            $key = ($sub->author_id ?? 0).($sub->approvedForLater() ? ':approved' : '');
            $locked[$key] ??= $this->changes->scheduleLock($sub, $actor) !== null;
            if ($locked[$key]) {
                return Cast::string($sub->translationFor($this->locales->default())?->title);
            }
        }

        return null;
    }

    /** Why the write is refused, in the current locale: the page that is locked, by its name, and its sentence. */
    public static function sentence(string $title): string
    {
        return ($title !== '' ? '«'.$title.'»: ' : '').Cast::string(__('entries.err_scheduled_later'));
    }
}
