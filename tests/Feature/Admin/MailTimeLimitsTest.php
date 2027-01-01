<?php

use App\Modules\Admin\Support\Mail\MailLimits;
use App\Modules\Admin\Support\Mail\MailReason;
use App\Modules\Admin\Support\Mail\TimedSmtpTransport;
use App\Modules\Admin\Support\MailHostGuard;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;
use Tests\Fixtures\LocalServer;

/*
 * A mail waits so long for one answer of its server and so long in all, in a page less than in a job, whichever
 * outbox it leaves through. Against small servers of the tests' own: one that stands still, one that is slow.
 */

$slowMail = null;

beforeAll(function () use (&$slowMail): void {
    $slowMail = LocalServer::start('slow-fixture-server.php');
});

afterAll(function () use (&$slowMail): void {
    $slowMail?->stop();
    $slowMail = null;
});

beforeEach(function () use (&$slowMail): void {
    $this->server = $slowMail;
    $this->server->clearLog();
});

/** @return float the seconds after which the send to 127.0.0.1:$port failed */
function mtlFailsAfter(int $port, float $answer, float $whole, string $scheme = 'smtp', float $spent = 0, string $text = 'Thử', string $reason = 'connection'): float
{
    $transport = TimedSmtpTransport::fromMailer(['host' => '127.0.0.1', 'port' => $port, 'scheme' => $scheme, 'timeout' => $answer, 'whole' => $whole, 'spent' => $spent]);
    $began = hrtime(true);
    $failed = null;
    try {
        $transport->send(new Email()->from('a@vi-du.test')->to('b@vi-du.test')->subject('Thử')->text($text));
    } catch (TransportException $e) {
        $failed = $e;
    }
    $took = (hrtime(true) - $began) / 1e9;
    // the mail log says that the server could not be reached in time, not «another fault»
    expect($failed)->not->toBeNull()
        ->and(MailReason::of($failed))->toBe($reason);

    return $took;
}

it('ends with the time of one answer at a server that takes the connection and says nothing', function (string $scheme): void {
    $silent = stream_socket_server('tcp://127.0.0.1:0');    // nobody answers what it takes
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($silent, false), ':'), 1);

    expect(mtlFailsAfter($port, answer: 2, whole: 12, scheme: $scheme))->toBeGreaterThan(1.9)->toBeLessThan(3.8);
})->with(['smtp', 'smtps']);

it('does not give the whole time of a mail to the first answer', function (string $scheme): void {
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($silent, false), ':'), 1);

    expect(mtlFailsAfter($port, answer: 9, whole: 9, scheme: $scheme))->toBeGreaterThan(4)->toBeLessThan(6.5);
})->with(['smtp', 'smtps']);

it('does not greet a silent server a second time, nor say goodbye to it', function (): void {
    expect(mtlFailsAfter($this->server->ports['greets'], answer: 2, whole: 12))->toBeGreaterThan(1.9)->toBeLessThan(3.8);
});

it('stops a mail whose every answer is slow once its whole time is used', function (): void {
    expect(mtlFailsAfter($this->server->ports['answers'], answer: 1, whole: 2))->toBeLessThan(3.5)
        ->and($this->server->received())->toBe([]);
});

it('ends with the whole time of the mail at a server that answers in pieces', function (string $way): void {
    expect(mtlFailsAfter($this->server->ports[$way], answer: 1, whole: 2))->toBeGreaterThan(1)->toBeLessThan(3.5);
})->with(['a line at a time' => 'trickles', 'a letter at a time' => 'drips']);

