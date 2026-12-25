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
