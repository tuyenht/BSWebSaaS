<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Support\SiteWriteLock;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The one road to the row of the website's manner of writing (AiSiteVoice). Every change reads the row anew behind the
 * website's settings lock and gives back all of it, so a save, a delete and a learning that ends at the same moment
 * each see what the other did. No page a visitor sees reads the row, so nothing is purged at the edge.
 */
final readonly class WebsiteVoiceRow
{
    public function __construct(private EdgeCachePause $edge) {}

    /**
     * $change gets the stored value (null: there is no row) and gives the new one, or null to leave everything as it
     * is. It gives up when the lock is not free soon (SettingsWrite); $waits, for a job that keeps nobody waiting: not
     * before it is.
     *
     * @param  Closure(array<array-key, mixed>|null): (array<array-key, mixed>|null)  $change
     * @return bool whether something was written
     *
     * @throws SettingsChangeRejected busy, never when $waits
     */
    public function change(Closure $change, bool $waits = false): bool
    {
        $write = static function () use ($change): bool {
            $row = SiteSetting::query()->where('group_name', AiSiteVoice::GROUP)->where('key', AiSiteVoice::KEY)->lockForUpdate()->first();
            $value = $change($row === null ? null : Cast::arr($row->value));
            if ($value === null) {
                return false;
            }
            SiteSetting::query()->updateOrCreate(['group_name' => AiSiteVoice::GROUP, 'key' => AiSiteVoice::KEY], ['value' => $value]);

            return true;
        };

        return $this->edge->during(static fn (): bool => $waits
            ? DB::transaction(static function () use ($write): bool {
                SiteWriteLock::take();

                return $write();
            })
            : SettingsWrite::run(AiSiteVoice::KEY, $write));
    }
}
