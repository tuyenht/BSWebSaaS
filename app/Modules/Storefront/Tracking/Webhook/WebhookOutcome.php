<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

/** What became of one POST to a website's webhook (WebhookSender). */
enum WebhookOutcome: string
{
    /** The receiver answered 2xx. */
    case Delivered = 'delivered';

    /** The receiver answered another status (a 3xx is not followed, a 4xx but 408/429 is final): not tried again. */
    case Refused = 'refused';

    /** No answer in time, no connection, no address for the host, or 408, 429 or 5xx: worth another try. */
    case Failed = 'failed';

    /** The host resolves to an address a send may not reach (private, loopback, metadata…): never sent. */
    case Blocked = 'blocked';
}
