<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Admin\Support\Members\MemberDirectory;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\Entitlement;

/**
 * The site's members («Thành viên»), through MemberDirectory (the members screen's own reader: only the
 * site's members, name without accents, email as typed), for a member with `users.manage` on a site
 * that carries the members module, judged as the members screen judges it (MembershipLock::permits).
 * Their emails are personal data and appear only to holders of that right, as on the members screen,
 * never in an address: a row opens the members screen searching for the member's name.
 */
final readonly class MemberSource implements SearchSource
{
    public const string KEY = 'members';

    public function __construct(
        private MemberDirectory $directory,
        private Entitlement $entitlement,
        private MembershipLock $lock,
    ) {}

    public function groups(SearchContext $ctx, int $rows, bool $count): array
    {
        if (! $this->allowed($ctx)) {
            return [];
        }
        $group = $this->read($ctx, '', $rows, $count);

        return $group->hits === [] ? [] : [$group];
    }

    public function more(SearchContext $ctx, string $key, ?string $after, int $rows): ?SearchGroup
    {
        if ($key !== self::KEY || ! $this->allowed($ctx)) {
            return null;
        }

        return $this->read($ctx, $after ?? '', $rows, true);
    }

    private function allowed(SearchContext $ctx): bool
    {
        // the members screen's own gate (MembershipLock::permits): a platform super_admin who holds a role
        // on the site is judged by that role there, never by the platform bypass
        return in_array('users', $this->entitlement->entitledModuleKeys(), true)
            && $this->lock->permits($ctx->user, $ctx->siteId, 'users.manage');
    }

    /**
     * @param  positive-int  $rows
     */
    private function read(SearchContext $ctx, string $after, int $rows, bool $count): SearchGroup
    {
        $label = Cast::string(__('admin.users'));
        if (! MemberDirectory::searches($ctx->q->text)) {
            return new SearchGroup(self::KEY, $label, []);
        }
        // a cursor that is not one of the site's members reads the first page (MemberDirectory); a row
        // shows the name and email only, so the roles are not read
        $page = $this->directory->page($ctx->q->text, [], $rows, $after, '', withRoles: false, sort: MemberDirectory::SORT_AZ);
        $hits = [];
        foreach ($page['rows'] as $member) {
            /** @var User $member */
            // the members screen searching for the name (it takes no member key in its address): no email in an address
            $hits[] = new SearchHit($member->name, route('admin.users.index', ['q' => mb_substr($member->name, 0, SearchQuery::MAX_LENGTH)]), $label.' · '.$member->email);
        }
        $n = $count ? $this->directory->matchCountUpTo($ctx->q->text, AdminSearch::CAP) : 0;

        return new SearchGroup(self::KEY, $label, $hits, $count ? min($n, AdminSearch::CAP) : null, $count && $n > AdminSearch::CAP, false, $page['older']);
    }
}
