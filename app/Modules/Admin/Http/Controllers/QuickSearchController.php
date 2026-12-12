<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\Search\AdminSearch;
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
 * admin address it opens by slug, code or ulid, the status of a content row). No numeric id, no count.
 *
 * GET, read only, behind the admin's signed-in tenant stack (the request's tenant transaction, RLS),
 * at most PER_MINUTE a minute per member and site (LIMITER, AdminServiceProvider). `q` is trimmed and
 * at most SearchQuery::MAX_LENGTH characters; fewer than two characters find nothing.
 */
final class QuickSearchController
{
    public const string LIMITER = 'admin-search';

    /** The drop-down sends one request per settled input (a 250 ms debounce): typing stays well under it. */
    public const int PER_MINUTE = 60;

    public function quick(Request $request, AdminSearch $search): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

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

        $q = SearchQuery::from(Cast::string(Cast::arr($validated)['q'] ?? ''));

        return response()->json([
            'q' => $q->text,
            'groups' => array_map(static fn (SearchGroup $group): array => [
                'key' => $group->key,
                'label' => $group->label,
                'hits' => array_map(static fn (SearchHit $hit): array => $hit->toArray(), $group->hits),
            ], $search->quick($q, $user)),
        ]);
    }
}
