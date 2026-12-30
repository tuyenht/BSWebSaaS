<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Storefront\Http\Controllers\LegalDocumentFileController as Address;

/**
 * The files of an official document as its page prints them. Every link and the frame lead to the website's own
 * address (LegalDocumentFileController), never to a signed one: the edge keeps the page far longer than a signed
 * link lives. That address stops answering when the document or the file is withdrawn. A scanned page is drawn
 * from the platform's media host, like every other picture of the website. In the admin's preview the files are
 * named without a link or a frame, since the address answers only for what visitors can read.
 */
final readonly class LegalDocumentFileViews
{
    private const array IMAGE_WIDTHS = [320, 640, 960, 1280, 1600];

    private const int IMAGE_WIDTH = 960;

    public function __construct(private LegalDocumentFiles $files, private PathBuilder $paths, private MediaUrlResolver $media, private LegalDocumentFrame $frame) {}

    /**
     * One query. `filesLd`: the same files as schema.org MediaObjects, for the page's structured data.
     *
     * @param  string  $path  the document's own address in $locale, unprefixed
     * @return array{file: array<string, mixed>|null, annexes: list<array{name: string, about: string, pdf: bool, download: string|null}>, filesLd: list<array<string, string>>}
     */
    public function of(int $entryId, string $path, string $locale, string $heading, bool $preview): array
    {
        $files = $this->files->of([$entryId])[$entryId] ?? [];
        $main = null;
        $annexes = $ld = [];
        foreach ($files as $place => $file) {
            $url = $preview ? null : $this->paths->documentFileUrl($file['ulid'], $path, $locale);
            $row = [
                'name' => $file['name'],
                'about' => Media::typeAndSize($file['mime'], $file['size']),
                'pdf' => $file['mime'] === 'application/pdf',
                'download' => $url === null ? null : $url.'?'.Address::MODE.'='.Address::DOWNLOAD,
            ];
            if ($url !== null) {
                $ld[] = ['@type' => 'MediaObject', 'name' => $file['name'], 'contentUrl' => url($url), 'encodingFormat' => $file['mime'], 'contentSize' => Media::sizeLabel($file['size'])];
            }
            if ($place > 0) {
                $annexes[] = $row;

                continue;
            }
            $main = [
                ...$row,
                'attached' => $file['attached'],
                'size' => Media::sizeLabel($file['size']),
                'type' => strtoupper(Media::MIME_EXT_LABELS[$file['mime']] ?? ''),
                'url' => $url,
                'frame' => $url !== null && $row['pdf'] && $this->frame->take() ? $url.'?'.Address::MODE.'='.Address::FRAME : null,
                'image' => $this->image($file, $locale, $heading),
            ];
        }

        return ['file' => $main, 'annexes' => $annexes, 'filesLd' => $ld];
    }

    /**
     * The picture of a scanned document, or null for any other file and for a picture whose size is not known.
     *
     * @param  array{mime: string, key: string, width: int|null, height: int|null, alt: array<string, string>, ...}  $file
     * @return array{src: string, srcset: string|null, width: int, height: int, alt: string}|null
     */
    private function image(array $file, string $locale, string $heading): ?array
    {
        if (! in_array($file['mime'], LegalDocumentFiles::MIMES, true) || ! str_starts_with($file['mime'], 'image/') || ($file['width'] ?? 0) < 1 || ($file['height'] ?? 0) < 1) {
            return null;
        }
        $alt = trim($file['alt'][$locale] ?? '');

        return [
            'src' => $this->media->url($file['key'], self::IMAGE_WIDTH),
            'srcset' => $this->media->srcset($file['key'], self::IMAGE_WIDTHS, $file['width']),
            'width' => (int) $file['width'],
            'height' => (int) $file['height'],
            'alt' => $alt !== '' ? $alt : $heading,
        ];
    }
}
