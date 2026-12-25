<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Site;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Public read surface over the GLOBAL site registry (sites + domains — D6, no RLS): by host for
 * callers that run outside a tenant context and so cannot lean on CurrentSite — e.g. an error
 * page, rendered after Tenancy::enter has already cleared the context — and for the current site
 * inside one. Feature modules use this instead of reaching into Tenancy\Models
 * (app/Modules/README.md). Read-only, and it hands back names, never ids
 * (connectable() and named() alone add the id their caller enters the website with).
 */
final readonly class SiteDirectory
{
    public function __construct(private SiteResolver $sites) {}

    /**
     * The display name of the site that owns $host, or null when the host is not a site domain.
     */
    public function nameForHost(string $host): ?string
    {
        $resolved = $this->sites->resolve($host);

        if ($resolved === null) {
            return null;
        }

        $name = Site::query()->whereKey($resolved->siteId)->value('name');

        return is_string($name) && trim($name) !== '' ? $name : null;
    }

    /**
     * The website an outside application names by its ulid (its MCP address), whatever its status:
     * the caller decides which may connect. Null when there is none or it was removed. host is its
     * primary name, '' while it has none. The id is for the caller's own Tenancy::enter, never shown.
     *
     * @return array{id: int, name: string, status: string, host: string}|null
     */
    public function connectable(string $ulid): ?array
    {
        $site = Site::query()->where('ulid', $ulid)
            ->addSelect(['id', 'name', 'status', 'host' => Domain::query()->select('hostname')
                ->whereColumn('domains.site_id', 'sites.id')->where('is_primary', true)->limit(1)])
            ->first();

        return $site === null ? null : [
            'id' => $site->id,
            'name' => $site->name,
            'status' => $site->status,
            'host' => Cast::string($site->getAttribute('host')),
        ];
    }

    /**
     * The website an operator names on the command line, by its permanent code or a verified hostname.
     * Null when there is none or it was removed. The id is for the caller's own Tenancy::enter.
     *
     * @return array{id: int, name: string}|null
     */
    public function named(string $codeOrHost): ?array
    {
        $given = mb_strtolower(trim($codeOrHost));
        $site = Site::query()->where('code', $given)->first(['id', 'name'])
            ?? Site::query()->find($this->sites->resolve($given)?->siteId, ['id', 'name']);

        return $site === null ? null : ['id' => $site->id, 'name' => $site->name];
    }

    /**
     * The stored name of the current site, exactly as saved ('' when unset) — the staging folder of
     * a presigned upload still nests it, so it is never trimmed or replaced by a display name. Takes
     * the context rather than an id: it reads the current site's own row.
     */
    public function nameOfCurrent(CurrentSite $current): string
    {
        return Cast::string(Site::query()->whereKey($current->id())->value('name'));
    }

    /**
     * The current site's permanent code (sites.code), the first folder of every media key it
     * writes ('' only when the row is gone). Read from the database each time: the model created in
     * this request does not carry it, because the database issues it on insert.
     */
    public function codeOfCurrent(CurrentSite $current): string
    {
        return Cast::string(Site::query()->withTrashed()->whereKey($current->id())->value('code'));
    }

    /**
     * The verified host names of the current site, its primary first: the ones it may be served at.
     *
     * @return list<string>
     */
    public function verifiedHostsOfCurrent(CurrentSite $current): array
    {
        return Cast::strings(Domain::query()->where('site_id', $current->id())->whereNotNull('verified_at')
            ->orderByDesc('is_primary')->orderBy('id')->pluck('hostname')->all());
    }

    /**
     * Whether $segment is the code of a website other than the current one: a live, trashed or
     * removed website (a removed website's code stays reserved and is never issued again).
     */
    public function isCodeOfAnotherSite(CurrentSite $current, string $segment): bool
    {
        return Site::query()->withTrashed()->where('code', $segment)->whereKeyNot($current->id())->exists()
            || DB::table('reserved_site_codes')->where('code', $segment)->where('reason', 'deleted_site')->exists();
    }

    /**
     * Whether $segment is an old media folder (a first folder of keys written before website codes)
     * that the current website does not own: another website's, or a removed website's, which nobody
     * may write under any more. Seeded folders and the single-site collections are open to every
     * website, so they never count.
     */
    public function isOldFolderOfAnotherSite(CurrentSite $current, string $segment): bool
    {
        $folder = DB::table('reserved_site_codes')->where('code', $segment);

        return (clone $folder)->where('reason', 'legacy_key')->exists()
            && ! (clone $folder)->where(fn (Builder $open) => $open
                ->whereIn('reason', ['seed_folder', 'collection'])
                ->orWhere(fn (Builder $mine) => $mine->where('reason', 'legacy_key')->where('site_id', $current->id())))
                ->exists();
    }

    /**
     * Which of these first folders are another website's than $siteId, by the two rules above (a code
     * or an old folder of another website): one statement for all of them, for a caller outside any
     * tenant context.
     *
     * @param  list<string>  $folders
     * @return list<string>
     */
    public function foldersOfOtherSites(int $siteId, array $folders): array
    {
        $rows = DB::select(<<<'SQL'
            select f.folder from json_array_elements_text(?::json) as f(folder)
            where exists (select 1 from sites s where s.code = f.folder and s.id <> ?)
                or exists (select 1 from reserved_site_codes r where r.code = f.folder and r.reason = 'deleted_site')
                or (exists (select 1 from reserved_site_codes r where r.code = f.folder and r.reason = 'legacy_key')
                    and not exists (select 1 from reserved_site_codes r where r.code = f.folder
                        and (r.reason in ('seed_folder', 'collection') or (r.reason = 'legacy_key' and r.site_id = ?))))
            SQL, [json_encode($folders, JSON_THROW_ON_ERROR), $siteId, $siteId]);

        return Cast::strings(array_column($rows, 'folder'));
    }

    /**
     * Every host name of a site (its primary, its platform subdomain and the spellings that only
     * redirect), for a caller outside any tenant context — e.g. a queued purge of the edge cache.
     *
     * @return list<string>
     */
    public function hostsOf(int $siteId): array
    {
        return Cast::strings(Domain::query()->where('site_id', $siteId)->orderBy('id')->pluck('hostname')->all());
    }

    /**
     * Whether $host, with or without «www.», is a verified name of any website here: a removed website's too,
     * for as long as its row stands. A name that only waits counts for nobody, as anyone may enter any name.
     * It says no more than that: whose it is stays unknown to the caller.
     */
    public function isVerifiedHostOfAnySite(string $host): bool
    {
        $bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;

        return Domain::query()->whereIn('hostname', [$bare, 'www.'.$bare])->whereNotNull('verified_at')->exists();
    }

    /**
     * hostsOf for many websites in one query.
     *
     * @param  list<int>  $siteIds
     * @return array<int, list<string>> website id => its host names; a website with none is left out
     */
    public function hostsOfMany(array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }

        $hosts = [];
        foreach (Domain::query()->whereIn('site_id', $siteIds)->orderBy('id')->get(['id', 'site_id', 'hostname']) as $domain) {
            $hosts[$domain->site_id][] = $domain->hostname;
        }

        return $hosts;
    }

    /**
     * The address a running website is read at right now: its primary, and whether that is the
     * customer's own domain (then verified, still pointing here, with HTTPS on) or a platform subdomain.
     * Null for a website that is not open or is gone, and while its own domain is not in service. Read
     * from the database, for a caller outside any tenant context.
     *
     * @return array{host: string, own: bool}|null
     */
    public function addressInService(int $siteId): ?array
    {
        $domain = Domain::query()
            ->where('site_id', $siteId)
            ->where('is_primary', true)
            ->where('is_redirect', false)
            ->where(fn (EloquentBuilder $query) => $query->where('kind', 'subdomain')
                ->orWhere(fn (EloquentBuilder $own) => $own->where('kind', 'custom')->where('ssl_status', 'active')
                    ->whereNotNull('verified_at')->whereNull('failing_since')))
            ->whereIn('site_id', Site::query()->select('id')->whereKey($siteId)->where('status', 'active'))
            ->first(['hostname', 'kind']);

        return $domain === null ? null : ['host' => strtolower($domain->hostname), 'own' => $domain->kind === 'custom'];
    }

    /**
     * Every host name of the site that $host resolves to (SiteResolver: a live name, also one that
     * only redirects), or [] when it resolves to none.
     *
     * @return list<string>
     */
    public function hostsOfSiteWith(string $host): array
    {
        $resolved = $this->sites->resolve($host);

        return $resolved === null ? [] : $this->hostsOf($resolved->siteId);
    }

    /**
     * The website's own verified domains (never the platform subdomain), in one query: the one that is
     * its primary, by the rule it is served on (SiteResolver::primaryOf: verified and not failing), null
     * when there is none; and the others, which send their visitors on to it. Read from the database.
     *
     * @return array{primary: string|null, others: list<string>}
     */
    public function ownDomainsOf(int $siteId): array
    {
        $rows = Domain::query()
            ->where('site_id', $siteId)
            ->where('kind', 'custom')
            ->whereNotNull('verified_at')
            ->orderBy('id')
            ->get(['hostname', 'is_primary', 'failing_since']);
        $primary = $rows->first(static fn (Domain $row): bool => $row->is_primary && $row->failing_since === null);

        return [
            'primary' => $primary !== null ? $primary->hostname : null,
            'others' => Cast::strings($rows->where('is_primary', false)->pluck('hostname')->all()),
        ];
    }

    /**
     * Every host name of the platform — or only of the websites on $planId — handed to $each $size at
     * a time, walked by id (never the whole table at once). A website on the plan is one that carries
     * it or whose customer is on it: what Entitlement reads from it, whichever of the two it reads.
     *
     * @param  Closure(list<string>): void  $each
     */
    public function eachHostChunk(int $size, Closure $each, ?int $planId = null): void
    {
        $query = Domain::query()->select(['id', 'hostname']);
        if ($planId !== null) {
            // Two selects joined by UNION, not one OR across sites and tenants: each half is driven by
            // its own plan index (sites_plan_id_index, tenants_plan_id_index), where the OR would read
            // every website. Both halves keep the soft-delete scope.
            $query->whereIn('site_id', Site::query()->select('sites.id')->where('sites.plan_id', $planId)
                ->union(Site::query()->select('sites.id')
                    ->join('tenants', 'tenants.id', '=', 'sites.tenant_id')
                    ->where('tenants.plan_id', $planId)));
        }

        $query->chunkById($size, static function (Collection $rows) use ($each): void {
            $each(Cast::strings($rows->pluck('hostname')->all()));
        });
    }
}
