<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Media\Support\MediaKey;
use App\Modules\Shared\Support\Cast;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * What the stored bytes of a document's file really are, read from their first bytes: a PDF, or a picture of
 * the three kinds a document takes. The file's name and the type its row carries are not asked.
 *
 * The answer is kept by storage key and size: a key names one content (another file gets another key), so it
 * never goes stale. When storage does not answer, the kind is unknown (null) and that is remembered for a
 * few seconds only, so a fault neither lasts nor makes every visitor wait for it.
 */
final readonly class LegalDocumentFileKind
{
    public const int KEEP_SECONDS = 30 * 86400;

    public const int SILENT_SECONDS = 20;

    /** Bytes that tell the kinds apart (WebP needs twelve). */
    private const int HEAD = 16;

    /** Seconds one connect or read may wait: a visitor and a worker are waiting. */
    private const int WAIT_SECONDS = 3;

    private const string OTHER = 'other';

    private const string SILENT = 'silent';

    public function __construct(private Repository $cache) {}

    /** The MIME type of the bytes stored under $key, or null when they are none of the four kinds or cannot be read. */
    public function of(string $key, int $size): ?string
    {
        $slot = 'document-file-kind:'.hash('xxh128', MediaKey::disk()."\0".$key."\0".$size);
        $kind = $this->cache->get($slot);
        if (! is_string($kind)) {
            $head = $this->head($key);
            $kind = $head === null ? self::SILENT : (self::sniff($head) ?? self::OTHER);
            $this->cache->put($slot, $kind, $head === null ? self::SILENT_SECONDS : self::KEEP_SECONDS);
        }

        return in_array($kind, [self::OTHER, self::SILENT], true) ? null : $kind;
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

    private function head(string $key): ?string
    {
        try {
            $disk = Storage::disk(MediaKey::disk());
            if ($disk instanceof AwsS3V3Adapter) {
                $body = $disk->getClient()->getObject([
                    'Bucket' => Cast::string($disk->getConfig()['bucket'] ?? null),
                    'Key' => $disk->path($key),
                    'Range' => 'bytes=0-'.(self::HEAD - 1),
                    '@retries' => 0,
                    '@http' => ['timeout' => self::WAIT_SECONDS, 'connect_timeout' => self::WAIT_SECONDS],
                ])->get('Body');

                return $body instanceof StreamInterface ? substr((string) $body, 0, self::HEAD) : null;
            }
            $stream = $disk->readStream($key);
            if (! is_resource($stream)) {
                return null;
            }
            $head = fread($stream, self::HEAD);
            fclose($stream);

            return $head === false ? null : $head;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
