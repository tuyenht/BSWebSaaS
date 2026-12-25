<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Support\Mail\MailSendContext;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Mail\Events\MessageSending;

/**
 * Stamps the tenant's configured reply-to onto an outgoing message so a recipient's reply reaches
 * the CUSTOMER, not the shared platform inbox — even when the mail is sent through the shared SMTP.
 * Read at SEND time from the current site's `email.reply_to` setting (stateless — no Octane reply-to
 * leak, unlike Mail::alwaysReplyTo). No-op off the tenant plane, when unset, or when the message
 * already carries an explicit Reply-To. Registered on Illuminate\Mail\Events\MessageSending.
 *
 * An account mail (a reset or verification link, a sign-in code, an invitation, a notice about the
 * sign-in itself, or about access the platform gave to a website: TenantMailer::applyPlatform()) never
 * carries the website's Reply-To: a member replying to it would quote the link or code to the website's
 * owner, and an owner asking the platform about its notice would write to the website. It carries the
 * platform's, when one is set.
 */
final class SetTenantReplyTo
{
    public function handle(MessageSending $event): void
    {
        // Everything is read at send time, from the container the mail was set up in (as the other
        // mail listeners do): under Octane the listener may be built from another one.
        if (! app(CurrentSite::class)->hasId()) {
            return;
        }

        $cfg = app(MailSendContext::class)->accountMail ? app(PlatformSettings::class)->get('email') : app(SettingsRepository::class)->get('email');
        $replyTo = is_array($cfg) ? ($cfg['reply_to'] ?? null) : null;
        if (! is_string($replyTo) || $replyTo === '') {
            return;
        }

        // An explicit Reply-To already on the message wins (never override a caller's choice).
        if ($event->message->getReplyTo() !== []) {
            return;
        }

        $event->message->replyTo($replyTo);
    }
}
