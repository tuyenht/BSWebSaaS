<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use RuntimeException;

/** Rows that cannot be saved, with everything wrong in them: the screen says each in its own words. */
final class RowsRejected extends RuntimeException
{
    /** @param  non-empty-list<RowsProblem>  $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct("{$problems[0]->path}: {$problems[0]->fault->plain()}");
    }

    /** The same with each place named after the part it is in: `rows.0` of the footer is `footer.rows.0`. */
    public function under(string $part): self
    {
        return new self(array_map(static fn (RowsProblem $problem): RowsProblem => new RowsProblem($problem->fault, "{$part}.{$problem->path}", $problem->limit), $this->problems));
    }
}
