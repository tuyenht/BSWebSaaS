<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

use App\Modules\Billing\Support\AiTopupKind;

/** A customer asked for more AI words or images. Dispatched once, after the request is committed. */
final readonly class AiTopupRequested
{
    /**
     * @param  string  $request  the request's ulid
     * @param  string  $customer  the customer's name
     */
    public function __construct(public string $request, public string $code, public AiTopupKind $kind, public string $customer) {}
}
