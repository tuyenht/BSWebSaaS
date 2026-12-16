<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

/**
 * The outcome of checking a customer's domain (CheckDomain). `status` is one of:
 *
 *   verified         the domain points at the platform and now belongs to this site;
 *   not_pointing     the domain resolves to nothing;
 *   points_elsewhere the domain resolves, but not (only) to the platform's server;
 *   dns_lame         the domain's name servers reply, and none of them serves the name: its DNS
 *                    service is gone or turned off (a definite answer, like not_pointing);
 *   dns_unknown      DNS gave no answer in time: not verified yet, and nothing else changed —
 *                    screens show it as not pointed yet;
 *   needs_proof      it points here, but another site also claims it — the owner proves the
 *                    domain is theirs by publishing the TXT record named here.
 *
 * `evictedSiteIds` lists the sites that lost the domain because this site proved ownership.
 * `twin` is the outcome for the name's other spelling (with or without `www.`) when it was checked
 * along with it. `streak` says whether this check began a live domain's failing streak ('started')
 * or ended one ('ended') — the same news the daily sweep would otherwise have given.
 * `newlyVerified` says this check is the one that verified the spelling (it was waiting before).
 * `httpsRequested` lists the spellings whose certificate the check requested because the name went
 * live (EnableHttps::automatically) — for the caller's trail, like a request by hand.
 */
final readonly class DomainCheck
{
    /**
     * @param  'verified'|'not_pointing'|'points_elsewhere'|'dns_lame'|'dns_unknown'|'needs_proof'  $status
     * @param  list<int>  $evictedSiteIds
     * @param  'started'|'ended'|null  $streak
     * @param  list<string>  $httpsRequested
     */
    public function __construct(
        public string $status,
        public string $txtName,
        public string $txtValue,
        public array $evictedSiteIds = [],
        public ?DomainCheck $twin = null,
        public ?string $streak = null,
        public bool $newlyVerified = false,
        public array $httpsRequested = [],
    ) {}

    public function withTwin(DomainCheck $twin): self
    {
        return new self($this->status, $this->txtName, $this->txtValue, $this->evictedSiteIds, $twin, $this->streak, $this->newlyVerified, $this->httpsRequested);
    }

    /** @param  list<string>  $hostnames */
    public function withHttpsRequested(array $hostnames): self
    {
        return new self($this->status, $this->txtName, $this->txtValue, $this->evictedSiteIds, $this->twin, $this->streak, $this->newlyVerified, $hostnames);
    }

    /** This check verified the name or its other spelling: the name just went live. */
    public function wentLive(): bool
    {
        return $this->newlyVerified || $this->twin?->newlyVerified === true;
    }

    public function verified(): bool
    {
        return $this->status === 'verified';
    }
}
