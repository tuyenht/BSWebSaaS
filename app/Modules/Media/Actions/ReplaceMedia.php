<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Jobs\CountPdfPages;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\PdfPages;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\MediaKeyPrefix;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Media\Support\PurgedObjects;
use App\Modules\Media\Support\StagedUpload;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Puts a new file in the place of one the library holds (design board 12 «Thay tệp»). The row stays
 * (id, ulid, words, folder, uploader), so every place that names it shows the new file; the file gets
 * a new address (ADR-17: other bytes, another key) and the old object is deleted once the change has
 * committed, under the same rule and last look as a file deleted for good (PurgedObjects; a shared
 * seed file stays). Nothing redirects the old address, and copies a browser or the CDN holds live on
 * until they expire: this is not a way to take back a file posted by mistake.
 *
 * The new file comes through the presigned upload and its one gate (StagedUpload). It must be of the
 * old file's group (a picture for a picture, a file of the same type otherwise: covers and picture
 * blocks need pictures, download buttons need documents), and not a file the library already holds
 * (unique per site and collection, the Trash included).
 *
 * The caller decides who may: it passes the query of the live row that person may replace (the
 * upload right and the right to delete that file), and the row is read again under its lock through
 * that same query. As the old file goes for good, the caller also refuses support staff signed in
 * for a member. The copy to the new address is made first, so the row's lock is never held across a
 * call to storage; a change that fails or rolls back deletes that copy and keeps the old file. The
 * storage total moves by the difference, as the last write (MediaStorage).
 */
