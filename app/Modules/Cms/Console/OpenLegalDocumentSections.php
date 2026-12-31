<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Actions\OpenLegalDocumentSection;
use App\Modules\Tenancy\Context\Tenancy;

/** Creates the «Văn bản» section and its ready-made kinds where they are missing (OpenFeatureSections). */
final class OpenLegalDocumentSections extends OpenFeatureSections
{
    #[\Override]
    protected $signature = 'cms:open-legal-documents'.self::OPTIONS;

    #[\Override]
    protected $description = 'Create the «Văn bản» section and its kinds on websites whose plan includes it (safe to re-run)';

    public function handle(Tenancy $tenancy, OpenLegalDocumentSection $open): int
    {
        return $this->open($tenancy, $open);
    }
}
