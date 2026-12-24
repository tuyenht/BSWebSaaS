<?php

declare(strict_types=1);

namespace App\Modules\Import\Data;

/**
 * One picture of an old website to bring into the library: its address as the old text names it, at any
 * size, and the description (alt) it has there, which is only counted: it stays in the text.
 */
final readonly class ImportedPicture
{
    public function __construct(
        public string $sourceUrl,
        public ?string $alt = null,
    ) {}

    public function hasAlt(): bool
    {
        return $this->alt !== null && trim($this->alt) !== '';
    }
}
