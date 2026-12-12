<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search\Platform;

use App\Modules\Admin\Support\Customers\CustomerDirectory;
use App\Modules\Admin\Support\Customers\CustomerPermissions;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;

/**
 * The customers («Khách hàng»), through CustomerDirectory (the customers screen's own reader: the
 * customer's name, its owner's name and email, its code, its phone), for an operator the customers
 * screen lets in (CustomerPermissions::canView: `platform.tenants.view`, or super_admin). A row opens the
 * customer's page by its ulid; the owner's name and email show under it, as on the customers screen,
 * never in an address.
 */
final readonly class CustomerSource implements PlatformSource
{
    public const string KEY = 'customers';

    public function __construct(
        private CustomerDirectory $directory,
        private CustomerPermissions $permissions,
    ) {}

    public function groups(SearchQuery $q, User $user, int $rows, bool $count): array
    {
        if (! $this->permissions->canView($user)) {
            return [];
        }
        $group = $this->read($q, '', $rows, $count);

        return $group->hits === [] ? [] : [$group];
    }

    public function more(SearchQuery $q, User $user, string $key, ?string $after, int $rows): ?SearchGroup
    {
        if ($key !== self::KEY || ! $this->permissions->canView($user)) {
            return null;
        }

        return $this->read($q, $after ?? '', $rows, true);
    }

    /**
     * @param  positive-int  $rows
     */
    private function read(SearchQuery $q, string $after, int $rows, bool $count): SearchGroup
    {
        $label = Cast::string(__('admin.platform_tenants'));
        $page = $this->directory->matches($q->text, $rows, $after);
        $hits = [];
        foreach ($page['rows'] as $customer) {
            $meta = array_filter([$label, trim(Cast::string($customer->getAttribute('owner_name'))), trim(Cast::string($customer->getAttribute('owner_email')))],
                static fn (string $part): bool => $part !== '');
            $hits[] = new SearchHit($customer->name, route('platform.tenants.show', ['ulid' => $customer->ulid]), implode(' · ', $meta), $customer->status);
        }
        $n = $count ? $this->directory->matchCountUpTo($q->text, AdminSearch::CAP) : 0;

        return new SearchGroup(self::KEY, $label, $hits, $count ? min($n, AdminSearch::CAP) : null, $count && $n > AdminSearch::CAP, false, $page['older']);
    }
}
