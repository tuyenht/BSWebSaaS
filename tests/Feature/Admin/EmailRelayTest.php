<?php

use App\Modules\Admin\Livewire\EmailSettings;
use App\Modules\Admin\Support\MailHostGuard;
use App\Modules\Admin\Support\MailRelay;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Fixtures\FakeDns;

/*
 * «Nhà cung cấp khác» → «Chọn dịch vụ»: a website picks one of seven mail services or «Email khác»,
 * and mail leaves through that service's own SMTP relay. The server, port and encryption of a
 * service come from the relay table on the server, never from the browser; the key is stored
 * encrypted, kept when the field is left blank, and never carried over to another service.
 */

beforeEach(function (): void {
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['93.184.216.34']));
    FakeDns::install(); // «Kiểm tra & lưu kết nối» also checks the domain's records: no lookup leaves the test
});

function erlAdmin(): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** @param array<string, mixed> $cfg */
function erlStore(array $cfg): void
{
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('email', 'config', $cfg));
}

/** @return array<string, mixed> */
function erlStored(): array
{
    return app(SettingsRepository::class)->get('email') ?? [];
}

function erlSendgrid(string $key = 'SG.cu'): void
{
    erlStore(['provider' => 'other', 'method' => 'smtp_password', 'relay' => 'sendgrid', 'send_domain' => 'congty.vn',
        'smtp' => ['host' => 'smtp.sendgrid.net', 'port' => 587, 'encryption' => 'tls', 'username' => 'apikey', 'password' => SecretCipher::encrypt($key)]]);
}

it('sends each service through its own relay, with the login that service expects', function (string $relay, string $region, string $login, string $host, int $port, string $username): void {
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $relay, $region, $login, $host, $port, $username): void {
        $page = Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('pickRelay', $relay)
            ->set('smtpPassword', 'khoa-bi-mat')
            ->set('sendDomain', 'CongTy.vn');
        if ($region !== '') {
            $page->set('relayRegion', $region);
        }
        if ($login !== '') {
            $page->set('smtpUsername', $login);
        }
        $page->call('save')->assertHasNoErrors();

        $stored = erlStored();
        expect($stored['relay'])->toBe($relay)
            ->and($stored['send_domain'])->toBe('congty.vn')
            ->and($stored['relay_region'])->toBe($region === '' ? null : $region)
            ->and(SecretCipher::decrypt($stored['smtp']['password']))->toBe('khoa-bi-mat')
            // Postmark's login is the key: it is never written in the clear
            ->and(json_encode($stored))->not->toContain('khoa-bi-mat');

        expect(app(TenantMailer::class)->apply())->toBeTrue()
            ->and(config('mail.mailers.smtp.host'))->toBe($host)
            ->and(config('mail.mailers.smtp.port'))->toBe($port)
            ->and(config('mail.mailers.smtp.encryption'))->toBe('tls')
            ->and(config('mail.mailers.smtp.scheme'))->toBe('smtp')
            ->and(config('mail.mailers.smtp.username'))->toBe($username)
            ->and(config('mail.mailers.smtp.password'))->toBe('khoa-bi-mat')
            // a service's login is no address: mail goes out from its sending domain
            ->and(config('mail.from.address'))->toBe('no-reply@congty.vn');
    });
})->with([
    'SendGrid' => ['sendgrid', '', '', 'smtp.sendgrid.net', 587, 'apikey'],
    'Postmark' => ['postmark', '', '', 'smtp.postmarkapp.com', 587, 'khoa-bi-mat'],
    'Resend' => ['resend', '', '', 'smtp.resend.com', 587, 'resend'],
    'Mailtrap' => ['mailtrap', '', '', 'live.smtp.mailtrap.io', 587, 'api'],
    'Brevo' => ['brevo', '', 'abc@smtp-brevo.com', 'smtp-relay.brevo.com', 587, 'abc@smtp-brevo.com'],
    'Mailgun US' => ['mailgun', 'us', 'postmaster@mg.congty.vn', 'smtp.mailgun.org', 587, 'postmaster@mg.congty.vn'],
    'Mailgun EU' => ['mailgun', 'eu', 'postmaster@mg.congty.vn', 'smtp.eu.mailgun.org', 587, 'postmaster@mg.congty.vn'],
    'Amazon SES' => ['ses', 'eu-west-1', 'AKIAEXAMPLE123456789', 'email-smtp.eu-west-1.amazonaws.com', 587, 'AKIAEXAMPLE123456789'],
]);

