<?php

declare(strict_types=1);

namespace App\Modules\Import\Data;

/**
 * One address of an old website and the address on this website it now leads to, as the «Chuyển hướng»
 * file has them: the language (empty: the website's default), the old address (a path, or a full address
 * on one of this website's own names), the new address, and `301` or `302` (empty: 301).
 */
final readonly class ImportedRedirect
{
    public function __construct(
        public string $locale,
        public string $from,
        public string $to,
        public string $code = '',
    ) {}
}
