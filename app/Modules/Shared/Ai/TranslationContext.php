<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * What a TextTranslator may know of the texts it translates beyond their two languages, so a title
 * is not translated like a paragraph: the kind of item they come from (`page`, `post` or `product`), whether
 * that page is one of the website's navigation pages (a menu target or a top-level page: its title
 * is a website label), the website's brand name in the source language and, when the website has
 * its own one, in the target language, and what each text is by its position in the list (a text
 * with no role is body text). A translator may ignore it. Holds values only.
 */
final readonly class TranslationContext
{
    /**
     * @param  string  $kind  `page`, `post` or `product`
     * @param  array<int, list<TranslationRole>>  $roles  position in the list of texts (from 0) → what that text is
     */
    public function __construct(
        public string $kind,
        public bool $navigation = false,
        public ?string $brand = null,
        public ?string $targetBrand = null,
        public array $roles = [],
    ) {}

    /**
     * The positions of the texts that are a title.
     *
     * @return list<int>
     */
    public function titles(): array
    {
        $positions = [];
        foreach ($this->roles as $position => $roles) {
            if (in_array(TranslationRole::Title, $roles, true)) {
                $positions[] = $position;
            }
        }

        return $positions;
    }
}
