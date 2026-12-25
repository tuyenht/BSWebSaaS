<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use DateTimeImmutable;

/**
 * One item of a WordPress website as it was read, whatever it was read from. `html` is the text as visitors
 * read it, `parentId` 0 for none, the dates are UTC. `language` and `translations` (language => item id)
 * come from a multilingual plugin and are empty without one. `coverUrl` is as the old website wrote it, and may
 * leave its host out (WpPicture::whole). Every text here is the old website's own.
 */
final readonly class WpItem
{
    /** @param array<string, int> $translations */
    public function __construct(
        public int $id,
        public string $type,
        public string $link,
        public string $slug = '',
        public string $title = '',
        public string $html = '',
        public string $excerpt = '',
        public string $seoTitle = '',
        public string $seoDescription = '',
        public ?DateTimeImmutable $publishedAt = null,
        public ?DateTimeImmutable $modifiedAt = null,
        public int $parentId = 0,
        public ?string $language = null,
        public array $translations = [],
        public ?string $coverUrl = null,
    ) {}
}