it('ends in time at a server that takes the mail in piece by piece, or not at all', function (string $way, float $answer, float $whole, float $from, float $to): void {
    $server = LocalServer::start('slow-fixture-server.php');    // its own: this one goes on reading long after
    try {
        expect(mtlFailsAfter($server->ports[$way], $answer, $whole, text: str_repeat(str_repeat('a', 70)."\r\n", 400_000)))->toBeGreaterThan($from)->toBeLessThan($to);
    } finally {
        $server->stop();
    }
})->with([
    'the whole ends a mail that goes on' => ['sips', 2, 5.5, 5, 7.5],
    'one that takes nothing more gets the time of one answer, and no goodbye' => ['stands', 2, 12, 1.9, 3.6],
]);

it('connects anew after a hundred mails, in the time of the next mail and not of the one just taken', function (): void {
    $transport = TimedSmtpTransport::fromMailer(['host' => '127.0.0.1', 'port' => $this->server->ports['counts'], 'timeout' => 5, 'whole' => 20]);
    $connections = fn (): int => count(array_filter($this->server->received(), fn (array $line): bool => isset($line['connection'])));
    $mail = new Email()->from('a@vi-du.test')->to('b@vi-du.test')->subject('Thử')->text('Thử');
    foreach (range(1, 100) as $_) {
        $transport->send($mail);
    }
    expect($connections())->toBe(1)->and($transport->getStream()->hasPendingData())->toBeFalse();

    $transport->send($mail);
    $transport->stop();
    expect($connections())->toBe(2)->and($this->server->received())->toHaveCount(103);
});

it('counts the setting up of the outbox in the time of the mail', function (): void {
    expect(mtlFailsAfter($this->server->ports['answers'], answer: 1, whole: 8, spent: 7))->toBeLessThan(3);
});

it('begins no encryption whose handshake no longer fits in the time of the mail', function (): void {
    expect(mtlFailsAfter($this->server->ports['encrypts'], answer: 3, whole: 3))->toBeLessThan(3.2)
        // and begins it while a handshake of the usual length fits: here it waits for one that never comes
        ->and(mtlFailsAfter($this->server->ports['encrypts'], answer: 4.1, whole: 12, spent: 7.9))->toBeGreaterThan(3)->toBeLessThan(5.5);
});

it('waits no longer than what is left of the whole, and says no goodbye to a server that stopped answering', function (): void {
    expect(mtlFailsAfter($this->server->ports['hushes'], answer: 8, whole: 9, spent: 6.5))->toBeLessThan(6)
        ->and(mtlFailsAfter($this->server->ports['hushes'], answer: 2, whole: 12))->toBeGreaterThan(1.9)->toBeLessThan(3.8);
});

it('holds the older greeting to what is left of the whole too', function (): void {
    // it did answer the first greeting, with a no: that is what the log says
    expect(mtlFailsAfter($this->server->ports['refuses'], answer: 5, whole: 5, reason: 'rejected'))->toBeLessThan(6);
});

it('does not begin the mail itself with little time left to hear that it was taken', function (): void {
    expect(mtlFailsAfter($this->server->ports['answers'], answer: 2, whole: 6))->toBeLessThan(5)
        ->and($this->server->received())->toBe([]);
});

it('waits for the word that the mail was taken longer than for another answer, so it is not sent twice', function (): void {
    $transport = TimedSmtpTransport::fromMailer(['host' => '127.0.0.1', 'port' => $this->server->ports['confirms'], 'timeout' => 1, 'whole' => 12]);
    $transport->send(new Email()->from('a@vi-du.test')->to('b@vi-du.test')->subject('Thử')->text('Thử'));
    $transport->stop();

    expect($this->server->received())->toHaveCount(1);
});

it('encrypts from the start with the scheme smtps and on port 465, and refuses a scheme it does not know', function (): void {
    $tls = fn (?string $scheme, int $port): bool => TimedSmtpTransport::fromMailer(['host' => 'mail.vi-du.test', 'port' => $port, 'scheme' => $scheme])->getStream()->isTLS();

    expect([$tls('smtps', 587), $tls('smtps', 465), $tls('smtp', 465), $tls(null, 465), $tls('smtp', 587), $tls(null, 587)])->toBe([true, true, true, true, false, false])
        ->and(fn (): bool => $tls('ssl', 587))->toThrow(InvalidArgumentException::class);
});

