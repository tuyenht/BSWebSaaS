<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\DocumentLibrary;

/**
 * Gives a website that has the feature the «Thư viện tài liệu» section, as a content pack makes one: a post
 * section over one category, whose groups staff add themselves (OpenFeatureSection says how, and what is
 * left alone).
 *
 * The category is new and holds no post, so no published post becomes a document without its file here.
 */
final readonly class OpenDocumentLibrary extends OpenFeatureSection
{
    public const string FAULT = 'Opening the document library failed for a site';

    /**
     * Not `section.documents`: with that key the menu would show this name in place of the one a website
     * gave its own library (ContentSection::localizedLabel()).
     */
    private const string NAME_KEY = 'document_library.name';

    #[\Override]
    protected function key(): string
    {
        return DocumentLibrary::KEY;
    }

    #[\Override]
    protected function feature(): string
    {
        return DocumentLibrary::FEATURE;
    }

    #[\Override]
    protected function label(string $locale): string
    {
        return $this->name(self::NAME_KEY, $locale);
    }

    #[\Override]
    protected function nameKey(): string
    {
        return self::NAME_KEY;
    }

    #[\Override]
    protected function childNameKeys(): array
    {
        return [];
    }

    #[\Override]
    protected function recorded(Taxonomy $root): void
    {
        $this->audit('cms.document_library.section_opened', $root);
    }
}
