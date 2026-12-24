<?php

declare(strict_types=1);

namespace App\Modules\Import\Enums;

/** What an old page is written as: a page or a post (`entries.type`). */
enum ImportedKind: string
{
    case Page = 'page';

    case Post = 'post';
}
