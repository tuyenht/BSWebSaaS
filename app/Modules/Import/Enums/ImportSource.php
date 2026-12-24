<?php

declare(strict_types=1);

namespace App\Modules\Import\Enums;

/** How the items were read from the old website (`import_runs.source_kind`). */
enum ImportSource: string
{
    /** WordPress over its REST API. */
    case WpRest = 'wp_rest';

    /** A WordPress export file. */
    case Wxr = 'wxr';

    /** A list typed by hand. */
    case Manual = 'manual';
}