it('takes a service\'s server from the relay table, never from what the browser or the store says', function (): void {
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('pickRelay', 'sendgrid')
            ->set('smtpHost', 'may-chu-la.example')->set('smtpPort', 2525)->set('smtpEncryption', 'null')->set('smtpUsername', 'ai-do')
            ->set('smtpPassword', 'SG.khoa')->set('sendDomain', 'congty.vn')
            ->call('save')
            ->assertHasNoErrors();

        expect(erlStored()['smtp'])->toMatchArray(['host' => 'smtp.sendgrid.net', 'port' => 587, 'encryption' => 'tls', 'username' => 'apikey']);

        // a stored setup that names a service sends to that service's server whatever host it holds
        $cfg = erlStored();
        $cfg['smtp']['host'] = 'may-chu-la.example';
        app(SettingsRepository::class)->put('email', 'config', $cfg);
        expect(app(TenantMailer::class)->apply())->toBeTrue()
            ->and(config('mail.mailers.smtp.host'))->toBe('smtp.sendgrid.net');
    });
});

it('offers only the listed regions, and sends nothing to a region it does not know', function (string $relay, string $region): void {
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $relay, $region): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('pickRelay', $relay)
            ->set('relayRegion', $region)->set('smtpUsername', 'dang-nhap')
            ->set('smtpPassword', 'k')->set('sendDomain', 'congty.vn')
            ->call('save')
            ->assertHasErrors(['relayRegion'])
            ->assertSee('Hãy chọn vùng của tài khoản.');
        expect(erlStored())->toBe([]);

        // a region written into the store by hand never builds a host
        app(SettingsRepository::class)->put('email', 'config', ['provider' => 'other', 'method' => 'smtp_password', 'relay' => $relay,
            'relay_region' => $region, 'send_domain' => 'congty.vn', 'smtp' => ['username' => 'dang-nhap', 'password' => SecretCipher::encrypt('k')]]);
        expect(MailRelay::ready(erlStored()))->toBeFalse()
            ->and(app(TenantMailer::class)->apply())->toBeFalse();
    });
})->with([
    'SES, a made-up region' => ['ses', 'evil.example.com#'],
    'SES, none picked' => ['ses', ''],
    'Mailgun, not US or EU' => ['mailgun', 'ap'],
]);

it('reads a setup saved before the services existed as «Email khác», and it keeps sending as before', function (): void {
    erlStore(['provider' => 'other', 'method' => 'smtp_password', 'from_address' => 'chu@congty.vn',
        'smtp' => ['host' => 'mail.congty.vn', 'port' => 465, 'encryption' => 'ssl', 'username' => 'chu', 'password' => SecretCipher::encrypt('cu')]]);
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        expect(MailRelay::of(erlStored()))->toBe('smtp');

        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->assertSet('relay', 'smtp')
            ->assertSet('smtpHost', 'mail.congty.vn')
            ->assertSee('Không xem lại được')
            ->call('save')
            ->assertHasNoErrors();

        expect(erlStored()['relay'])->toBe('smtp')
            ->and(SecretCipher::decrypt(erlStored()['smtp']['password']))->toBe('cu');
        expect(app(TenantMailer::class)->apply())->toBeTrue()
            ->and(config('mail.mailers.smtp.host'))->toBe('mail.congty.vn')
            ->and(config('mail.mailers.smtp.username'))->toBe('chu')
            ->and(config('mail.from.address'))->toBe('chu@congty.vn');
    });
});

it('keeps the saved key when the field is left blank, and shows it as saved, not readable', function (): void {
    erlSendgrid('SG.cu');
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->assertSet('relay', 'sendgrid')
            ->assertSee('Đã lưu')->assertSee('Không xem lại được — muốn đổi thì bấm Thay.')->assertSee('Thay')
            ->assertDontSee('SG.cu')
            ->set('sendDomain', 'moi.vn')
            ->call('save')
            ->assertHasNoErrors();

        expect(SecretCipher::decrypt(erlStored()['smtp']['password']))->toBe('SG.cu')
            ->and(erlStored()['send_domain'])->toBe('moi.vn');
    });
});

