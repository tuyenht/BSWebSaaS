<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\Gate;

/**
 * Deletes the website's manner of writing (AiSiteVoice): the row goes, the notes, the names of the source posts
 * and what was learned from them with it, and a learning under way ends: it finds no row to write to. The posts written so far stay as they are; a draft still being written goes on without the notes. Leaves
 * an audit row, none when there was nothing to delete.
 */
final readonly class DeleteWebsiteVoice
{
    public function __construct(private EdgeCachePause $edge) {}

    /** @throws SettingsChangeRejected */
    public function handle(): void
    {
        Gate::authorize('settings.manage');

        // no page a visitor sees reads it, so nothing is purged at the edge
        $gone = $this->edge->during(static fn (): bool => SettingsWrite::run(AiSiteVoice::KEY, static function (): bool {
            $row = SiteSetting::query()->where('group_name', AiSiteVoice::GROUP)->where('key', AiSiteVoice::KEY)->lockForUpdate()->first();

            return $row !== null && $row->delete() === true;
        }));

        if ($gone) {
            Audit::record('settings.ai_voice.deleted');
        }
    }
}
