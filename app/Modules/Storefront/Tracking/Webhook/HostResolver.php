<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

/** Looks a webhook's host up once, before a send (WebhookSender pins the connection to the answer). */
interface HostResolver
{
    /** @return list<string> every IPv4 and IPv6 address $host resolves to now; empty when none */
    public function resolve(string $host): array;
}
