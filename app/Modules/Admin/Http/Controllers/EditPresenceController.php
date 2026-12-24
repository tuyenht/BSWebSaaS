<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Cms\Support\EntryMark;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * An open editor saying «I am still here» (beat) and «I am closing» (leave), for EditPresence. The
 * browser sends the kind and the ulid of the item, never a website or a person: the website is the
 * address's own, the person is whoever is signed in.
 *
 *  - beat: the item is found inside the website and the right to change it is asked every time. A
 *    member who loses that right (or the item's category), or whose item is now in the Trash, stops
 *    counting as an editor at the next beat: it takes their own row away. The answer is who else is
 *    there and, for a page or a post, the mark of what is stored (EntryMark). Anything refused is one same
 *    empty 404, so a guessed ulid learns nothing.
 *  - leave: takes only the caller's own row away, so no right is asked: somebody who has just lost
 *    theirs may still close the editor. Always 204, whatever was sent.
 *
 * Both answer a script, not a page: a message kept for the next page («Đã lưu») stays kept.
 *
 * At most PER_MINUTE requests a minute per member over every website (LIMITER, AdminServiceProvider),
 * counted apart from every other limit. An open tab sends two a minute and only while it is the one
 * being looked at.
 */
final readonly class EditPresenceController
{
    public const string LIMITER = 'edit-presence';

    public const int PER_MINUTE = 120;

    /** PostgreSQL's code for a row that refers to one no longer there. */
    private const string FOREIGN_KEY_VIOLATION = '23503';

    public function __construct(
        private EditPresence $presence,
        private Entitlement $entitlement,
        private SiteTime $time,
    ) {}

    public function beat(Request $request): JsonResponse|Response
    {
        $request->session()->reflash();
        $user = $request->user();
        $kind = $this->kind($request);
        $target = $kind === null ? null : $this->target($kind, $request->input('ulid'));
        if (! $user instanceof User || $kind === null || $target === null) {
            return response()->noContent(404);
        }

        if ($target->trashed() || ! $this->mayEdit($kind, $target)) {
            // answered, not thrown: an exception would roll this back with the request's transaction
            $this->presence->leave($kind, $target->id, $user);

            return response()->noContent(404);
        }

        try {
            $this->presence->touch($kind, $target->id, $user);
        } catch (QueryException $e) {
            // deleted for good by somebody else since it was found, a moment ago; no query may follow in
            // this transaction, which Tenancy::enter rolls back
            if ($e->getCode() === self::FOREIGN_KEY_VIOLATION) {
                return response()->noContent(404);
            }

            throw $e;
        }

        $others = $this->presence->othersOn($kind, [$target->id], $user)[$target->id] ?? [];

        return response()->json(['others' => array_map(fn (array $other): array => [
            'name' => $other['name'],
            // in the website's own time zone: the hour in the text is the one to show
            'since' => ($this->time->forDisplay($other['since']) ?? $other['since'])->toIso8601String(),
        ], $others)] + ($target instanceof Entry ? ['mark' => EntryMark::take($target)] : []));
    }

    public function leave(Request $request): Response
    {
        $request->session()->reflash();
        $user = $request->user();
        $kind = $this->kind($request);
        $target = $kind === null ? null : $this->target($kind, $request->input('ulid'));
        if ($user instanceof User && $kind !== null && $target !== null) {
            $this->presence->leave($kind, $target->id, $user);
        }

        return response()->noContent();
    }

    private function kind(Request $request): ?EditTargetKind
    {
        $kind = $request->input('kind');

        return is_string($kind) ? EditTargetKind::tryFrom($kind) : null;
    }

    /**
     * The item of this website with this ulid, or null: another website's, or no ulid at all. One in the
     * Trash is found too, so that the row of whoever had it open can go.
     *
     * Read on every beat, so only the columns the right to change it is judged by (EntryPolicy,
     * CatalogPolicy, CategoryScopes): the id also finds its main category. One left out would read as
     * null there. An entry's stored state (EntryMark) comes with it, in the same statement.
     */
    private function target(EditTargetKind $kind, mixed $ulid): Entry|Product|null
    {
        if (! is_string($ulid) || preg_match('/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}$/D', $ulid) !== 1) {
            return null;
        }

        return match ($kind) {
            EditTargetKind::Entry => EntryMark::with(Entry::withTrashed()->where('ulid', $ulid)->select(['id', 'ulid', 'type', 'author_id', 'deleted_at']))->first(),
            EditTargetKind::Product => Product::withTrashed()->where('ulid', $ulid)->first(['id', 'deleted_at']),
        };
    }

    /** What the item's editor asks before it saves: the plan includes products, and the member may change this one. */
    private function mayEdit(EditTargetKind $kind, Entry|Product $target): bool
    {
        return ($kind !== EditTargetKind::Product || in_array('catalog', $this->entitlement->entitledModuleKeys(), true))
            && Gate::allows('update', $target);
    }
}
