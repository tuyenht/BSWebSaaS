<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Jobs\CountPdfPages;
use App\Modules\Media\Jobs\DropFreedObjects;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\PdfPages;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\MediaKeyPrefix;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Media\Support\ObjectClaims;
use App\Modules\Media\Support\PurgedObjects;
use App\Modules\Media\Support\RawAddresses;
use App\Modules\Media\Support\StagedUpload;
use App\Modules\Media\Support\SvgIconCheck;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Puts a new file in the place of one the library holds (design board 12 «Thay tệp»). The row stays
 * (id, ulid, words, folder, uploader), so every place that names it shows the new file; the file gets
 * a new address (ADR-17: other bytes, another key). Nothing is deleted here. Pages kept at the edge and
 * forms left open go on showing the old address, and a text that holds it (a product's description, a
 * pasted link) does not follow the row: the old object goes later, and only when neither a row nor a
 * text of the website names it (DropFreedObjects; a shared seed file stays). Nothing redirects the old
 * address, and copies a browser or the CDN holds live on until they expire: this is not a way to take
 * back a file posted by mistake.
 *
 * The new file comes through the presigned upload and its one gate (StagedUpload). It must be of the
 * old file's group (a picture for a picture, a file of the same type otherwise: covers and picture
 * blocks need pictures, download buttons need documents), and not a file the library already holds
 * (unique per site and collection, the Trash included). An SVG icon is never replaced: the presigned
 * upload takes no SVG, and another picture is chosen on the screen that uses the icon.
 *
 * The caller decides who may: it passes the query of the live row that person may replace (the
 * upload right and the right to delete that file), and the row is read again under its lock through
 * that same query. Someone who may replace only files nobody uses ($onlyUnheld) is refused when a text
 * of the website holds the file's address, which no list of uses knows about. As the old file goes for
 * good, the caller also refuses support staff signed in for a member. The copy to the new address is
 * made first, its key claimed (ObjectClaims), so the row's lock is never held across a call to storage;
 * the copy of a change that fails or rolls back is handed to the same later look, never deleted here:
 * another upload of the same bytes may have the same address. The storage total moves by the
 * difference, as the last write (MediaStorage).
 */
final readonly class ReplaceMedia
{
    /** `meta` keys that say where a picture is cropped around: meaningless on one of another size. */
    private const array FOCAL_KEYS = ['focal', 'focal_point'];

    /** The keys a row remembers having given up. */
    private const int KEPT_KEYS = 10;

    /** A person waits for the search of the website's texts: past this, the file counts as used. */
    public const int SEARCH_MS = 2_000;

    public function __construct(
        private CurrentSite $current,
        private MediaKeyPrefix $prefix,
        private MediaStorage $storage,
    ) {}

    /**
     * @param  Builder<Media>  $allowed  the live file to replace, narrowed to what this person may replace
     * @param  bool  $onlyUnheld  refuse a file whose address a text of the website holds
     */
    public function handle(Builder $allowed, string $tempKey, bool $onlyUnheld = false): Media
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
            ObjectClaims::claim($key); // until the row is committed, nobody deletes what is stored there
            if (! $upload->storeAt($key)) {
                DropFreedObjects::later($this->current->id(), MediaKey::disk(), [$key]); // storage may have stored it all the same
                throw MediaRejectedException::storageFailed('replace');
            }
        } finally {
            $upload->drop();
        }

        try {
            // in a savepoint of its own: a refusal, or any failed statement, really rolls back, which
            // hands the new copy over and forgets the old file
            $media = DB::transaction(function () use ($allowed, $upload, $key, $onlyUnheld): Media {
                MediaKey::dropOnRollBack($key);

                return $this->swap($allowed, $upload, $key, $onlyUnheld);
            });
        } catch (UniqueConstraintViolationException $e) {
            // the same bytes were added between the check and the write
            throw $this->copyOf($before, $upload->hash) ?? $e;
        }

        if ($media->mime === PdfPages::MIME) {
            CountPdfPages::dispatch($media->site_id, Cast::int($media->getKey()));
        }

        return $media;
    }

    /** @param  Builder<Media>  $allowed */
    private function swap(Builder $allowed, StagedUpload $upload, string $key, bool $onlyUnheld): Media
    {
        $media = (clone $allowed)->whereNull('deleted_at')->lockForUpdate()->first();
        if (! $media instanceof Media) {
            throw new MediaRejectedException('replace_gone');
        }
        // someone else may have replaced it meanwhile: the file that goes is the one it holds now
        $this->assertSameGroup($media, $upload);
        $this->assertOther($media, $upload);

        $oldKey = $media->storage_key;
        if ($onlyUnheld && RawAddresses::held(RawAddresses::addressesOf($oldKey, $media->meta), self::SEARCH_MS) !== false) {
            throw new MediaRejectedException('replace_held');
        }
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
        $meta[MediaKey::PREVIOUS_KEYS] = self::withKey($meta[MediaKey::PREVIOUS_KEYS] ?? null, $oldKey);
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
        // The row keeps `meta.moved_from`, by which older content still finds it: the later look does
        // not count this row itself as naming its old address.
        $siteId = $media->site_id;
        $rowId = Cast::int($media->getKey());
        $media->getConnection()->afterCommit(static fn () => DropFreedObjects::later($siteId, $oldDisk, $freed, $rowId));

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
        if ($media->mime === SvgIconCheck::MIME || $image !== $upload->isImage() || (! $image && $media->mime !== $upload->mime)) {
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
     * The keys the row gave up, $key last with the time of now; each once, only the latest ones.
     *
     * @return list<array{key: string, at: int}>
     */
    private static function withKey(mixed $kept, string $key): array
    {
        $keys = [];
        foreach (Cast::arr($kept) as $previous) {
            $previous = Cast::arr($previous);
            $old = Cast::string($previous['key'] ?? null);
            if ($old !== '' && $old !== $key) {
                $keys[] = ['key' => $old, 'at' => Cast::int($previous['at'] ?? null)];
            }
        }

        return [...array_slice($keys, 1 - self::KEPT_KEYS), ['key' => $key, 'at' => (int) now()->getTimestamp()]];
    }
}
