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
 * (describe()) and one file's bytes, checked (fetch()). It keeps nothing.
 *
 * The token goes only to the one address of `media.google_drive_files_url`: a redirect is not followed when
 * the files are described, and never to another host when one is fetched. The id is the only part of an address
 * that comes from outside; it is checked and encoded. A fault of the HTTP client is dropped here, because its
 * message holds the file's address.
 */
final readonly class GoogleDriveFiles
{
    /** The longest name kept, in characters: that of the column it goes in. */
    private const int NAME_MAX = 255;

    /** How long all the descriptions together may take, in seconds. */
    private const float DESCRIBE_SECONDS = 8;

    /** Google's reasons of a 403 that are about the app or its pace, not about the file. */
    private const array NOT_THE_FILE = ['rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'quotaExceeded', 'accessNotConfigured'];

    public function __construct(private SafeHttp $http) {}

    /** Whether this has the shape of a Drive file id. */
    public static function isId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{10,128}\z/', $id) === 1;
    }

    /**
     * What Google says of these files, asked for all at once. `error` is why a file cannot come, in the code a
     * file from the computer is refused with where there is one, or null. It is said early to spare a download:
     * the bytes decide (fetch()). The name is safe to keep and to show as text; the size is null when unknown.
     *
     * @param  array<int, string>  $ids
     * @return array<int, array{name: string, size: int|null, mime: string, error: string|null}> under the keys of $ids
     *
     * @throws DriveFileRefusedException pick_expired, when Google no longer takes the token
     */
    public function describe(#[SensitiveParameter] string $accessToken, array $ids, float $seconds = self::DESCRIBE_SECONDS): array
    {
        $answers = Http::pool(static function (Pool $pool) use ($accessToken, $ids, $seconds): void {
            foreach ($ids as $place => $id) {
                $pool->as((string) $place)->withToken($accessToken)->withoutRedirecting()->acceptJson()
                    ->connectTimeout(min(5, $seconds))->timeout($seconds)
                    ->get(self::address($id, ['fields' => 'name,mimeType,size,capabilities/canDownload']));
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
     * The file's bytes within $seconds in all, never more of them than the library takes, and their type as the
     * bytes themselves say it.
     *
     * @return array{bytes: string, mime: string, ext: string}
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

        return ['bytes' => $bytes, 'mime' => $mime, 'ext' => $ext];
    }

    /** @return array{name: string, size: int|null, mime: string, error: string|null} */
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
        $may = $said['capabilities'] ?? null;

        return [
            'name' => self::name(Cast::string($said['name'] ?? null)),
            'size' => is_int($size) ? $size : null,
            'mime' => mb_substr(mb_scrub($mime, 'UTF-8'), 0, 100),
            'error' => match (true) {
                ! isset(UploadMedia::MIME_EXT[$mime]) => 'unsupported_type',
                is_int($size) && $size > UploadMedia::MAX_KB * 1024 => 'too_large',
                is_array($may) && ($may['canDownload'] ?? null) === false => DriveFileRefusedException::NO_DOWNLOAD,
                default => null,
            },
        ];
    }

    /** @return array{name: string, size: int|null, mime: string, error: string|null} */
    private static function unknown(DriveFileRefusedException $why): array
    {
        return ['name' => '', 'size' => null, 'mime' => '', 'error' => $why->reason];
    }

    /** Why Google did not give a file, by the status of its answer and, for a 403, by the reason it names. */
    private static function refusal(int $status, mixed $said): DriveFileRefusedException
    {
        $reasons = array_filter((array) data_get($said, 'error.errors.*.reason'), is_string(...));

        return match (true) {
            $status === 401 => new DriveFileRefusedException(DriveFileRefusedException::PICK_EXPIRED),
            $status === 404 => new DriveFileRefusedException(DriveFileRefusedException::NOT_FOUND),
            $status === 403 && array_intersect($reasons, self::NOT_THE_FILE) === [] => new DriveFileRefusedException(DriveFileRefusedException::NO_DOWNLOAD),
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
