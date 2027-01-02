<?php

declare(strict_types=1);

namespace App\Modules\Media\Services;

use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\DriveFileRefusedException;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Shared\Http\SafeHttpException;
use App\Modules\Shared\Support\Cast;
use finfo;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Files a person chose in Google Drive, read with the access token they gave: what Google says of them
 * (describe()), one file's bytes, checked (fetch()), and one part of a large picture (part()). It keeps nothing.
 *
 * The token goes only to the one address of `media.google_drive_files_url`: a redirect is not followed when
 * the files are described, and never to another host when one is fetched. The id is the only part of an address
 * that comes from outside; it is checked and encoded. A fault of the HTTP client is dropped here, because its
 * message holds the file's address.
 */
final readonly class GoogleDriveFiles
{
    /** A picture that is wider is made smaller in the browser: MAX_WIDTH of resources/js/media-shrink.js. */
    public const int WIDE = 2560;

    /** The heaviest picture the browser makes smaller, in bytes: MAX_SOURCE there. */
    public const int PICTURE_MAX = 50 * 1024 * 1024;

    /** The types the browser makes smaller: EXT there. */
    public const array SHRINKABLE = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * How much of a large picture part() gives at once, in bytes. Small enough for the system to take the whole
     * answer at once, as a rule, so that a browser that stops reading does not keep a worker, and to arrive in
     * time on a slow line.
     */
    public const int PART = 1024 * 1024;

    /** The longest name kept, in characters: that of the column it goes in. */
    private const int NAME_MAX = 255;

    /** How long all the descriptions together may take, in seconds. */
    private const float DESCRIBE_SECONDS = 8;

    /** Google's reasons of a 403 that are about the file itself. Any other is about the app, its rights or its pace. */
    private const array THE_FILE = ['cannotDownloadFile', 'insufficientFilePermissions', 'cannotDownloadAbusiveFile'];

    public function __construct(private SafeHttp $http) {}

    /** Whether this has the shape of a Drive file id. */
    public static function isId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{10,128}\z/', $id) === 1;
    }

    /**
     * Whether the browser may make this file smaller before it goes into the library: a picture of a type it can
     * redraw, over the library's limit or with a side over WIDE. Google gives the sides unturned, so either counts.
     *
     * @param  array{size: int|null, mime: string, width: int|null, height: int|null, error: string|null, ...}  $file  as describe() gives it
     */
    public static function isLarge(array $file): bool
    {
        return $file['error'] === null && in_array($file['mime'], self::SHRINKABLE, true)
            && ($file['size'] > UploadMedia::MAX_KB * 1024 || max($file['width'], $file['height']) > self::WIDE);
    }

    /**
     * What Google says of these files, asked for all at once. `error` is why a file cannot come, in the code a
     * file from the computer is refused with where there is one, or null. It is said early to spare a download:
     * the bytes decide (fetch()). The name is safe to keep and to show as text; the size is null when unknown.
     *
     * @param  array<int, string>  $ids
     * @return array<int, array{name: string, size: int|null, mime: string, width: int|null, height: int|null, error: string|null}> under the keys of $ids
     *
     * @throws DriveFileRefusedException pick_expired, when Google no longer takes the token
     */
    public function describe(#[SensitiveParameter] string $accessToken, array $ids, float $seconds = self::DESCRIBE_SECONDS): array
    {
        $answers = Http::pool(static function (Pool $pool) use ($accessToken, $ids, $seconds): void {
            foreach ($ids as $place => $id) {
                $pool->as((string) $place)->withToken($accessToken)->withoutRedirecting()->acceptJson()
                    ->connectTimeout(min(5, $seconds))->timeout($seconds)
                    ->get(self::address($id, ['fields' => 'name,mimeType,size,imageMediaMetadata(width,height),capabilities/canDownload']));
            }
        });

        $files = [];
        foreach (array_keys($ids) as $place) {
            $answer = $answers[$place] ?? null;
            $files[$place] = $answer instanceof Response
                ? self::read($answer)
                : self::unknown(DriveFileRefusedException::fetchFailed('fetch_unreachable'));
        }

        return $files;
    }

    /**
     * The file's bytes within $seconds in all, never more of them than the library takes, and the extension
     * of the type the bytes themselves say.
     *
     * @return array{bytes: string, ext: string}
     *
     * @throws DriveFileRefusedException|MediaRejectedException
     */
    public function fetch(#[SensitiveParameter] string $accessToken, string $id, float $seconds): array
    {
        $cap = UploadMedia::MAX_KB * 1024;
        try {
            ['response' => $response] = $this->http->get(
                self::address($id, ['alt' => 'media']), ['Authorization' => 'Bearer '.$accessToken],
                timeout: $seconds, connectTimeout: 5, sameHost: true, maxBytes: $cap, plain: true,
            );
        } catch (SafeHttpException $e) {
            throw DriveFileRefusedException::fetchFailed($e->reason);
        }

        [$bytes, $more] = SafeHttp::readUpTo($response, $cap);
        if (! $response->successful()) {
            throw self::refusal($response->status(), json_decode($bytes, true));
        }
        if ($more) {
            throw new MediaRejectedException('too_large');
        }
        $mime = (string) new finfo(FILEINFO_MIME_TYPE)->buffer($bytes);
        $ext = UploadMedia::MIME_EXT[$mime] ?? throw new MediaRejectedException('unsupported_type');

        return ['bytes' => $bytes, 'ext' => $ext];
    }

    /**
     * One part of a large picture (isLarge()) within $seconds in all, and how heavy the whole is. Only this part is
     * asked for and never more is taken, also when Google sends the whole file instead. The bytes are for the
     * browser of the person who chose the file, which makes the picture smaller; they are not checked here.
     *
     * @param  int  $part  which one, from 0
     * @return array{bytes: string, whole: int}
     *
     * @throws DriveFileRefusedException|MediaRejectedException
     */
    public function part(#[SensitiveParameter] string $accessToken, string $id, int $part, float $seconds): array
    {
        $from = $part * self::PART;
        if ($part < 0 || $from >= self::PICTURE_MAX) {
            throw new MediaRejectedException('file_invalid');
        }
        try {
            ['response' => $response] = $this->http->get(
                self::address($id, ['alt' => 'media']),
                ['Authorization' => 'Bearer '.$accessToken, 'Range' => 'bytes='.$from.'-'.($from + self::PART - 1)],
                timeout: $seconds, connectTimeout: 5, sameHost: true, maxBytes: self::PART, plain: true,
            );
        } catch (SafeHttpException $e) {
            throw DriveFileRefusedException::fetchFailed($e->reason);
        }

        [$bytes, $more] = SafeHttp::readUpTo($response, self::PART);
        if (! $response->successful()) {
            throw self::refusal($response->status(), json_decode($bytes, true));
        }
        $length = strlen($bytes);
        if ($response->status() === 200) {
            [$first, $whole] = [0, $length]; // the whole file: of use when it is no more than one part
        } else {
            preg_match('/\Abytes (\d{1,15})-\d{1,15}\/(\d{1,15})\z/', $response->header('Content-Range'), $range);
            [$first, $whole] = [(int) ($range[1] ?? -1), isset($range[2]) ? (int) $range[2] : null];
        }
        if ($whole > self::PICTURE_MAX) {
            throw new MediaRejectedException('too_large');
        }
        if ($more || $whole === null || $first !== $from || $length === 0 || $length !== min(self::PART, $whole - $from)) {
            throw DriveFileRefusedException::fetchFailed('part_not_as_asked');
        }

        return ['bytes' => $bytes, 'whole' => $whole];
    }

    /** @return array{name: string, size: int|null, mime: string, width: int|null, height: int|null, error: string|null} */
    private static function read(Response $answer): array
    {
        $said = json_decode($answer->body(), true);
        $mime = is_array($said) ? ($said['mimeType'] ?? null) : null;
        if (! $answer->successful() || ! is_array($said) || ! is_string($mime)) {
            $refusal = $answer->successful() ? DriveFileRefusedException::fetchFailed('unreadable') : self::refusal($answer->status(), $said);
            if ($refusal->reason === DriveFileRefusedException::PICK_EXPIRED) {
                throw $refusal;
            }

            return self::unknown($refusal);
        }
        // Google writes the size as text, and gives none for a document of its own
        $size = filter_var($said['size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $limit = in_array($mime, self::SHRINKABLE, true) ? self::PICTURE_MAX : UploadMedia::MAX_KB * 1024;
        $may = $said['capabilities'] ?? null;

        return [
            'name' => self::name(Cast::string($said['name'] ?? null)),
            'size' => is_int($size) ? $size : null,
            'mime' => mb_substr(mb_scrub($mime, 'UTF-8'), 0, 100),
            'width' => self::side($said, 'width'),
            'height' => self::side($said, 'height'),
            'error' => match (true) {
                ! isset(UploadMedia::MIME_EXT[$mime]) => 'unsupported_type',
                is_int($size) && $size > $limit => 'too_large',
                is_array($may) && ($may['canDownload'] ?? null) === false => DriveFileRefusedException::NO_DOWNLOAD,
                default => null,
            },
        ];
    }

    /** @return array{name: string, size: int|null, mime: string, width: int|null, height: int|null, error: string|null} */
    private static function unknown(DriveFileRefusedException $why): array
    {
        return ['name' => '', 'size' => null, 'mime' => '', 'width' => null, 'height' => null, 'error' => $why->reason];
    }

    /**
     * A side of the picture in pixels, as Google gives it; null for a file that is none, or one it has not looked at.
     *
     * @param  array<array-key, mixed>  $said
     */
    private static function side(array $said, string $side): ?int
    {
        $pixels = data_get($said, 'imageMediaMetadata.'.$side);

        return is_int($pixels) && $pixels > 0 ? $pixels : null;
    }

    /** Why Google did not give a file, by the status of its answer and, for a 403, by the reason it names. */
    private static function refusal(int $status, mixed $said): DriveFileRefusedException
    {
        $reasons = array_filter((array) data_get($said, 'error.errors.*.reason'), is_string(...));

        return match (true) {
            $status === 401 => new DriveFileRefusedException(DriveFileRefusedException::PICK_EXPIRED),
            $status === 404 => new DriveFileRefusedException(DriveFileRefusedException::NOT_FOUND),
            $status === 403 && array_intersect($reasons, self::THE_FILE) !== [] => new DriveFileRefusedException(DriveFileRefusedException::NO_DOWNLOAD),
            default => DriveFileRefusedException::fetchFailed($status),
        };
    }

    /** A file name as kept: whole characters on one line, none that turns the direction of the text, at most NAME_MAX. */
    private static function name(string $name): string
    {
        $clean = preg_replace('/[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', mb_scrub($name, 'UTF-8'));
        $clean = trim(mb_substr(trim((string) $clean), 0, self::NAME_MAX));

        return $clean === '' ? 'google-drive' : $clean;
    }

    /** @param  array<string, string>  $query */
    private static function address(string $id, array $query): string
    {
        if (! self::isId($id)) {
            throw new DriveFileRefusedException(DriveFileRefusedException::NOT_FOUND);
        }

        // without supportsAllDrives Google says that a file of a shared drive does not exist
        return Cast::string(config('media.google_drive_files_url')).'/'.rawurlencode($id).'?'.http_build_query([...$query, 'supportsAllDrives' => 'true']);
    }
}