it('asks for a new key when another service is picked, and never carries the old one over', function (string $to, string $message): void {
    erlSendgrid('SG.cu');
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $to, $message): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->call('pickRelay', $to)
            ->assertDontSee('Không xem lại được')
            ->set('sendDomain', 'congty.vn')->set('smtpHost', 'mail.congty.vn')->set('smtpUsername', 'chu')
            ->call('save')
            ->assertHasErrors(['smtpPassword'])
            ->assertSee($message);

        expect(erlStored()['relay'])->toBe('sendgrid');
    });
})->with([
    'to Postmark' => ['postmark', 'Hãy dán khóa lấy từ nhà cung cấp.'],
    'to «Email khác»' => ['smtp', 'Hãy dán mật khẩu ứng dụng.'],
]);

it('says what is wrong with the board\'s words', function (): void {
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('pickRelay', 'brevo')
            ->set('sendDomain', 'khong co dau cham')
            ->call('save')
            ->assertHasErrors(['smtpPassword', 'sendDomain', 'smtpUsername'])
            ->assertSee('Hãy dán khóa lấy từ nhà cung cấp.')
            ->assertSee('Tên miền chưa hợp lệ (ví dụ congty.vn).')
            ->assertSee('Hãy nhập tên đăng nhập SMTP lấy từ nhà cung cấp.');
    });
});

it('refuses a service the list does not offer', function (): void {
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('pickRelay', 'fax')
            ->assertSet('relay', 'sendgrid')
            ->set('relay', 'fax')->set('smtpPassword', 'k')->set('sendDomain', 'congty.vn')
            ->call('save')
            ->assertHasErrors(['relay']);
        expect(erlStored())->toBe([]);
    });
});

it('still refuses a server on the private network for «Email khác»', function (): void {
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['10.0.0.5']));
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('pickRelay', 'smtp')
            ->set('smtpHost', 'mail.noi-bo.test')->set('smtpUsername', 'u')->set('smtpPassword', 'p')
            ->call('save')
            ->assertHasErrors(['smtpHost'])
            ->assertSee('Máy chủ này nằm trong mạng nội bộ');
        expect(erlStored())->toBe([]);
    });
});

it('fills in Gmail\'s and Yahoo\'s server from the sending address, only while none is typed', function (string $email, string $typed, string $host, int $port, string $enc): void {
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $email, $typed, $host, $port, $enc): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('pickRelay', 'smtp')
            ->set('smtpHost', $typed)
            ->set('smtpUsername', $email)
            ->assertSet('smtpHost', $host)
            ->assertSet('smtpPort', $port)
            ->assertSet('smtpEncryption', $enc);
    });
})->with([
    'Gmail' => ['ban@gmail.com', '', 'smtp.gmail.com', 587, 'tls'],
    'Googlemail' => ['ban@GoogleMail.com', '', 'smtp.gmail.com', 587, 'tls'],
    'Yahoo' => ['ban@yahoo.com', '', 'smtp.mail.yahoo.com', 465, 'ssl'],
    'a server already typed' => ['ban@gmail.com', 'mail.congty.vn', 'mail.congty.vn', 587, 'tls'],
    'an unknown domain' => ['ban@congty.vn', '', '', 587, 'tls'],
]);

it('points an Outlook or Hotmail address at the Microsoft row instead of filling a server', function (string $email): void {
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $email): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('pickRelay', 'smtp')
            ->set('smtpUsername', $email)
            ->assertSet('smtpHost', '')
            ->assertSee('Outlook / Hotmail không gửi được bằng mật khẩu');
    });
})->with(['ban@outlook.com', 'ban@hotmail.com', 'ban@live.com']);

it('draws the eight services as one radio group in the board\'s order, with the picked one\'s tip', function (): void {
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(EmailSettings::class)->assertDontSee('Chọn dịch vụ');
        $html = $page->set('provider', 'other')->html();
        $group = (string) strstr((string) strstr($html, 'aria-labelledby="em-prov-title"'), 'id="em-panel-sign"', true);

        expect(substr_count($group, 'role="radio"'))->toBe(8)
            ->and(substr_count($group, 'aria-checked="true"'))->toBe(1)
            ->and($html)->toContain('Chọn dịch vụ')
            ->and($html)->toContain('Khuyến nghị: nền tảng dùng nhiều nhất');
        $at = fn (string $s): int|false => strpos($group, $s);
        $names = ['SendGrid', 'Postmark', 'Amazon SES', 'Mailgun', 'Brevo', 'Resend', 'Mailtrap', 'Email khác (nhập máy chủ gửi thư)'];
        foreach (array_slice($names, 1) as $i => $name) {
            expect($at($names[$i].'</span>'))->toBeLessThan($at($name.'</span>'));
        }

        $page->call('pickRelay', 'ses')
            ->assertSee('Khuyến nghị: chi phí thấp nhất')
            ->assertSee('Tên đăng nhập SMTP')->assertSee('Vùng');
    });
});

