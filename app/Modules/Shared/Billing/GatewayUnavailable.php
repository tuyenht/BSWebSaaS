<?php

declare(strict_types=1);

namespace App\Modules\Shared\Billing;

use RuntimeException;

/**
 * The payment gateway could not be reached or did not answer in time: a passing fault. The caller keeps
 * the checkout open and tries again later. Any other failure of a gateway is a fault in our code or in
 * its set-up, and is thrown as it is.
 */
final class GatewayUnavailable extends RuntimeException {}