it('sends through a slow server as long as the whole mail fits, one mail after the other', function (): void {
    $transport = TimedSmtpTransport::fromMailer(['host' => '127.0.0.1', 'port' => $this->server->ports['answers'], 'scheme' => 'smtp', 'timeout' => 7, 'whole' => 8, 'spent' => 0.1]);
    foreach ([1, 2] as $_) {
        $transport->send(new Email()->from('a@vi-du.test')->to('b@vi-du.test')->subject('Thử')->text('Thử'));
    }
    $transport->stop();

    expect($this->server->received())->toHaveCount(2);
});

it('gives every outbox the limits of a page inside a page and those of a job outside one', function (string $outbox, bool $page): void {
    config(['admin.encryption_key' => 'base64:'.base64_encode('0123456789abcdef0123456789abcdef')]);
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    app()->instance(MailHostGuard::class, new MailHostGuard(fn (string $host): array => ['93.184.216.34']));
    $smtp = ['method' => 'smtp_password', 'from_address' => 'info@example.net', 'smtp' => ['host' => 'mail.example.net', 'port' => 587, 'username' => 'u', 'password' => SecretCipher::encrypt('p')]];
    Cache::put('mail-oauth-access:google:'.sha1('refresh'), 'access', 60);

    app(Tenancy::class)->enter(1, function () use ($outbox, $smtp, $page): void {
        match ($outbox) {
            'own' => app(SettingsRepository::class)->put('email', 'config', $smtp),
            'platform' => app(PlatformSettings::class)->put('email', 'config', $smtp),
            'mailbox' => app(SettingsRepository::class)->put('email', 'config', ['method' => 'oauth2', 'oauth' => [
                'provider' => 'google', 'email' => 'box@example.net', 'client_id' => 'c', 'client_secret' => SecretCipher::encrypt('s'), 'refresh_token' => SecretCipher::encrypt('refresh'),
            ]]),
        };
        (fn (): bool => $this->isRunningInConsole = ! $page)->call(app());
        try {
            expect(app(TenantMailer::class)->apply(fallback: false, checked: ['host' => 'mail.example.net', 'refusal' => null, 'address' => '93.184.216.34', 'seconds' => 3.0]))->toBeTrue();
        } finally {
            (fn (): bool => $this->isRunningInConsole = true)->call(app());
        }

        $transport = Mail::mailer()->getSymfonyTransport();
        expect($transport)->toBeInstanceOf(TimedSmtpTransport::class)
            ->and($transport->getStream()->getTimeout())->toBe($page ? MailLimits::PAGE_ANSWER : MailLimits::JOB_ANSWER)
            ->and(config('mail.mailers.'.config('mail.default').'.whole'))->toBe($page ? MailLimits::PAGE_WHOLE : MailLimits::JOB_WHOLE)
            ->and(config('mail.mailers.'.config('mail.default').'.spent'))->toBeGreaterThan(3.0)->toBeLessThan(10.0);
    });
})->with(['own', 'platform', 'mailbox'])->with(['in a page' => true, 'in a job' => false]);

it('keeps a mail under what a page and a job may take, and its place longer than a page', function (): void {
    expect(MailLimits::PAGE_WHOLE)->toBeLessThan((float) config('octane.max_execution_time'))
        ->and(MailLimits::JOB_WHOLE)->toBeLessThan((float) config('horizon.defaults.supervisor-1.timeout'))
        ->and(MailLimits::PLACE_SECONDS)->toBeGreaterThan(config('octane.max_execution_time'))
        ->and(config('mail.mailers.smtp.timeout'))->not->toBeNull()
        ->and(WaitingPlaces::PER_SITE)->toBeLessThan(WaitingPlaces::PLACES);
});