it('saves, sends a test mail to the member, and says so until a field changes', function (): void {
    Mail::fake();
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->assertSee('Kiểm tra &amp; lưu kết nối', false)->assertSee('Chưa kiểm tra')
            ->set('smtpPassword', 'SG.moi')->set('sendDomain', 'congty.vn')
            ->call('checkRelay')
            ->assertHasNoErrors()
            ->assertSet('testResult', 'ok')
            ->assertSet('relayChecked', true)
            ->assertSee('Đã kết nối và gửi thử thành công')
            ->assertSee('Kiểm tra lại')
            ->assertSet('toast', 'Kết nối thành công — đã gửi một thư kiểm tra qua nhà cung cấp');
        expect(erlStored()['relay'])->toBe('sendgrid')
            ->and(erlStored())->toHaveKey('checked_at');

        // opened again: still checked
        Livewire::actingAs($admin)->test(EmailSettings::class)->assertSet('relayChecked', true);

        // any change: not checked any more, and saving it drops the old check
        $page->set('sendDomain', 'khac.vn')
            ->assertSet('relayChecked', false)
            ->assertSee('Chưa kiểm tra')
            ->call('save');
        expect(erlStored())->not->toHaveKey('checked_at');
    });
});

it('looks the server up once per press of «Kiểm tra & lưu kết nối», and tests at the address found then', function (array $answer, string $relay, string $host, string $result): void {
    if ($result === 'ok') {
        Mail::fake();
    }
    $asked = [];
    app()->instance(MailHostGuard::class, new MailHostGuard(function (string $name) use (&$asked, $answer): array {
        $asked[] = $name;

        usleep(300_000);    // counts in the time of the mail that follows

        return count($asked) === 1 ? $answer : ['10.0.0.5'];    // a second lookup would be refused
    }));
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $relay, $host, $result): void {
        $page = Livewire::actingAs($admin)->test(EmailSettings::class)->set('provider', 'other')->call('pickRelay', $relay);
        $relay === 'smtp'
            ? $page->set('smtpHost', $host)->set('smtpUsername', 'chu@congty.vn')
            : $page->set('sendDomain', 'congty.vn');
        $page->set('smtpPassword', 'mat-khau')
            ->call('checkRelay')
            ->assertHasNoErrors()
            ->assertSet('testResult', $result);
        expect(erlStored()['relay'])->toBe($relay);
    });

    expect($asked)->toBe([$host])
        ->and(config('mail.default'))->toBe('smtp')
        ->and(config('mail.mailers.smtp.host'))->toBe($host)
        ->and(config('mail.mailers.smtp.address'))->toBe($answer[0] ?? null)
        ->and(config('mail.mailers.smtp.spent'))->toBeGreaterThanOrEqual(0.3);
})->with([
    'a service' => [['93.184.216.34'], 'sendgrid', 'smtp.sendgrid.net', 'ok'],
    'a service whose name has no address right now' => [[], 'sendgrid', 'smtp.sendgrid.net', 'error'],
    '«Email khác»' => [['93.184.216.34'], 'smtp', 'mail.congty.vn', 'ok'],
]);

