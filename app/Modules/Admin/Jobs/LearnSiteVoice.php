<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Modules\Admin\Support\Ai\AiEntryRights;
use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Admin\Support\Ai\AiVoiceRuns;
use App\Modules\Admin\Support\Ai\AiVoiceSamples;
use App\Modules\Admin\Support\Ai\AiWordQuota;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Admin\Support\Settings\WebsiteVoiceRow;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Messages\SiteNotice;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\Writing\PostWriterException;
use App\Modules\Shared\Ai\Writing\PostWriterFailure;
use App\Modules\Shared\Ai\Writing\VoiceManner;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Learns the website's manner of writing from its source posts (AiSiteVoice), once: LearnWebsiteVoice starts it. No
 * post is touched, and nothing of their words is kept.
 *
 *  - Made for one run: when that was stopped, replaced, closed or went with the manner, the job writes nothing.
 *  - Its parts: a short transaction that asks everything again and reads the posts; the slot (AiGateway::acquire); a
 *    second one that marks the run as asked; the AI call, with no transaction open; a short one that asks the member's
 *    right and the plan once more, with nothing remembered; and a last one, under the website's settings lock, that
 *    records the cost and stores the choices together. A run asks the AI once, however often the job is handed out.
 *  - The two that take the settings lock while the slot is held wait for it no longer than a person's save does
 *    (SettingsWrite::LOCK_TIMEOUT), so that the call and both waits fit in the slot's life (AiGateway::lockSeconds).
 *    Refused before the call, the run is put back; refused after it, the run fails, its cost recorded.
 *  - Free: held and settled with 0 words, the cost recorded all the same. A call that keeps nothing is recorded too
 *    and counts toward the website's pause (AiGateway::failed).
 *  - A post that left the website since the start is left out; one that became too short fails the run, naming it.
 *  - Whatever fails leaves the choices made before in use. The member who started it is told how it ended, by the
 *    bell, unless they stopped it or may no longer manage the settings.
 *  - No free slot: put back for some ten seconds, WAIT_SECONDS at most. A run that is not over after
 *    AiSiteVoice::RUN_SECONDS reads as failed; its job, once handed out, closes it and tells the member.
 *  - $tries is 1: a worker killed in the middle leaves the job to be handed out once more after the connection's
 *    retry_after, which ends in failed().
 */
final class LearnSiteVoice implements ShouldQueue
{
    use Queueable;

    /** The notice's kind (NotificationKinds). */
    public const string KIND = 'system.ai_voice_learned';

    /** How long a run may be put back before it gives up: with the call after it, less than AiSiteVoice::RUN_SECONDS. */
    public const int WAIT_SECONDS = 1500;

    /** The least and the most seconds it is put back for. */
    private const array PUT_BACK_SECONDS = [8, 13];

    public int $tries = 1;

    /** Longer than a slot lasts (AiGateway::lockSeconds), shorter than the connection's retry_after. */
    public int $timeout = 300;

    public bool $failOnTimeout = true;

    /**
     * @param  string  $run  the run's ulid
     * @param  int  $since  when it was started (a Unix time)
     */
    public function __construct(public readonly int $siteId, public readonly string $run, public readonly int $since)
    {
        $this->onConnection(WritePostStep::CONNECTION);
        $this->onQueue(WritePostStep::QUEUE);
        $this->afterCommit();
    }

    /** Queue the run once the caller's transaction commits. */
    public static function send(int $siteId, string $run): void
    {
        self::dispatch($siteId, $run, CarbonImmutable::now()->getTimestamp());
    }

    public function handle(Tenancy $tenancy, AiGateway $ai): void
    {
        $work = $tenancy->enter($this->siteId, fn (): ?array => $this->prepare($ai));
        if ($work === null) {
            return;
        }
        if ($work['why'] !== '') {
            $this->rest($tenancy, $work['why'], $work['post']);

            return;
        }
        $paused = $ai->pausedFor(AiTask::LearnVoice, $this->siteId);
        if ($paused !== null && $paused > 0) {
            $this->rest($tenancy, 'paused');

            return;
        }
        $slot = $paused === null ? null : $ai->acquire(AiTask::LearnVoice, $this->siteId, 'run:'.$this->run);
        if ($slot === null) {
            $this->putBack($tenancy);

            return;
        }
        try {
            $outcome = $this->learn($tenancy, $ai, $slot, $work);
        } finally {
            $slot->release();
        }
        match ($outcome) {
            'busy' => $this->putBack($tenancy),
            'learned' => $this->tell($tenancy, $work['user'], ['count' => count($work['texts'])]),
            'learned_off' => $this->tell($tenancy, $work['user'], ['count' => count($work['texts']), 'sentence' => 'off']),
            // gone: closes one that ran out of time, no other; expired: its hold on the cost had ended
            'gone', 'expired' => $this->rest($tenancy, 'fault'),
            default => $this->rest($tenancy, $outcome),
        };
    }