final readonly class ReplaceMedia
{
    /** `meta` keys that say where a picture is cropped around: meaningless on one of another size. */
    private const array FOCAL_KEYS = ['focal', 'focal_point'];

    public function __construct(
        private CurrentSite $current,
        private MediaKeyPrefix $prefix,
        private MediaStorage $storage,
    ) {}

    /** @param  Builder<Media>  $allowed  the live file to replace, narrowed to what this person may replace */
    public function handle(Builder $allowed, string $tempKey): Media
    {
        MediaKey::assertConfigured();

        $before = (clone $allowed)->whereNull('deleted_at')->first();
        if (! $before instanceof Media) {
            throw new MediaRejectedException('replace_gone');
        }

        $upload = StagedUpload::take($tempKey, $this->current);
        try {
            $this->assertFits($before, $upload);
            $key = MediaKey::unique($this->prefix->forNewObject($before->collection), $this->slug($before), $upload->hash, $upload->ext);
            if (! $upload->copyTo($key)) {
                throw new MediaRejectedException('storage_failed');
            }
        } finally {
            $upload->drop();
        }

        try {
            // in a savepoint of its own: a refusal, or any failed statement, really rolls back, which
            // drops the new copy and the queued delete of the old file
            $media = DB::transaction(fn (): Media => $this->swap($allowed, $upload, $key));
        } catch (UniqueConstraintViolationException $e) {
            // the same bytes were added between the check and the write
            $this->discard($key);
            throw $this->copyOf($before, $upload->hash) ?? $e;
        } catch (Throwable $e) {
            $this->discard($key);
            throw $e;
        }

        if ($media->mime === PdfPages::MIME) {
            CountPdfPages::dispatch($media->site_id, Cast::int($media->getKey()));
        }

        return $media;
    }

    /** @param  Builder<Media>  $allowed */
    private function swap(Builder $allowed, StagedUpload $upload, string $key): Media
    {
        $media = (clone $allowed)->whereNull('deleted_at')->lockForUpdate()->first();
        if (! $media instanceof Media) {
            throw new MediaRejectedException('replace_gone');
        }
        // someone else may have replaced it meanwhile: the file that goes is the one it holds now
        $this->assertSameGroup($media, $upload);
        $this->assertOther($media, $upload);

        $oldKey = $media->storage_key;
        $oldSize = $media->size;
        $oldDisk = $media->disk;
        [$freed] = PurgedObjects::freedBy($media);
        [$width, $height] = $upload->dimensions();

        $meta = $media->meta;
        unset($meta['pages'], $meta['pages_unreadable']); // counted again for the new file
        if ($width !== $media->width || $height !== $media->height) {
            foreach (self::FOCAL_KEYS as $focal) {
                unset($meta[$focal]);
            }
        }
        $media->update([
            'storage_key' => $key,
            'disk' => MediaKey::disk(),
            'hash' => $upload->hash,
            'original_filename' => self::renamed($media->original_filename, $media->mime, $upload),
            'mime' => $upload->mime,
            'size' => $upload->size(),
            'width' => $width,
            'height' => $height,
            'meta' => $meta,
        ]);
        // from here on the row holds the copy: a rollback, of this savepoint or of the request, drops it
        MediaKey::dropOnRollBack($key);

        // The row keeps `meta.moved_from`, by which older content still finds it, so the old address is
        // passed as a plain key: the last look must not keep the object because of this row itself.
        app(PurgedObjects::class)->add($media->getConnection(), $media->site_id, $oldDisk, $freed, null);

        Audit::recordOrFail('media.file.replaced', [
            'auditable_type' => Media::class,
            'auditable_id' => $media->id,
            'meta' => ['name' => $media->downloadName(), 'from' => $oldKey, 'to' => $key, 'old_size' => $oldSize, 'new_size' => $media->size],
        ]);

        $this->storage->replaced($oldSize, $media->size);

        return $media;
    }

    private function assertFits(Media $media, StagedUpload $upload): void
    {
        $this->assertSameGroup($media, $upload);
        $this->assertOther($media, $upload);
        $copy = $this->copyOf($media, $upload->hash);
        if ($copy !== null) {
            throw $copy;
        }
    }

    private function assertSameGroup(Media $media, StagedUpload $upload): void
    {
        $image = str_starts_with($media->mime, 'image/');
        if ($image !== $upload->isImage() || (! $image && $media->mime !== $upload->mime)) {
            throw new MediaRejectedException('replace_group');
        }
    }

    private function assertOther(Media $media, StagedUpload $upload): void
    {
        if ($media->hash === $upload->hash) {
            throw new MediaRejectedException('replace_same');
        }
    }

    /** The refusal when another file of the library holds these bytes; one in the Trash is not named. */
    private function copyOf(Media $media, string $hash): ?MediaRejectedException
    {
        $other = Media::query()->withTrashed()->where('collection', $media->collection)->where('hash', $hash)->whereKeyNot($media->id)->first();
        if ($other === null) {
            return null;
        }

        return $other->trashed()
            ? new MediaRejectedException('replace_in_trash')
            : new MediaRejectedException('replace_duplicate', ['name' => $other->downloadName()]);
    }

    /** The key's slug stays the row's; a row from before slugs, or with one no key accepts, gets it from its name. */
    private function slug(Media $media): string
    {
        $slug = $media->slug ?? '';

        return preg_match(MediaKey::SLUG_PATTERN, $slug) === 1 ? $slug : MediaKey::slugFromFilename($media->downloadName());
    }

    /** The stored name, with the new file's extension when the format changed. */
    private static function renamed(?string $name, string $oldMime, StagedUpload $upload): ?string
    {
        if ($name === null || $name === '' || $oldMime === $upload->mime) {
            return $name;
        }

        return pathinfo($name, PATHINFO_FILENAME).'.'.$upload->ext;
    }

    /**
     * Deletes the copy of a replace that did not happen, unless a row names its key by now: an upload
     * of the same bytes under the same slug gets the same key, and its object is not ours to delete.
     */
    private function discard(string $key): void
    {
        try {
            if (! Media::query()->withTrashed()->where('storage_key', $key)->exists()) {
                Storage::disk(MediaKey::disk())->delete($key);
            }
        } catch (Throwable $e) {
            report($e); // a leaked object, never a row without its file
        }
    }
}
