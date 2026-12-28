<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use App\Modules\Shared\Support\Cast;
use Override;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * SMTP to the server a website typed in: the connection goes only to the address MailHostGuard
 * checked, with no second name lookup, while TLS (from the start or by STARTTLS) still verifies the
 * certificate against the server's name. A name that had no address at the check connects nowhere:
 * the send fails like any unreachable server, so a queued mail is tried again.
 */
final class SiteSmtpTransport extends EsmtpTransport
{
    /** @param  string  $address  the checked address; '' when the name had none */
    public function __construct(private readonly string $server, int $port, bool $tls, private readonly string $address)
    {
        parent::__construct($server, $port, $tls);

        $stream = $this->getStream();
        if ($address !== '' && $stream instanceof SocketStream) {
            $stream->setHost(str_contains($address, ':') ? '['.$address.']' : $address);
            $stream->setStreamOptions(['ssl' => ['peer_name' => rtrim(trim(trim($server), '[]'), '.')]]);
        }
    }

    /** @param  array<array-key, mixed>  $config  the mailer's config, as TenantMailer sets it */
    public static function fromConfig(array $config): self
    {
        $transport = new self(
            Cast::string($config['host'] ?? null),
            Cast::int($config['port'] ?? null, 587),
            ($config['scheme'] ?? null) === 'smtps',
            Cast::string($config['address'] ?? null),
        );
        $transport->setUsername(Cast::string($config['username'] ?? null));
        $transport->setPassword(Cast::string($config['password'] ?? null));
        $stream = $transport->getStream();
        if (is_numeric($config['timeout'] ?? null) && $stream instanceof SocketStream) {
            $stream->setTimeout((float) $config['timeout']);
        }
        if (is_string($config['local_domain'] ?? null)) {
            $transport->setLocalDomain($config['local_domain']);
        }

        return $transport;
    }

    #[Override]
    public function start(): void
    {
        if ($this->address === '') {
            throw new TransportException(sprintf('Connection could not be established with host "%s": the name has no address.', $this->server));
        }

        parent::start();
    }
}
