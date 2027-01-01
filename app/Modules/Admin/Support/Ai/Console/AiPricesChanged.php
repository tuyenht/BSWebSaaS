<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use RuntimeException;

/** Somebody else added a price to the channel since the person read its prices: nothing is added. */
final class AiPricesChanged extends RuntimeException {}
