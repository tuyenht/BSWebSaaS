<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * What learning the website's manner of writing asks before it starts: whether the website may, whether the posts can
 * be learned from, and how often it did today. It costs the customer nothing, so a website starts A_DAY a day at most,
 * the day being that of the AI quota, which no setting of the website moves. A start is counted when it is made:
 * stopping, failing or deleting the manner gives none back, which is why the count is not kept in the row that goes
 * with it.
 * Runs in the website's context. Holds no state.
 *
 * @phpstan-import-type Post from AiVoiceSamples
 */
final readonly class AiVoiceRuns
{
    public const int A_DAY = 5;

    /** Longer than any day lasts, the day's name being in the counter's own. */
    private const int KEPT_SECONDS = 172_800;

    public function __construct(private AiPostDrafts $drafts, private AiVoiceSamples $samples, private SiteLocale $locales, private CurrentSite $site) {}

    /** Why the website may not learn now, as a code: that of AiPostDrafts::siteRefusal(), `off` also for the learning itself. */
    public function refusal(): ?string
    {
        return $this->drafts->siteRefusal() ?? (AiGateway::enabled(AiTask::LearnVoice) ? null : 'off');
    }

    /** How many may still be started today; none while the count cannot be read. */
    public function left(): int
    {
        try {
            $made = RateLimiter::attempts($this->counter());

            return max(0, self::A_DAY - (is_numeric($made) ? (int) $made : 0));
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * One more start today. Called under the website's settings lock, so that two never take the same last one.
     *
     * @throws SettingsChangeRejected day_used; busy when it cannot be counted
     */
    public function count(): void
    {
        try {
            $made = RateLimiter::increment($this->counter(), self::KEPT_SECONDS);
        } catch (Throwable $e) {
            throw new SettingsChangeRejected('busy', AiSiteVoice::KEY, $e);
        }
        if ($made > self::A_DAY) {
            throw new SettingsChangeRejected('day_used', AiSiteVoice::KEY);
        }
    }

    /**
     * The source posts a person names, each once, and those of them that can be read now. A post not named before has
     * to be one the member may learn from, and long enough; one the website named already may have gone since, and is
     * kept until it is taken out. $toLearn: every post that can be read has to be long enough.
     *
     * @param  array<array-key, mixed>  $sent  ulids, as the browser names them
     * @param  list<string>  $had
     * @return array{named: list<string>, open: array<string, Post>}
     *
     * @throws SettingsChangeRejected
     */
    public function choose(User $user, array $sent, array $had, bool $toLearn): array
    {
        $named = [];
        foreach ($sent as $ulid) {
            if (! is_string($ulid) || ! Str::isUlid($ulid)) {
                throw new SettingsChangeRejected('post_gone', AiSiteVoice::KEY);
            }
            $named[$ulid] = $ulid;
        }
        $named = array_values($named);
        if (count($named) > AiSiteVoice::SOURCES) {
            throw new SettingsChangeRejected('posts_too_many', AiSiteVoice::KEY);
        }
        if (! $toLearn && array_diff($named, $had) === []) {
            return ['named' => $named, 'open' => []];   // nothing new to ask about
        }
        $open = $this->samples->posts($user, $this->locales->default(), $named);
        foreach ($named as $ulid) {
            $new = ! in_array($ulid, $had, true);
            $post = $open[$ulid] ?? null;
            if ($post === null) {
                if ($new) {
                    throw new SettingsChangeRejected('post_gone', AiSiteVoice::KEY);
                }
            } elseif (($new || $toLearn) && $post['words'] < AiSiteVoice::SOURCE_WORDS) {
                throw new SettingsChangeRejected('post_short', AiSiteVoice::KEY, post: $post['title']);
            }
        }

        return ['named' => $named, 'open' => $open];
    }

    private function counter(): string
    {
        return 'ai-voice-learn:'.$this->site->id().':'.CarbonImmutable::now(AiQuotaBook::TIMEZONE)->toDateString();
    }
}
