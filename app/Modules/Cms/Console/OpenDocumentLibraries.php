<?php

declare(strict_types=1);

namespace App\Modules\Cms\Console;

use App\Modules\Cms\Actions\OpenDocumentLibrary;
use App\Modules\Tenancy\Context\Tenancy;

/** Creates the «Thư viện tài liệu» section and its category where they are missing (OpenFeatureSections). */
final class OpenDocumentLibraries extends OpenFeatureSections
{
    #[\Override]
    protected $signature = 'cms:open-document-library'.self::OPTIONS;

    #[\Override]
    protected $description = 'Create the «Thư viện tài liệu» section on websites that have its feature (safe to re-run)';

    public function handle(Tenancy $tenancy, OpenDocumentLibrary $open): int
    {
        return $this->open($tenancy, $open);
    }
}
