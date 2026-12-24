<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Notifications\PausedSiteNotification;
use App\Modules\Billing\Events\IdleSitesPaused;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Queues one mail to the customer's owner for each website the idle pass paused. Two reads for the whole
 * batch, whatever its size; a customer with no owner gets none. A mail that cannot be queued is reported
 * and the others still go.
 *
 * The mails share their queue and outbox with sign-in codes and reset links, so a large run is spread out:
 * PER_MINUTE a minute, counted over the whole run, the last ones at the end of the same UTC day.
 */
final readonly class MailPausedSiteOwners
{
    private const int PER_MINUTE = 10;

    public function handle(IdleSitesPaused $event): void
    {
        $sites = DB::table('sites as s')
            ->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->whereIn('s.id', $event->siteIds)
            ->whereNotNull('t.owner_user_id')
            ->orderBy('s.id')
            ->get(['s.id', 's.name', 't.owner_user_id']);
        $owners = User::query()->whereKey($sites->pluck('owner_user_id')->unique()->values()->all())
            ->get(['id', 'name', 'email', 'preferences'])->keyBy('id');
        $now = CarbonImmutable::now('UTC');
        $latest = $now->endOfDay()->subMinutes(15)->max($now);
        $place = $event->before;

        foreach ($sites as $site) {
            $owner = $owners->get(Cast::int($site->owner_user_id));
            if (! $owner instanceof User) {
                continue;
            }
            $siteId = Cast::int($site->id);
            try {
                $mail = new PausedSiteNotification($siteId, $owner->name, Cast::string($site->name), $event->days, $event->at->format('U.u'));
                $due = $now->addSeconds(intdiv($place++ * 60, self::PER_MINUTE))->min($latest);
                $owner->notify($mail->locale(self::locale($owner))->delay($due));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** The owner's saved language when the platform has it, else the platform's default. */
    private static function locale(User $owner): string
    {
        $saved = Cast::string($owner->preferences['locale'] ?? null);

        return preg_match('/^[a-z]{2}$/', $saved) === 1 && is_file(lang_path($saved.'.json'))
            ? $saved
            : Cast::string(config('app.fallback_locale'), 'vi');
    }
}
