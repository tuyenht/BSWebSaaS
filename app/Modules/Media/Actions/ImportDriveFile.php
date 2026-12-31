<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Media\Exceptions\DriveFileRefusedException;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Jobs\DeleteLargeMediaFolder;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Media\Services\GoogleDriveFiles;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * Brings one file chosen in Google Drive into the library of the current website. Its bytes, checked by
 * GoogleDriveFiles, go to the `_incoming/` staging with the same ownership record as a presigned upload, and
 * RegisterMediaUpload does the rest: size, type, duplicates, the Trash and the storage limit are those of any
 * upload. A file it refuses leaves nothing in the staging.
 */
final readonly class ImportDriveFile
{
    public function __construct(
        private GoogleDriveFiles $drive,
        private RegisterMediaUpload $register,
        private MediaStorage $storage,
        private CurrentSite $current,
        private SiteDirectory $sites,
    ) {}

    /**
     * @param  string  $name  the file's name as GoogleDriveFiles::describe() gave it
     * @param  int|null  $size  its size as Google gave it, when known: a file with no room left for it is not fetched
     * @param  float  $seconds  the longest the download may take
     * @param  bool  $mayRestore  as in RegisterMediaUpload
     * @param  int|null  $folderId  the folder the file is for; one deleted, or being deleted, meanwhile leaves the
     *                              file in no folder, as an upload from the computer does
     * @param  bool  $picturesOnly  refuse a file whose bytes are no picture, whatever type Google names
     *
     * @throws DriveFileRefusedException|MediaRejectedException
     */
    public function handle(#[SensitiveParameter] string $accessToken, string $id, string $name, ?int $size, float $seconds, ?int $createdBy, bool $mayRestore, ?int $folderId, bool $picturesOnly = false): Media
    {
        MediaKey::assertConfigured();
        if ($size !== null && ! $this->storage->fits($size)) {
            throw $this->storage->refusal($size);
        }

        ['bytes' => $bytes, 'ext' => $ext] = $this->drive->fetch($accessToken, $id, $seconds);
        if ($picturesOnly && $ext === 'pdf') {
            throw new MediaRejectedException('unsupported_type');
        }

        $tempKey = MediaKey::STAGING_SEGMENT.'/'.(Str::slug($this->sites->nameOfCurrent($this->current)) ?: 'site').'/drive-'.Str::ulid().'.'.$ext;
        $disk = Storage::disk(MediaKey::disk());
        $claim = PresignMediaUpload::ownershipKey($tempKey);

        try {
            // inside: storage may have taken a file whose answer was lost
            if (! $disk->put($tempKey, $bytes)) {
                throw MediaRejectedException::storageFailed('drive');
            }
            unset($bytes); // registering reads the file back: one copy in memory at a time
            Cache::put($claim, $this->current->id(), now()->addMinutes(5));

            return $this->register->handle($tempKey, $name, $createdBy, mayRestore: $mayRestore, folderId: $this->folder($folderId));
        } catch (Throwable $fault) {
            $disk->delete($tempKey);
            Cache::forget($claim);

            throw $fault;
        }
    }

    /** The folder while this website still has it and it is not being deleted; asked after the download. */
    private function folder(?int $id): ?int
    {
        return $id !== null && MediaFolder::query()->whereKey($id)->exists() && ! DeleteLargeMediaFolder::pending($this->current->id(), $id) ? $id : null;
    }
}