    /** The worker died, ran out of time, or the run broke outside the call. */
    public function failed(?Throwable $e = null): void
    {
        try {
            $this->rest(app(Tenancy::class), 'fault');
        } catch (Throwable $error) {
            report($error);
        }
    }

    /**
     * What the call needs, read and asked again; `why`: the code of what stops it, with the post it is about; null
     * when nothing is left for this job to end.
     *
     * @return array{why: string, post: string, user: int, limit: int, language: string, texts: list<string>}|null
     */
    private function prepare(AiGateway $ai): ?array
    {
        $run = $this->open(app(AiSiteVoice::class)->stored());
        if ($run === null) {
            return null;
        }
        $work = ['why' => '', 'post' => '', 'user' => $run['by'], 'limit' => 0, 'language' => '', 'texts' => []];
        // asked: the worker that did is gone
        $refusal = $run['asked'] || $run['state'] !== AiSiteVoice::LEARNING ? 'fault' : self::refusal($run['by']);
        if ($refusal !== null) {
            return [...$work, 'why' => $refusal];
        }
        $user = User::query()->whereKey($run['by'])->firstOrFail();
        $language = app(SiteLocale::class)->default();
        $posts = app(AiVoiceSamples::class)->posts($user, $language, $run['posts']);
        foreach ($posts as $ulid => $post) {
            if ($post['words'] < AiSiteVoice::SOURCE_WORDS) {
                return [...$work, 'why' => 'post_short', 'post' => (string) $ulid];
            }
        }

        return [
            ...$work, 'why' => $posts === [] ? 'post_gone' : '', 'limit' => app(AiWordQuota::class)->state($ai->period())['limit'],
            'language' => $language, 'texts' => array_column($posts, 'text'),
        ];
    }

    /**
     * Mark, ask, land: `learned`, `learned_off` while the website's manner is switched off, `gone` when the run no
     * longer takes the choices, `expired` when its cost could no longer be recorded, `busy` to be put back, else the
     * code of the fault.
     *
     * @param  array{user: int, limit: int, language: string, texts: list<string>, ...}  $work
     */
    private function learn(Tenancy $tenancy, AiGateway $ai, AiSlot $slot, array $work): string
    {
        if ($ai->reserve($slot, 0, $work['limit'], $work['user']) !== AiReserve::Held) {
            return 'busy';
        }
        try {
            if (! $tenancy->enter($this->siteId, $this->mark(...))) {
                return 'gone';
            }
        } catch (SettingsChangeRejected) {
            return 'busy';   // the settings are being written
        }
        $slot->begin();
        try {
            $manner = $ai->learnVoice($work['texts'], $work['language'], $slot);
        } catch (Throwable $e) {
            report($e);
            if ($e instanceof PostWriterException && in_array($e->failure, [PostWriterFailure::Off, PostWriterFailure::Refused], true)) {
                return $e->failure === PostWriterFailure::Off ? 'off' : 'fault';   // no call was made
            }
            $this->unkept($tenancy, $ai, $slot, 'failed', $e instanceof PostWriterException ? $e->failure->value : 'no_answer');

            return 'answer';
        }
        try {
            // asked before the transaction that holds the settings lock, which then waits for none of these reads
            $landed = $tenancy->enter($this->siteId, static fn (): ?string => self::refusal($work['user']))
                ?? $tenancy->enter($this->siteId, fn (): string => $this->land($ai, $slot, $manner, count($work['texts']), $work['user']));
        } catch (Throwable $e) {
            report($e);
            $slot->unsettled();
            $this->unkept($tenancy, $ai, $slot, 'failed', 'not_stored');

            return 'fault';
        }
        if (! in_array($landed, ['learned', 'learned_off'], true)) {
            $this->unkept($tenancy, $ai, $slot, 'skipped', $landed);
        }

        return $landed;
    }

    /** Note that the run's one call is about to be made; false when the run no longer waits for it. */
    private function mark(): bool
    {
        return app(WebsiteVoiceRow::class)->change(function (?array $was): ?array {
            $run = $this->current($was);

            return $was === null || $run === null || $run['asked'] ? null : [...$was, 'run' => [...$run, 'asked' => true]];
        });
    }

    /**
     * Record the cost and store the choices in the caller's transaction, both or neither. Of the row nothing else is
     * touched: what a person saved during the call stands.
     *
     * @param  list<VoiceManner>  $manner
     */
    private function land(AiGateway $ai, AiSlot $slot, array $manner, int $posts, int $userId): string
    {
        $outcome = 'gone';
        app(WebsiteVoiceRow::class)->change(function (?array $was) use ($ai, $slot, $manner, $posts, &$outcome): ?array {
            if ($was === null || $this->current($was) === null) {
                return null;
            }
            if ($ai->settle($slot, 'ok', 0) === null) {
                $outcome = 'expired';

                return null;
            }
            $outcome = ($was['on'] ?? null) === true ? 'learned' : 'learned_off';

            return [
                ...array_diff_key($was, ['run' => true]),
                'learned' => ['manner' => array_column($manner, 'value'), 'posts' => $posts, 'at' => CarbonImmutable::now()->toIso8601String()],
            ];
        });
        if (in_array($outcome, ['learned', 'learned_off'], true)) {
            Audit::record('settings.ai_voice.learned', [...self::actor($userId), 'meta' => ['posts' => $posts, 'choices' => count($manner)]]);
        }

        return $outcome;
    }

