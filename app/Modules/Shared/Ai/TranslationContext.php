<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

/**
 * What a TextTranslator may know of the texts it translates beyond their two languages, so a title
 * is not translated like a paragraph: the kind of item they come from (`page`, `post`, `product`, `picture`: a
 * file's description and title, or `category`: its name is its title), whether
 * that page is one of the website's navigation pages (a menu target or a top-level page: its title
 * is a website label), the website's brand name in the source language and, when the website has
 * its own one, in the target language, and what each text is by its position in the list (a text
 * with no role is body text). Also, as background only: the website's tagline and short description
 * (in the target language, else the source's), and fixed terms, names the website already shows in
 * both languages (the item's categories, and the website's categories, navigation pages and products
 * the texts hold: source name → target name). Nothing personal. A translator
 * may ignore it. Holds values only.
 */
final readonly class TranslationContext
{
    /**
     * @param  string  $kind  `page`, `post`, `product`, `picture` or `category`
     * @param  array<int, list<TranslationRole>>  $roles  position in the list of texts (from 0) → what that text is
     * @param  list<array{string, string}>  $terms  pairs of a name in the source language and the website's own name for it in the target language
     */
    public function __construct(
        public string $kind,
        public bool $navigation = false,
        public ?string $brand = null,
        public ?string $targetBrand = null,
        public array $roles = [],
        public ?string $tagline = null,
        public ?string $about = null,
        public array $terms = [],
    ) {}

    /**
     * The same context for another list of texts (a repair call sends only some of them again).
     *
     * @param  array<int, list<TranslationRole>>  $roles
     */
    public function withRoles(array $roles): self
    {
        return new self($this->kind, $this->navigation, $this->brand, $this->targetBrand, $roles, $this->tagline, $this->about, $this->terms);
    }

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
