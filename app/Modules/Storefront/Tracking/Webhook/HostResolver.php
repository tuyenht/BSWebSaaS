<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

/** Looks a webhook's host up once, before a send (WebhookSender pins the connection to the answer). */
interface HostResolver
{
    /** @return list<string> the addresses $host resolves to now (its IPv4 ones, else its IPv6 ones); empty when none */
    public function resolve(string $host): array;
}
