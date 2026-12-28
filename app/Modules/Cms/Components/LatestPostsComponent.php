<?php

namespace App\Modules\Cms\Components;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Support\PostsInLanguage;
use App\Modules\Shared\Contracts\Component;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Builder;

/**
 * A DATA-BOUND page component: pulls the latest posts published in the page's language (from a
 * different object than the page itself) at render time. Demonstrates a homepage composed of
 * components sourced from many objects. Auto-scoped to the current site (RLS).
 */
final class LatestPostsComponent implements Component
{
    public function view(): string
    {
        return 'theme::sections.latest_posts';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function schema(): array
    {
        // `locale` is server-resolved (the page's language), not author-set → not in the schema.
        return [
            'heading' => ['type' => 'text'],
            'limit' => ['type' => 'int', 'default' => 3],
        ];
    }

    /**
     * @param  array<string, mixed>  $props  supports: heading, limit, locale
     * @return array<string, mixed>
     */
    public function data(array $props): array
    {
        // Livewire number inputs hydrate as strings, so coerce rather than is_int-reject
        // (which would silently pin the limit to the default). Clamp to 1..50: author-tunable
        // but bounded, so a careless/forged value can't issue an unbounded query.
        $rawLimit = $props['limit'] ?? 3;
        $limit = is_numeric($rawLimit) ? min(50, max(1, (int) $rawLimit)) : 3;
        $language = app(PostsInLanguage::class);
        $locale = $language->ofPage($props);

        $posts = Entry::query()
            ->select(['entries.id', 'entries.site_id'])
            // the title and the address of the version shown, in this read
            ->addSelect([
                'version_title' => EntryTranslation::query()->select('title')->whereColumn('entry_translations.entry_id', 'entries.id')->where('locale', $locale)->limit(1),
                'version_path' => SiteRoute::query()->select('path')->whereColumn('routes.entry_id', 'entries.id')->where('locale', $locale)->limit(1),
            ])
            ->where('type', 'post')
            ->where('status', 'published')
            ->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptPosts($query))
            ->whereRaw(...app(LegalDocumentSection::class)->openEntry('entries.id'))
            ->tap(static fn (Builder $query) => $language->only($query, $locale))
            // nulls last: a backward walk of the posts list index
            ->orderByRaw('entries.published_at DESC NULLS LAST, entries.id DESC')
            ->limit($limit)
            ->get()
            ->map(static fn (Entry $entry): array => [
                'title' => Cast::string($entry->getAttribute('version_title')),
                'url' => $language->url(Cast::string($entry->getAttribute('version_path')), $locale),
            ])
            ->all();

        return ['props' => $props, 'posts' => $posts];
    }
}
