<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use Carbon\CarbonInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Which websites have something for an every-minute sweep to do, asked in one read, so the sweep opens a
 * transaction only for those. The answer comes from the database function sites_with_due_content(), the
 * one place allowed to look across websites for it: it returns website ids and nothing else. What is due
 * inside a website is still read under that website's own context (Tenancy::enter).
 */
final readonly class DueSites
{
    /** A scheduled post or page whose publish time has come. */
    public const string ENTRIES_PUBLISH = 'entries_publish';

    /** A live post or page whose end time has come. */
    public const string ENTRIES_UNPUBLISH = 'entries_unpublish';

    /** A live product whose end time has come. */
    public const string PRODUCTS_UNPUBLISH = 'products_unpublish';

    public function __construct(private DatabaseManager $db) {}

    /**
     * @param  self::*  $what
     * @return list<int> website ids, in id order
     */
    public function ids(string $what, CarbonInterface $at): array
    {
        $ids = [];
        foreach ($this->db->connection()->select('select public.sites_with_due_content(?, ?::timestamptz) as id', [$what, $at->avoidMutation()->utc()->format('Y-m-d H:i:s.uP')]) as $row) {
            if ($row instanceof \stdClass && is_numeric($row->id)) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }
}
