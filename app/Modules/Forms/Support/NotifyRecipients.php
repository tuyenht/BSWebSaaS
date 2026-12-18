<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\TrialRules;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Who a form's lead notices may go to. On the free trial (TrialRules::isTrial()) only a verified email of
 * a member of the website (an account holding a role on it), so the platform's shared mailbox never mails
 * a stranger for a website anyone can open for free. Every other plan takes any well-formed address.
 */
final readonly class NotifyRecipients
{
    public function __construct(
        private TrialRules $trial,
        private CurrentSite $current,
    ) {}

    /**
     * The first of $emails the current website may not send its lead notices to, or null when it may
     * send to all of them. One query on a paid plan (none for an empty list), two on the trial.
     *
     * @param  list<string>  $emails
     */
    public function firstRefused(array $emails): ?string
    {
        if ($emails === [] || ! $this->trial->isTrial()) {
            return null;
        }
        $siteId = $this->current->id();

        // users.email is citext: an address matches whatever its case
        $members = Cast::strings(User::query()
            ->whereIn('email', $emails)
            ->whereNotNull('email_verified_at')
            ->whereExists(fn (QueryBuilder $m): QueryBuilder => $m->selectRaw('1')
                ->from('model_has_roles')
                ->whereColumn('model_has_roles.model_id', 'users.id')
                ->where('model_has_roles.model_type', User::class)
                ->where('model_has_roles.site_id', $siteId))
            ->pluck('email')
            ->all());
        // ASCII case only: an address the database matched through a wider case folding is still refused
        $allowed = array_flip(array_map(strtolower(...), $members));
        foreach ($emails as $email) {
            if (! isset($allowed[strtolower($email)])) {
                return $email;
            }
        }

        return null;
    }
}
