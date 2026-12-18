<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\TrialRules;
use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;

/**
 * Who a form's lead notices may go to. On the free trial (TrialRules::isTrial()) only a verified email of
 * a member of the website (an account holding a role on it), so the platform's shared mailbox never mails
 * a stranger for a website anyone can open for free. Every other plan takes any well-formed address.
 *
 * Checked twice: when a form's addresses are saved (SaveForm, the «Biểu mẫu» editor: firstRefused()), and
 * again when a lead notice is sent (narrow(), from the notice's shouldSend() in the worker, inside the
 * website), so an address stored before the rule, or a member who has left since, gets nothing, and a
 * website that moved to the trial after the notice was queued is read at send time.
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

        return $this->members($emails)['refused'][0] ?? null;
    }

    /**
     * The ones of $emails the current website may send its lead notices to, in their order: all of them on
     * a paid plan, only verified emails of its members on the trial (narrow()'s rule, for a notice that
     * failed to record only the addresses it was going to).
     *
     * @param  list<string>  $emails
     * @return list<string>
     */
    public function allowed(array $emails): array
    {
        if ($emails === [] || ! $this->trial->isTrial()) {
            return $emails;
        }

        return $this->members($emails)['allowed'];
    }

    /**
     * Narrows a lead notice's mail addresses ($notifiable's on-demand `mail` route) to the ones the current
     * website may send to, as firstRefused() decides; false when none is left, so nothing is sent. Every
     * other plan keeps the route as it is. A notifiable that is not an on-demand one is refused on the
     * trial: its addresses could not be narrowed. Without a website (no CurrentSite) nothing is sent: the
     * plan cannot be read, and a lead notice always runs inside its website (WithinSite).
     */
    public function narrow(object $notifiable): bool
    {
        if (! $this->current->hasId()) {
            return false;
        }
        if (! $this->trial->isTrial()) {
            return true;
        }
        if (! $notifiable instanceof AnonymousNotifiable) {
            return false;
        }
        $route = $notifiable->routeNotificationFor('mail');
        $emails = Cast::strings(is_string($route) ? [$route] : (is_array($route) ? array_values($route) : []));
        $allowed = $this->members($emails)['allowed'];
        if ($allowed !== $emails) {
            $notifiable->route('mail', $allowed);
        }

        return $allowed !== [];
    }

    /**
     * Runs a lead notice's send check ($check, narrow() among it) inside website $siteId, the one the notice
     * was built for: as it stands when that website is the current one (the worker, under WithinSite),
     * entering it when there is none (a send made at once, after the request's transaction has closed the
     * website). False for a notice of no website, or with another website current: nothing is sent. Nor is
     * a website entered inside a transaction someone else opened: its setting would outlive the savepoint.
     *
     * @param  Closure(): bool  $check
     */
    public function within(?int $siteId, Closure $check): bool
    {
        if ($siteId === null) {
            return false;
        }
        if ($this->current->hasId()) {
            return $this->current->id() === $siteId && $check();
        }
        if (DB::transactionLevel() > 0) {
            return false;
        }

        return (bool) app(Tenancy::class)->enter($siteId, $check);
    }

    /**
     * $emails split, in their order, into verified emails of the current website's members and the rest (the
     * trial's rule; the caller has checked the website is on the trial).
     *
     * @param  list<string>  $emails
     * @return array{allowed: list<string>, refused: list<string>}
     */
    private function members(array $emails): array
    {
        if ($emails === []) {
            return ['allowed' => [], 'refused' => []];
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
        $members = array_flip(array_map(strtolower(...), $members));
        $sorted = ['allowed' => [], 'refused' => []];
        foreach ($emails as $email) {
            $sorted[isset($members[strtolower($email)]) ? 'allowed' : 'refused'][] = $email;
        }

        return $sorted;
    }
}
