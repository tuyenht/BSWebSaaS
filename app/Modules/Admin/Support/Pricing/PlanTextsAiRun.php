<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Pricing;

use App\Modules\Admin\Support\Ai\AiAttempt;
use App\Modules\Admin\Support\Ai\AiProviderSpend;
use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiTranslationRun;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Billing\Actions\SaveItemText;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiSlot;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Ai\TranslationContext;
use App\Modules\Shared\Ai\TranslationRole;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * «Dịch bằng AI» of the plan names on «Giá & bán hàng»: plans' source texts put in one language by one AI
 * call of the platform itself. It gives the texts back and stores none of them: the screen shows them as
 * «AI dịch · chờ duyệt».
 *
 *  - The call belongs to no website: it is recorded with its tokens and cost through
 *    AiUsageLedger::settlePlatform(), whatever came of it, and counts against no customer's words. An answer
 *    the ledger could not record is not given. The ledger refuses a platform call inside a website, so run()
 *    refuses there before the AI is asked.
 *  - One call per language at a time (the slot's job), and a pause after repeated failures, as for a
 *    website's calls, under the platform's own number (AiGateway::PLATFORM); an operator lifts it with
 *    `ai:unpause --platform`.
 *  - An answer is used for a plan only when every one of its texts came back, as plain text: a plan whose
 *    answer lacks a line is left out whole. A name or «Phù hợp với» past its limit is cut at a word.
 *
 * Holds no state.
 *
 * @phpstan-type Text array{name: string, fit: string, benefits: list<string>}
 */
final readonly class PlanTextsAiRun
{
    public function __construct(private AiGateway $ai, private AiUsageLedger $ledger, private BillingAccess $access) {}

    /** Whether the AI can be asked at all (the provider has a key). */
    public static function available(): bool
    {
        return AiGateway::enabled(AiTask::Translate);
    }

    /**
     * How many of $sources, from the first, go in one call (`bs-ai.translate.max_words`); at least one.
     *
     * @param  list<Text>  $sources
     */
    public static function fits(array $sources): int
    {
        $max = max(1, Cast::int(config('bs-ai.translate.max_words'), 4000));
        $words = 0;
        foreach ($sources as $i => $source) {
            $words += count(preg_split('/\s+/u', implode(' ', self::texts($source)), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            if ($words > $max) {
                return max(1, $i);
            }
        }

        return count($sources);
    }

    /**
     * @param  array<string, Text>  $sources  plan → its source text (a name each)
     * @return array{why: 'done'|'off'|'busy'|'paused'|'failed', texts: array<string, Text>}
     *
     * @throws AuthorizationException without platform.billing.manage
     * @throws LogicException inside a website's context
     */
    public function run(User $actor, array $sources, string $to): array
    {
        if (app(CurrentSite::class)->hasId()) {
            throw new LogicException('An AI call of the platform is never made inside a website.');
        }
        $this->access->authorize($actor);
        if (! self::available()) {
            return ['why' => 'off', 'texts' => []];
        }
        $paused = $this->ai->pausedFor(AiTask::Translate, AiGateway::PLATFORM);
        if ($paused !== 0) {
            return ['why' => $paused === null ? 'busy' : 'paused', 'texts' => []];
        }
        $slot = $this->ai->acquire(AiTask::Translate, AiGateway::PLATFORM, 'plan-texts:'.$to);
        if ($slot === null) {
            return ['why' => 'busy', 'texts' => []];
        }
        try {
            $texts = $this->ask($slot, $sources, $to);
            try {
                $this->record($slot, $actor, $texts !== []);
            } catch (Throwable $e) {
                // a call whose cost is not in the ledger gives nothing: the failure is seen, never a free answer
                report($e);
                $texts = [];
            }
            if ($texts === []) {
                $this->ai->failed(AiTask::Translate, AiGateway::PLATFORM);
            }

            return ['why' => $texts === [] ? 'failed' : 'done', 'texts' => $texts];
        } finally {
            $slot->release();
        }
    }

    /**
     * @param  array<string, Text>  $sources
     * @return array<string, Text> the plans whose every text came back
     */
    private function ask(AiSlot $slot, array $sources, string $to): array
    {
        $texts = [];
        $roles = [];
        foreach ($sources as $source) {
            $roles[count($texts)] = [TranslationRole::Title];
            array_push($texts, ...self::texts($source));
        }
        $slot->begin();
        try {
            $answers = $this->ai->translate($texts, SaveItemText::SOURCE_LOCALE, $to, new TranslationContext('page', roles: $roles), $slot);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $done = [];
        $at = 0;
        foreach ($sources as $plan => $source) {
            $asked = self::texts($source);
            $lines = [];
            foreach ($asked as $i => $text) {
                $line = self::plain($answers[$at + $i] ?? null, $text);
                if ($line !== null) {
                    $lines[] = $line;
                }
            }
            $at += count($asked);
            if (count($lines) !== count($asked)) {
                continue;
            }
            $done[$plan] = [
                'name' => AiTranslationRun::fit((string) array_shift($lines), SaveItemText::SHORT_NAME),
                'fit' => $source['fit'] === '' ? '' : AiTranslationRun::fit((string) array_shift($lines), SaveItemText::SHORT_FIT),
                'benefits' => $lines,
            ];
        }

        return $done;
    }

    /** The attempt, its cost, its channel and its key, in the platform's own part of the AI ledger. */
    private function record(AiSlot $slot, User $actor, bool $ok): void
    {
        $use = $slot->usage;
        $channel = AiGateway::channelOf(AiTask::Translate, $use);
        $cost = AiGateway::costMicroUsd(AiTask::Translate, $use->inputTokens(), $use->outputTokens(), $use->cacheReadTokens(), $use->cacheWriteTokens(), $slot->startedAt(), AiGateway::candidatesOf(AiTask::Translate, $use));
        $this->ledger->settlePlatform(new AiAttempt(
            ulid: Str::upper($slot->attempt()),
            requestUlid: Str::upper($slot->attempt()),
            attempt: 1,
            task: AiTask::Translate->recordedAs(),
            channelId: $channel ?? AiQuotaBook::ENV_CHANNEL,
            keyId: $use->keyId(),
            status: $ok ? 'ok' : 'failed',
            period: $this->ai->period(),
            costMicroUsd: $cost,
            errorCode: $ok ? null : 'no_answer',
            inputTokens: $use->inputTokens(),
            outputTokens: $use->outputTokens(),
            cacheReadTokens: $use->cacheReadTokens(),
            cacheWriteTokens: $use->cacheWriteTokens(),
            latencyMs: $slot->latencyMs(),
            userId: Cast::int($actor->getKey()),
        ));
        AiProviderSpend::recorded($channel, $use->keyId(), $cost);
    }

    /**
     * What is sent for a plan, in order: the name, «Phù hợp với» when there is one, each benefit.
     *
     * @param  Text  $source
     * @return non-empty-list<string>
     */
    private static function texts(array $source): array
    {
        return [$source['name'], ...($source['fit'] === '' ? [] : [$source['fit']]), ...$source['benefits']];
    }

    /** One line of plain text; null for no answer, or markup the source does not have. */
    private static function plain(?string $answer, string $source): ?string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $answer ?? ''));

        return $line === '' || (strip_tags($line) !== $line && strip_tags($source) === $source) ? null : $line;
    }
}
