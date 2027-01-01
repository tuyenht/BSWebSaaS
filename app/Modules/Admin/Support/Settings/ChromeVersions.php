<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Models\SiteChromeVersion;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * «Các bản trước» of the current website's header and footer: record one, list them, read one. The newest
 * KEEP stay. Nothing here changes what the website shows, and whoever calls it has asked for the
 * permission of the header and footer screen. Who saved a version is said by savedByName() alone: the
 * platform's staff are never named to a website.
 */
final class ChromeVersions
{
    /** The versions a website keeps. */
    public const int KEEP = 20;

    /**
     * Keep one version and let go of those beyond KEEP. Called in the save that replaces it, under the
     * website's settings lock (SettingsWrite); a version one person's save lost to another's is recorded
     * the same way, with that person's own values.
     *
     * @param  array<array-key, mixed>  $header  the whole `storefront.header` value, [] when the website had none
     * @param  array<array-key, mixed>  $footer  the whole `storefront.footer` value
     * @param  int|null  $savedBy  the account whose content it is
     * @param  bool|null  $byPlatform  in what capacity they saved it, read at that save: a member of the website
     *                                 (false), the platform's staff, in a support session too (true), or null when neither or not known
     * @param  Carbon|null  $savedAt  when that content was saved; now when it never was
     */
    public function record(array $header, array $footer, ?int $savedBy, ?bool $byPlatform, ?Carbon $savedAt = null): SiteChromeVersion
    {
        return DB::transaction(function () use ($header, $footer, $savedBy, $byPlatform, $savedAt): SiteChromeVersion {
            $version = SiteChromeVersion::query()->create([
                // an empty array would be written as a list
                'header' => $header === [] ? new stdClass : $header,
                'footer' => $footer === [] ? new stdClass : $footer,
                'saved_by' => $savedBy,
                'by_platform' => $byPlatform,
                'saved_at' => $savedAt ?? now(),
            ]);
            SiteChromeVersion::query()
                ->whereNotIn('id', SiteChromeVersion::query()->select('id')->orderByDesc('id')->limit(self::KEEP))
                ->delete();

            return $version;
        });
    }

    /**
     * The versions kept, the last one recorded first, each with who saved it (savedByName()); without their content.
     *
     * @return Collection<int, SiteChromeVersion>
     */
    public function latest(): Collection
    {
        return SiteChromeVersion::query()->with(['savedBy' => SitePersonName::load(app(CurrentSite::class)->id())])->orderByDesc('id')->limit(self::KEEP)
            ->get(['id', 'ulid', 'site_id', 'saved_by', 'by_platform', 'saved_at']);
    }

    /** One version of the current website with its content, null when it has none by that ulid. */
    public function find(string $ulid): ?SiteChromeVersion
    {
        return SiteChromeVersion::query()->where('ulid', $ulid)
            ->with(['savedBy' => SitePersonName::load(app(CurrentSite::class)->id())])->first();
    }

    /**
     * Who saved a version read with latest() or find(), by what they were when they saved it, as the history of
     * a page names them (SitePersonName::ofVersion); null when nobody is known.
     */
    public static function savedByName(SiteChromeVersion $version): ?string
    {
        return $version->saved_by === null ? null : (SitePersonName::ofVersion($version->savedBy, $version->by_platform) ?? SitePersonName::left());
    }
}
