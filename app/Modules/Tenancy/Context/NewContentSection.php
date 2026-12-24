<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\ContentSection;

/**
 * Adds a content section to the current site, for feature modules, which must not reach into
 * Tenancy\Models (ContentSections is the read surface). Scoped to the current site by BelongsToSite
 * with RLS underneath. Holds no state, so it is safe to inject anywhere under Octane.
 */
final readonly class NewContentSection
{
    public function exists(string $key): bool
    {
        return ContentSection::query()->where('key', $key)->exists();
    }

    /** Create the section over the category $taxonomyId, listed after every section there is. */
    public function append(string $key, string $label, string $entryType, int $taxonomyId, string $permissionPrefix): void
    {
        $last = ContentSection::query()->max('sort_order');

        ContentSection::query()->create([
            'key' => $key,
            'label' => $label,
            'entry_type' => $entryType,
            'taxonomy_id' => $taxonomyId,
            'permission_prefix' => $permissionPrefix,
            'sort_order' => $last === null ? 0 : Cast::int($last) + 1,
        ]);
    }
}
