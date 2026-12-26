<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

/**
 * What the post's form holds that a draft of the panel does not, for the checks of AiDraftCheck. Only measured,
 * never stored; all of it may come through the browser. Holds values only.
 */
final readonly class AiDraftForm
{
    /**
     * @param  int  $title  which of the draft's titles the person took, from 0
     * @param  string  $seoTitle  «» where the form has none: Google is then given the title
     * @param  string  $seoDescription  «» where the form has none: Google is then given the excerpt
     * @param  string  $address  the last part of the post's address; «» where it is made from the title
     * @param  int  $pictures  how many the body has in the form; a draft has none
     * @param  string|null  $coverDescription  null: there is no cover picture
     */
    public function __construct(
        public int $title = 0,
        public string $seoTitle = '',
        public string $seoDescription = '',
        public string $address = '',
        public int $pictures = 0,
        public ?string $coverDescription = null,
    ) {}
}
