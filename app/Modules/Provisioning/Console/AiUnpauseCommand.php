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
 * Operator tool: lift the AI pause of one website, or of the platform's own calls (plan names put in
 * another language), at once, until the platform console has a screen for it.
 * A website whose AI calls reach the AI and write nothing 5 times in an hour is paused for the rest of
 * that hour (Shared\Ai\AiGateway::pausedFor); after the cause is fixed (a provider outage, a key), the
 * operator lets it call again; the platform's own calls are paused and let go the same way:
 *
 *   ai:unpause av1.baoson.net --reason="Nhà cung cấp AI đã hoạt động lại"
 *   ai:unpause --platform --reason="Nhà cung cấp AI đã hoạt động lại"
 *
 * The count starts again from 0. Nothing is charged or refunded. The change is audited with the
 * reason and the minutes the pause still had.
 */
final class AiUnpauseCommand extends Command
{
    #[\Override]
    protected $signature = 'ai:unpause
        {host? : Primary hostname of the website}
        {--platform : Lift the pause of the platform\'s own AI calls instead of a website\'s}
        {--reason= : Why the pause is lifted (required, up to 500 characters)}';

    #[\Override]
    protected $description = 'Lift the AI pause of a website or of the platform (5 failed AI calls in an hour) at once.';

    public function handle(AiGateway $ai, Tenancy $tenancy): int
    {
        $host = Cast::string($this->argument('host'));
        $reason = trim(Cast::string($this->option('reason')));
        if ($reason === '' || mb_strlen($reason) > 500) {
            $this->error('reason_required — add --reason="…" (up to 500 characters): it is the only record of why the pause was lifted.');

            return self::FAILURE;
        }

        $platform = $this->option('platform') === true;
        if ($platform === ($host !== '')) {
            $this->error('Name either the website\'s hostname or --platform.');

            return self::FAILURE;
        }

        $resolved = $platform ? null : app(SiteResolver::class)->resolve($host);
        if (! $platform && $resolved === null) {
            $this->error("No site found for host '{$host}'.");

            return self::FAILURE;
        }

        $task = AiTask::Translate;
        $number = $resolved === null ? AiGateway::PLATFORM : $resolved->siteId;
        $left = $ai->pausedFor($task, $number);
        if ($left === null) {
            $this->error('The cache store cannot be read now: nothing changed. Try again in a moment.');

            return self::FAILURE;
        }
        $ai->clearPause($task, $number);

        $meta = ['task' => $task->value, 'was_paused_seconds' => $left, 'reason' => $reason];
        if ($resolved === null) {
            Audit::record('platform.ai.unpaused', ['site_id' => null, 'actor_label' => 'console', 'meta' => $meta]);
        } else {
            $tenancy->enter($resolved->siteId, static function () use ($resolved, $meta): void {
                Audit::record('provisioning.site.ai_unpaused', ['site_id' => $resolved->siteId, 'actor_label' => 'console', 'meta' => $meta]);
            });
        }

        $who = $platform ? 'the platform' : $host;
        $this->info($left > 0
            ? "AI on {$who} was paused for ".max(1, (int) ceil($left / 60)).' more minute(s): it can call again now.'
            : "AI on {$who} was not paused: its failure count starts again from 0.");

        return self::SUCCESS;
    }
}
