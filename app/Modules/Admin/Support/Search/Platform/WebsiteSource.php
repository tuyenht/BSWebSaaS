<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search\Platform;

use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;

/**
 * The websites («Website»), through SiteDirectory (the websites screen's own reader: the website's
 * name, its customer's name, its code, part of an address with a dot), for an operator the websites
 * screen lets in (SitePermissions::canView: `platform.sites.view`, or super_admin). A row opens the
 * website's page by its ulid, with its address under the name and its status. Only what an index
 * serves is looked up (SiteDirectory::looksUp): a text without three letters or digits in a row finds
 * no website here.
 */
final readonly class WebsiteSource implements PlatformSource
{
    public const string KEY = 'sites';

    /** The word of each website status; the board names the first four, `paused` reads as on the websites screen. Read by the results page and the top bar. */
    public const array STATUS_WORDS = [
        'active' => 'admin.search_page.site_active',
        'provisioning' => 'admin.search_page.site_provisioning',
        'suspended' => 'admin.search_page.site_suspended',
        'archived' => 'admin.search_page.site_archived',
        'paused' => 'admin.psites.status_paused',
    ];

    public function __construct(
        private SiteDirectory $directory,
        private SitePermissions $permissions,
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
        $label = Cast::string(__('admin.platform_sites'));
        $page = $this->directory->matches($q->text, $rows, $after);
        $hits = [];
        foreach ($page['rows'] as $site) {
            $host = trim(Cast::string($site->getAttribute('shown_host')));
            $hits[] = new SearchHit($site->name, route('platform.sites.show', ['ulid' => $site->ulid]), $host === '' ? $label : $label.' · '.$host, $site->status);
        }
        $n = $count ? $this->directory->matchCountUpTo($q->text, AdminSearch::CAP) : 0;

        return new SearchGroup(self::KEY, $label, $hits, $count ? min($n, AdminSearch::CAP) : null, $count && $n > AdminSearch::CAP, false, $page['older']);
    }
}
