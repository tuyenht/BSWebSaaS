<?php

declare(strict_types=1);

namespace App\Modules\Audit\Models;

use App\Modules\Tenancy\Concerns\BelongsToSite;
use LogicException;

/**
 * One audit row as the website it belongs to may read it: the view `site_activity`, which holds only
 * the rows of the transaction's website (none without one) and none of the log's internal columns.
 * The global scope of BelongsToSite names the website in the query as well.
 *
 * Read only: the app's database role may only SELECT from the view, and a model refuses to be saved
 * or deleted. Audit rows are written through the Audit service.
 */
class SiteActivity extends AuditLog
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'site_activity';

    /**
     * @param  array<string, mixed>  $options
     */
    #[\Override]
    public function save(array $options = []): bool
    {
        throw new LogicException('A website\'s activity log is read only.');
    }

    #[\Override]
    public function delete(): ?bool
    {
        throw new LogicException('A website\'s activity log is read only.');
    }
}
