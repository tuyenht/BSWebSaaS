<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Jobs\LearnSiteVoice;
use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Admin\Support\Ai\AiVoiceRuns;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Names the website's source posts and starts learning its manner of writing from them (Admin\Jobs\LearnSiteVoice).
 * One at a time per website, AiVoiceRuns::A_DAY a day. A post too short refuses the start, naming it, before any AI
 * is asked. What was learned before stays in use until the new choices are there. A learning on a
 * website with nothing to follow yet switches the voice on. The start leaves an audit line of its own: the job, where nobody is signed in, can name
 * the member alone, never the support staff who acted for them.
 */
final readonly class LearnWebsiteVoice
{
    public function __construct(private AiVoiceRuns $runs, private WebsiteVoiceRow $row, private CurrentSite $site) {}

    /**
     * @param  array<array-key, mixed>  $posts  ulids, as a form sends them
     * @return string the run's ulid: what StopWebsiteVoiceLearning names
     *
     * @throws SettingsChangeRejected
     */
    public function handle(array $posts): string
    {
        Gate::authorize('settings.manage');
        $user = Auth::user();
        if (! $user instanceof User) {
            throw new AuthorizationException;
        }
        $refusal = $this->runs->refusal();
        if ($refusal !== null) {
            throw new SettingsChangeRejected($refusal, AiSiteVoice::KEY);
        }
        $id = (string) Str::ulid();

        $read = 0;
        $this->row->change(function (?array $was) use ($user, $posts, $id, &$read): array {
            if ((AiSiteVoice::run($was)['state'] ?? null) === AiSiteVoice::LEARNING) {
                throw new SettingsChangeRejected('learning', AiSiteVoice::KEY);
            }
            ['named' => $named, 'open' => $open] = $this->runs->choose($user, $posts, AiSiteVoice::sources($was), toLearn: true);
            if ($open === []) {
                throw new SettingsChangeRejected($named === [] ? 'posts_none' : 'post_gone', AiSiteVoice::KEY);
            }
            // with nothing the AI could follow yet, a switch left off by an earlier voice does not hold for this one
            $fresh = AiSiteVoice::notes($was) === [] && AiSiteVoice::learned($was) === null && AiSiteVoice::run($was) === null;
            $this->runs->count();
            $read = count($open);
            LearnSiteVoice::send($this->site->id(), $id);

            return [...['on' => true, 'notes' => [], 'made_at' => null, 'made_by' => null], ...($was ?? []), ...($fresh ? ['on' => true] : []), 'from' => $named, 'run' => [
                'id' => $id, 'state' => AiSiteVoice::LEARNING, 'at' => CarbonImmutable::now()->toIso8601String(), 'by' => $user->id, 'posts' => array_keys($open),
            ]];
        });
        Audit::record('settings.ai_voice.learning_started', ['meta' => ['posts' => $read]]);

        return $id;
    }
}
