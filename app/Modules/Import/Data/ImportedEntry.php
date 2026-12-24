<?php

declare(strict_types=1);

namespace App\Modules\Import\Data;

use App\Modules\Import\Enums\ImportedKind;
use DateTimeInterface;

/**
 * One page or post of an old website, in one language, as the caller read it. `sourceUrl` is its address
 * there and decides whether it was imported before. `html`, `title`, `excerpt` and `seoDescription` (the
 * Google description) are the old website's text; `slug` is the link to give it here (empty: made from
 * the title). A post is filed under `categoryUlid`; a page may stand under the page imported from
 * `parentSourceUrl`. `sourcePublishedAt` is kept with the import, nothing is published by it.
 */
final readonly class ImportedEntry
{
    public function __construct(
        public ImportedKind $kind,
        public string $locale,
        public string $sourceUrl,
        public string $title,
        public string $html = '',
        public string $slug = '',
        public string $excerpt = '',
        public string $seoDescription = '',
        public ?string $categoryUlid = null,
        public ?string $parentSourceUrl = null,
        public ?DateTimeInterface $sourcePublishedAt = null,
    ) {}
}