it('keeps a passed check, and looks nothing up, when only the signature is saved beside a server name stored with a blank', function (bool $awayAndBack): void {
    $asked = [];
    app()->instance(MailHostGuard::class, new MailHostGuard(function (string $name) use (&$asked): array {
        $asked[] = $name;

        return ['93.184.216.34'];
    }));
    $checkedAt = now()->utc()->toIso8601String();
    erlStore(['provider' => 'other', 'method' => 'smtp_password', 'relay' => 'smtp', 'checked_at' => $checkedAt,
        'smtp' => ['host' => 'mail.example.net ', 'port' => 587, 'encryption' => 'tls', 'username' => 'chu@congty.vn', 'password' => SecretCipher::encrypt('p')]]);
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $awayAndBack, $checkedAt): void {
        $page = Livewire::actingAs($admin)->test(EmailSettings::class)->assertSet('smtpHost', 'mail.example.net');
        if ($awayAndBack) {
            $page->call('pickRelay', 'postmark')->call('pickRelay', 'smtp')->assertSet('smtpHost', 'mail.example.net');
        }
        $page->set('sigHtml', '<p>Trân trọng</p>')
            ->call('save')
            ->assertHasNoErrors();
        expect(erlStored()['checked_at'] ?? null)->toBe($checkedAt);
    });

    expect($asked)->toBe([]);
})->with(['as loaded' => [false], 'another service picked, then this one again' => [true]]);

it('takes an answer already found only for the very server it was asked for', function (): void {
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (): array => ['10.0.0.5']));
    erlSendgrid();

    app(Tenancy::class)->enter(1, function (): void {
        $answer = ['refusal' => null, 'address' => '93.184.216.34'];

        expect(app(TenantMailer::class)->apply(fallback: false, checked: ['host' => 'mail.khac.vn', ...$answer]))->toBeFalse()
            ->and(app(TenantMailer::class)->apply(fallback: false, checked: ['host' => 'smtp.sendgrid.net', ...$answer]))->toBeTrue()
            ->and(app(TenantMailer::class)->apply(fallback: false))->toBeFalse();
    });
});

it('names the fields still wrong when «Kiểm tra & lưu kết nối» cannot save', function (): void {
    Mail::fake();
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('checkRelay')
            ->assertHasErrors(['smtpPassword', 'sendDomain'])
            ->assertSet('relayChecked', false)
            ->assertSet('toast', 'Còn 2 mục chưa hợp lệ — sửa rồi thử lại')
            ->assertSet('toastTone', 'error');
        expect(erlStored())->toBe([]);
    });
    Mail::assertNothingOutgoing();
});

it('refuses every action of «Chọn dịch vụ» to a member who lost the settings permission', function (string $action): void {
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $action): void {
        $page = Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')->assertSee('Chọn dịch vụ');

        $admin->roles()->firstOrFail()->revokePermissionTo('settings.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        auth()->setUser($admin->fresh());

        match ($action) {
            'pickRelay' => $page->call('pickRelay', 'postmark'),
            'checkRelay' => $page->call('checkRelay'),
            'save' => $page->call('save'),
            'relay' => $page->set('relay', 'smtp'),
        };
        $page->assertForbidden();
        expect(erlStored())->toBe([]);
    });
})->with(['pickRelay', 'checkRelay', 'save', 'relay']);

it('drops a passed check and says so when the test mail cannot be sent', function (): void {
    erlStore(['provider' => 'other', 'method' => 'smtp_password', 'relay' => 'sendgrid', 'send_domain' => 'congty.vn', 'checked_at' => now()->utc()->toIso8601String(),
        'smtp' => ['host' => 'smtp.sendgrid.net', 'port' => 587, 'encryption' => 'tls', 'username' => 'apikey', 'password' => SecretCipher::encrypt('SG.cu')]]);
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Mail::partialMock()->shouldReceive('send')->once()->andThrow(new RuntimeException('550 the relay refused the login'));

        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->assertSet('relayChecked', true)
            ->call('checkRelay')
            ->assertHasNoErrors()
            ->assertSet('testResult', 'error')
            ->assertSet('relayChecked', false)
            ->assertSee('Không gửi được email thử.')
            ->assertSee('Chưa kiểm tra');
        expect(erlStored()['relay'])->toBe('sendgrid')
            ->and(erlStored())->not->toHaveKey('checked_at');

        // opened again: still not checked
        Livewire::actingAs($admin)->test(EmailSettings::class)->assertSet('relayChecked', false);
    });
});

it('refuses a service whose server leads to the private network, and saves nothing', function (): void {
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => $host === 'smtp.postmarkapp.com' ? ['10.0.0.5'] : ['93.184.216.34']));
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->call('pickRelay', 'postmark')
            ->set('smtpPassword', 'pm-khoa')->set('sendDomain', 'congty.vn')
            ->call('save')
            ->assertHasErrors(['relay'])
            ->assertSee('Máy chủ này nằm trong mạng nội bộ');
        expect(erlStored())->toBe([]);
    });
});

