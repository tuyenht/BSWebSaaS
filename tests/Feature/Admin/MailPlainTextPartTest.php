<?php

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
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Billing\Notifications\InvoiceIssued;
use App\Modules\Billing\Notifications\PaymentReceived;
use App\Modules\Billing\Notifications\PlanEnding;
use App\Modules\Billing\Notifications\PlanPastDue;
use App\Modules\Billing\Support\AiTopupKind;
use App\Modules\Billing\Support\RenewalNotice;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Notifications\LeadsHeldNotification;
use App\Modules\Forms\Notifications\NewLeadNotification;
use App\Modules\Shared\Support\MailPlainText;
use App\Modules\Shared\Support\PlainTextMarkdown;
use App\Modules\Signup\Notifications\AbuseReportDigestNotification;
use App\Modules\Signup\Notifications\AbuseReportNotification;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Notifications\SignupWelcomeNotification;
use App\Modules\Signup\Notifications\WebsiteReadyNotification;
use App\Modules\Signup\Support\AbuseReportKind;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * The plain-text part of a mail is read by phone mail apps and screen readers as it is: no Markdown
 * marks may show in it, and every link must still be there as a bare address.
 */

beforeEach(function (): void {
    seedTenancy();
    Cache::flush();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings, mail_logs restart identity cascade');
    config(['mail.default' => 'array', 'admin.brand.name' => 'Bảo Sơn']);
    // the outbox is not what is checked here: a built message is
    app()->instance(TenantMailer::class, new class
    {
        public function apply(): bool
        {
            return true;
        }

        public function applyPlatform(): bool
        {
            return true;
        }
    });
});

