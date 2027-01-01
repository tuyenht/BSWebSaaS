<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use App\Modules\Shared\Support\Cast;
use Override;
use ReflectionProperty;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\RawMessage;

/**
 * SMTP held to two limits: seconds for one answer, and seconds for one whole mail (MailLimits). The mailer itself
 * knows only the first, and a mail takes some ten answers.
 *
 * No answer is waited for longer than what is left of the whole, and with next to nothing left no command is sent.
 * The answer after the mail's last dot may take all that is left: the server has the mail by then, and one given up
 * there is sent a second time by the queue's next try; so the mail itself is not begun with little time left. Once an
 * answer did not come, nothing more is asked over that connection, neither the older greeting nor the goodbye: each
 * would wait as long again.
 */
class TimedSmtpTransport extends EsmtpTransport
{
    /** With less than this left of the whole (seconds) no command is sent any more. */
    private const float LEAST = 0.5;

    /** What must be left for the mail itself and for the server's word that it took it. */
    private const float FOR_THE_MAIL = 5.0;

    /** The part of the whole by which a handshake slower than any seen in practice may pass it. */
    private const float HANDSHAKE_OVER = 0.15;

    private const string LAST_DOT = "\r\n.\r\n";

    /** Seconds for one answer; null: PHP's own default_socket_timeout. */
    private ?float $answer = null;

    /** Seconds for one mail; null: no limit. */
    private ?float $whole = null;

    /** Seconds used before the first mail, by the setting up of the outbox. */
    private float $spent = 0.0;

    /** When the mail on its way began, in seconds of hrtime(). */
    private ?float $began = null;

    /** Seconds the connection that is open was given to be reached; the handshake of STARTTLS waits as long. */
    private float $reach = 0.0;

    /** An answer did not come over the connection that is open. */
    private bool $lost = false;

    /** @param  array<array-key, mixed>  $config  the mailer's config; encrypted from the start with scheme smtps, and always on port 465 */
    public static function fromMailer(array $config): self
    {
        $port = Cast::int($config['port'] ?? null, 587);
        $scheme = Cast::string($config['scheme'] ?? null);
        if (! in_array($scheme, ['', 'smtp', 'smtps'], true)) {
            throw new InvalidArgumentException('A mail server is reached with the scheme smtp or smtps.');
        }
        $transport = new self(Cast::string($config['host'] ?? null), $port, $scheme === 'smtps' || $port === 465);
        $transport->setUsername(Cast::string($config['username'] ?? null));
        $transport->setPassword(Cast::string($config['password'] ?? null));
        if (is_string($config['local_domain'] ?? null)) {
            $transport->setLocalDomain($config['local_domain']);
        }

        return $transport->limitedBy($config);
    }

    /**
     * The limits of the mailer's config: `timeout` for one answer, `whole` for one mail, `spent` already used.
     *
     * @param  array<array-key, mixed>  $config
     */
    public function limitedBy(array $config): static
    {
        $this->answer = is_numeric($config['timeout'] ?? null) ? (float) $config['timeout'] : null;
        $this->whole = is_numeric($config['whole'] ?? null) ? (float) $config['whole'] : null;
        $this->spent = is_numeric($config['spent'] ?? null) ? (float) $config['spent'] : 0.0;
        $stream = $this->getStream();
        if ($this->answer !== null && $stream instanceof SocketStream) {
            $stream->setTimeout($this->answer);
        }

        return $this;
    }

    #[Override]
    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ($this->lost) {
            $this->stop();    // closes what the last mail left open; this one connects anew
        }
        $this->began = self::now() - $this->spent;
        $this->spent = 0.0;

        return parent::send($message, $envelope);
    }

    #[Override]
    public function start(): void
    {
        $this->lost = false;
        $stream = $this->getStream();
        if ($this->answer !== null && $this->whole !== null && $stream instanceof SocketStream) {
            // the connection and the greeting each wait as long (a stream takes one limit for both), and so does
            // an encryption from the start, which takes next to no time at a server that answers
            $this->reach = min($this->answer, max(0.1, $this->left() / 2));
            $stream->setTimeout($this->reach);
        }

        try {
            parent::start();
        } catch (SmtpConnectionLost $e) {
            $stream->terminate();

            throw new TransportException($e->getMessage(), 0, $e);
        }
    }

    #[Override]
    public function executeCommand(string $command, array $codes): string
    {
        if ($this->lost) {
            throw new TransportException('The mail server gave no answer.');
        }
        $greeting = str_starts_with($command, 'EHLO ');
        $this->allow($command, $greeting);

        try {
            return parent::executeCommand($command, $codes);
        } catch (UnexpectedResponseException $e) {
            if ($greeting) {
                $this->allow('HELO', true);    // the mailer greets in the older way next, without asking here
            }

            throw $e;    // it answered
        } catch (TransportExceptionInterface $e) {
            $this->lost = true;

            throw $greeting ? new SmtpConnectionLost($e->getMessage(), 0, $e) : $e;
        }
    }

    /** Gives the answer to $command its time, or refuses the command when too little of the whole is left. */
    private function allow(string $command, bool $greeting): void
    {
        if ($this->whole === null) {
            return;
        }
        $left = $this->left();
        $handshake = str_starts_with($command, 'STARTTLS') ? max(0.0, $this->reach - self::HANDSHAKE_OVER * $this->whole) : 0.0;
        if ($left - $handshake < ($command === "DATA\r\n" ? self::FOR_THE_MAIL : self::LEAST)) {
            $this->lost = true;

            throw $greeting ? new SmtpConnectionLost('The mail server took too long.') : new TransportException('The mail server took too long.');
        }
        $left -= $handshake;
        $this->waitAtMost($command === self::LAST_DOT ? $left : min($this->answer ?? $left, $left));
    }

    /** For the next answer over the connection that is open: the stream sets its own limit only when it opens one. */
    private function waitAtMost(float $seconds): void
    {
        $stream = $this->getStream();
        $open = new ReflectionProperty($stream, 'stream')->getValue($stream);
        if (is_resource($open)) {
            stream_set_timeout($open, (int) $seconds, (int) (($seconds - (int) $seconds) * 1e6));
        }
    }

    /** What is left of the whole, in seconds. */
    private function left(): float
    {
        $this->began ??= self::now();

        return ($this->whole ?? INF) - (self::now() - $this->began);
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
