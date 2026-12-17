<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Tenancy\Entitlement\Entitlement;

/**
 * The «Văn bản» content section (content_sections key `legal_documents`): posts that carry the facts of
 * an official document (legal_document_details). The website has it only while its plan (or its own
 * value) turns on `sections.legal_documents`: off, the section is hidden from the admin menu and nothing
 * new is written to the facts (SaveLegalDocument refuses), while every post and its facts stay stored,
 * so turning it on again brings everything back.
 *
 * Holds no state, so it is safe to inject anywhere under Octane.
 */
final readonly class LegalDocumentSection
{
    /** The section's content_sections key. */
    public const string KEY = 'legal_documents';

    /** The plan feature that turns the section on (FeatureRegistry). */
    public const string FEATURE = 'sections.legal_documents';

    public function __construct(private Entitlement $entitlement) {}

    /** Whether the current website may use the section now. */
    public function enabled(): bool
    {
        return $this->entitlement->featureEnabled(self::FEATURE);
    }

    /**
     * Whether the section with $key is hidden from the current website: only this section, and only
     * while it is off. Every screen that lists, opens or counts a section asks this with the section's
     * key, and treats a hidden one as a section the website does not have.
     */
    public function hides(string $key): bool
    {
        return $key === self::KEY && ! $this->enabled();
    }
}
