<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

/**
 * The names of the running totals (site_counters) of what a website's content takes, in bytes. Each
 * module counts its own: Cms the pages and posts, Catalog the products, Forms the leads and the files
 * sent with them. The names live here so that Media, which adds them to the library's own total for
 * the plan's storage (MediaStorage::usage()), reads them without depending on any of those modules.
 */
final class ContentBytes
{
    /** Pages and posts, their languages and legal document details (Cms, EntryBytes). */
    public const string ENTRIES = 'entries.bytes';

    /** Products and their languages (Catalog, ProductBytes). */
    public const string PRODUCTS = 'products.bytes';

    /** Leads and the files kept with them (Forms, LeadBytes). */
    public const string LEADS = 'leads.bytes';

    /** @var list<string> */
    public const array METRICS = [self::ENTRIES, self::PRODUCTS, self::LEADS];
}
