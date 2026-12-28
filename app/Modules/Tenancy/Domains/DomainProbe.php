<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

/**
 * What DNS says about one spelling of a site's domain, gathered by CheckDomain::probe() before any
 * transaction opens, so no row lock — and, for a caller that enters the site itself, no tenant
 * transaction — is held across the lookups. CheckDomain::apply() writes it inside the site.
 *
 * `pointing` is null when the name points at the platform, else the reason it does not
 * (not_pointing · points_elsewhere · dns_lame), or dns_unknown when DNS gave no answer; `proved` says the
 * site's TXT record for this hostname is
 * published. `seen` is how the row stood when it was read for the probe (which row, verified,
 * failing, last checked): a write that finds it different knows someone else checked the name
 * meanwhile, or that it was removed and added again. It names a row id, so it stays on the server.
 * `twin` is the other spelling, when the check will need it.
 */
final readonly class DomainProbe
{
    /** @param  'not_pointing'|'points_elsewhere'|'dns_lame'|'dns_unknown'|null  $pointing */
    public function __construct(
        public int $siteId,
        public string $host,
        public string $txtName,
        public string $txtValue,
        public ?string $pointing,
        public bool $proved,
        public string $seen,
        public ?DomainProbe $twin = null,
    ) {}

    public function withTwin(DomainProbe $twin): self
    {
        return new self($this->siteId, $this->host, $this->txtName, $this->txtValue, $this->pointing, $this->proved, $this->seen, $twin);
    }
}
