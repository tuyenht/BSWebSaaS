<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

/**
 * A site's names as its Domains screen lists them, with what counts against the plan: `used` is
 * how many of the customer's own names count there (DomainAllowance: a name and its `www.` spelling
 * once, a stopped name too, and one name kept beside a main name of the site's own not at all),
 * `lost` how many of its names stopped, `primary` the host visitors land on. Whether the site may add
 * a name is allowsOneMore(), never `used` against the limit: a site may use all of it and still add
 * the name it is about to move to.
 */
final readonly class DomainOverview
{
    public int $used;

    /**
     * @param  list<DomainGroup>  $groups
     */
    public function __construct(
        public array $groups,
        private DomainAllowance $allowance,
        public int $lost,
        public ?string $primary,
    ) {
        $this->used = $allowance->used();
    }

    /** Whether the site may add one more name under the plan's $limit, as AttachDomain decides. */
    public function allowsOneMore(int $limit): bool
    {
        return $this->allowance->allowsOneMore($limit);
    }

    /** Whether removing the names that stopped (none is ever the main one) makes room for one more. */
    public function lostMakeRoom(int $limit): bool
    {
        return $this->lost > 0 && $this->allowance->without($this->lost)->allowsOneMore($limit);
    }

    /** Whether visitors land on a name of the site's own. */
    public function runsOnOwn(): bool
    {
        return array_any($this->custom(), fn (DomainGroup $group): bool => $group->primary);
    }

    /**
     * The one name kept beside the site's own main name that only sends visitors on to it, for which
     * the plan asks no place; null when there is none, or none of the others works. While the main name
     * does not point here the others serve the website themselves, so none is only kept.
     */
    public function keptBeside(): ?DomainGroup
    {
        $main = array_find($this->custom(), fn (DomainGroup $group): bool => $group->primary);

        return $main === null || in_array($main->state, ['failing', 'expiring'], true) ? null : $this->working();
    }

    /**
     * The name of its own the site only has to run on to be allowed one more under $limit: it still
     * runs on its platform subdomain and uses exactly what the plan gives.
     */
    public function roomByRunningOn(int $limit): ?DomainGroup
    {
        return ! $this->runsOnOwn() && $this->used === $limit ? $this->working() : null;
    }

    /** The latest added of the site's own names that work and are not the main one. */
    private function working(): ?DomainGroup
    {
        return array_find(array_reverse($this->custom()), fn (DomainGroup $group): bool => ! $group->primary && $group->state === 'active');
    }

    public function find(string $name): ?DomainGroup
    {
        foreach ($this->groups as $group) {
            if (! $group->platform && $group->name === $name) {
                return $group;
            }
        }

        return null;
    }

    /** A certificate is on its way somewhere: the screen looks again shortly. */
    public function pending(): bool
    {
        foreach ($this->groups as $group) {
            if ($group->state === 'issuing') {
                return true;
            }
        }

        return false;
    }

    /** @return list<DomainGroup> */
    public function custom(): array
    {
        return array_values(array_filter($this->groups, fn (DomainGroup $group): bool => ! $group->platform));
    }
}
