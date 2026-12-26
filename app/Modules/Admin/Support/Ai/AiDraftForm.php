<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Cms\Validation\ValidPageJson;

/**
 * What the post's form holds that a draft of the panel does not, for the checks of AiDraftCheck. Only measured,
 * never stored; all of it may come through the browser, so no text is kept beyond what the post's save takes: one that
 * long is too long for its check all the same. Holds values only.
 */
final readonly class AiDraftForm
{
    /** The most characters of a Google title or description, and of an address, a post is saved with (EntryContentRules::rules). */
    public const int SEO_MAX = 255;

    public const int ADDRESS_MAX = 200;

    public string $seoTitle;

    public string $seoDescription;

    public string $address;

    public int $pictures;

    public ?string $coverDescription;

    /**
     * @param  int  $title  which of the draft's titles the person took, from 0; one it has not counts as the first
     * @param  string  $seoTitle  «» where the form has none: Google is then given the title
     * @param  string  $seoDescription  «» where the form has none: Google is then given the excerpt
     * @param  string  $address  the last part of the post's address; «» where it is made from the title
     * @param  int  $pictures  how many the body has in the form, never more than it holds characters; a draft has none
     * @param  string|null  $coverDescription  null: there is no cover picture
     */
    public function __construct(
        public int $title = 0,
        string $seoTitle = '',
        string $seoDescription = '',
        string $address = '',
        int $pictures = 0,
        ?string $coverDescription = null,
    ) {
        $this->seoTitle = self::upTo($seoTitle, self::SEO_MAX);
        $this->seoDescription = self::upTo($seoDescription, self::SEO_MAX);
        $this->address = self::upTo($address, self::ADDRESS_MAX);
        $this->pictures = min(max(0, $pictures), ValidPageJson::MAX_HTML_CHARS);
        $this->coverDescription = $coverDescription === null ? null : self::upTo($coverDescription, EntryContentRules::COVER_ALT_MAX);
    }

    private static function upTo(string $text, int $most): string
    {
        return mb_substr(trim($text), 0, $most);
    }
}