it('saves a service while its server name does not resolve for a moment, and still refuses «Email khác» there', function (): void {
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => []));
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('provider', 'other')
            ->set('smtpPassword', 'SG.moi')->set('sendDomain', 'congty.vn')
            ->call('save')
            ->assertHasNoErrors();
        expect(erlStored()['relay'])->toBe('sendgrid');

        // a server the member typed in is checked as before
        $page->call('pickRelay', 'smtp')
            ->set('smtpHost', 'mail.khong-co.test')->set('smtpUsername', 'chu@congty.vn')->set('smtpPassword', 'mat-khau')
            ->call('save')
            ->assertHasErrors(['smtpHost'])
            ->assertSee('Không tìm thấy máy chủ này.');
        expect(erlStored()['relay'])->toBe('sendgrid');
    });
});

it('never reuses a saved key for a service set without its tile', function (string $to, string $message): void {
    erlSendgrid('SG.cu');
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $to, $message): void {
        Livewire::actingAs($admin)->test(EmailSettings::class)
            ->set('relay', $to)->set('sendDomain', 'congty.vn')->set('smtpUsername', 'chu')
            ->call('save')
            ->assertHasErrors(['smtpPassword'])
            ->assertSee($message);

        expect(erlStored()['relay'])->toBe('sendgrid')
            ->and(SecretCipher::decrypt(erlStored()['smtp']['password']))->toBe('SG.cu');
    });
})->with([
    'to Postmark' => ['postmark', 'Hãy dán khóa lấy từ nhà cung cấp.'],
    'to «Email khác»' => ['smtp', 'Hãy dán mật khẩu ứng dụng.'],
]);

it('asks for the app password when a service with a saved key moves to «Email khác» with no server, and never drops the key unseen', function (): void {
    erlSendgrid('SG.cu');
    $admin = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(EmailSettings::class)
            ->call('pickRelay', 'smtp')
            ->call('save')
            ->assertHasErrors(['smtpPassword'])
            ->assertSee('Hãy dán mật khẩu ứng dụng.');
        expect(erlStored()['relay'])->toBe('sendgrid')
            ->and(SecretCipher::decrypt(erlStored()['smtp']['password']))->toBe('SG.cu');

        // the platform's outbox keeps what is stored and needs nothing pasted
        $page->set('provider', 'platform')->call('save')->assertHasNoErrors();
        expect(erlStored()['provider'])->toBe('platform')
            ->and(erlStored()['relay'])->toBe('sendgrid')
            ->and(SecretCipher::decrypt(erlStored()['smtp']['password']))->toBe('SG.cu');
    });
});

it('lets a member start five test sends a minute, then says how long to wait', function (): void {
    $this->freezeTime();
    erlSendgrid('SG.cu');
    $admin = erlAdmin();
    $other = erlAdmin();

    app(Tenancy::class)->enter(1, function () use ($admin, $other): void {
        // the five, one more by another member, one more a minute later: each opens one connection
        Mail::partialMock()->shouldReceive('send')->times(7);

        $page = Livewire::actingAs($admin)->test(EmailSettings::class);
        foreach (range(1, 5) as $i) {
            $page->call('sendTest')->assertSet('testResult', 'ok');
        }
        $page->call('sendTest')
            ->assertSet('testResult', null)
            ->assertSet('toast', 'Bạn vừa thử gửi nhiều lần. Hãy đợi 60 giây rồi thử lại.')
            ->assertSet('toastTone', 'error');

        // «Kiểm tra & lưu kết nối» shares the count, and is refused before anything is saved
        $page->set('sendDomain', 'moi.vn')
            ->call('checkRelay')
            ->assertHasErrors(['relay'])
            ->assertSee('Bạn vừa thử gửi nhiều lần. Hãy đợi 60 giây rồi thử lại.');
        expect(erlStored()['send_domain'])->toBe('congty.vn');

        // another member of the website has a count of their own
        Livewire::actingAs($other)->test(EmailSettings::class)->call('sendTest')->assertSet('testResult', 'ok');

        $this->travel(61)->seconds();
        Livewire::actingAs($admin)->test(EmailSettings::class)->call('sendTest')->assertSet('testResult', 'ok');
    });
});
