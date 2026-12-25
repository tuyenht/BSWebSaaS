<?php

declare(strict_types=1);

namespace App\Modules\Admin\Notifications;

use App\Modules\Admin\Notifications\Concerns\QueuesTenantMail;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Notifications\Channels\SiteDatabaseChannel;
use App\Modules\Notifications\Contracts\ToSiteDatabase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * Security notice: two-step sign-in was just switched off on the account — or, with $turnedOn,
 * just switched on (a new sign-in factor). It goes to the account itself — in the bell AND by
 * mail, and cannot be switched off (NotificationKinds: locked) — so someone who took over a
 * session cannot quietly change how the account signs in without its owner hearing. With $moved
 * it tells that the authenticator app was moved to a new phone (two-step sign-in stays on). All
 * read the one locked kind `security.two_factor_disabled`; switching on reads its `enabled`
 * sentence, a move its `moved` sentence. A passkey added or removed (one more way through step
 * two) reads `passkey_added` / `passkey_removed`, naming the host it works on; one the account had that
 * signs in without the password from now on reads `passkey_alone`, the same way.
 *
 * Queued like the other tenant mails (WithinSite isolation + re-applied mailer); the in-app row is
 * written by the worker inside that same site context. The mail leaves through the platform's outbox
 * only: it is about the account every website shares.
 */
final class TwoFactorDisabledNotification extends Notification implements ShouldQueue, ToSiteDatabase
{
    use Queueable;
    use QueuesTenantMail;

    public int $tries = 3;

    /**
     * The move to a new phone. A plain property with its own default, not a promoted one: a notice
     * queued before this field existed unserializes with false instead of an unset property.
     */
    private bool $moved = false;

    /** A passkey added (true) or removed (false) on $host; null when the notice is not about one. Plain, like $moved. */
    private ?bool $passkeyAdded = null;

    private string $host = '';

    /**
     * The passkey added signs in without the password on $host (Passkey::mayReplacePassword(), its switch on then);
     * with $passkeyAdded null, one the account had does so from now on. Plain, like $moved.
     */
    private bool $passkeyAlone = false;

    /** The passkey is the platform's console's: the worker that writes the mail is on no host. Plain, like $moved. */
    private bool $onConsole = false;

    public function __construct(
        private readonly string $disabledAt,
        private readonly bool $turnedOn = false,
        bool $moved = false,
        ?bool $passkeyAdded = null,
        string $host = '',
        bool $passkeyAlone = false,
        bool $onConsole = false,
    ) {
        $this->moved = $moved;
        $this->passkeyAdded = $passkeyAdded;
        $this->host = $host;
        $this->passkeyAlone = $passkeyAlone;
        $this->onConsole = $onConsole;
    }

    /** Which event this notice tells: 'disabled', 'enabled', 'moved', 'passkey_added', 'passkey_removed' or 'passkey_alone'. */
    private function event(): string
    {
        return match (true) {
            $this->passkeyAdded === true => 'passkey_added',
            $this->passkeyAdded === false => 'passkey_removed',
            $this->passkeyAlone => 'passkey_alone',
            $this->moved => 'moved',
            $this->turnedOn => 'enabled',
            default => 'disabled',
        };
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20];
    }

    public function failed(Throwable $e): void
    {
        Audit::record('auth.2fa.'.$this->event().'_notice_failed', [
            'meta' => ['site_id' => $this->tenantSiteId, 'error' => $e::class],
        ]);
        $this->recordMailFailure($e);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [SiteDatabaseChannel::class, 'mail'];
    }

    public function toSiteDatabase(object $notifiable): array
    {
        $sentence = $this->event() === 'disabled' ? [] : ['sentence' => $this->event()];

        $host = $this->passkeyAdded === null && ! $this->passkeyAlone ? [] : ['host' => $this->host];

        return ['kind' => 'security.two_factor_disabled', 'data' => [...$sentence, 'at' => $this->disabledAt, ...$host]];
    }

    protected function platformOutboxOnly(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->applyPlatformMailer();

        $mail = 'two_factor_'.$this->event();
        $intro = $mail.'_intro';
        if ($this->passkeyAdded === true && $this->passkeyAlone) {
            $intro .= $this->onConsole ? '_first_console' : '_first';
        } elseif ($this->event() === 'passkey_alone' && $this->onConsole) {
            $intro .= '_console';
        }
        // what to do when it was not the member is the same as for a passkey added
        $action = $this->event() === 'passkey_alone' ? 'two_factor_passkey_added_action' : $mail.'_action';

        return (new MailMessage)
            ->subject(__("notifications.mail.{$mail}_subject"))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line(__("notifications.mail.{$intro}", ['at' => $this->disabledAt, 'host' => $this->host]))
            ->line(__("notifications.mail.{$action}"));
    }
}
