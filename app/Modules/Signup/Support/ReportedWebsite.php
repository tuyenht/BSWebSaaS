<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

/** A website that can be reported (AbuseReports::website()): looked up, never as the address was typed. */
final readonly class ReportedWebsite
{
    public function __construct(
        public int $siteId,
        public string $host,
        public string $url,
    ) {}
}
