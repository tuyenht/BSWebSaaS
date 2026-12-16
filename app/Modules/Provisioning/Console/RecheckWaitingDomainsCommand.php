<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Console;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Tenancy\Domains\WaitingDomains;
use Illuminate\Console\Command;

/**
 * The frequent look at the names still waiting to be pointed or proved (design.md §28): a name the
 * owner pointed goes live, and gets HTTPS, without anyone pressing Check. Every 15 minutes for every
 * waiting name; every minute with `--recent` for the names attached in the last hour. The rules live
 * in Tenancy\Domains\WaitingDomains; this runs it and puts each name it verified, each HTTPS request
 * that followed, and each site that lost a name to the proved owner on the sites' audit trails, as a
 * check by hand would. The site that lost a name is told by the admin's listener on
 * DomainNeedsAttention.
 */
final class RecheckWaitingDomainsCommand extends Command
{
    #[\Override]
    protected $signature = 'domains:recheck-waiting
        {--budget= : stop taking new names after this many seconds}
        {--recent : only the names attached in the last hour}';

    #[\Override]
    protected $description = 'Check again the customer domains still waiting to be pointed or proved, and verify the ones that are.';

    public function handle(WaitingDomains $waiting): int
    {
        $budget = $this->option('budget');
        $verified = $waiting->recheck(is_numeric($budget) ? (int) $budget : null, (bool) $this->option('recent'));

        foreach ($verified as $name) {
            Audit::record('tenancy.domain.verified', [
                'site_id' => $name['site_id'],
                'actor_label' => 'system',
                'meta' => ['hostname' => $name['hostname'], 'took_over_from' => count($name['evicted'])],
            ]);

            foreach ($name['evicted'] as $evicted) {
                Audit::record('tenancy.domain.taken_over', [
                    'site_id' => $evicted,
                    'actor_label' => 'system',
                    'meta' => ['hostname' => $name['hostname']],
                ]);
            }

            if ($name['https'] !== []) {
                Audit::record('tenancy.domain.https_requested', [
                    'site_id' => $name['site_id'],
                    'actor_label' => 'system',
                    'meta' => ['hostnames' => $name['https']],
                ]);
            }

            $this->line("verified: {$name['hostname']}");
        }

        $this->info(count($verified).' verified.');

        return self::SUCCESS;
    }
}
