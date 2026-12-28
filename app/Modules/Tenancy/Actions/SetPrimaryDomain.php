<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Events\PrimaryDomainMoved;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Support\Facades\DB;

/**
 * Make one of the current site's domains its primary — the address the site is known by
 * (design.md §28). A site has exactly one, and the switch is one transaction, so it never has
 * none or two:
 *
 *  - only a verified domain can be primary, and a customer's own domain only once its HTTPS is
 *    on — the primary is where every visitor is sent, it must answer;
 *  - the previous primary stays attached; it simply stops being the one;
 *  - overPlatformSubdomain() is the same switch made by the platform itself, when the certificate
 *    of a site's own domain comes on while the site still goes by its platform subdomain and that
 *    name (with its other spelling) is the site's only own domain: the default primary is the
 *    customer's own name. A site whose primary is already one of its own domains keeps it, and a
 *    site with more than one own name has its primary chosen by the owner;
 *  - a move from one own name to another one (PrimaryDomainMoved) is told inside the transaction,
 *    so what is noted about it never outlives a change that was undone.
 *
 * Who may manage a site's domains is the caller's check. Runs inside the tenant context.
 */
final readonly class SetPrimaryDomain
{
    public function __construct(
        private CurrentSite $current,
        private SiteResolver $sites,
    ) {}

    /**
     * @throws DomainChangeRejectedException invalid · not_found · not_verified · redirect_only · https_not_on
     */
    public function handle(string $input): Domain
    {
        return $this->switchTo(DomainName::parse($input), onlyOverPlatformSubdomain: false)
            ?? throw new DomainChangeRejectedException('not_found');
    }

    /**
     * Make the name primary only while the site's primary is its platform subdomain, only when the
     * site has no own domain besides this name and its other spelling (attached in any state), and
     * only when the name could be the primary by hand: verified, the spelling that runs, HTTPS on.
     * Read under the same site lock as the switch, so it never overrides a primary the owner chose
     * meanwhile.
     *
     * @return Domain|null the new primary; null when nothing changed
     *
     * @throws DomainChangeRejectedException invalid
     */
    public function overPlatformSubdomain(string $input): ?Domain
    {
        return $this->switchTo(DomainName::parse($input), onlyOverPlatformSubdomain: true);
    }

    /**
     * @throws DomainChangeRejectedException not_found · not_verified · redirect_only · https_not_on
     */
    private function switchTo(string $host, bool $onlyOverPlatformSubdomain): ?Domain
    {
        $siteId = $this->current->id();

        [$domain, $hosts] = DB::transaction(function () use ($host, $siteId, $onlyOverPlatformSubdomain): array {
            Site::query()->whereKey($siteId)->lockForUpdate()->value('id');

            $rows = Domain::query()->where('site_id', $siteId)->get();
            $domain = $rows->firstWhere('hostname', $host);

            if ($onlyOverPlatformSubdomain) {
                $primary = $rows->firstWhere('is_primary', true);
                $pair = [$host, DomainName::sibling($host)];
                $otherOwn = $rows->contains(fn (Domain $row): bool => $row->kind === 'custom' && ! in_array($row->hostname, $pair, true));

                if ($primary?->kind !== 'subdomain' || $otherOwn || $domain === null || $domain->kind !== 'custom'
                    || $domain->verified_at === null || $domain->is_redirect || $domain->ssl_status !== 'active') {
                    return [null, []];
                }
            }

            if ($domain === null) {
                throw new DomainChangeRejectedException('not_found');
            }

            if ($domain->verified_at === null) {
                throw new DomainChangeRejectedException('not_verified');
            }

            // The spelling that only redirects never runs, so it cannot be the site's address.
            if ($domain->is_redirect) {
                throw new DomainChangeRejectedException('redirect_only');
            }

            if ($domain->kind === 'custom' && $domain->ssl_status !== 'active') {
                throw new DomainChangeRejectedException('https_not_on');
            }

            if (! $domain->is_primary) {
                $previous = $rows->firstWhere('is_primary', true);
                // Clear first: the database allows one primary per site at any moment.
                Domain::query()->where('site_id', $siteId)->where('is_primary', true)->update(['is_primary' => false]);
                $domain->forceFill(['is_primary' => true])->save();
                // its other hosts now send visitors to the new primary instead of showing pages
                event(new PublicSiteChanged($siteId));

                if ($previous?->kind === 'custom' && $domain->kind === 'custom'
                    && DomainName::pairKey($previous->hostname) !== DomainName::pairKey($domain->hostname)) {
                    event(new PrimaryDomainMoved($siteId, $previous->hostname, $domain->hostname));
                }
            }

            return [$domain, Cast::strings($rows->pluck('hostname')->all())];
        });

        if ($domain === null) {
            return null;
        }

        $this->sites->forget(...$hosts);

        return $domain;
    }
}
