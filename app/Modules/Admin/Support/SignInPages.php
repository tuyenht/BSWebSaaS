<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Http\Middleware\RestrictAdminAddress;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;

/**
 * Whether the sign-in pages of this host (sign in, «Quên mật khẩu») open for whoever asks now, so the
 * pages that open regardless (AccountRecoveryPages) send nobody to a page that refuses them. It asks the
 * two rules those pages' routes stand behind: `site.active:paused` and RestrictAdminAddress. A website
 * paused as idle keeps its sign-in pages, and the console, which has no website, always has them.
 *
 * It says something of the website and the network address alone, nothing of any account.
 */
final readonly class SignInPages
{
    /** The website itself is not open (suspended, archived, not ready yet). */
    public const string WEBSITE = 'website';

    /** The website lets its admin be opened from a list of networks, and this one is not on it. */
    public const string NETWORK = 'network';

    public function __construct(
        private CurrentSite $current,
        private Entitlement $entitlement,
        private RestrictAdminAddress $addresses,
    ) {}

    /** Why they are closed, or null when they are open. A closed website comes first: no other network opens it. */
    public function closedBy(): ?string
    {
        if (! $this->current->hasId()) {
            return null;
        }

        return match (true) {
            ! in_array($this->entitlement->siteStatus(), ['active', 'paused'], true) => self::WEBSITE,
            ! $this->addresses->admits(request()) => self::NETWORK,
            default => null,
        };
    }
}
