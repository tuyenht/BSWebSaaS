<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

/**
 * The result of one send, with only what may be logged: the outcome, the host (never the path or the
 * query, which may carry the receiver's own secret), the HTTP status and the class of an exception.
 */
final readonly class WebhookDelivery
{
    public function __construct(
        public WebhookOutcome $outcome,
        public string $host,
        public ?int $status = null,
        public ?string $error = null,
    ) {}

    /** @return array{host: string, status: int|null, error: string|null, outcome: string} */
    public function logContext(): array
    {
        return ['host' => $this->host, 'status' => $this->status, 'error' => $this->error, 'outcome' => $this->outcome->value];
    }
}
