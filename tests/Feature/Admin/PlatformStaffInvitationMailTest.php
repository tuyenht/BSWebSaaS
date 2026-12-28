<?php

use App\Modules\Admin\Notifications\PlatformStaffInvitationNotification;
use App\Modules\Admin\Support\MailBrand;
use App\Modules\Admin\Support\Staff\PlatformStaffInvitationMail;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    truncateRbac();
    DB::connection('pgsql_admin')->statement('truncate platform_invitations, platform_mail_templates, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->travelTo('2026-03-02 05:00:00');
    $this->admin = User::factory()->create(['name' => 'Trần <b>Hà</b>']);
    app(PlatformStaffRoster::class)->setRole($this->admin, 'super_admin');
    $this->issued = app(InvitePlatformStaff::class)->handle($this->admin, 'nhung@example.test', 'support');
});

/** The notification sent, with the locale it was sent in. */
function staffMailSent(string $locale): PlatformStaffInvitationNotification
{
    Notification::fake();
    app(PlatformStaffInvitationMail::class)->send(test()->issued, test()->admin, $locale);
    $sent = null;
    Notification::assertSentOnDemand(PlatformStaffInvitationNotification::class, function ($mail, array $channels, AnonymousNotifiable $to) use (&$sent): bool {
        $sent = $mail;

        return $to->routes['mail'] === 'nhung@example.test';
    });

    return $sent;
}

it('invites in the platform\'s name, in each language, with the link and its last day', function (string $locale, string $role): void {
    $mail = staffMailSent($locale);
    app()->setLocale($locale);
    $message = $mail->toMail(new AnonymousNotifiable);
    $html = (string) $message->render();
    $link = PlatformStaffInvitationMail::url($this->issued->token);

    expect($mail->locale)->toBe($locale)
        ->and(parse_url($link, PHP_URL_HOST))->toBe(config('tenancy.platform_host'))
        ->and($link)->toEndWith('/'.$this->issued->token)
        ->and($message->subject)->toContain(MailBrand::platformName())->not->toContain($this->issued->token)
        ->and($html)->toContain('href="'.$link.'"')
        ->and($html)->toContain($role)->toContain('09/03/2026 12:00')   // seven days on, Vietnamese time
        ->and($html)->not->toContain('<b>Hà</b>')
        ->and($html)->not->toContain('rbac.staff_invitation')->not->toContain('{accept_url}');
})->with([['vi', 'Nhân viên hỗ trợ'], ['en', 'Support'], ['ja', 'サポート'], ['zh', '7 天']]);

it('is worded by the platform when it stored a wording', function (): void {
    DB::connection('pgsql_admin')->table('platform_mail_templates')->insert([
        'template_key' => 'staff_invite', 'locale' => 'vi', 'subject' => 'Lời mời riêng', 'body' => '<p><a href="{accept_url}">Vào đây</a></p>',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $mail = staffMailSent('vi');
    app()->setLocale('vi');

    expect($mail->toMail(new AnonymousNotifiable)->subject)->toBe('Lời mời riêng');
});

it('keeps the link out of the queue and out of the log of a failed mail', function (): void {
    $mail = staffMailSent('vi');
    $mail->failed(new RuntimeException('550 '.$this->issued->token));
    $row = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'platform.staff.invitation_send_failed')->sole();

    expect($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($row->site_id)->toBeNull()
        ->and((int) $row->auditable_id)->toBe(PlatformInvitation::query()->sole()->id)
        ->and(json_encode($row))->not->toContain($this->issued->token)->toContain('RuntimeException');
});
