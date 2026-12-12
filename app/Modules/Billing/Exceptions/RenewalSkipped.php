<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * @internal OpenRenewal's own: a renewal not opened on this pass (the same one waits already, a plan
 * change waits for payment, the next period is paid, or the subscription changed while it was read).
 * Thrown inside the opening transaction so that it rolls back with nothing written; never leaves
 * OpenRenewal.
 */
final class RenewalSkipped extends RuntimeException {}
