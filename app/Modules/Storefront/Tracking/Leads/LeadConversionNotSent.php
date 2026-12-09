<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

use RuntimeException;

/** A lead that one or more tools did not take; it names the tools only (failed_jobs keeps this message). */
final class LeadConversionNotSent extends RuntimeException
{
    /** @param  list<string>  $providers */
    public static function to(array $providers): self
    {
        return new self('A lead was not taken by: '.implode(', ', $providers).'.');
    }
}
