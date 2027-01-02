<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\SiteExport;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Fills one file of an export that takes the website's library out: every file of it that is not in the
 * Trash, pictures, documents and videos alike, each with one line in the file's own table.
 *
 *  - In id order, from the picture after the last one packed until the file is full of pictures
 *    (SiteExportFile) or none is left. Batches of BATCH, each read in one short transaction of the website's
 *    context; none is open while the store is read.
 *  - A picture is named as its address ends, in the folder it has in the library. That name is unique over all
 *    files of the export, whatever the folder: a name another picture had first (keys of the older layout,
 *    the same file in two collections), or one a computer cannot unpack, gets the picture's ulid behind it.
 *    The tables and the read-mes carry the file's number, so all files unpack into one folder.
 *  - A picture the store does not have, does not give whole, or that no file can hold is named in the
 *    table with that state and counted, and the export goes on. A store that answers nothing is another
 *    matter: after SILENT pictures in a row, or when a run got none from it and others are still to come,
 *    the export stops. So at most SILENT - 1 pictures, named and counted, can be missing at the end of an
 *    export that is offered because the store went down.
 */
final readonly class SiteExportLibrary
{
    private const int BATCH = 100;

    /** Pictures in a row the store may leave unanswered. */
    private const int SILENT = 20;

    private const string PACKED = 'packed';

    private const string MISSING = 'missing';

    private const string UNREAD = 'unread';

    private const string TOO_BIG = 'too_big';

    public function __construct(
        private Tenancy $tenancy,
        private SiteExportContent $content,
        private MediaUrlResolver $urls,
        private SiteLocale $locales,
    ) {}

    /**
     * Write file $number of $export into $file, its read-me included.
     *
     * @return array{counts: array<string, int>, pictures: int, next: int|null, last: bool} the counts of the
     *                                                                                      export so far; the pictures in this file; the last one handled; whether none is left
     */
    public function fill(SiteExport $export, int $number, SiteExportFile $file): array
    {
        $siteId = $export->site_id;
        $locale = $export->locale;
        $counts = $export->counts ?? [];
        $gathered = null;
        if ($number === 1) {
            $counts = ['pictures' => 0, 'pictures_total' => $this->total($siteId), 'pictures_unread' => 0];
            if ($export->scope === SiteExport::SITE) {
                $gathered = $this->content->gather($siteId, $export->format, $locale, $file);
                $counts = [...$gathered['counts'], ...$counts];
            }
        }

        $part = $this->pictures($siteId, $locale, $number, $export->next_media_id, $counts['pictures'], $gathered !== null, $file);
        $counts['pictures'] += $part['pictures'];
        $counts['pictures_unread'] += $part['unread'];

        $says = self::about($locale, $number, $part);
        $file->text(
            self::word('readme_name', $locale).($number === 1 ? '' : '-'.$number).'.txt',
            SiteExportContent::readme($gathered === null
                ? [self::word('readme_library_title', $locale, ['time' => $this->content->madeAt($siteId)]), '', ...$says, self::word('readme_library_left_out', $locale)]
                : $this->content->about($siteId, $locale, $export->format === SiteExport::ARCHIVE, $counts, $gathered['unread'], $says)),
        );

        return ['counts' => $counts, 'pictures' => $part['pictures'], 'next' => $part['next'], 'last' => $part['last']];
    }

    private function total(int $siteId): int
    {
        return $this->tenancy->enter($siteId, fn (): int => Media::query()->where('site_id', $siteId)->count());
    }

    /**
     * @param  int|null  $after  the last picture of the files before this one
     * @param  int  $before  how many pictures those hold
     * @param  bool  $beside  whether this file holds the content already, and so may end without a picture
     * @return array{pictures: int, unread: int, next: int|null, last: bool}
     */
    private function pictures(int $siteId, string $locale, int $number, ?int $after, int $before, bool $beside, SiteExportFile $file): array
    {
        $disk = Storage::disk(MediaKey::disk());
        $table = self::word('file_library', $locale).'-'.$number.'.csv';
        [$languages, $twins] = $this->tenancy->enter($siteId, fn (): array => [$this->locales->enabled(), $this->twins($siteId)]);
        $file->row($table, self::head($locale, $languages));

        $packed = $unread = $silent = 0;
        $last = true;
        do {
            $file->check();
            $batch = $this->tenancy->enter($siteId, fn (): array => $this->batch($siteId, $after ?? 0));
            foreach ($batch as $media) {
                $more = $beside || $packed + $unread > 0;
                if ($more && $file->isFullOfPictures()) {
                    $last = false;
                    break 2;
                }
                [$state, $bytes] = $this->take($disk, $media, $file);
                if ($state === self::TOO_BIG && $more) {
                    // it may still fit a file of its own, which the next one begins as
                    $last = false;
                    break 2;
                }
                $name = '';
                if ($state === self::PACKED) {
                    $name = self::path($media, $locale, isset($twins[Cast::int($media->id)]));
                    $file->keep($name, $bytes);
                    $packed++;
                } else {
                    $unread++;
                }
                $silent = $state === self::UNREAD ? $silent + 1 : 0;
                $file->row($table, $this->line($media, $name, $bytes, $state, $locale, $languages));
                $after = Cast::int($media->id);
                if ($silent >= self::SILENT) {
                    throw new SiteExportStopped(SiteExportStopped::STORAGE, 'The store of the pictures does not answer.');
                }
            }
        } while (count($batch) === self::BATCH);

        // a run that got nothing from a silent store is no step forward; and a store without one of many pictures is the wrong one
        if ($packed === 0 && (($silent > 0 && (! $last || $before === 0)) || ($before === 0 && $unread >= self::SILENT))) {
            throw new SiteExportStopped(SiteExportStopped::STORAGE, 'The store gave none of the pictures.');
        }

        return ['pictures' => $packed, 'unread' => $unread, 'next' => $after, 'last' => $last];
    }

    /** @return list<stdClass> */
    private function batch(int $siteId, int $after): array
    {
        $folder = static fn (string $name, string $key) => static fn (JoinClause $join) => $join->on($name.'.id', '=', $key)->where($name.'.site_id', $siteId);

        return array_values(Media::query()->where('media.site_id', $siteId)->where('media.id', '>', $after)
            ->leftJoin('media_folders as folder', $folder('folder', 'media.folder_id'))
            ->leftJoin('media_folders as parent', $folder('parent', 'folder.parent_id'))
            ->orderBy('media.id')->limit(self::BATCH)->toBase()
            ->get(['media.id', 'media.ulid', 'media.storage_key', 'media.original_filename', 'media.mime', 'media.size', 'media.width', 'media.height', 'media.alt', 'media.title', 'folder.name as folder', 'parent.name as parent'])
            ->all());
    }

    /**
     * The pictures whose address ends as that of an earlier one does, capitals aside. Those in the Trash count, so
     * that one sent there between two files changes no name.
     *
     * @return array<int, int> keyed by media id
     */
    private function twins(int $siteId): array
    {
        $named = Media::withTrashed()->where('site_id', $siteId)
            ->selectRaw("id, row_number() over (partition by lower(substring(storage_key from '[^/]+$')) order by id) as place");

        return DB::query()->fromSub($named->toBase(), 'named')->where('place', '>', 1)->pluck('id')
            ->mapWithKeys(static fn (mixed $id): array => [Cast::int($id) => 1])->all();
    }

    /**
     * Bring one picture to the disk.
     *
     * @return array{string, int} its state, and its bytes (as the library has them when it was not read)
     */
    private function take(Filesystem $disk, stdClass $media, SiteExportFile $file): array
    {
        $key = Cast::string($media->storage_key);
        $known = Cast::int($media->size);
        if (! $file->hasRoomFor($known)) {
            return [self::TOO_BIG, $known];
        }
        $stream = null;
        try {
            $stream = $disk->readStream($key);
            if (! is_resource($stream)) {
                return [$disk->exists($key) ? self::UNREAD : self::MISSING, $known];
            }
            $bytes = $file->receive($stream);
            if ($bytes === null) {
                return [self::TOO_BIG, $known];
            }

            // the library may remember an older size; only the store knows whether this is the whole of it
            return $bytes === $known || $bytes === $disk->size($key) ? [self::PACKED, $bytes] : [self::UNREAD, $known];
        } catch (SiteExportStopped $e) {
            throw $e;
        } catch (Throwable) {
            return [self::UNREAD, $known];
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** Where a picture lies in the archive: its folders of the library, then the name its address ends with. */
    private static function path(stdClass $media, string $locale, bool $twin): string
    {
        $base = Str::afterLast(Cast::string($media->storage_key), '/');
        $extension = pathinfo($base, PATHINFO_EXTENSION);
        $end = $extension === '' ? '' : '.'.SiteExportFile::segment($extension);
        $name = SiteExportFile::segment(pathinfo($base, PATHINFO_FILENAME));
        if ($twin || $name.$end !== $base) {
            $name .= '-'.strtolower(Cast::string($media->ulid));
        }
        $folders = array_filter([Cast::string($media->parent), Cast::string($media->folder)], static fn (string $folder): bool => $folder !== '');

        return implode('/', [
            self::word('file_library', $locale),
            // no dot, so a folder never has the name of a picture beside it
            ...array_map(static fn (string $folder): string => str_replace('.', '-', SiteExportFile::segment($folder)), $folders),
            $name.$end,
        ]);
    }

    /**
     * @param  list<string>  $languages
     * @return list<string>
     */
    private function line(stdClass $media, string $name, int $bytes, string $state, string $locale, array $languages): array
    {
        $mime = Cast::string($media->mime);
        $kind = match (Str::before($mime, '/')) {
            'image', 'video', 'audio' => Str::before($mime, '/'),
            default => 'document',
        };
        $said = static function (mixed $json) use ($languages): array {
            $texts = json_decode(Cast::string($json), true);

            return array_map(static fn (string $language): string => is_array($texts) ? Cast::string($texts[$language] ?? '') : '', $languages);
        };

        return [
            $name, $this->urls->fileUrl(Cast::string($media->storage_key)), Cast::string($media->original_filename), self::word('kind_'.$kind, $locale),
            (string) $bytes, self::number($media->width), self::number($media->height),
            ...$said($media->alt), ...$said($media->title), self::word('picture_'.$state, $locale),
        ];
    }

    private static function number(mixed $value): string
    {
        return $value === null ? '' : (string) Cast::int($value);
    }

    /**
     * @param  list<string>  $languages
     * @return list<string>
     */
    private static function head(string $locale, array $languages): array
    {
        $each = static fn (string $column): array => array_map(static fn (string $language): string => self::word($column, $locale, ['language' => $language]), $languages);

        return [
            ...array_map(static fn (string $column): string => self::word('col_'.$column, $locale), ['path', 'address', 'original', 'kind', 'bytes', 'width', 'height']),
            ...$each('col_alt'), ...$each('col_picture_title'), self::word('col_state', $locale),
        ];
    }

    /**
     * What the read-me says of the pictures: which file of the export this is, what it holds of the library,
     * and how the picture of a text is found in it.
     *
     * @param  array{pictures: int, unread: int, last: bool, ...}  $part
     * @return list<string>
     */
    private static function about(string $locale, int $number, array $part): array
    {
        return [
            self::word(match (true) {
                ! $part['last'] => 'readme_part',
                $number === 1 => 'readme_only_part',
                default => 'readme_last_part',
            }, $locale, ['n' => $number]),
            self::word('readme_library', $locale, ['pictures' => $part['pictures'], 'n' => $number]),
            self::word('readme_same_name', $locale),
            ...$part['unread'] > 0 ? [self::word('readme_library_unread', $locale, ['unread' => $part['unread'], 'n' => $number])] : [],
        ];
    }

    /** @param  array<string, int|string>  $replace */
    private static function word(string $key, string $locale, array $replace = []): string
    {
        return SiteExportContent::word($key, $locale, $replace);
    }
}
