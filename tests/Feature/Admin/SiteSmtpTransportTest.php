<?php

use App\Modules\Admin\Support\Mail\SiteSmtpTransport;
use App\Modules\Admin\Support\MailHostGuard;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;
use Tests\Fixtures\LocalServer;

/*
 * Mail through a website's own server goes only to the address that was checked, and TLS still
 * verifies the server's name. Real connections, to a small SMTP server of the tests' own
 * (tests/Fixtures/smtp-fixture-server.php) on 127.0.0.x. No test leaves the machine.
 */

/** @var LocalServer|null */
$smtpFixture = null;

beforeAll(function () use (&$smtpFixture): void {
    $smtpFixture = LocalServer::start('smtp-fixture-server.php');
});

afterAll(function () use (&$smtpFixture): void {
    $smtpFixture?->stop();
    $smtpFixture = null;
});

beforeEach(function () use (&$smtpFixture): void {
    $this->server = $smtpFixture;
    $this->server->clearLog();
});

/** A transport to the fixture's $port (`smtp` or `smtps`) that trusts the fixture's authority. */
function siteSmtp(LocalServer $server, string $port, string $name, string $address): SiteSmtpTransport
{
    $transport = SiteSmtpTransport::fromConfig(['host' => $name, 'port' => $server->ports[$port], 'scheme' => $port, 'address' => $address]);
    $stream = $transport->getStream();
    assert($stream instanceof SocketStream);
    $stream->setTimeout(3);
    $stream->setStreamOptions(array_replace_recursive($stream->getStreamOptions(), ['ssl' => ['cafile' => $server->ca()]]));

    return $transport;
}

function siteSmtpMail(): Email
{
    return new Email()->from('a@vi-du.test')->to('b@vi-du.test')->subject('Thử')->text('Thử');
}

it('sends to the checked address, whatever the name, with the certificate verified for that name', function (string $port): void {
    siteSmtp($this->server, $port, 'vi-du.test', '127.0.0.2')->send(siteSmtpMail());

    expect($this->server->received())->toBe([['to' => '127.0.0.2', 'tls' => true]]);
})->with(['STARTTLS' => 'smtp', 'TLS from the start' => 'smtps']);

it('takes a server name that ends in a dot, and the timeout of the mailer', function (string $port): void {
    siteSmtp($this->server, $port, 'vi-du.test.', '127.0.0.2')->send(siteSmtpMail());

    expect($this->server->received())->toBe([['to' => '127.0.0.2', 'tls' => true]])
        ->and(SiteSmtpTransport::fromConfig(['host' => 'vi-du.test', 'address' => '127.0.0.2', 'timeout' => 7])->getStream()->getTimeout())->toBe(7.0);
})->with(['STARTTLS' => 'smtp', 'TLS from the start' => 'smtps']);

it('refuses a certificate made for another name', function (string $port): void {
    // the system itself resolves localhost, so only the certificate can stop this one
    expect(fn () => siteSmtp($this->server, $port, 'localhost', '127.0.0.2')->send(siteSmtpMail()))->toThrow(TransportException::class);
    expect($this->server->received())->toBe([]);
})->with(['STARTTLS' => 'smtp', 'TLS from the start' => 'smtps']);

it('connects nowhere when the name had no address', function (): void {
    expect(fn () => siteSmtp($this->server, 'smtp', 'localhost', '')->send(siteSmtpMail()))
        ->toThrow(TransportException::class, 'Connection could not be established with host "localhost"');
    expect($this->server->received())->toBe([]);
});

it('hands the checked address to the mailer of a website’s own server', function (string $name, array $answers, string $stream): void {
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    config(['mail.mailers.smtp.url' => 'smtp://127.0.0.9:25']);
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => $answers));

    app(Tenancy::class)->enter(1, function () use ($name, $stream): void {
        app(SettingsRepository::class)->put('email', 'config', [
            'method' => 'smtp_password',
            'from_address' => 'info@example.net',
            'smtp' => ['host' => $name, 'port' => 587, 'username' => 'u', 'password' => SecretCipher::encrypt('p')],
        ]);

        expect(app(TenantMailer::class)->apply())->toBeTrue();
        $transport = Mail::mailer()->getSymfonyTransport();
        expect($transport)->toBeInstanceOf(SiteSmtpTransport::class)
            ->and(config('mail.mailers.smtp.url'))->toBeNull()
            ->and($transport->getUsername())->toBe('u')
            ->and($transport->getPassword())->toBe('p')
            ->and($transport->getStream()->getHost())->toBe($stream);
    });
})->with([
    'an IPv4 answer' => ['mail.example.net', ['93.184.216.34', '93.184.216.35'], '93.184.216.34'],
    'an IPv6 answer' => ['mail.example.net', ['2606:4700:4700::1111'], '[2606:4700:4700::1111]'],
    'an address typed in' => ['93.184.216.36', [], '93.184.216.36'],
]);
