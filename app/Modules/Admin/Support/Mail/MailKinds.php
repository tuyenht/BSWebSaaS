<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use App\Modules\Admin\Notifications\AiTopupDoneNotification;
use App\Modules\Admin\Notifications\DomainHelpRequestNotification;
use App\Modules\Admin\Notifications\DomainNoticeNotification;
use App\Modules\Admin\Notifications\EmailChangeCodeNotification;
use App\Modules\Admin\Notifications\EmailChangedNotification;
use App\Modules\Admin\Notifications\EmailOtpNotification;
use App\Modules\Admin\Notifications\LeadAcknowledgementNotification;
use App\Modules\Admin\Notifications\MemberInvitationNotification;
use App\Modules\Admin\Notifications\NewWebsiteRequestedNotification;
use App\Modules\Admin\Notifications\OwnerRecoveredNotification;
use App\Modules\Admin\Notifications\PausedSiteNotification;
use App\Modules\Admin\Notifications\PlatformStaffInvitationNotification;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Notifications\ServiceQuoteRequestedNotification;
use App\Modules\Admin\Notifications\SiteExportNotification;
use App\Modules\Admin\Notifications\SiteOwnerInvitationNotification;
use App\Modules\Admin\Notifications\SocialLinkedNotification;
use App\Modules\Admin\Notifications\StorageNearLimitNotification;
use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Admin\Notifications\TrackingHelpRequestNotification;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Notifications\UpgradeRequestedNotification;
use App\Modules\Admin\Notifications\VerifyEmailLinkNotification;
use App\Modules\Forms\Notifications\LeadsHeldNotification;
use App\Modules\Forms\Notifications\NewLeadNotification;

/**
 * The kind of each website mail (`mail_logs.kind`, whose CHECK lists the same codes) and whether the
 * daily limit may hold it back. Security mails (codes, links, warnings about the account) and the
 * contact-form notice are never held: a reset link a day late is worse than a few mails over the
 * limit. Only the ordinary kinds and the bulk mails (PLATFORM_CAPPED) are held. A notification class
 * not listed here is logged as `other` and, like a security mail, never held (a new security mail must not wait a day because nobody
 * listed it yet); tests/Feature/Admin/MailLogTest.php fails on any mail notification left out.
 */
final class MailKinds
{
    /** @var array<class-string, string> notification class => kind */
    public const array KINDS = [
        ResetPasswordLinkNotification::class => 'password_reset',
        // a set-password link too (the new owner's), under the kind the column's CHECK already lists
        SiteOwnerInvitationNotification::class => 'password_reset',
        EmailOtpNotification::class => 'email_otp',
        EmailChangeCodeNotification::class => 'email_change_code',
        EmailChangedNotification::class => 'email_changed',
        SupportSignInNotification::class => 'support_sign_in',
        OwnerRecoveredNotification::class => 'owner_recovered',
        TwoFactorDisabledNotification::class => 'two_factor_disabled',
        // a new way to sign in, under the kind of the other changes to how the account signs in
        SocialLinkedNotification::class => 'two_factor_disabled',
        VerifyEmailLinkNotification::class => 'email_verification',
        NewLeadNotification::class => 'lead',
        // the hour's one digest once a website's lead ceilings are reached: a lead notice too
        LeadsHeldNotification::class => 'lead',
        LeadAcknowledgementNotification::class => 'lead_ack',
        MemberInvitationNotification::class => 'invitation',
        PlatformStaffInvitationNotification::class => 'invitation',
        DomainNoticeNotification::class => 'domain_notice',
        DomainHelpRequestNotification::class => 'domain_help',
        TrackingHelpRequestNotification::class => 'tracking_help',
        // about the website's trial, to its customer's owner: no code of its own in the column's CHECK
        PausedSiteNotification::class => self::OTHER,
        // no kind of their own: `mail_logs.kind` has no code for them, so they read «Thư khác» and are never held
        StorageNearLimitNotification::class => self::OTHER,
        UpgradeRequestedNotification::class => self::OTHER,
        NewWebsiteRequestedNotification::class => self::OTHER,
        ServiceQuoteRequestedNotification::class => self::OTHER,
        AiTopupDoneNotification::class => self::OTHER,
        SiteExportNotification::class => self::OTHER,
    ];

    /** The kinds the daily limit may hold back to the next day. */
    public const array HOLDABLE = ['invitation', 'domain_notice', 'domain_help', 'lead_ack', 'tracking_help'];

    /**
     * Mails sent in bulk that are held back once a share of the platform's daily ceiling is used
     * (mail.quota.platform_bulk_percent), though no website's own limit holds them: named by class, so that no other mail of their kind waits.
     *
     * @var list<class-string>
     */
    public const array PLATFORM_CAPPED = [PausedSiteNotification::class];

    public const string OTHER = 'other';

    /** @return list<string> every code `mail_logs.kind` accepts */
    public static function all(): array
    {
        return array_values(array_unique([...array_values(self::KINDS), self::OTHER]));
    }

    public static function of(string $notificationClass): string
    {
        return self::KINDS[$notificationClass] ?? self::OTHER;
    }

    public static function holdable(string $kind): bool
    {
        return in_array($kind, self::HOLDABLE, true);
    }
}
