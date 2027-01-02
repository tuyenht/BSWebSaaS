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
use Aws\Exception\AwsException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\StreamInterface;
use stdClass;
use Throwable;

/**
 * Fills one file of an export that takes the website's library out: every file of it that is not in the
 * Trash, pictures, documents and videos alike, each with one line in the file's own table.
 *
 *  - In id order, from the picture after the last one packed until the file is full of pictures
 *    (SiteExportFile) or none is left of those the library held when the first file was begun. Batches of BATCH, each read in one short transaction of the website's
 *    context; none is open while the store is read.
 *  - A picture is named as its address ends, in the folder it has in the library. That name is unique over all
 *    files of the export, whatever the folder: each of several that end alike (keys of the older layout, the
 *    same file in two collections), and one a computer cannot unpack, gets its ulid behind it. The first of
 *    them too: it may be deleted for good before the next file is made, which then cannot know of it.
 *    The tables and the read-mes carry the file's number, so all files unpack into one folder.
 *  - A picture the store does not have, or that no file can hold, is named in the table with that state and
 *    counted, and the export goes on with the next one.
 *  - One the store gives no answer for, or not whole, is asked for once more at once. A run that is still
 *    without it at its end stops, to be made again (MakeSiteExport); only the last try names and counts it. The
 *    same holds for one that takes too long in a file of its own. So one odd picture never keeps a website from
 *    the others, wherever it lies in the library.
 *  - A store that is down is another matter. Any try stops after SILENT pictures in a row without an answer. The
 *    last one stops too when it ends on SILENT_AT_END of them, those the file before ended on included.
 *  - Each picture packed is described in the machine's part of the same file too (SiteExportData), and the first
 *    file of an export with the content describes there, without one, those its texts name and it does not hold.
 *  - An export of the library alone that holds none of its pictures is not offered, whatever became of them. An
 *    empty library is: its read-me says so. So an export that is offered may lack pictures, each named
 *    and counted, but no file of it ends on SILENT_AT_END in a row the store was silent for.
 */
