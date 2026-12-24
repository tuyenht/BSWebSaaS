<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck;

use App\Modules\Shared\Contracts\BotChallenge;
use Throwable;

/**
 * Runs the background bot check on a form post or a sign-in and counts how it ended. It decides nothing: the
 * caller goes on the same whatever comes back, and no fault here (the check, the counters' store) reaches it.
 * A store that is down is reported once per request.
 */
final readonly class BotCheckGauge
{
    public function __construct(private BotChallenge $challenge, private BotCheckCounts $counts) {}

    /**
     * @param  string|null  $page  the page's name in the counters, when it is not the scope's own
     * @param  bool  $turnstilePassed  whether Turnstile was asked and passed the same post
     */
    public function observe(
        BotCheckScope $scope,
        ?int $website,
        string $form,
        mixed $payload,
        ?string $userAgent,
        ?string $page = null,
        bool $turnstilePassed = false,
    ): ?BotCheckResult {
        try {
            $result = $this->challenge->verify($scope, $website, $form, $payload);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if ($result === null) {
            return null;
        }

        $counters = [$result->outcome->value];
        if ($result->waiting) {
            $counters[] = 'waiting';
        }
        if ($turnstilePassed && $result->outcome !== BotCheckOutcome::Verified) {
            $counters[] = 'turnstile_only';
        }
        if ($result->solveMs !== null) {
            $device = preg_match('/Mobi|Android|iPhone|iPad|iPod/i', (string) $userAgent) === 1 ? 'phone' : 'desktop';
            $counters[] = 'time_'.$device.'_'.BotCheckCounts::band($result->solveMs);
        }
        $this->add($website, $page ?? $scope->value, $counters, quiet: $result->outcome === BotCheckOutcome::StoreError);

        return $result;
    }

    /** The sign-in $result was found on had the right password: counted apart, as a real person's. */
    public function passed(BotCheckResult $result, ?int $website): void
    {
        $counters = ['passed'];
        if (! in_array($result->outcome, [BotCheckOutcome::Verified, BotCheckOutcome::StoreError], true)) {
            $counters[] = 'passed_unverified';
        }
        if ($result->waiting) {
            $counters[] = 'passed_waiting';
        }
        $this->add($website, BotCheckScope::Login->value, $counters, quiet: $result->outcome === BotCheckOutcome::StoreError);
    }

    public function issued(BotCheckScope $scope, ?int $website): void
    {
        $this->add($website, $scope->value, ['issued']);
    }

    /**
     * @param  list<string>  $counters
     * @param  bool  $quiet  the same store already failed in this request, and was reported then
     */
    private function add(?int $website, string $page, array $counters, bool $quiet = false): void
    {
        try {
            $this->counts->add($website, $page, $counters);
        } catch (Throwable $e) {
            if (! $quiet) {
                report($e);
            }
        }
    }
}
