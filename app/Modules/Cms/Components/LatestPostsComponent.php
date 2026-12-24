<?php

namespace App\Modules\Cms\Components;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Shared\Contracts\Component;
use Illuminate\Database\Eloquent\Builder;

/**
 * A DATA-BOUND page component: pulls the latest published posts (from a different
 * object than the page itself) at render time. Demonstrates a homepage composed of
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
        // `locale` is server-resolved (site default), not author-set → not in the schema.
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
        $locale = is_string($props['locale'] ?? null) ? $props['locale'] : 'vi';

        $posts = Entry::query()
            ->where('type', 'post')
            ->where('status', 'published')
            ->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptPosts($query))
            ->whereRaw(...app(LegalDocumentSection::class)->openEntry('entries.id'))
            ->with(['translations', 'routes'])
            // nulls last: a backward walk of the posts list index
            ->orderByRaw('entries.published_at DESC NULLS LAST, entries.id DESC')
            ->limit($limit)
            ->get()
            ->map(function (Entry $entry) use ($locale): array {
                $translation = $entry->translationFor($locale);
                $route = $entry->routes->firstWhere('locale', $locale);

                return [
                    'title' => $translation instanceof EntryTranslation ? $translation->title : '',
                    'url' => $route !== null ? $route->path : '',
                ];
            })
            ->all();

        return ['props' => $props, 'posts' => $posts];
    }
}
