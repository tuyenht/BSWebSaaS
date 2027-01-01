<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Models\SiteChromeVersion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * «Các bản trước» of the current website's header and footer: record one, list them, read one. The newest
 * KEEP stay. Nothing here changes what the website shows, and whoever calls it has asked for the
 * permission of the header and footer screen.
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
     * @param  Carbon|null  $savedAt  when that content was saved; now when it never was
     */
    public function record(array $header, array $footer, ?int $savedBy, ?Carbon $savedAt = null): SiteChromeVersion
    {
        return DB::transaction(function () use ($header, $footer, $savedBy, $savedAt): SiteChromeVersion {
            $version = SiteChromeVersion::query()->create([
                // an empty array would be written as a list
                'header' => $header === [] ? new stdClass : $header,
                'footer' => $footer === [] ? new stdClass : $footer,
                'saved_by' => $savedBy,
                'saved_at' => $savedAt ?? now(),
            ]);
            SiteChromeVersion::query()
                ->whereNotIn('id', SiteChromeVersion::query()->select('id')->orderByDesc('id')->limit(self::KEEP))
                ->delete();

            return $version;
        });
    }

    /**
     * The versions kept, the last one recorded first, each with who saved it; without their content.
     *
     * @return Collection<int, SiteChromeVersion>
     */
    public function latest(): Collection
    {
        return SiteChromeVersion::query()->with('savedBy:id,name')->orderByDesc('id')->limit(self::KEEP)
            ->get(['id', 'ulid', 'site_id', 'saved_by', 'saved_at']);
    }

    /** One version of the current website with its content, null when it has none by that ulid. */
    public function find(string $ulid): ?SiteChromeVersion
    {
        return SiteChromeVersion::query()->where('ulid', $ulid)->first();
    }
}