final readonly class SiteExportLibrary
{
    private const int BATCH = 100;

    /** Pictures in a row the store may leave unanswered. */
    private const int SILENT = 20;

    /** As many when the run ends: the store is down, and not at fault with a picture or two. */
    private const int SILENT_AT_END = 3;

    private const string PACKED = 'packed';

    private const string MISSING = 'missing';

    private const string UNREAD = 'unread';

    private const string TOO_BIG = 'too_big';

    /** Broken off for the time it takes: unread in a file of its own, else left to the next one. */
    private const string LATE = 'late';

    public function __construct(
        private Tenancy $tenancy,
        private SiteExportContent $content,
        private MediaUrlResolver $urls,
        private SiteLocale $locales,
        private SiteExportLimits $limits,
        private SiteExportData $data,
    ) {}

    /**
     * Write file $number of $export into $file, its read-me included. The answer: the counts of the export so far,
     * the pictures in this file, whether none is left, and where the next file goes on (columns of the row).
     *
     * @param  bool  $lastTry  whether this file is not made again when a picture of it gets no answer
     * @return array{counts: array<string, int>, pictures: int, last: bool, place: array{next_media_id: int|null, last_media_id: int|null, unanswered: int}}
     */
    public function fill(SiteExport $export, int $number, SiteExportFile $file, bool $lastTry): array
    {
        $siteId = $export->site_id;
        $locale = $export->locale;
        $counts = $export->counts ?? [];
        $whole = $export->scope === SiteExport::SITE;
        $through = $export->last_media_id;
        $gathered = null;
        $named = new SiteExportNamed;
        if ($number === 1) {
            [$total, $through] = $this->measure($siteId);
            $counts = ['pictures' => 0, 'pictures_total' => $total, 'pictures_unread' => 0];
            if ($whole) {
                $gathered = $this->content->gather($siteId, $export->format, $locale, $file, $named);
                $counts = [...$gathered['counts'], ...$counts];
            }
        }

        if ($gathered === null) {
            $this->data->begin($file, $number, false);
        }
        $file->promise($named->bytes());   // what the texts name is described after the pictures

        $part = $this->pictures($export, $number, $through ?? 0, $counts['pictures'], $gathered !== null, $file, $named, $lastTry);
        $counts['pictures'] += $part['pictures'];
        $counts['pictures_unread'] += $part['unread'];
        // some leave the library meanwhile, and some come back out of the Trash: it never holds fewer than were
        // handled, and at the end just those
        $handled = $counts['pictures'] + $counts['pictures_unread'];
        $counts['pictures_total'] = $part['last'] ? $handled : max($counts['pictures_total'], $handled);
        // not before a tenth of the files is made: the first may all meet a slow store
        if (! $part['last'] && $file->ranOutOfTime() && $number * 10 >= $this->limits->maxFiles) {
            $files = $export->files ?? [];
            $best = [
                // those that could not be taken cost their time too; which file met them is not kept, so all count
                max([$part['pictures'], ...array_column($files, 'pictures')]) + $counts['pictures_unread'],
                max([$file->bytes(), ...array_column($files, 'bytes')]),
            ];
            if (! $this->limits->mayFinish($number, $best, $this->rest($siteId, $part['next'] ?? 0, $through ?? 0))) {
                throw new SiteExportStopped(SiteExportStopped::TOO_MANY);
            }
        }

        $this->data->finish($siteId, $export->scope, $number, $part['last'], $part['unread'], $file, $named);

        $says = self::about($locale, $number, $part);
        $title = $whole ? 'readme_site_title' : 'readme_library_title';
        $file->text(
            self::word('readme_name', $locale).($number === 1 ? '' : '-'.$number).'.txt',
            SiteExportContent::readme($gathered === null
                ? [self::word($title, $locale, ['time' => $this->content->madeAt($siteId)]), '', ...$says, self::word('readme_data', $locale, ['folder' => SiteExportData::folder($number)])]
                : $this->content->about($siteId, $locale, $export->format === SiteExport::ARCHIVE, $counts, $gathered['unread'], $says, $title)),
        );

        return [
            'counts' => $counts, 'pictures' => $part['pictures'], 'last' => $part['last'],
            'place' => ['next_media_id' => $part['next'], 'last_media_id' => $through, 'unanswered' => $part['silent']],
        ];
    }

    /**
     * How many pictures the library holds, and the last of them. A library larger than all the files an export
     * may be stops here, before hours of work; one of too many small ones, a few files later (mayFinish()).
     *
     * @return array{int, int|null}
     */
    private function measure(int $siteId): array
    {
        $room = $this->limits->pictureRoom();
        // one too big for any file is left out of the export, and so of the sum
        $library = $this->tenancy->enter($siteId, fn (): ?stdClass => Media::query()->where('site_id', $siteId)->toBase()
            ->selectRaw('count(*) as pictures, max(id) as last, sum(size) filter (where size <= ?) as bytes, max(size) filter (where size <= ?) as largest', [$room, $room])
            ->first());
        if (! $this->limits->mayHold(Cast::int($library?->bytes), Cast::int($library?->largest))) {
            throw new SiteExportStopped(SiteExportStopped::TOO_MANY);
        }

        return [Cast::int($library?->pictures), $library?->last === null ? null : Cast::int($library->last)];
    }

    /**
     * The pictures after $next an export still takes, and their bytes; without those too big for any file.
     *
     * @return array{int, int}
     */
    private function rest(int $siteId, int $next, int $through): array
    {
        $rest = $this->tenancy->enter($siteId, fn (): ?stdClass => Media::query()->where('site_id', $siteId)
            ->where('id', '>', $next)->where('id', '<=', $through)->where('size', '<=', $this->limits->pictureRoom())->toBase()
            ->selectRaw('count(*) as pictures, sum(size) as bytes')->first());

        return [Cast::int($rest?->pictures), Cast::int($rest?->bytes)];
    }

    /**
     * @param  int  $through  the last picture of the export
     * @param  int  $before  how many pictures the files before this one hold
     * @param  bool  $beside  whether this file holds the content already, and so may end without a picture
     * @return array{pictures: int, unread: int, next: int|null, last: bool, silent: int}
     */
    private function pictures(SiteExport $export, int $number, int $through, int $before, bool $beside, SiteExportFile $file, SiteExportNamed $named, bool $lastTry): array
    {
        $siteId = $export->site_id;
        $locale = $export->locale;
        $after = $export->next_media_id;
        $disk = Storage::disk(MediaKey::disk());
        $table = self::word('file_library', $locale).'-'.$number.'.csv';
        [$languages, $twins] = $this->tenancy->enter($siteId, fn (): array => [$this->locales->enabled(), $this->twins($siteId)]);
        $file->row($table, self::head($locale, $languages));

        $packed = $unread = $mute = 0;
        $silent = $export->unanswered;
        $last = true;
        do {
            $file->check();
            $batch = $this->tenancy->enter($siteId, fn (): array => $this->batch($siteId, $after ?? 0, $through));
            foreach ($batch as $media) {
                $more = $beside || $packed + $unread > 0;
                if ($more && $file->isFullOfPictures()) {
                    $last = false;
                    break 2;
                }
                [$state, $bytes, $sha256] = $this->take($disk, $media, $file);
                if ($state === self::UNREAD && ! $file->isLate()) {
                    [$state, $bytes, $sha256] = $this->take($disk, $media, $file);
                }
                if ($more && in_array($state, [self::TOO_BIG, self::LATE], true)) {
                    // a file of its own may still have the room or the time, and the next one begins as that
                    $last = false;
                    break 2;
                }
                $state = $state === self::LATE ? self::UNREAD : $state;
                $name = '';
                if ($state === self::PACKED) {
                    $name = self::path($media, $locale, isset($twins[Cast::int($media->id)]));
                    $file->keep($name, $bytes);
                    $this->data->packed($media, $name, $bytes, $sha256, $file, $named);
                    $packed++;
                } else {
                    $unread++;
                }
                $mute += $state === self::UNREAD ? 1 : 0;
                $silent = match ($state) {
                    self::UNREAD => $silent + 1,
                    self::TOO_BIG => $silent,   // the store was not asked, or not to the end
                    default => 0,
                };
                $file->row($table, $this->line($media, $name, $bytes, $state, $locale, $languages));
                $after = Cast::int($media->id);
                if ($silent >= self::SILENT) {
                    throw new SiteExportStopped(SiteExportStopped::READING, 'The store of the pictures does not answer.');
                }
            }
        } while (count($batch) === self::BATCH);

        if ($mute > 0 && (! $lastTry || $silent >= self::SILENT_AT_END)) {
            throw new SiteExportStopped(SiteExportStopped::READING, 'The store gave no answer for some of the pictures.');
        }
        // a store without one of many pictures is the wrong one; and nobody is offered a library without a picture, whatever became of those it has
        $alone = $export->scope === SiteExport::MEDIA;
        $lost = $unread + ($export->counts['pictures_unread'] ?? 0);   // with those of the files before
        if ($packed === 0 && $before === 0 && ($unread >= self::SILENT || ($alone && $last && $lost > 0))) {
            throw new SiteExportStopped(SiteExportStopped::READING, 'The store gave none of the pictures.');
        }

        return ['pictures' => $packed, 'unread' => $unread, 'next' => $after, 'last' => $last, 'silent' => $silent];
    }

    /** @return list<stdClass> */
    private function batch(int $siteId, int $after, int $through): array
    {
        $folder = static fn (string $name, string $key) => static fn (JoinClause $join) => $join->on($name.'.id', '=', $key)->where($name.'.site_id', $siteId);

        return array_values(Media::query()->where('media.site_id', $siteId)->where('media.id', '>', $after)->where('media.id', '<=', $through)
            ->leftJoin('media_folders as folder', $folder('folder', 'media.folder_id'))
            ->leftJoin('media_folders as parent', $folder('parent', 'folder.parent_id'))
            ->orderBy('media.id')->limit(self::BATCH)->toBase()
            ->get(['media.id', 'media.ulid', 'media.hash', 'media.collection', 'media.deleted_at', 'media.storage_key', 'media.original_filename', 'media.mime', 'media.size', 'media.width', 'media.height', 'media.alt', 'media.title', 'folder.name as folder', 'parent.name as parent'])
            ->all());
    }

    /**
     * The pictures whose address ends as that of another one does, capitals aside. Those in the Trash count: one
     * may come back out of it between two files.
     *
     * @return array<int, int> keyed by media id
     */
    private function twins(int $siteId): array
    {
        $named = Media::withTrashed()->where('site_id', $siteId)
            ->selectRaw("id, count(*) over (partition by lower(substring(storage_key from '[^/]+$'))) as alike");

        return DB::query()->fromSub($named->toBase(), 'named')->where('alike', '>', 1)->pluck('id')
            ->mapWithKeys(static fn (mixed $id): array => [Cast::int($id) => 1])->all();
    }

    /**
     * Bring one picture to the disk.
     *
     * @return array{string, int, string} its state, its bytes (as the library has them when it was not read) and the sha256 of what was read
     */
    private function take(Filesystem $disk, stdClass $media, SiteExportFile $file): array
    {
        $key = Cast::string($media->storage_key);
        $known = Cast::int($media->size);
        if (! $file->hasRoomFor($known)) {
            return [self::TOO_BIG, $known, ''];
        }
        $stream = null;
        try {
            $stream = $this->open($disk, $key, $file);
            if (! is_resource($stream)) {
                return [match (true) {
                    $file->isLate() => self::LATE,
                    $disk->exists($key) => self::UNREAD,
                    default => self::MISSING,
                }, $known, ''];
            }
            $read = $file->receive($stream);
            if (! is_array($read)) {
                return [$read === null ? self::TOO_BIG : self::LATE, $known, ''];
            }
            ['bytes' => $bytes, 'sha256' => $sha256] = $read;

            // the library may remember an older size; only the store knows whether this is the whole of it
            return $bytes === $known || $bytes === $disk->size($key) ? [self::PACKED, $bytes, $sha256] : [self::UNREAD, $known, ''];
        } catch (SiteExportStopped $e) {
            throw $e;
        } catch (Throwable) {
            return [self::UNREAD, $known, ''];
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * The picture as the store gives it. The real store answers once all of it has come, so how long that may take
     * is said beforehand; what it had sent by then is let go. take() asks again itself.
     *
     * @return resource|null
     */
    private function open(Filesystem $disk, string $key, SiteExportFile $file)
    {
        if (! $disk instanceof AwsS3V3Adapter) {
            return $disk->readStream($key);
        }
        try {
            $body = $disk->getClient()->getObject([
                'Bucket' => Cast::string($disk->getConfig()['bucket'] ?? null),
                'Key' => $disk->path($key),
                '@retries' => 0,
                '@http' => ['timeout' => $file->secondsForPicture()],   // beside the limits of the disk
            ])->get('Body');
        } catch (AwsException) {
            return null;
        }

        return $body instanceof StreamInterface ? $body->detach() : null;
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
     * how the picture of a text is found in it, and what is missing.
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
            ...$part['pictures'] === 0
                ? [self::word('readme_library_none', $locale)]
                : [self::word('readme_library', $locale, ['pictures' => $part['pictures'], 'n' => $number]), self::word('readme_same_name', $locale)],
            ...$part['unread'] > 0 ? [self::word('readme_library_unread', $locale, ['unread' => $part['unread'], 'n' => $number])] : [],
            self::word('readme_library_left_out', $locale),
        ];
    }

    /** @param  array<string, int|string>  $replace */
    private static function word(string $key, string $locale, array $replace = []): string
    {
        return SiteExportContent::word($key, $locale, $replace);
    }
}
