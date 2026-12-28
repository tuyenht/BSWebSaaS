<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Sites;

use App\Modules\Admin\Notifications\SiteOwnerInvitationNotification;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\OwnerInvites;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use Throwable;

/**
 * Sends the owner account «Tạo website» made its invitation: a set-password link on the new website's
 * admin (its platform subdomain, AdminPlane::accountRoute), valid as long as the owner invitation
 * broker says (OwnerInvites), in a mail queued for that website (SiteOwnerInvitationNotification).
 *
 * Called once the website is made and every transaction of the run has committed; the mail is also
 * marked to leave only after a commit, should a caller ever hold one open. A website is made whether or
 * not its invitation could be handed over, so a failure is reported, recorded in the trail, and answered
 * false for the screen to say so. A mail that fails later, in the queue, is retried and then recorded the
 * same way, and logged in the website's recent mail.
 *
 * The link is made only while the sender's account still has the password this request was signed in
 * with: from an account taken back meanwhile (EmailChangeReversals) none is made. That is recorded in the
 * trail too, and is the one failure thrown on (PasswordReplaced), for the screen to end the request.
 *
 * Lock order: the sender's users row (shared), then the reset token row of the owner's address, as whoever
 * changes an account takes them; the locks of the run that made the website are given back by then.
 */
final readonly class OwnerInvitation
{
    public function __construct(private Tenancy $tenancy, private OwnerInvites $invites) {}

    /**
     * Whether the invitation was handed to the mail queue.
     *
     * @throws PasswordReplaced $actor's account has another password than this request was signed in with; no link is made, nothing is mailed
     */
    public function send(string $siteUlid, string $email, string $locale, User $actor): bool
    {
        $siteId = null;
        try {
            $site = Site::query()->where('ulid', $siteUlid)->firstOrFail(['id', 'name']);
            $siteId = Cast::int($site->getKey());
            $user = User::query()->where('email', $email)->firstOrFail();

            // inside the website: the link's expiry is told in its clock, and the mail is queued for it
            $notification = $this->tenancy->enter($siteId, function () use ($actor, $site, $siteId, $user): SiteOwnerInvitationNotification {
                $actor->shareUnderSamePassword();
                $token = $this->invites->broker()->createToken($user);
                $url = AdminPlane::accountRoute('password.reset', [
                    'token' => $token,
                    'email' => $user->getEmailForPasswordReset(),
                    'invite' => 1,
                ], $siteId);
                $expiresAt = $this->invites->expiresAt();
                $expiresOn = app(SiteTime::class)->forDisplay($expiresAt)?->format('d/m/Y H:i') ?? '';

                return (new SiteOwnerInvitationNotification($url, $site->name, $expiresOn))->validUntil($expiresAt)->forCurrentSite();
            });

            $user->notify($notification->locale(self::mailLocale($locale))->afterCommit());

            return true;
        } catch (PasswordReplaced $e) {
            $this->recordFailure($siteId, $actor, $e);

            throw $e;
        } catch (Throwable $e) {
            report($e);
            $this->recordFailure($siteId, $actor, $e);

            return false;
        }
    }

    /** Called once the transaction that made the link is over, so the row is not undone with it. */
    private function recordFailure(?int $siteId, User $actor, Throwable $e): void
    {
        Audit::record('provisioning.site.owner_invite_failed', [
            'site_id' => $siteId,
            'actor_id' => Cast::int($actor->getKey()),
            'meta' => ['error' => $e::class],
        ]);
    }

    /** The website's language when the admin speaks it, else the admin's own fallback. */
    private static function mailLocale(string $locale): string
    {
        return preg_match('/^[a-z]{2}$/', $locale) === 1 && is_file(lang_path($locale.'.json'))
            ? $locale
            : Cast::string(config('app.fallback_locale'), 'vi');
    }
}
