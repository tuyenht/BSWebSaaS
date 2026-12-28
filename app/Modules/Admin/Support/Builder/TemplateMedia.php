<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Cast;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The pictures of a page template (PageTemplateLibrary) in this website's media library. Each picture
 * a template names as `{"media": "<slot>"}` is the slot's file; it is copied into the library once,
 * through the library's own upload path (UploadMedia: magic-byte type sniffing, the upload whitelist,
 * the content-hash key, one row per collection and file), the same path the content packs' image step
 * takes, and a file the library already holds (same bytes) is used again, never copied twice. Then each
 * `{"media": slot}` becomes the row's id, as an image prop stores it (ValidPageJson). One query reads
 * the rows the files already have.
 *
 * Refused, with nothing changed: a picture whose row is in the Trash (restoring it is the member's
 * choice, in the library), and a picture to copy for a member who may not add pictures (media.upload).
 * A copy is counted in the library's storage like any upload, and a website that is full gets nothing:
 * the copies run in one transaction, so a refusal part way (the third picture does not fit) takes back
 * the ones copied before it, their stored files and their count included.
 */
final readonly class TemplateMedia
{
    public const string COLLECTION = 'library';

    public function __construct(private UploadMedia $upload, private PageTemplateLibrary $library) {}

    /**
     * Every slot a value names, once each, in order.
     *
     * @return list<string>
     */
    public static function slotsIn(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        if (self::isRef($value)) {
            return [Cast::string($value['media'])];
        }
        $slots = [];
        foreach ($value as $child) {
            foreach (self::slotsIn($child) as $slot) {
                $slots[$slot] = true;
            }
        }

        return array_keys($slots);
    }

    /**
     * The library row id of each slot, copying the files the library does not have yet.
     *
     * @param  list<string>  $slots
     * @return array<string, int> slot → media id
     *
     * @throws TemplateRefused
     */
    public function place(array $slots, ?int $createdBy, bool $mayUpload): array
    {
        if ($slots === []) {
            return [];
        }
        $files = $this->library->slots();
        $hashes = [];
        foreach ($slots as $slot) {
            $file = $files[$slot] ?? null;
            if ($file === null || ! is_file($file['path'])) {
                throw new TemplateRefused(Cast::string(__('entries.tpl.err_file')));
            }
            $hashes[$slot] = (string) hash_file('sha256', $file['path']);
        }

        $rows = [];
        foreach (Media::query()->withTrashed()->where('collection', self::COLLECTION)->whereIn('hash', array_values(array_unique($hashes)))->get(['id', 'hash', 'deleted_at']) as $row) {
            $rows[$row->hash] = $row;
        }

        $missing = [];
        foreach ($hashes as $slot => $hash) {
            $row = $rows[$hash] ?? null;
            if ($row instanceof Media && $row->trashed()) {
                throw new TemplateRefused(Cast::string(__('entries.tpl.err_trash', ['name' => $files[$slot]['name']])));
            }
            if (! $row instanceof Media) {
                $missing[$slot] = $hash;
            }
        }
        if ($missing !== [] && ! $mayUpload) {
            throw new TemplateRefused(Cast::string(__('entries.tpl.err_upload', ['n' => count(array_unique($missing))])));
        }

        // all or nothing: a refusal rolls back the copies before it (UploadMedia drops their stored
        // files on that rollback)
        return DB::transaction(function () use ($hashes, $rows, $files, $createdBy): array {
            $ids = [];
            foreach ($hashes as $slot => $hash) {
                $row = $rows[$hash] ?? null;
                if (! $row instanceof Media) {
                    $row = $rows[$hash] = $this->copy($files[$slot], $createdBy);
                }
                $ids[$slot] = $row->id;
            }

            return $ids;
        });
    }

    /**
     * $value with every `{"media": slot}` replaced by the slot's id in $ids (null when it has none).
     *
     * @param  array<string, int>  $ids
     */
    public static function resolve(mixed $value, array $ids): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (self::isRef($value)) {
            return $ids[Cast::string($value['media'])] ?? null;
        }
        foreach ($value as $key => $child) {
            $value[$key] = self::resolve($child, $ids);
        }

        return $value;
    }

    /** @param array<array-key, mixed> $value */
    private static function isRef(array $value): bool
    {
        return count($value) === 1 && is_string($value['media'] ?? null);
    }

    /**
     * @param  array{path: string, name: string, alt: string}  $file
     *
     * @throws TemplateRefused
     */
    private function copy(array $file, ?int $createdBy): Media
    {
        try {
            $media = $this->upload->handle(
                file: new UploadedFile($file['path'], $file['name'], null, null, true),
                collection: self::COLLECTION,
                createdBy: $createdBy,
                mayRestore: false,
                // counted against the website's storage like any upload: one that is full gets nothing
                // copied (owner's delegation 02/12 00:13, row 97: «tính như ảnh tải lên»)
                mayRefuse: true,
            );
        } catch (MediaRejectedException $rejected) {
            // no size and room here: the pictures copied before this one are taken back with it, so the
            // room left at this moment is not the room the website has
            throw new TemplateRefused(Cast::string($rejected->reason === 'storage_full' ? __('media.err_storage_full') : __('entries.tpl.err_copy')));
        }
        if ($media->wasRecentlyCreated && $file['alt'] !== '') {
            $media->alt = [PageTemplateLibrary::LOCALE => $file['alt']];
            $media->save();
        }

        return $media;
    }
}
