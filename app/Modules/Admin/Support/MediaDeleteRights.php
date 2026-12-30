<?php

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Contracts\PublishedFiles;
use App\Modules\Tenancy\Context\BrandMediaIds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Who may send which files to the Trash and take them back out (design board 12):
 *
 *   - media.delete.any: every file of the website, in or out of use, and back out of the Trash
 *     whoever put it there;
 *   - media.delete.own: only files this person uploaded (media.created_by) that are not used
 *     anywhere; the Trash lists only their own files, and they take back out only what they put
 *     in themselves (media.deleted_by, or no one recorded);
 *   - neither: no Trash at all.
 *
 * Whichever half: the website's brand images (logo, logo on a dark background, favicon, share image)
 * never go to the Trash; they are only replaced (BrandMediaIds; TrashMedia and PurgeMedia hold the
 * same rule whatever a caller chose). Nor does the file of a published library document
 * (PublishedFiles; TrashMedia holds that rule too): it is replaced, or its document taken off first.
 *
 * Every rule is a query constraint, so a list, a count and a write all use the same one: the
 * page never decides which rows a write touches. Deleting for good stays with media.purge.
 */
final readonly class MediaDeleteRights
{
    public function __construct(private MediaUsageLocator $usage, private PublishedFiles $published) {}

    /** Holds either half: sees the Trash and its actions. */
    public static function some(): bool
    {
        return Gate::allows('media.delete.any') || Gate::allows('media.delete.own');
    }

    public static function any(): bool
    {
        return Gate::allows('media.delete.any');
    }

    /**
     * Narrows a query of live files to those this person may send to the Trash.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function trashable(Builder $query): Builder
    {
        $query = $this->replaceable($query);

        // with «own» such a file is in use: replaceable() left it out already
        return self::any() ? $this->published->exclude($query) : $query;
    }

    /**
     * Narrows a query of live files to those this person may put another file in the place of («Thay tệp»):
     * as for the Trash, and a published document's file too, which keeps its place on the website.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function replaceable(Builder $query): Builder
    {
        if (self::any()) {
            return BrandMediaIds::exclude($query);
        }
        if (! Gate::allows('media.delete.own')) {
            return $query->whereRaw('false');
        }
        $query->where('created_by', Auth::id());
        $this->usage->constrain($query, false); // a brand image is in use: never «own»-trashable

        return $query;
    }

    /**
     * Why $n chosen files stay for published documents ($shown: the number as the screen writes it), and what to
     * do: replace them, for who may («Thay tệp» asks for the upload right too); else whom to ask.
     */
    public static function documentsKept(int $n, string $shown): string
    {
        return trans_choice(self::replacesUsed() ? 'media.lib.ask_trash_kept_document' : 'media.lib.ask_trash_kept_document_ask', $n, ['n' => $shown]);
    }

    /** documentsKept() where nothing else was chosen. */
    public static function documentsOnly(int $n, string $shown): string
    {
        return self::replacesUsed() ? trans_choice('media.lib.trash_none_document', $n, ['n' => $shown]) : self::documentsKept($n, $shown);
    }

    /** Whether this person may put another file in the place of one in use: never support staff signed in for a member. */
    private static function replacesUsed(): bool
    {
        return self::any() && Gate::allows('media.upload') && ! app(SupportSession::class)->active();
    }

    /**
     * Narrows a query of trashed files to those this person sees in the Trash.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function visibleTrash(Builder $query): Builder
    {
        if (self::any()) {
            return $query;
        }
        if (! Gate::allows('media.delete.own')) {
            return $query->whereRaw('false');
        }

        return $query->where('created_by', Auth::id());
    }

    /**
     * Narrows a query of trashed files to those this person may take back out.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function restorable(Builder $query): Builder
    {
        if (self::any()) {
            return $query;
        }

        return self::visibleTrash($query)
            ->where(fn (Builder $q) => $q->whereNull('deleted_by')->orWhere('deleted_by', Auth::id()));
    }
}
