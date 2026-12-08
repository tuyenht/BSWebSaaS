<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Console;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Command;

/**
 * Operator tool: lift one website's AI pause at once, until the platform console has a screen for it.
 * A website whose AI calls reach the AI and write nothing 5 times in an hour is paused for the rest of
 * that hour (Shared\Ai\AiGateway::pausedFor); after the cause is fixed (a provider outage, a key), the
 * operator lets it call again:
 *
 *   ai:unpause av1.baoson.net --reason="Nhà cung cấp AI đã hoạt động lại"
 *
 * The count starts again from 0. Nothing is charged or refunded. The change is audited with the
 * reason and the minutes the pause still had.
 */
final class AiUnpauseCommand extends Command
{
    #[\Override]
    protected $signature = 'ai:unpause
        {host : Primary hostname of the website}
        {--reason= : Why the pause is lifted (required, up to 500 characters)}';

    #[\Override]
    protected $description = 'Lift a website\'s AI pause (5 failed AI calls in an hour) at once.';

    public function handle(AiGateway $ai, Tenancy $tenancy): int
    {
        $host = Cast::string($this->argument('host'));
        $reason = trim(Cast::string($this->option('reason')));
        if ($reason === '' || mb_strlen($reason) > 500) {
            $this->error('reason_required — add --reason="…" (up to 500 characters): it is the only record of why the pause was lifted.');

            return self::FAILURE;
        }

        $resolved = app(SiteResolver::class)->resolve($host);
        if ($resolved === null) {
            $this->error("No site found for host '{$host}'.");

            return self::FAILURE;
        }

        $task = AiTask::Translate;
        $left = $ai->pausedFor($task, $resolved->siteId);
        if ($left === null) {
            $this->error('The cache store cannot be read now: nothing changed. Try again in a moment.');

            return self::FAILURE;
        }
        $ai->clearPause($task, $resolved->siteId);

        $tenancy->enter($resolved->siteId, static function () use ($resolved, $task, $left, $reason): void {
            Audit::record('provisioning.site.ai_unpaused', [
                'site_id' => $resolved->siteId,
                'actor_label' => 'console',
                'meta' => ['task' => $task->value, 'was_paused_seconds' => $left, 'reason' => $reason],
            ]);
        });

        $this->info($left > 0
            ? "AI on {$host} was paused for ".max(1, (int) ceil($left / 60)).' more minute(s): it can call again now.'
            : "AI on {$host} was not paused: its failure count starts again from 0.");

        return self::SUCCESS;
    }
}
