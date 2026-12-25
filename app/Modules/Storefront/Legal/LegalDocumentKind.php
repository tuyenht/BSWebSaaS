<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Shared\Support\SiteSearchWords;

/** A category of the «Văn bản» section in the page's language: a kind of document («Quyết định»), or the section's own one. */
final readonly class LegalDocumentKind
{
    /**
     * @param  string  $name  '' when the category has no name in the language (nor, then, a $slug)
     * @param  list<int>  $path  the ids from the top category down to this one, itself included
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $slug,
        public array $path,
    ) {}

    /** Whether its name holds the folded word $word, whole or (with $start) as the start of one of its words. */
    public function named(string $word, bool $start): bool
    {
        foreach (SiteSearchWords::words($this->name) as $own) {
            if ($own === $word || ($start && str_starts_with($own, $word))) {
                return true;
            }
        }

        return false;
    }
}
