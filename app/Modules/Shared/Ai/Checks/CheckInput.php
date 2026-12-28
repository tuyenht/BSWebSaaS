<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * What the checks read, as plain values. A value left null is not asked about: its rule finds nothing.
 * TextChecks::pictures() and innerLinks() count two of them from the passages.
 */
final readonly class CheckInput
{
    /**
     * @param  string  $language  of the text, as the website names it («vi», «en», «ja», «zh»)
     * @param  list<Passage>  $passages  in the order a visitor reads them
     * @param  int|null  $asked  the words asked for (a draft)
     * @param  string|null  $seoTitle  as Google is given it: the page's own title where no other is set
     * @param  string|null  $address  the last part of the page's address
     * @param  string|null  $material  what the customer gave: the only source a figure has
     * @param  list<string>  $sources  the titles of the customer's own links: a passage that names one gives its figures a source
     * @param  string|null  $coverDescription  null: there is no cover picture; «» one without a description
     */
    public function __construct(
        public string $language,
        public array $passages,
        public ?string $keyword = null,
        public ?int $asked = null,
        public ?string $seoTitle = null,
        public ?string $seoDescription = null,
        public ?string $address = null,
        public ?int $innerLinks = null,
        public ?string $material = null,
        public ?int $pictures = null,
        public ?string $coverDescription = null,
        public array $sources = [],
    ) {}
}
