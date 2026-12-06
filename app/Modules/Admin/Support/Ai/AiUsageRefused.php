<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use RuntimeException;

/**
 * The AI ledger refused a write and wrote nothing: `quota` (the units would pass the subscription's
 * limit), `held` (more released than held), `context` (no website context) or `input` (bad values).
 */
final class AiUsageRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
