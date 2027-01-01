<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use RuntimeException;

/** Another price was added to the channel since the person read its prices: nothing is added. */
final class AiPricesChanged extends RuntimeException {}