/** Every notification that sends mail: how to build one, and the addresses its text part must keep. */
function mptCases(): array
{
    return [
        'domain help' => [fn () => new DomainHelpRequestNotification('An Vinh', 'anvinh.test', 'Lan', 'lan@anvinh.test', [['label' => '@', 'kind' => 'A', 'target' => '103.82.27.129']]), ['lan@anvinh.test', '103.82.27.129']],
        'domain notice' => [fn () => new DomainNoticeNotification('verified', ['anvinh.test'], null), []],
        'email change code' => [fn () => new EmailChangeCodeNotification('482913', 10, true), []],
        'email changed' => [fn () => new EmailChangedNotification('10:30 17/12/2026', 'l***@anvinh.test'), ['l***@anvinh.test']],
        'email otp' => [fn () => new EmailOtpNotification('482913', 10), []],
        'lead acknowledgement' => [fn () => new LeadAcknowledgementNotification('Lan'), []],
        'member invitation' => [fn () => new MemberInvitationNotification('https://a.test/admin/invitations/abc', 'An Vinh', 'Lan', [['name' => 'editor', 'system' => true]], 'Mời bạn vào', '24/12/2026'), ['https://a.test/admin/invitations/abc']],
        'owner recovered' => [fn () => new OwnerRecoveredNotification('An Vinh', 'lan@anvinh.test', 'Mất mật khẩu', '10:30 17/12/2026'), []],
        'paused website' => [fn () => new PausedSiteNotification(1, 'Lan', 'An *Vinh*', 60, 'p1'), ['https://a.test/admin/login']],
        'platform staff invitation' => [fn () => new PlatformStaffInvitationNotification(1, 'lan@anvinh.test', 'Hà', 'support', 'https://console.test/staff/invitations/abc', '24/12/2026'), ['https://console.test/staff/invitations/abc']],
        'reset password' => [fn () => new ResetPasswordLinkNotification('https://a.test/admin/reset/abc'), ['https://a.test/admin/reset/abc']],
        'email verification' => [fn () => new VerifyEmailLinkNotification('https://a.test/admin/email/verify/u/h?signature=s'), ['https://a.test/admin/email/verify/u/h?signature=s']],
        'site owner invitation' => [fn () => new SiteOwnerInvitationNotification('https://a.test/admin/set-password/abc', 'An Vinh', '24/12/2026'), ['https://a.test/admin/set-password/abc']],
        'storage near its limit' => [fn () => new StorageNearLimitNotification(80, 80 * 1048576, 100 * 1048576, true), ['20 MB']],
        'storage used up' => [fn () => new StorageNearLimitNotification(95, 100 * 1048576, 100 * 1048576, true), ['100 MB']],
        'support sign in' => [fn () => new SupportSignInNotification('Nhân viên', 'Lan', 'Hỗ trợ', '10:30 17/12/2026'), []],
        'tracking help' => [fn () => new TrackingHelpRequestNotification('An Vinh', 'G-ABC123', 'Lan', 'lan@anvinh.test'), []],
        'sign-in account linked' => [fn () => new SocialLinkedNotification('Google', '17/12/2026 10:30'), []],
        'more AI words done' => [fn () => new AiTopupDoneNotification(1, 'MT-7KQ2XM', AiTopupKind::Words, 'Đã cộng 50.000 từ.'), []],
        'website export ready' => [fn () => new SiteExportNotification(1, null, '2027-01-02T03:00:00+00:00', 'https://a.test/admin/settings'), ['https://a.test/admin/settings']],
        'website export failed' => [fn () => new SiteExportNotification(1, 'size'), []],
        'upgrade requested' => [fn () => new UpgradeRequestedNotification(['by_platform' => false, 'actor' => 'Lan'], 'ai.write_post', true), []],
        'new website asked' => [fn () => new NewWebsiteRequestedNotification(['by_platform' => false, 'actor' => 'Lan'], 'An *Vinh*', 'https://a.test/admin/websites/new'), ['https://a.test/admin/websites/new']],
        'service quote requested' => [fn () => new ServiceQuoteRequestedNotification('Lan', 'lan@anvinh.test', 'An *Vinh*', 'anvinh.test', ['Tên miền']), ['lan@anvinh.test', 'anvinh.test']],
        'two factor' => [fn () => new TwoFactorDisabledNotification('10:30 17/12/2026'), []],
        'leads held' => [fn () => new LeadsHeldNotification('https://a.test/admin/forms', true), ['https://a.test/admin/forms']],
        'lead mails held back' => [fn () => new LeadsHeldNotification('https://a.test/admin/forms'), ['https://a.test/admin/forms']],
        'invoice issued' => [fn () => new InvoiceIssued('HD1', 'C26T', 12, 'ABC123', 'https://tracuu.test/hd/abc'), ['https://tracuu.test/hd/abc']],
        'payment received' => [fn () => new PaymentReceived('BS1234', 500000, true), []],
        'plan past due' => [fn () => new PlanPastDue(new RenewalNotice('An *Vinh*', 'anvinh.test', 'BS1234', 328900, '970436', '0123456789', 'Công ty Bảo Sơn', 'BS1234', '10:05 ngày 15/01/2027 (GMT+7)')), ['anvinh.test', '0123456789']],
        'plan ending' => [fn () => new PlanEnding(new RenewalNotice('An *Vinh*', 'anvinh.test', 'BS1234', 328900, '970436', '0123456789', 'Công ty Bảo Sơn', 'BS1234', '10:05 ngày 15/01/2027 (GMT+7)')), ['anvinh.test', '0123456789']],
        'new lead' => [function () {
            [$form, $submission] = app(Tenancy::class)->enter(1, function () {
                $form = Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'notify_emails' => ['sales@anvinh.test'], 'status' => 'active']);
                $submission = FormSubmission::query()->create([
                    'form_id' => $form->id,
                    'name' => 'Khách A',
                    'email' => 'khach-a@example.test',
                    'data' => ['name' => 'Khách A', 'message' => 'Cần báo giá'],
                ]);

                return [$form, $submission];
            });

            return new NewLeadNotification($submission, $form, 0, 'https://a.test/admin/leads/01ABC');
        }, ['https://a.test/admin/leads/01ABC']],
        'abuse report' => [fn () => new AbuseReportNotification('01JABUSE', 'a.test', AbuseReportKind::Fraud, 'Trang giả mạo', 'lan@anvinh.test', CarbonImmutable::parse('2026-12-24 03:00:00+00:00'), true), ['a.test', 'lan@anvinh.test', '01JABUSE']],
        'abuse reports without a mail' => [fn () => new AbuseReportDigestNotification(
            [['website' => 'a.test', 'kinds' => ['fraud' => 2], 'texts' => [['code' => '01JABUSE', 'kind' => 'fraud', 'sent_at' => '2026-12-24T03:00:00+00:00', 'text' => 'Trang giả mạo https://a.test/x']]]],
            3, 7, CarbonImmutable::parse('2026-12-24 17:00:00+00:00'),
        ), ['a.test', '01JABUSE', 'https://a.test/x']],
        'signup code' => [fn () => new SignupCodeNotification('Lan', '482913', 10), []],
        'signup welcome' => [fn () => new SignupWelcomeNotification('Lan'), []],
        'website ready' => [fn () => new WebsiteReadyNotification('Lan', 'An Vinh', 'anvinh.test'), ['https://anvinh.test/']],
    ];
}

