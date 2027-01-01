<?php

namespace App\Modules\Media\Services;

use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\PictureSize;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Shared\Http\SafeHttpException;
use App\Modules\Tenancy\Context\CurrentSite;
use finfo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Server-side fetch of an EXTERNAL image URL for the picker's "Ảnh từ URL" source. The admin
 * types an arbitrary URL and the APP fetches it, so it goes through the shared SSRF guard
 * (SafeHttp: http(s) only, no private/reserved IPs, every redirect hop re-validated); the body is
 * taken up to the upload cap, the real type sniffed from magic bytes, and only the picture types
 * the library takes are let in. The verified bytes land on the SAME `_incoming/` staging as
 * presigned uploads (swept every hour by media:sweep-staged, with one R2 lifecycle rule behind it)
 * with the same ownership cache, so RegisterMediaUpload can finalize an import through the
 * existing hardened pipeline.
 *
 * fetch() is the download and its checks alone: it knows no website and keeps nothing, so a caller that
 * stores the picture itself (the import of an old website) runs it with no website context open.
 *
 * NOT final on purpose: the tests subclass it to override resolveHostIps() and exercise the
 * DNS-rebind guard (a hostname resolving to a private address) without real DNS.
 */
class ExternalImageFetcher
{
    /**
     * Seconds for one picture in all: every hop, the body and the name lookups before them. Enough for a
     * full-size picture at 4 Mbit/s. A lookup cannot be cut short (see MailHostGuard::resolve()): one that
     * outlasts the limit ends the call as soon as it returns, and nothing is asked after it.
     */
    public const int SECONDS = 20;

    public function __construct(private CurrentSite $current) {}

    /**
     * Fetch + validate the URL and stage its bytes for a later RegisterMediaUpload. A picture that did not
     * arrive within SECONDS is refused as one that took too long, not as an address that does not answer.
     *
     * @return array{tempKey: string, url: string, filename: string, mime: string, size: int, width: int|null, height: int|null}
     *
     * @throws MediaRejectedException
     */
    public function handle(string $url, string $siteName): array
    {
        MediaKey::assertConfigured();

        $began = hrtime(true);
        try {
            ['bytes' => $bytes, 'url' => $finalUrl, 'filename' => $filename, 'mime' => $mime, 'ext' => $ext] = $this->fetch($url, static::SECONDS);
        } catch (MediaRejectedException $e) {
            // cURL counts whole milliseconds, so its own end may come one short of the limit
            throw $e->reason === 'fetch_unreachable' && (hrtime(true) - $began) / 1e9 >= static::SECONDS - 0.05 ? new MediaRejectedException('fetch_slow') : $e;
        }

        [$width, $height] = PictureSize::of($bytes);

        // Same staging shape + ownership guard as the presigned flow (PresignMediaUpload):
        // `_incoming/` stays the left-anchored prefix so one lifecycle rule expires abandons.
        $tempKey = MediaKey::STAGING_SEGMENT.'/'.(Str::slug($siteName) ?: 'site').'/url-'.Str::ulid().'.'.$ext;
        if (! Storage::disk(MediaKey::disk())->put($tempKey, $bytes)) {
            throw MediaRejectedException::storageFailed('fetch');
        }
        // Longer than presign's 5m: the admin reads the preview before deciding to insert.
        Cache::put(PresignMediaUpload::ownershipKey($tempKey), $this->current->id(), now()->addMinutes(30));

        return [
            'tempKey' => $tempKey,
            'url' => $finalUrl,
            'filename' => $filename,
            'mime' => $mime,
            'size' => strlen($bytes),
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * Download the picture at $url and check it, within $seconds in all. `url` is the address that
     * answered, `ext` the extension of the type read from the bytes, `filename` the name its address gives.
     * $plain: every address on the way is on its scheme's default port and has no user name (SafeHttp::get).
     *
     * @return array{bytes: string, url: string, filename: string, mime: string, ext: string}
     *
     * @throws MediaRejectedException
     */
    public function fetch(string $url, float $seconds = self::SECONDS, bool $plain = false): array
    {
        [$bytes, $finalUrl] = $this->download($url, $seconds, $plain);

        $mime = (string) new finfo(FILEINFO_MIME_TYPE)->buffer($bytes);
        $ext = self::imageTypes()[$mime] ?? null;
        if ($ext === null) {
            throw new MediaRejectedException('not_an_image', taken: strlen($bytes));
        }

        return ['bytes' => $bytes, 'url' => $finalUrl, 'filename' => $this->filenameFrom($finalUrl, $ext), 'mime' => $mime, 'ext' => $ext];
    }

    /**
     * The pictures the library itself takes: what the preview shows can then be kept. A server that
     * offers several types for one address is asked for these only.
     *
     * @return array<string, string> type => extension
     */
    private static function imageTypes(): array
    {
        return array_filter(UploadMedia::MIME_EXT, static fn (string $mime): bool => str_starts_with($mime, 'image/'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * GET through the shared SSRF guard (every redirect hop re-validated), the body up to the
     * upload cap, $seconds in all.
     *
     * @return array{0: string, 1: string} [bytes, final url]
     */
    private function download(string $url, float $seconds, bool $plain): array
    {
        $cap = UploadMedia::MAX_KB * 1024;
        try {
            ['response' => $response, 'url' => $url] = new SafeHttp($this->resolveHostIps(...))
                ->get($url, ['Accept' => implode(',', array_keys(self::imageTypes()))], timeout: $seconds, connectTimeout: 5, maxBytes: $cap, plain: $plain);
        } catch (SafeHttpException $e) {
            throw new MediaRejectedException($e->reason);
        }

        if (! $response->successful()) {
            $taken = $response->toPsrResponse()->getBody()->getSize() ?? 0;
            SafeHttp::discard($response);

            throw new MediaRejectedException('fetch_failed', ['status' => $response->status()], $taken);
        }

        // A lying Content-Length can never balloon memory: at most one byte over the cap is taken.
        [$bytes, $more] = SafeHttp::readUpTo($response, $cap);
        if ($more) {
            throw new MediaRejectedException('image_too_large', taken: $cap);
        }
        if ($bytes === '') {
            throw new MediaRejectedException('empty_response');
        }

        return [$bytes, $url];
    }

    /**
     * Every A/AAAA answer for the host. Protected so tests can override it to drive the guard
     * (a hostname resolving to a private address) without touching real DNS.
     *
     * @return list<string>
     */
    protected function resolveHostIps(string $host): array
    {
        return SafeHttp::lookup($host);
    }

    /** A readable filename off the URL path (register re-slugs it anyway); decoded, bounded. */
    private function filenameFrom(string $url, string $ext): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $base = rawurldecode(basename($path));
        if ($base === '' || $base === '/' || ! str_contains($base, '.')) {
            return 'anh-tu-url.'.$ext;
        }

        return Str::limit($base, 120, '');
    }
}
