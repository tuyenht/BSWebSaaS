<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Tenancy\Events\DomainMadePrimary;

/**
 * Puts a primary domain the platform chose on its own on the site's trail, as the system — the same
 * entry a primary chosen by hand leaves (design.md §28).
 */
final class NoteAutomaticPrimaryDomain
{
    public function handle(DomainMadePrimary $event): void
    {
        Audit::record('tenancy.domain.primary_changed', [
            'site_id' => $event->siteId,
            'actor_label' => 'system',
            'meta' => ['hostname' => $event->hostname],
        ]);
    }
}
