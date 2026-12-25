<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

/**
 * One row of the admin search: what it is called, a short line under it, the admin address it opens
 * (always by slug, code or ulid, never a numeric id), the status key of a content row (the page
 * translates it), the languages it has, and the words to show in place of the status key's own where
 * visitors have something else than it says.
 */
final readonly class SearchHit
{
    /**
     * @param  list<string>  $locales
     */
    public function __construct(
        public string $title,
        public string $url,
        public ?string $meta = null,
        public ?string $status = null,
        public array $locales = [],
        public ?string $statusText = null,
    ) {}

    /**
     * @return array{title: string, url: string, meta: string|null, status: string|null, locales: list<string>, statusText: string|null}
     */
    public function toArray(): array
    {
        return ['title' => $this->title, 'url' => $this->url, 'meta' => $this->meta, 'status' => $this->status, 'locales' => $this->locales, 'statusText' => $this->statusText];
    }
}
