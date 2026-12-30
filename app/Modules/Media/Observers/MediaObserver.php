<?php

namespace App\Modules\Media\Observers;

use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Media\Support\BrandImageNotDeletable;
use App\Modules\Media\Support\PublishedFileNotDeletable;
use App\Modules\Media\Support\PurgedObjects;
use App\Modules\Shared\Contracts\PublishedFiles;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\BrandMediaIds;

/**
 * Force-purge cleanup for a media master (design.md §16, D3). Soft-delete (Thùng rác) keeps the R2
 * object + attachments; a force-delete (emptying the trash) is the irreversible purge. We drop the
 * master's attachments in forceDeleting — while media_id still resolves them, BEFORE the FK SET NULL
 * cascade strands them. forceDeleted decides which stored objects go (inside the transaction, where
 * the website's other rows are still visible) and deletes them only once that transaction has
 * committed (afterCommit): a purge that fails later on, at its counter write or anywhere else, rolls
 * its rows back into the Trash with their files still there. A worker killed between the commit and
 * the delete leaves an object no row names (a leak, never a row without its file). RLS scopes the
 * attachment cleanup to the master's site.
 *
 * Between the commit and the delete the key is free again: an upload of the same bytes under the same
 * name gets the same key (MediaKey::unique looks at rows only) and stores its object there. So right
 * before deleting, the website's rows are looked at once more, in the website's context (PurgedObjects:
 * the looks of one purge batch together), and a key a row names by then (trashed or not) is
 * kept, an old address too when a row names it as its own old address or seed source; when that look
 * fails the objects are kept too (a leak, never a row without its file). An upload whose object is
 * stored and whose row is not committed yet holds its key (ObjectClaims), so its object is kept too.
 *
 * A row media:rekey-site moved still has its old object at `meta.moved_from` (kept so addresses
 * already shared keep working); a purge removes that one too, so a file deleted for good is gone
 * under both addresses — unless another row of the website still holds that key or was seeded from
 * it. `meta.seed_source` is never deleted: it is the shared seed file other websites copy from.
 * Nor is any object under a demo seed source (`media.seed_folders`), whichever field names it: a
 * row still holding a seed key, or one whose recorded old key is a seed file.
 *
 * Per-instance only: a MASS forceDelete (Media::query()->forceDelete()) bypasses model events, so
 * this never runs — the FK SET NULL keeps mediables valid, and the content-hash R2 orphans are
 * swept by the deferred D3 job. Purge masters one instance at a time (as the Trash UI does).
 *
 * Support staff signed in for a member never delete the website's files for good: forceDeleting
 * refuses it before anything goes, whoever asks (a queued job or the console has no session).
 *
 * The website's brand images (BrandMediaIds) are only ever replaced: TrashMedia and PurgeMedia leave
 * them out themselves, in the look they take under the row locks, and mark the rows they cleared.
 * Any other delete of one (to the Trash or for good) is refused here, before anything changes, as
 * the last line: one look at the profile for that row. So is the delete of a published library
 * document's file (PublishedFiles) that is not in the Trash; one already there may be purged.
 */
final class MediaObserver
{
    public function deleting(Media $media): void
    {
        if ($media->isForceDeleting()) {
            return; // forceDeleting looked already
        }
        self::keepWhatTheWebsiteNeeds($media);
    }

    public function forceDeleting(Media $media): void
    {
        app(SupportSession::class)->forbid();
        self::keepWhatTheWebsiteNeeds($media);
        Mediable::query()->where('media_id', $media->id)->delete();
    }

    public function forceDeleted(Media $media): void
    {
        [$keys, $freedOld] = PurgedObjects::freedBy($media);

        // deleted once the purge commits, after one last look at the website's rows
        app(PurgedObjects::class)->add($media->getConnection(), Cast::int($media->site_id), $media->disk, $keys, $freedOld);
    }

    /** Refuses the delete of a brand image, and of a file out of the Trash that a published document needs. */
    private static function keepWhatTheWebsiteNeeds(Media $media): void
    {
        if ($media->takeBrandImageClearance()) {
            return;
        }
        $id = Cast::int($media->id);
        if (BrandMediaIds::among([$id]) !== []) {
            throw BrandImageNotDeletable::for($id);
        }
        if (! $media->trashed() && app(PublishedFiles::class)->among([$id]) !== []) {
            throw PublishedFileNotDeletable::for($id);
        }
    }
}
