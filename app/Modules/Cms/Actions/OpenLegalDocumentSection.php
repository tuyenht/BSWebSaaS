<?php

declare(strict_types=1);

namespace App\Modules\Cms\Actions;

use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\LegalDocumentSection;

/**
 * Gives a website whose plan includes the «Văn bản» section that section: its category and the
 * ready-made kinds of document under it (OpenFeatureSection says how, and what is left alone).
 */
final readonly class OpenLegalDocumentSection extends OpenFeatureSection
{
    public const string FAULT = 'Opening the legal documents section failed for a site';

    /** The ready-made kinds, in the order they are listed: legal_documents.kind.{kind}. */
    private const array KINDS = [
        'law', 'decree', 'circular', 'resolution', 'decision', 'directive',
        'plan', 'official_letter', 'announcement', 'regulation', 'charter',
    ];

    #[\Override]
    protected function key(): string
    {
        return LegalDocumentSection::KEY;
    }

    #[\Override]
    protected function feature(): string
    {
        return LegalDocumentSection::FEATURE;
    }

    /** The menu shows it in the reader's language (ContentSection::localizedLabel()). */
    #[\Override]
    protected function label(string $locale): string
    {
        return 'Văn bản';
    }

    #[\Override]
    protected function nameKey(): string
    {
        return 'section.legal_documents';
    }

    #[\Override]
    protected function childNameKeys(): array
    {
        return array_map(static fn (string $kind): string => 'legal_documents.kind.'.$kind, self::KINDS);
    }

    #[\Override]
    protected function recorded(Taxonomy $root): void
    {
        $this->audit('cms.legal_documents.section_opened', $root, ['kinds' => count(self::KINDS)]);
    }
}
