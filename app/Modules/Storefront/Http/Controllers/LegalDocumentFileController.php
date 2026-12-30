<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Cms\Routing\ResolvedContent;
use App\Modules\Cms\Routing\RouteResolver;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\SavedFileName;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Legal\LegalDocumentFileKind;
use App\Modules\Storefront\Legal\LegalDocumentPost;
use App\Modules\Storefront\Library\LibraryPages;
use App\Modules\Storefront\Support\VisitorLimit;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * One file of an official document or of a document of the library, at an address of the website itself: `/_file/{file}/{document's path}`
 * (PathBuilder::documentFileUrl), prefixed with the language like the document's page. Answers a redirect to
 * a freshly signed link of the storage, which no cache keeps.
 *
 * Asked anew each time: the document's page must open for a visitor now, decided by what decides the page
 * itself (RouteResolver, then LegalDocumentPost::factsOf or LibraryPages::holdsEntry), and the file must be one
 * the page shows (all of an official document's, the one of a library's) and not in the Trash (LegalDocumentFiles::of). So this address stops answering when the document or the file is withdrawn:
 * anything else is handed to the storefront, which answers as it does for every address with no page.
 *
 * A file opens in the browser only when its stored bytes are a PDF or a picture (LegalDocumentFileKind), and
 * then under that exact type; everything else, and `?as=download`, is saved as `application/octet-stream`.
 * The page's own frame (`?as=frame`) shows nothing rather than start a download nobody asked for, or draw the
 * website's page for a missing address, or the answer to too many requests, inside the document's. The file is
 * read from the storage's host, another origin than the website; a disk that signs no such link (a developer's
 * machine) streams it from here.
 */
final readonly class LegalDocumentFileController
{
    /** Files one visitor may open on one website a minute (VisitorLimit). */
    public const int MAX_PER_MINUTE = 60;

    /** A reader's browser goes on asking for parts of a long PDF while it is read. */
    public const int VIEW_SECONDS = 600;

    public const int DOWNLOAD_SECONDS = 60;

    /** The query key that says how the file is asked for. */
    public const string MODE = 'as';

    public const string DOWNLOAD = 'download';

    public const string FRAME = 'frame';

    /** Kept out of search results: the document's page is what they show. */
    private const array HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Robots-Tag' => 'noindex',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function __invoke(Request $request): Response
    {
        // asked for per call: a controller may outlive its request, and these read the current website
        $locales = app(SiteLocale::class);
        $default = $locales->default();
        $prefix = $request->route('locale');
        $locale = is_string($prefix) ? strtolower($prefix) : $default;
        $mode = $request->query(self::MODE);
        if ($prefix !== null && $locale === $default) {
            return $this->missing($request);   // the default language has no prefix
        }
        if ($prefix !== null && ! $locales->isPublic($locale)) {
            return $mode === self::FRAME ? $this->nothing() : $this->missing($request);
        }

        $wait = VisitorLimit::wait($request, 'document-file:'.app(CurrentSite::class)->id().'|', self::MAX_PER_MINUTE);
        if ($wait > 0 && $mode === self::FRAME) {
            return $this->nothing();
        }
        if ($wait > 0) {
            return response(__('storefront.legal_documents.file.busy', ['seconds' => $wait], $locale), Response::HTTP_TOO_MANY_REQUESTS, [
                ...self::HEADERS, 'Content-Type' => 'text/plain; charset=utf-8', 'Retry-After' => (string) $wait,
            ]);
        }

        $file = $this->file(Cast::string($request->route('file')), Cast::string($request->route('path')), $locale);
        if ($file === null) {
            return $mode === self::FRAME ? $this->nothing() : $this->missing($request);
        }

        $type = $mode === self::DOWNLOAD ? null : app(LegalDocumentFileKind::class)->of($file['key'], $file['size'], $file['hash']);
        if ($type === null && $mode === self::FRAME) {
            return $this->nothing();
        }

        return $this->answer($file, $type);
    }

    /**
     * The file $ulid of the document whose page a visitor may open at $path in $locale, or null.
     *
     * @return array{name: string, mime: string, size: int, key: string, hash: string, ...}|null
     */
    private function file(string $ulid, string $path, string $locale): ?array
    {
        $page = app(RouteResolver::class)->resolve($locale, '/'.strtolower($path));
        if (! $page instanceof ResolvedContent || $page->entry->type !== 'post') {
            return null;
        }
        $library = app(LibraryPages::class)->holdsEntry($page->entry);
        if (! $library && app(LegalDocumentPost::class)->factsOf($page->entry, $page->entry->primaryCategory()) === null) {
            return null;
        }
        $files = app(LegalDocumentFiles::class)->of([$page->entry->id])[$page->entry->id] ?? [];
        foreach ($library ? array_slice($files, 0, 1) : $files as $file) {
            if ($file['ulid'] === strtoupper($ulid)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @param  array{name: string, mime: string, size: int, key: string, ...}  $file
     * @param  string|null  $type  what the bytes are, to be shown; null to be saved
     */
    private function answer(array $file, ?string $type): Response
    {
        $disposition = SavedFileName::header(
            $type === null ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE,
            $file['name'],
            Media::MIME_EXT_LABELS[$type ?? $file['mime']] ?? 'bin',
        );
        $type ??= 'application/octet-stream';

        $name = MediaKey::disk();
        $disk = Storage::disk($name);
        if (config("filesystems.disks.{$name}.driver") === 's3') {
            $seconds = $type === 'application/octet-stream' ? self::DOWNLOAD_SECONDS : self::VIEW_SECONDS;

            return redirect()->away($disk->temporaryUrl($file['key'], now()->addSeconds($seconds), [
                'ResponseContentType' => $type,
                'ResponseContentDisposition' => $disposition,
                'ResponseCacheControl' => 'no-store, private',
            ]))->withHeaders(self::HEADERS);
        }

        return $disk->response($file['key'], $file['name'], self::HEADERS + ['Content-Type' => $type, 'Content-Disposition' => $disposition]);
    }

    /** What a frame is given when there is nothing to show in it. */
    private function nothing(): Response
    {
        return response()->noContent()->withHeaders(self::HEADERS);
    }

    /** What the storefront answers for an address with no page. */
    private function missing(Request $request): Response
    {
        return app(StorefrontController::class)($request);
    }
}