    /** Why the run may not go on, as a code, with nothing remembered from before; null: it may. */
    private static function refusal(int $userId): ?string
    {
        AiEntryRights::forgetWhatIsRemembered();

        return self::manager($userId) === null ? 'right' : app(AiVoiceRuns::class)->refusal();
    }

    /** The member who started the run, while they may manage the website's settings. */
    private static function manager(int $userId): ?User
    {
        $user = User::query()->whereKey($userId)->first();

        return $user !== null && Gate::forUser($user)->allows('settings.manage') ? $user : null;
    }

    /** Record a call whose choices are not kept: its cost, nothing charged, one more toward the pause. */
    private function unkept(Tenancy $tenancy, AiGateway $ai, AiSlot $slot, string $status, string $code): void
    {
        $ai->failed(AiTask::LearnVoice, $this->siteId);
        try {
            $tenancy->enter($this->siteId, fn (): ?int => $ai->settle($slot, $status, 0, $code));
        } catch (Throwable $e) {
            $slot->unsettled();
            report($e);
        }
    }

    /**
     * The run ended without choices, for the reason $code, one that ran out of time included; nothing when it was
     * ended already. It waits for the settings lock as long as it takes: the slot is free by then.
     */
    private function rest(Tenancy $tenancy, string $code, string $post = ''): void
    {
        $by = $tenancy->enter($this->siteId, function () use ($code, $post): ?int {
            $run = null;
            app(WebsiteVoiceRow::class)->change(function (?array $was) use ($code, $post, &$run): ?array {
                $run = $this->open($was);

                return $was === null || $run === null ? null : [...$was, 'run' => [...$run, 'state' => AiSiteVoice::FAILED, 'reason' => $code, 'post' => $post]];
            }, waits: true);
            if ($run === null) {
                return null;
            }
            Audit::record('settings.ai_voice.learning_failed', [...self::actor($run['by']), 'meta' => ['posts' => count($run['posts'])]]);

            return $run['by'];
        });
        if ($by !== null) {
            $this->tell($tenancy, $by, ['sentence' => 'failed']);
        }
    }

    /**
     * Who an audit line names: the member who started the run, nobody being signed in here.
     *
     * @return array{actor_id: int|null, actor_label: string|null}
     */
    private static function actor(int $userId): array
    {
        $user = User::query()->whereKey($userId)->first(['id', 'email']);

        return ['actor_id' => $user?->id, 'actor_label' => $user?->email];
    }

    /**
     * Tell the member who started it, in a transaction of its own: what was learned stands whatever becomes of the
     * notice.
     *
     * @param  array<string, int|string>  $facts
     */
    private function tell(Tenancy $tenancy, int $userId, array $facts): void
    {
        try {
            $tenancy->enter($this->siteId, static function () use ($userId, $facts): void {
                AiEntryRights::forgetWhatIsRemembered();
                self::manager($userId)?->notify(new SiteNotice(self::KIND, $facts));
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function putBack(Tenancy $tenancy): void
    {
        if (CarbonImmutable::now()->getTimestamp() - $this->since >= self::WAIT_SECONDS) {
            $this->rest($tenancy, 'busy');

            return;
        }
        // a new job rather than release(): a release would count as the one try this job has
        self::dispatch($this->siteId, $this->run, $this->since)->delay(random_int(...self::PUT_BACK_SECONDS));
    }

    /**
     * The run in a stored value while it is this job's and under way.
     *
     * @param  array<array-key, mixed>|null  $stored
     * @return array{id: string, state: string, at: string, by: int, posts: list<string>, asked: bool, reason: string, post: string}|null
     */
    private function current(?array $stored): ?array
    {
        $run = $this->open($stored);

        return ($run['state'] ?? null) === AiSiteVoice::LEARNING ? $run : null;
    }

    /**
     * The run in a stored value while it is this job's and nothing has ended it; one that ran out of time has the
     * state AiSiteVoice::FAILED.
     *
     * @param  array<array-key, mixed>|null  $stored
     * @return array{id: string, state: string, at: string, by: int, posts: list<string>, asked: bool, reason: string, post: string}|null
     */
    private function open(?array $stored): ?array
    {
        $run = AiSiteVoice::run($stored);

        return $run !== null && $run['id'] === $this->run && (Cast::arr($stored['run'] ?? null)['state'] ?? null) === AiSiteVoice::LEARNING ? $run : null;
    }
}
