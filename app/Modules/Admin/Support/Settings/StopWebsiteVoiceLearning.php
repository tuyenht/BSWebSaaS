<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Audit\Facades\Audit;
use Illuminate\Support\Facades\Gate;

/**
 * Ends the learning under way: whatever its call still brings is not written, and what was learned before stays in
 * use. It does not come back as one of the day's starts.
 */
final readonly class StopWebsiteVoiceLearning
{
    public function __construct(private WebsiteVoiceRow $row) {}

    /**
     * @param  string  $run  the ulid of the run on the person's screen: a newer one is left alone
     * @return bool false when that run is no longer under way
     *
     * @throws SettingsChangeRejected
     */
    public function handle(string $run): bool
    {
        Gate::authorize('settings.manage');
        $posts = 0;
        $stopped = $this->row->change(static function (?array $was) use ($run, &$posts): ?array {
            $now = AiSiteVoice::run($was);
            if ($was === null || $now === null || $now['id'] !== $run || $now['state'] !== AiSiteVoice::LEARNING) {
                return null;
            }
            $posts = count($now['posts']);

            return array_diff_key($was, ['run' => true]);
        });
        if ($stopped) {
            Audit::record('settings.ai_voice.learning_stopped', ['meta' => ['posts' => $posts]]);
        }

        return $stopped;
    }
}
