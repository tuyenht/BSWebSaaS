<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

/**
 * What a website's own domain names count toward the plan's `custom_domains.max`, the one place that says
 * it (design.md §28):
 *
 *  - a name and its `www.` spelling are one name, whatever their state;
 *  - once the website runs on a name of its own (its primary), ONE of its other names does not count: a
 *    website that changes its name keeps the old one redirecting to the new one;
 *  - one more name may be added while the count WITH it stays within the limit. So a plan of one name lets
 *    a website that runs on its own name add the next one, and refuses a third; a plan of none lets no
 *    name in, also on a website that still holds one.
 *
 * Only adding is ever refused. A website whose primary falls back to the platform's subdomain counts all
 * its names again, and may read over its limit.
 */
final readonly class DomainAllowance
{
    private function __construct(private int $names, private bool $runsOnOwn) {}

    /**
     * @param  array<array-key, mixed>  $names  the website's own hostnames (kind `custom`) => whether it is the primary
     */
    public static function of(array $names): self
    {
        $pairs = array_unique(array_map(static fn (int|string $host): string => DomainName::pairKey((string) $host), array_keys($names)));

        return new self(count($pairs), in_array(true, $names, true));
    }

    /** How many names count toward the limit. */
    public function used(): int
    {
        return self::counted($this->names, $this->runsOnOwn);
    }

    /** Whether the website may add one more name under $limit. */
    public function allowsOneMore(int $limit): bool
    {
        return self::counted($this->names + 1, $this->runsOnOwn) <= $limit;
    }

    /** The same website once $names of its names, none of them the primary, are removed. */
    public function without(int $names): self
    {
        return new self(max(0, $this->names - $names), $this->runsOnOwn);
    }

    /**
     * used() as SQL, an aggregate over one website's rows of `domains` of kind `custom`.
     *
     * @param  literal-string  $hostname  the hostname column
     * @param  literal-string  $isPrimary  the is_primary column
     * @return literal-string
     */
    public static function usedSql(string $hostname, string $isPrimary): string
    {
        $names = 'count(distinct '.DomainName::pairKeySql($hostname).')';

        return "{$names} - case when bool_or({$isPrimary}) and {$names} >= 2 then 1 else 0 end";
    }

    private static function counted(int $names, bool $runsOnOwn): int
    {
        return $runsOnOwn && $names >= 2 ? $names - 1 : $names;
    }
}
