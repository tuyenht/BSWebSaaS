<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Staff;

/** One page of the platform's staff list, with every number the screen shows around it. */
final readonly class PlatformStaffPage
{
    /**
     * @param  list<PlatformStaffEntry>  $entries
     * @param  array<string, int>  $tabs  per tab, under the search and the role chosen
     * @param  array<string, int>  $roles  per role, under the search and the tab chosen
     * @param  array<string, int>  $groups  per role, everyone and every open invitation
     * @param  int  $anyRole  under the search and the tab chosen, whatever the role
     * @param  bool  $signInsKnown  false when the last sign-ins could not be read in time
     */
    public function __construct(
        public array $entries,
        public array $tabs,
        public array $roles,
        public array $groups,
        public int $anyRole,
        public int $matching,
        public int $total,
        public int $page,
        public int $pages,
        public bool $signInsKnown,
    ) {}
}
