<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Support\Customers\CustomerDirectory;
use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Billing\Support\QuoteCatalog;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Domains\HostnameRegistry;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteType;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the «Tạo website» wizard (design 04, section #tao-website) reads and checks. Every table here is
 * platform-wide (D6, no RLS: tenants, sites, domains, plans, site_types, the billing catalog), read with
 * no tenant context, behind the console's own permission. The website itself is created by
 * ProvisionSite, the single path that creates one; this class only says what the steps show and
 * whether an answer can be taken.
 */
final class SiteWizard
{
    /** The longest and shortest temporary address name the wizard takes (the board's subCheck). */
    public const int SUB_MIN = 3;

    public const int SUB_MAX = 40;

    /** How many customers the customer step lists at once (the board's khList). */
    public const int CUSTOMERS = 20;

    /** The longest customer name (as site:provision takes it: tenants.name). */
    public const int NAME_MAX = 255;

    public function __construct(private CustomerDirectory $customers, private SiteLimit $siteLimit) {}

    /** The platform base a new website's temporary address ends in. */
    public static function base(): string
    {
        return Cast::string(config('tenancy.primary_base'));
    }

    /**
     * A temporary address name as typed: the reason it cannot be taken (a lang key and its values),
     * or null when it is free. Its format first (the board's order), then whether the name is kept for
     * the platform or already names a website (any domain row, a website still proving it included).
     *
     * $finishing: the customer of a run that stopped after making its website at this address. That
     * website, still being made (`provisioning`) and its own, does not count as taking the address: the
     * run is finished on it (ProvisionSite re-runs it). Anyone else's, or a live one, still does.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public function subError(string $sub, ?int $finishing = null): ?array
    {
        $sub = mb_strtolower(trim($sub));
        if ($sub === '') {
            return ['admin.psites.wz_err_sub_empty', []];
        }
        if (preg_match('/^[a-z0-9-]+$/', $sub) !== 1) {
            return ['admin.psites.wz_err_sub_chars', []];
        }
        $length = strlen($sub);
        if ($length < self::SUB_MIN || $length > self::SUB_MAX) {
            return ['admin.psites.wz_err_sub_length', []];
        }
        if (str_starts_with($sub, '-') || str_ends_with($sub, '-')) {
            return ['admin.psites.wz_err_sub_dash', []];
        }
        $host = $sub.'.'.self::base();
        // a website still being made keeps its address, even one the platform has kept for itself since
        if (! $this->beingFinished($host, $finishing) && (! DomainName::isPlatformSubdomain($host) || HostnameRegistry::isTaken($host))) {
            return ['admin.psites.wz_err_sub_taken', ['sub' => $sub]];
        }

        return null;
    }

    /** Whether $host is the address of $customer's own website that is still being made. */
    private function beingFinished(string $host, ?int $customer): bool
    {
        $siteId = $customer === null ? null : HostnameRegistry::verifiedSiteId($host);

        return $siteId !== null && Site::query()->whereKey($siteId)->where('tenant_id', $customer)->where('status', 'provisioning')->exists();
    }

    /**
     * The customers the customer step lists: newest first, or those whose name or owner matches the
     * search (CustomerDirectory's search: diacritics and case ignored), each with its plan and how many
     * websites it has.
     *
     * @return list<array{ulid: string, name: string, plan: int|null, sites: int}>
     */
    public function customers(string $search): array
    {
        $search = mb_substr(trim($search), 0, CustomerDirectory::SEARCH_MAX);
        $page = $this->customers->page($search, '', [], self::CUSTOMERS, '', '');
        $rows = [];
        foreach ($page['rows'] as $tenant) {
            $rows[] = [
                'ulid' => $tenant->ulid,
                'name' => $tenant->name,
                'plan' => $tenant->plan_id === null ? null : Cast::int($tenant->plan_id),
                'sites' => Cast::int($tenant->getAttribute('sites_count')),
            ];
        }

        return $rows;
    }

    /**
     * A chosen customer's websites against what its plan allows, counted as ProvisionSite counts them
     * (SiteLimit: every website not soft-deleted, whatever its status, except one paid up or waiting
     * for its first payment).
     *
     * @return array{count: int, max: int}
     */
    public function usage(Tenant $customer): array
    {
        return [
            'count' => $this->siteLimit->counted($customer->id),
            'max' => $this->siteLimit->max($customer->id),
        ];
    }

    /**
     * The plans a new customer may start on (those on sale), in the order customers see them, each with
     * its monthly price a new buyer pays now (the billing catalog's price in force; null when the plan has
     * no price yet), whether it is the free plan, how many websites it allows, and whether the catalog
     * recommends it.
     *
     * @return list<array{id: int, key: string, name: string, price: int|null, free: bool, sites: int, recommended: bool}>
     */
    public function plans(): array
    {
        $plans = Plan::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'key', 'name', 'is_free']);
        if ($plans->isEmpty()) {
            return [];
        }
        $items = DB::table('billing_items')->where('kind', 'plan')->where('is_composition', false)
            ->whereIn('plan_id', $plans->modelKeys())->get(['id', 'plan_id', 'is_recommended']);
        $itemOf = [];
        $recommended = [];
        foreach ($items as $item) {
            $r = (array) $item;
            $itemOf[Cast::int($r['plan_id'])] = Cast::int($r['id']);
            $recommended[Cast::int($r['plan_id'])] = Cast::bool($r['is_recommended']);
        }
        $prices = QuoteCatalog::prices(array_values($itemOf), CarbonImmutable::now());
        $values = app(PlanChangePreview::class)->values(array_values(array_map(Cast::int(...), $plans->modelKeys())));

        $out = [];
        foreach ($plans as $plan) {
            $item = $itemOf[$plan->id] ?? null;
            $out[] = [
                'id' => $plan->id,
                'key' => $plan->key,
                'name' => $plan->name,
                'price' => $item === null ? null : (isset($prices[$item]) ? $prices[$item]['vnd'] : null),
                'free' => Cast::bool($plan->getAttribute('is_free')),
                'sites' => (int) ($values[$plan->id]['sites.max'] ?? 0),
                'recommended' => $recommended[$plan->id] ?? false,
            ];
        }

        return $out;
    }

    /**
     * The website types the wizard offers: the one ProvisionSite gives every new website (it ships only
     * `corporate`, design.md §15.2).
     *
     * @return list<array{key: string, name: string}>
     */
    public function types(): array
    {
        $type = SiteType::query()->where('key', 'corporate')->first(['id', 'key', 'label']);

        return $type === null ? [] : [['key' => $type->key, 'name' => SiteDirectory::typeName($type) ?? $type->key]];
    }

    /**
     * The languages a new website may take as its default: the platform's content languages
     * (config locales.content), each named in its own language.
     *
     * @return array<string, string> code → native name
     */
    public static function languages(): array
    {
        $labels = Cast::arr(config('locales.labels'));
        $out = [];
        foreach (Cast::arr(config('locales.content')) as $code) {
            if (is_string($code) && $code !== '') {
                $out[$code] = is_string($labels[$code] ?? null) ? $labels[$code] : strtoupper($code);
            }
        }

        return $out;
    }
}
