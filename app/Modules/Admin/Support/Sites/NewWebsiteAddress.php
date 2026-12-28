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

    /**
     * Why $sub cannot be used, in the reader's language, or null when it can; and the name of the customer's own
     * website that ordering at it goes on with, or null when it makes a new one.
     *
     * @return array{error: string|null, website: string|null}
     */
    public function check(string $sub): array
    {
        $wrong = $this->wizard->subError($sub);
        $website = $wrong !== null && $wrong[0] === self::TAKEN ? $this->goesOn(self::host($sub)) : null;

        return ['website' => $website, 'error' => match (true) {
            $wrong === null, $website !== null => null,
            $wrong[0] === self::TAKEN => Cast::string(__('admin.nw.address_taken')),
            $wrong[0] === 'admin.psites.wz_err_sub_empty' => Cast::string(__('admin.nw.address_empty')),
            default => Cast::string(__($wrong[0], $wrong[1])),
        }];
    }

    /** The name of the website at $host when it is the current customer's own, made to be paid for, never paid and not stopped by staff. */
    private function goesOn(string $host): ?string
    {
        $siteId = HostnameRegistry::verifiedSiteId($host);
        if ($siteId === null || ! $this->current->hasId() || PaidSitePlans::everPaid($siteId)) {
            return null;
        }
        $row = DB::table('sites as s')->join('sites as here', 'here.tenant_id', '=', 's.tenant_id')
            ->where('here.id', $this->current->id())->where('s.id', $siteId)->whereNull('s.deleted_at')
            ->whereIn('s.status', SitesMadeToBePaid::PAYABLE)->first(['s.ulid', 's.name', 's.tenant_id']);
        $goesOn = $row !== null && Cast::bool(DB::scalar('select exists (select 1 from ('.SitesMadeToBePaid::ulids('?').') m (site) where m.site = ?)',
            [Cast::int($row->tenant_id), Cast::string($row->ulid)]));

        return $goesOn ? Cast::string($row->name) : null;
    }
}
