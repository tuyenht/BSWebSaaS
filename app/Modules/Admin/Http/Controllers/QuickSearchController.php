<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\Platform\PlatformSearch;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The quick results of the admin top-bar search («Kết quả nhanh»), as JSON for the drop-down: the
 * groups the signed-in member may see on this site, each with a few rows (title, a short line, the
 * admin address it opens by slug, code or ulid, the status of a content row) and, for a content group,
 * its kind of entry (page or post). No numeric id, no count.
 *
 * GET, read only, behind the admin's signed-in tenant stack (the request's tenant transaction, RLS),
 * at most PER_MINUTE a minute per member, over every website (LIMITER, AdminServiceProvider). `q` is trimmed and
 * at most SearchQuery::MAX_LENGTH characters; fewer than two characters find nothing.
 *
 * platform() answers the console's own drop-down the same way (PlatformSearch: screens, customers,
 * websites and the platform's staff), on the console host behind its operator stack, with the same limit per operator.
 */
final class QuickSearchController
{
    public const string LIMITER = 'admin-search';

    /** The drop-down sends one request per settled input (a 250 ms debounce): typing stays well under it. */
    public const int PER_MINUTE = 60;

    /**
     * The counter of the limiter LIMITER for one member, as its throttle middleware keeps it: the middleware
     * runs before the website is resolved, so the limiter's key ends in site 0 (one counter per member, over
     * every website). The results page counts against this same counter; a test fails if the order changes.
     */
    public static function limiterKey(int $userId): string
    {
        return md5(self::LIMITER.$userId.':0');
    }

    public function quick(Request $request, AdminSearch $search): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $q = self::query($request);

        return $q instanceof JsonResponse ? $q : self::answer($q, $search->quick($q, $user));
    }

    public function platform(Request $request, PlatformSearch $search): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $q = self::query($request);

        return $q instanceof JsonResponse ? $q : self::answer($q, $search->quick($q, $user));
    }

    /** What was typed, read once; the 422 answer when it is not a text of at most SearchQuery::MAX_LENGTH characters. */
    private static function query(Request $request): SearchQuery|JsonResponse
    {
        // the length is judged on the text as it is read (spaces squeezed), not on padding around it
        $raw = $request->query('q');
        if (is_string($raw)) {
            $request->query->set('q', SearchQuery::squeeze($raw));
        }
        try {
            $validated = $request->validate(['q' => ['nullable', 'string', 'max:'.SearchQuery::MAX_LENGTH]]);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return SearchQuery::from(Cast::string(Cast::arr($validated)['q'] ?? ''));
    }

    /**
     * @param  list<SearchGroup>  $groups
     */
    private static function answer(SearchQuery $q, array $groups): JsonResponse
    {
        return response()->json([
            'q' => $q->text,
            'groups' => array_map(static fn (SearchGroup $group): array => [
                'key' => $group->key,
                'label' => $group->label,
                'type' => $group->type,
                'hits' => array_map(static fn (SearchHit $hit): array => $hit->toArray(), $group->hits),
            ], $groups),
        ]);
    }
}
