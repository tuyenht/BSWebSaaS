<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Billing\Support\PaidSitePlans;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Domains\HostnameRegistry;
use App\Modules\Tenancy\Support\SitesMadeToBePaid;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The trial address of a further website, checked as the staff wizard checks it, but for one: the address of the
 * customer's own website that was made to be paid for and never was is free to it, because ordering again at that
 * address goes on with that website. Only what the screen says while typing: the order asks all of it again.
 */
final readonly class NewWebsiteAddress
{
    private const string TAKEN = 'admin.psites.wz_err_sub_taken';

    public function __construct(private SiteWizard $wizard, private CurrentSite $current) {}

    public static function suggested(string $name): string
    {
        return trim(mb_substr(Str::slug(Str::ascii($name)), 0, SiteWizard::SUB_MAX), '-');
    }

    public static function host(string $sub): string
    {
        return mb_strtolower(trim($sub)).'.'.SiteWizard::base();
    }

    /** Why $sub cannot be used, in the reader's language; null when it can. */
    public function error(string $sub): ?string
    {
        $wrong = $this->wizard->subError($sub);
        if ($wrong === null || ($wrong[0] === self::TAKEN && $this->goesOn(self::host($sub)))) {
            return null;
        }

        return match ($wrong[0]) {
            self::TAKEN => Cast::string(__('admin.nw.address_taken')),
            'admin.psites.wz_err_sub_empty' => Cast::string(__('admin.nw.address_empty')),
            default => Cast::string(__($wrong[0], $wrong[1])),
        };
    }

    /** Whether $host is the current customer's own website, made to be paid for and never paid. */
    private function goesOn(string $host): bool
    {
        $siteId = HostnameRegistry::verifiedSiteId($host);
        if ($siteId === null || ! $this->current->hasId() || PaidSitePlans::everPaid($siteId)) {
            return false;
        }
        $row = DB::table('sites as s')->join('sites as here', 'here.tenant_id', '=', 's.tenant_id')
            ->where('here.id', $this->current->id())->where('s.id', $siteId)->whereNull('s.deleted_at')->first(['s.ulid', 's.tenant_id']);

        return $row !== null && Cast::bool(DB::scalar('select exists (select 1 from ('.SitesMadeToBePaid::ulids('?').') m (site) where m.site = ?)',
            [Cast::int($row->tenant_id), Cast::string($row->ulid)]));
    }
}
