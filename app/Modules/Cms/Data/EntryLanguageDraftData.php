<?php

declare(strict_types=1);

namespace App\Modules\Cms\Data;

/**
 * One more language of a page or post that is still a draft (AddEntryLanguageDraft): what the editor's
 * form holds in that language when «Lưu nháp» is pressed. `locale` is one the website has turned on.
 * `slug` empty: made from the title the way the editor makes it. `bodyHtml` names pictures of the
 * website's library by their address. `coverAlt` describes the entry's cover in this language; the
 * cover itself is every language's and is not set here.
 */
final readonly class EntryLanguageDraftData
{
    public function __construct(
        public string $locale,
        public string $title,
        public string $bodyHtml = '',
        public string $slug = '',
        public string $excerpt = '',
        public string $seoTitle = '',
        public string $seoDescription = '',
        public string $coverAlt = '',
    ) {}
}
