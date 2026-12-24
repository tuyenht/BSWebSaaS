<?php

declare(strict_types=1);

namespace App\Modules\Cms\Data;

/**
 * One page or post to write as a draft (CreateEntryDraft), in one language: what the editor's form
 * holds when «Lưu nháp» is pressed on a new page or post. `type` is `page` or `post`; `locale` one the
 * website has turned on. `slug` empty: made from the title the way the editor makes it. `bodyHtml` is
 * the «Soạn thảo» text; a picture in it names one of the website's library pictures (by its address),
 * like the editor's. `seoTitle` and `seoDescription` are what Google shows. `coverUrl` names the
 * cover the same way as a picture in the body (empty: none), `coverAlt` describes it in this language. A
 * post is filed under the post category `categoryUlid` names (required for a post, refused for a page); a
 * page may go under the page `parentUlid` names (refused for a post). Both are named by their ulid, never
 * by their row id.
 */
final readonly class EntryDraftData
{
    public function __construct(
        public string $type,
        public string $locale,
        public string $title,
        public string $bodyHtml = '',
        public string $slug = '',
        public string $excerpt = '',
        public string $seoDescription = '',
        public ?string $categoryUlid = null,
        public ?string $parentUlid = null,
        public string $seoTitle = '',
        public string $coverUrl = '',
        public string $coverAlt = '',
    ) {}
}
