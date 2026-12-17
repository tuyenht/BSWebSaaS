<?php

declare(strict_types=1);

namespace App\Modules\Forms\Notifications;

use App\Modules\Forms\Models\Form;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * How many «new lead» emails one website's owner gets in an hour
 * (`forms.lead_ceilings.owner_mails_per_site_per_hour`). A flood of leads (a bot on a domain with no
 * bot check, rotating its addresses) would otherwise fill the owner's inbox and spend the
 * platform's mail quota. Past the ceiling the lead is still kept, listed in «Khách liên hệ» and
 * shown in the bell; only its email is held back. Counted per website (`site_id` of the form's
 * row), so one website's flood never mutes another's.
 */
final class LeadMailCeiling
{
    /**
     * Takes one email slot of the form's website for this hour; false once the hour's slots are used.
     * A counter store that fails never lets the email through unchecked: the fault is reported and
     * the email held back, while the lead itself is kept (it is already saved in this request).
     */
    public static function take(Form $form): bool
    {
        $max = Cast::int(config('forms.lead_ceilings.owner_mails_per_site_per_hour'));

        try {
            return RateLimiter::hit('lead-owner-mail:'.Cast::int($form->site_id), 3600) <= $max;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
