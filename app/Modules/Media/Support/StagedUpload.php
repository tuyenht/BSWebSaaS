<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Tenancy\Context\CurrentSite;
use finfo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * A file the browser PUT straight to storage under the temp key presign gave it, taken once and
 * checked: the one gate of the presigned path, for a new file (RegisterMediaUpload) and for a file
 * that takes another's place (ReplaceMedia). The client's declared type and size are never trusted.
 */
final readonly class StagedUpload
{
    private function __construct(
        private Filesystem $disk,
        private string $tempKey,
        public string $contents,
        public string $mime,
        public string $ext,
        /** The full SHA-256 of the bytes: the dedup column, separate from the short suffix in a key. */
        public string $hash,
    ) {}

    /**
     * Takes the upload for the current website, or refuses it. A spoofed or oversize file's temp
     * object is deleted: its bytes never become a usable media row.
     */
    public static function take(string $tempKey, CurrentSite $current): self
    {
        $disk = Storage::disk(MediaKey::disk());

        // 1) Cross-tenant guard — the temp key MUST have been issued to the current site (presign
        // recorded it). A client replaying another site's temp key cannot use its object.
        $ownershipKey = PresignMediaUpload::ownershipKey($tempKey);
        $owner = Cache::get($ownershipKey);
        // Cache may return the site_id as a string; a missing/forged key normalizes to 0 (never a
        // real site_id) → rejected. site_id is never 0, so this is a safe equality.
        $ownerId = is_numeric($owner) ? (int) $owner : 0;
        if ($ownerId !== $current->id()) {
            // The key came from the client: it may name another site's file, so storage is never
            // touched here (abandoned staging objects expire through the `_incoming/` lifecycle),
            // and the real owner's claim stays in the cache so a replay cannot spoil its upload.
            throw new MediaRejectedException('upload_session_invalid');
        }
        Cache::forget($ownershipKey);
        if (! $disk->exists($tempKey)) {
            throw new MediaRejectedException('upload_missing');
        }

        // 2) Size FIRST via HEAD — the presigned PUT does NOT cap size, so reject a huge object
        // BEFORE loading it into memory (otherwise get() would OOM the worker on a malicious upload).
        if ($disk->size($tempKey) > UploadMedia::MAX_KB * 1024) {
            $disk->delete($tempKey);
            throw new MediaRejectedException('too_large');
        }

        // 3) Now read the object — sniff + hash come from the same bytes. The address is still open, so
        // a second PUT after the HEAD may be larger: read one byte past the cap at most, then measure.
        $stream = $disk->readStream($tempKey);
        if (! is_resource($stream)) {
            throw new MediaRejectedException('upload_missing');
        }
        $contents = (string) stream_get_contents($stream, UploadMedia::MAX_KB * 1024 + 1);
        fclose($stream);
        if (strlen($contents) > UploadMedia::MAX_KB * 1024) {
            $disk->delete($tempKey);
            throw new MediaRejectedException('too_large');
        }

        // 4) Real MIME from magic bytes — NEVER trust the client header/extension.
        $mime = (string) new finfo(FILEINFO_MIME_TYPE)->buffer($contents);
        $ext = UploadMedia::MIME_EXT[$mime] ?? null;
        if ($ext === null) {
            $disk->delete($tempKey);
            throw new MediaRejectedException('unsupported_type');
        }

        return new self($disk, $tempKey, $contents, $mime, $ext, hash('sha256', $contents));
    }

    public function size(): int
    {
        return strlen($this->contents);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    /**
     * The picture's size in pixels, read from the bytes; nulls when it cannot be read (or no picture).
     *
     * @return array{0: int|null, 1: int|null}
     */
    public function dimensions(): array
    {
        $info = $this->isImage() ? @getimagesizefromstring($this->contents) : false;

        return $info === false ? [null, null] : [$info[0], $info[1]];
    }

    /**
     * Writes the checked bytes to $key with the server's own headers (MediaKey::objectOptions), as the
     * direct upload does. Never a copy of the temp object: its presigned address stays open for a
     * while, and a second PUT after the check would put bytes nobody sniffed, sized or hashed under
     * the row. False when the storage refuses, like the disk's own put() on this ('throw' => false) disk.
     */
    public function storeAt(string $key): bool
    {
        return $this->disk->put($key, $this->contents, MediaKey::objectOptions($this->mime));
    }

    /** Deletes the temp object: the file was stored, or is not wanted. */
    public function drop(): void
    {
        $this->disk->delete($this->tempKey);
    }
}
