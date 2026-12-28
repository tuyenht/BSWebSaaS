<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Jobs;

use App\Modules\Tenancy\Actions\CheckDomain;
use App\Modules\Tenancy\Domains\ProbeResults;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * The DNS part of a check by hand, off the request: asks about one site's name (CheckDomain::probe)
 * and leaves the answers for the screen that asked (ProbeResults). It writes no database row and
 * enters no site: the member's own next request writes the outcome, after checking again who they are.
 *
 * On `tracking`, whose workers already wait on nameservers a website chose, so a slow one never holds
 * the mail. One try: a look that broke is told to the screen as "could not be asked" (failed()), and
 * the exception reaches the log like any failed job's. A job whose turn comes after the screen gave
 * up (ProbeResults::WAIT_SECONDS from the press) asks nothing and leaves the same.
 */
final class ProbeDomain implements ShouldQueue
{
    use Queueable;

    public const string QUEUE = 'tracking';

    public int $tries = 1;

    /** Above the DNS time limit of one check (CheckDomain::DNS_BUDGET_SECONDS), below the supervisor's 40 s. */
    public int $timeout = 30;

    public bool $failOnTimeout = true;

    /** @param  int  $pressedAt  when the member pressed (unix time) */
    public function __construct(public int $siteId, public string $host, public string $token, public int $pressedAt)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(CheckDomain $check, ProbeResults $results): void
    {
        // Nobody waits for the answers any more: the worker goes to the next job instead.
        if (now()->getTimestamp() - $this->pressedAt >= ProbeResults::WAIT_SECONDS) {
            $results->keepFailure($this->token, $this->siteId, $this->host);

            return;
        }

        try {
            $probe = $check->probe($this->host, $this->siteId);
        } catch (DomainChangeRejectedException) {
            // Removed since the check began: nothing broke, and there is nothing to write.
            $results->keepFailure($this->token, $this->siteId, $this->host);

            return;
        }

        $results->keep($this->token, $probe);
    }

    public function failed(?Throwable $e): void
    {
        app(ProbeResults::class)->keepFailure($this->token, $this->siteId, $this->host);
    }
}
