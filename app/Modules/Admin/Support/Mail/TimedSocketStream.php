<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use Override;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * The connection of TimedSmtpTransport: what is read and written ends at one moment, into however many pieces the
 * server cuts it. A socket's own limit begins anew with every piece. Connecting and encrypting stay with the mailer's
 * own stream ($socket); only reading and writing happen here.
 */
final class TimedSocketStream extends AbstractStream
{
    private const int PIECE = 8192;

    /** The longest wait for one piece, in seconds. */
    private float $each = 0.0;

    /** When all waiting ends, in seconds of hrtime(); null: only the socket's own limit counts. */
    private ?float $until = null;

    public function __construct(private readonly SocketStream $socket = new SocketStream) {}

    /** From now on: at most $each seconds for one piece, and $all seconds for everything. */
    public function waitAtMost(float $each, float $all): void
    {
        $this->each = $each;
        $this->until = hrtime(true) / 1e9 + $all;
    }

    #[Override]
    public function write(string $bytes, bool $debug = true): void
    {
        if ($this->until === null) {
            parent::write($bytes, $debug);

            return;
        }

        foreach (str_split($bytes, self::PIECE) as $piece) {
            $in = $this->in;
            $this->limitNext();
            // only part of a piece is taken when the server took nothing more for the whole limit: no second wait
            if (! is_resource($in) || @fwrite($in, $piece) !== strlen($piece)) {
                throw new TransportException($this->said('timed out or was closed while writing'));
            }
        }
    }

    /** Byte by byte: reading a whole line at once would begin the limit anew with each of its pieces. */
    #[Override]
    public function readLine(): string
    {
        if ($this->until === null) {
            return parent::readLine();
        }

        $line = '';
        while (! str_ends_with($line, "\n")) {
            $out = $this->out;
            if (! is_resource($out)) {
                throw new TransportException($this->said('has been closed unexpectedly'));
            }
            if (feof($out)) {
                return $line;
            }
            $this->limitNext();
            $byte = @fgets($out, 2);
            if ($byte === false || $byte === '') {
                if (stream_get_meta_data($out)['timed_out']) {
                    throw new TransportException($this->said('timed out'));
                }
                if ($line === '') {
                    throw new TransportException($this->said('has been closed unexpectedly'));
                }

                return $line;
            }
            $line .= $byte;
        }

        return $line;
    }

    #[Override]
    public function initialize(): void
    {
        $this->socket->initialize();
        $this->stream = $this->in = $this->out = $this->socket->stream;
    }

    #[Override]
    public function terminate(): void
    {
        $this->socket->terminate();
        parent::terminate();
    }

    public function startTLS(): bool
    {
        return $this->socket->startTLS();
    }

    public function setHost(string $host): static
    {
        $this->socket->setHost($host);

        return $this;
    }

    public function getHost(): string
    {
        return $this->socket->getHost();
    }

    public function setPort(int $port): static
    {
        $this->socket->setPort($port);

        return $this;
    }

    public function getPort(): int
    {
        return $this->socket->getPort();
    }

    public function disableTls(): static
    {
        $this->socket->disableTls();

        return $this;
    }

    public function isTLS(): bool
    {
        return $this->socket->isTLS();
    }

    /** How long connecting, encrypting from the start and the first answer may each wait, in seconds. */
    public function setTimeout(float $seconds): static
    {
        $this->socket->setTimeout($seconds);

        return $this;
    }

    public function getTimeout(): float
    {
        return $this->socket->getTimeout();
    }

    /** @param  array<string, array<string, mixed>>  $options  of the stream's context */
    public function setStreamOptions(array $options): static
    {
        $this->socket->setStreamOptions($options);

        return $this;
    }

    /** @return array<array-key, mixed> */
    public function getStreamOptions(): array
    {
        return $this->socket->getStreamOptions();
    }

    #[Override]
    protected function getReadConnectionDescription(): string
    {
        return $this->getHost().':'.$this->getPort();
    }

    private function limitNext(): void
    {
        $left = (float) $this->until - hrtime(true) / 1e9;
        if ($left <= 0) {
            throw new TransportException($this->said('timed out'));
        }
        if (is_resource($this->out)) {
            $wait = max(0.01, min($this->each, $left));
            stream_set_timeout($this->out, (int) $wait, (int) (($wait - (int) $wait) * 1e6));
        }
    }

    private function said(string $what): string
    {
        return sprintf('Connection to "%s" %s.', $this->getReadConnectionDescription(), $what);
    }
}
