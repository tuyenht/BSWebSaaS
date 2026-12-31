<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Media\Support\MediaKey;
use App\Modules\Shared\Support\Cast;
use Aws\Exception\AwsException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What the stored bytes of a document's file really are, read from their first bytes: a PDF, or a picture of
 * the three kinds a document takes. The file's name and the type its row carries are not asked.
 *
 * The answer is kept by storage key, size and the fingerprint of the content, so a key used again for another
 * content never gets the answer of the one before.
 *
 * When storage gives no answer the kind is unknown (null), and for a few seconds no file is asked for on that
 * disk, whichever file or website it was: a silent storage costs one short wait, not one for each file. A file
 * whose kind is already kept needs no answer and opens as before. That a file is not there is an answer too:
 * it is remembered for that file alone, as briefly, and the others go on being asked. So is a first part cut
 * short that tells no kind: the file is asked for again soon, never taken for another kind.
 */
final readonly class LegalDocumentFileKind
{
    public const int KEEP_SECONDS = 30 * 86400;

    public const int SILENT_SECONDS = 20;

    /** Bytes that tell the kinds apart (WebP needs twelve). */
    private const int HEAD = 16;

    /** Seconds the whole read may take, connecting included: a visitor and a worker are waiting. */
    private const int WAIT_SECONDS = 1;

    private const string OTHER = 'other';

    public function __construct(private Repository $cache) {}

    /** The MIME type of the bytes stored under $key, or null when they are none of the four kinds or cannot be read. */
    public function of(string $key, int $size, string $hash): ?string
    {
        $slot = 'document-file-kind:'.hash('xxh128', MediaKey::disk()."\0".$key."\0".$size."\0".$hash);
        $kind = $this->cache->get($slot);
        if (! is_string($kind)) {
            $silent = 'document-file-silent:'.MediaKey::disk();
            if ($this->cache->has($silent)) {
                return null;
            }
            $seconds = self::KEEP_SECONDS;
            try {
                $head = $this->head($key);
                $kind = self::sniff($head) ?? (strlen($head) < min(self::HEAD, $size) ? throw UnableToReadFile::fromLocation($key, 'its first bytes are missing') : self::OTHER);
            } catch (Throwable $e) {
                report($e);
                $kind = self::OTHER;
                $slot = self::answered($e) ? $slot : $silent;
                $seconds = self::SILENT_SECONDS;
            }
            // a cache that refuses the note says nothing about storage, nor about this file
            rescue(fn () => $this->cache->put($slot, $kind, $seconds));
        }

        return $kind === self::OTHER ? null : $kind;
    }

    /** The kind $head (the first bytes of a file) opens, or null. */
    public static function sniff(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, '%PDF-') => 'application/pdf',
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    /**
     * Whether a failed read was storage answering about this one file (it is not there, or may not be read), not
     * storage being out of reach, failing or asking to be left alone.
     */
    private static function answered(Throwable $e): bool
    {
        if (! $e instanceof AwsException) {
            return $e instanceof UnableToReadFile;
        }
        $status = (int) $e->getStatusCode();

        return $status >= 400 && $status < 500 && $status !== Response::HTTP_TOO_MANY_REQUESTS;
    }

    /** @throws Throwable the file could not be read (answered() tells why) */
    private function head(string $key): string
    {
        $disk = Storage::disk(MediaKey::disk());
        if ($disk instanceof AwsS3V3Adapter) {
            $body = $disk->getClient()->getObject([
                'Bucket' => Cast::string($disk->getConfig()['bucket'] ?? null),
                'Key' => $disk->path($key),
                'Range' => 'bytes=0-'.(self::HEAD - 1),
                '@retries' => 0,
                '@http' => ['timeout' => self::WAIT_SECONDS, 'connect_timeout' => self::WAIT_SECONDS],
            ])->get('Body');

            if (! $body instanceof StreamInterface) {
                throw UnableToReadFile::fromLocation($key);
            }
            // a stream may give less than asked at a time; what storage sends past the head is never read
            $head = '';
            while (strlen($head) < self::HEAD && ! $body->eof() && ($part = $body->read(self::HEAD - strlen($head))) !== '') {
                $head .= $part;
            }

            return $head;
        }
        // a disk of this machine: it always answers
        $stream = $disk->readStream($key);
        $head = is_resource($stream) ? fread($stream, self::HEAD) : false;
        if (is_resource($stream)) {
            fclose($stream);
        }

        return $head === false ? throw UnableToReadFile::fromLocation($key) : $head;
    }
}
