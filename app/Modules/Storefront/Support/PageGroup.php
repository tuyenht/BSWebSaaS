<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Routing\PathBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The pages a page's side column lists: the published pages under the same parent, in the order the
 * staff gave them, the one being read marked. A page with no parent lists the pages under it. Nothing
 * when the page stands alone. Holds no state; reads only the current site's rows.
 */
final readonly class PageGroup
{
    /** The most pages the column lists (a group is a handful; the cap bounds a bad tree). */
    public const int CAP = 50;

    public function __construct(private PathBuilder $paths) {}

    /**
     * Three reads (rows, texts, routes), on the (site_id, parent_id) index.
     *
     * @return list<array{name: string, url: string, current: bool}>
     */
    public function of(Entry $page, string $locale): array
    {
        $rows = Entry::query()
            ->select(['id', 'site_id', 'type', 'parent_id', 'position'])
            ->where('type', 'page')
            ->where('status', 'published')
            ->where('parent_id', $page->parent_id ?? $page->id)
            ->whereHas('translations', fn (Builder $query) => $query->where('locale', $locale)->where('status', 'published'))
            ->with([
                'translations' => fn (Relation $query) => $query->where('locale', $locale)->where('status', 'published')->select(['id', 'entry_id', 'locale', 'title', 'status']),
                'routes' => fn (Relation $query) => $query->where('locale', $locale),
            ])
            ->orderBy('position')
            ->orderBy('id')
            ->limit(self::CAP)
            ->get();

        $items = [];
        foreach ($rows as $row) {
            $title = trim((string) $row->translationFor($locale)?->title);
            $route = $row->routes->first();
            if ($title !== '' && $route !== null) {
                $items[] = ['name' => $title, 'url' => $this->paths->publicUrl($route->path, $locale), 'current' => $row->id === $page->id];
            }
        }

        return array_any($items, static fn (array $item): bool => ! $item['current']) ? $items : [];
    }
}
