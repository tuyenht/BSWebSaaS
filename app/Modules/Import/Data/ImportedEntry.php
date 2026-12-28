<?php

declare(strict_types=1);

namespace App\Modules\Import\Data;

use App\Modules\Import\Enums\ImportedKind;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * One page or post of an old website, in one language, as the caller read it. `sourceUrl` is its address
 * there and decides whether it was imported before. `html`, `title`, `excerpt` and `seoDescription` (the
 * Google description) are the old website's text; `slug` is the link to give it here (empty: made from
 * the title). A post is filed under `categoryUlid`; a page may stand under the page imported from
 * `parentSourceUrl`. `sourcePublishedAt` is kept with the import and publishes
 * nothing: the entry takes it as its date when a person first puts it live here. `seoTitle` is the Google title.
 * `coverUrl` is the address of a picture in this website's library, as pictures in `html` are named, and `coverAlt`
 * describes it in this language.
 *
 * `translationOf` is the old address of another language of the same item: this text then becomes one
 * more language of the page or post that item is here. The category and the parent page are that one's,
 * so the two fields of this item are not read; neither is `coverUrl`, for the cover is every language's.
 *
 * `sourceHash` is the SHA-256 (64 lower-case hex digits) of the old text as the caller read it, or of
 * the part of it that counts as the text, for one that sends another text than it read: the next import then compares old text with old text. Without it
 * the text sent is compared. One website's imports keep to one of the two ways.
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
        public ?string $translationOf = null,
        public ?string $sourceHash = null,
        public string $seoTitle = '',
        public string $coverUrl = '',
        public string $coverAlt = '',
    ) {
        if ($sourceHash !== null && preg_match('/\A[0-9a-f]{64}\z/', $sourceHash) !== 1) {
            throw new InvalidArgumentException('The hash of the old text must be a SHA-256 in lower-case hex digits.');
        }
    }

    /** The same item with its text and cover naming pictures by other addresses. */
    public function withPictures(string $html, string $coverUrl): self
    {
        return new self(
            $this->kind, $this->locale, $this->sourceUrl, $this->title, $html, $this->slug, $this->excerpt, $this->seoDescription, $this->categoryUlid,
            $this->parentSourceUrl, $this->sourcePublishedAt, $this->translationOf, $this->sourceHash, $this->seoTitle, $coverUrl, $this->coverAlt,
        );
    }

    /** Whether this is one more language of another old item, not a page or post of its own. */
    public function addsLanguage(): bool
    {
        return $this->translationOf !== null && trim($this->translationOf) !== '';
    }
}
