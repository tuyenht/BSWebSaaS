<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/** One thing wrong with the rows: where (`rows.0.cells.2.1.text.vi`), why, and the limit it passed. */
final readonly class RowsProblem
{
    public function __construct(public RowsFault $fault, public string $path, public ?int $limit = null) {}
}
