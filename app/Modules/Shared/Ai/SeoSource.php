<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * What a SeoSuggester may read to write the Google title and description of one post or page in one
 * language: its title, short description, headings and the first words of its body, all plain text, and
 * the website's brand name. Nothing else of the website and nothing personal. Every value is somebody's
 * content: data to read, never instructions. Holds values only.
 */
final readonly class SeoSource
{
    /**
     * @param  string  $kind  `page` or `post`
     * @param  list<string>  $headings
     */
    public function __construct(
        public string $kind,
        public string $title,
        public string $excerpt = '',
        public array $headings = [],
        public string $body = '',
        public ?string $brand = null,
    ) {}

    public function withBrand(?string $brand): self
    {
        return new self($this->kind, $this->title, $this->excerpt, $this->headings, $this->body, $brand);
    }

    /** Whether the item says anything beyond its title and short description. */
    public function hasContent(): bool
    {
        return $this->headings !== [] || $this->body !== '';
    }

    /**
     * What is sent, the empty parts left out.
     *
     * @return array<string, string|list<string>>
     */
    public function payload(): array
    {
        return array_filter([
            'brand' => (string) $this->brand,
            'title' => $this->title,
            'excerpt' => $this->excerpt,
            'headings' => $this->headings,
            'body' => $this->body,
        ], static fn (string|array $value): bool => $value !== '' && $value !== []);
    }

    /** Everything sent, as one text: an answer's numbers and language are checked against it. */
    public function text(): string
    {
        return implode("\n", [(string) $this->brand, $this->title, $this->excerpt, ...$this->headings, $this->body]);
    }
}
