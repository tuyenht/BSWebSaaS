<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

use App\Modules\Billing\Support\AiTopupKind;

/** Staff closed a customer's request for more AI words or images. Dispatched once, after the commit. */
final readonly class AiTopupClosed
{
    /**
     * @param  string  $request  the request's ulid
     * @param  int|null  $askerId  who sent it; null once that account is gone
     * @param  string  $result  the one line staff wrote, as typed
     */
    public function __construct(
        public string $request,
        public string $code,
        public AiTopupKind $kind,
        public int $siteId,
        public ?int $askerId,
        public string $result,
    ) {}
}