it('shows no Markdown mark in the plain-text part of any mail', function (string $name): void {
    [$build, $urls] = mptCases()[$name];
    $notification = $build();
    if ($notification instanceof Notification) {
        $notification->locale ??= 'vi';
    }

    $message = app(Tenancy::class)->enter(1, fn () => $notification->toMail(new AnonymousNotifiable));
    expect($message)->toBeInstanceOf(MailMessage::class)
        ->and(app(Markdown::class))->toBeInstanceOf(PlainTextMarkdown::class);

    $text = (string) app(Markdown::class)->renderText('notifications::email', $message->data());

    expect($text)->not->toBe('')
        // a masked address (l***@host) is content, not bold: look for a bold pair; the listed
        // addresses and urls must come through exactly
        ->not->toMatch('/\*\*[^*\s][^*]*\*\*/')
        ->not->toContain('](')
        ->not->toContain('<span')
        ->not->toMatch('/^\s*#/m')
        ->not->toMatch('/^\s*>/m')
        ->not->toMatch('/^\s*\|/m');
    foreach ($urls as $url) {
        expect($text)->toContain($url);
    }
})->with(array_keys(mptCases()));

it('lists every mail the app sends', function (): void {
    $source = (string) file_get_contents(__FILE__);
    $found = 0;
    foreach (glob(base_path('app/Modules/*/Notifications/*.php')) ?: [] as $file) {
        $class = 'App\\Modules\\'.basename(dirname($file, 2)).'\\Notifications\\'.basename($file, '.php');
        if (class_exists($class) && method_exists($class, 'toMail')) {
            $found++;
            expect($source)->toContain('new '.class_basename($class).'(');
        }
    }
    expect($found)->toBeGreaterThan(0);
});

it('turns Markdown into plain lines', function (): void {
    $markdown = "# Xin chào\n\nĐây là **đậm** và *nghiêng* và `mã`.\n\n[Mở](https://a.test/x) và [https://b.test](https://b.test)\n\n---\n\n> trích dẫn\n\n| Tên | Giá |\n|---|---|\n| Bàn | 100 |\n\n-- \nChữ ký";

    expect(MailPlainText::fromMarkdown($markdown))->toBe(
        "Xin chào\n\nĐây là đậm và nghiêng và mã.\n\nMở: https://a.test/x và https://b.test\n\ntrích dẫn\n\nTên: Giá\nBàn: 100\n\n-- \nChữ ký",
    );
});

it('shows what a person typed exactly as typed', function (): void {
    // MailText::plain escapes the Markdown; the plain-text part drops the backslashes, not the characters
    expect(MailPlainText::fromMarkdown('\\[x\\](https://evil.test) \\*\\*không đậm\\*\\* \\# không tiêu đề'))
        ->toBe('[x](https://evil.test) **không đậm** # không tiêu đề');
});

it('keeps addresses, urls and code exactly as written', function (string $markdown, string $plain): void {
    expect(MailPlainText::fromMarkdown($markdown))->toBe($plain);
})->with([
    'masked address' => ['Mã: l***@host.test', 'Mã: l***@host.test'],
    'masked address in bold' => ['**l***@host.test**', 'l***@host.test'],
    'url with stars and brackets' => ['Xem https://a.test/?x=*y*&z=(1) nhé', 'Xem https://a.test/?x=*y*&z=(1) nhé'],
    'url with underscores in bold' => ['**https://a.test/__a__b**', 'https://a.test/__a__b'],
    'link url with stars' => ['[Mở](https://a.test/?q=*a*)', 'Mở: https://a.test/?q=*a*'],
    'long rule of stars' => ["trên\n\n**********\n\ndưới", "trên\n\ndưới"],
    'fenced code' => ["```\nmã *giữ* __nguyên__\n```", 'mã *giữ* __nguyên__'],
    'table keeps empty cells' => ["| A | B | C |\n|---|---|---|\n| 1 |  | 3 |", "A, B, C\n1, , 3"],
]);

it('ignores stray token marks and stops a url at a backtick', function (): void {
    expect(MailPlainText::fromMarkdown("a\x030\x04b \x01"))->toBe('a0b ')
        ->and(MailPlainText::fromMarkdown('`https://a.test/*x*`'))->toBe('https://a.test/*x*');
});
