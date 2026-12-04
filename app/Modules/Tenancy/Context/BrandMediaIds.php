<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\SiteProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The website's brand images (logo, logo on a dark background, favicon, share image) are media ids
 * on its profile (SiteProfile::IMAGE_COLUMNS). They are only ever replaced, never deleted: while the
 * profile names a file, it stays out of the Trash and out of every purge, whoever asks; once another
 * image takes its place it is an ordinary file again.
 *
 * The profile is read through its site scope (BelongsToSite, then RLS), so only the current
 * website's own images are ever named. It lives here, on the tenancy's public surface, so the media
 * module reads the profile without reaching into the tenancy's models.
 */
final class BrandMediaIds
{
    /**
     * The four columns of the website's profile as one list of media ids, without NULLs (NOT IN with
     * a NULL in its list matches nothing), for a `whereIn`/`whereNotIn` in the caller's own query.
     *
     * @return Builder<SiteProfile>
     */
    public static function query(): Builder
    {
        $columns = array_values(SiteProfile::IMAGE_COLUMNS);
        $ids = SiteProfile::query()->whereNotNull($columns[0])->select($columns[0]);
        foreach (array_slice($columns, 1) as $column) {
            $ids->unionAll(SiteProfile::query()->whereNotNull($column)->select($column));
        }

        return $ids;
    }

    /**
     * Leaves the brand images out of a query of media rows, in that same query.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $media
     * @return Builder<TModel>
     */
    public static function exclude(Builder $media): Builder
    {
        return $media->whereNotIn($media->qualifyColumn('id'), self::query());
    }

    /**
     * Which of $ids the profile names now: one statement of its own, so under READ COMMITTED it sees
     * a save committed while the caller waited for its row locks.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function among(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $profile = SiteProfile::query()->first(array_values(SiteProfile::IMAGE_COLUMNS));
        if ($profile === null) {
            return [];
        }
        $brand = [];
        foreach (SiteProfile::IMAGE_COLUMNS as $column) {
            $id = $profile->getAttribute($column);
            if ($id !== null) {
                $brand[] = Cast::int($id);
            }
        }

        return array_values(array_intersect($ids, $brand));
    }
}
