<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Shared\Contracts\PublishedFiles;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\BrandMediaIds;
use Illuminate\Database\Eloquent\Collection;

/**
 * Sends files to the Trash and takes them back out, keeping the library's Trash total
 * (`media.trash_bytes`, MediaStorage) in step in the same transaction. The stored total
 * (`media.bytes`) does not change: a file in the Trash still takes its room.
 *
 * The caller has already chosen the rows the person may act on (MediaDeleteRights). Their rows are
 * locked first, in id order, and only the ones still in the state the step starts from are acted
 * on: a file someone else trashed (or took back) meanwhile is neither moved nor counted twice. Each
 * goes one by one (the model's own soft delete records who trashed it; restore clears it), then
 * their sizes are counted as the last write.
 *
 * The website's brand images never go to the Trash (BrandMediaIds), whoever asks and whatever the
 * caller chose: once the rows are locked, one more look at the profile, in a statement of its own,
 * leaves them out. A brand save waiting on one of these rows (it locks the image it names) has
 * committed by then, so that look sees it; one coming after waits for this move and then finds the
 * file in the Trash, and refuses it.
 *
 * The same holds for the file of a published library document (PublishedFiles), with a second such look:
 * the publish holds the file's row FOR KEY SHARE until it commits, so of the two steps the later one sees
 * the earlier. Neither look locks a row, so a publish (the post first, then its file) never waits for one
 * this move holds while the move waits for the post.
 *
 * The rows that go are marked as looked at, so MediaObserver's last check asks nothing more for them.
 */
final readonly class TrashMedia
{
    public function __construct(private MediaStorage $storage, private PublishedFiles $published) {}

    /**
     * @param  Collection<int, Media>  $rows
     * @return Collection<int, Media> the files that went to the Trash
     */
    public function trash(Collection $rows): Collection
    {
        [$go, $bytes] = $this->still($rows, trashed: false);
        $go->each(fn (Media $media) => $media->delete());
        $this->storage->trashed($bytes);

        return $go;
    }

    /**
     * @param  Collection<int, Media>  $rows
     * @return Collection<int, Media> the files that came back out of the Trash
     */
    public function restore(Collection $rows): Collection
    {
        [$back, $bytes] = $this->still($rows, trashed: true);
        $back->each(fn (Media $media) => $media->restore());
        $this->storage->restored($bytes);

        return $back;
    }

    /**
     * The rows still (not) in the Trash, under a row lock, and their sizes added up.
     *
     * @param  Collection<int, Media>  $rows
     * @return array{0: Collection<int, Media>, 1: int}
     */
    private function still(Collection $rows, bool $trashed): array
    {
        if ($rows->isEmpty()) {
            return [$rows, 0];
        }

        $state = Media::withTrashed()->whereKey($rows->modelKeys())->orderBy('id')->lockForUpdate()
            ->toBase()->get(['id', 'size', 'deleted_at'])->keyBy('id');
        // to the Trash: never a brand image nor a published document's file (one look each for the whole batch, after the locks)
        $ids = $trashed ? [] : array_values(array_map(Cast::int(...), $state->keys()->all()));
        $stays = array_flip([...BrandMediaIds::among($ids), ...$this->published->among($ids)]);
        $bytes = 0;
        $kept = $rows->filter(function (Media $media) use ($state, $trashed, $stays, &$bytes): bool {
            $row = $state->get($media->id);
            if ($row === null || ($row->deleted_at !== null) !== $trashed || isset($stays[$media->id])) {
                return false;
            }
            if (! $trashed) {
                $media->clearAsNotBrandImage();
            }
            $bytes += max(0, Cast::int($row->size));

            return true;
        })->values();

        return [$kept, $bytes];
    }
}
