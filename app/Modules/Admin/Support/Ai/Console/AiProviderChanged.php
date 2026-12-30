<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai\Console;

use RuntimeException;

/** Somebody else changed the provider while it was being saved: thrown inside the save, so all of it is rolled back. */
final class AiProviderChanged extends RuntimeException {}
