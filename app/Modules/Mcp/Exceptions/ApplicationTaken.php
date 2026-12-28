<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Exceptions;

use RuntimeException;

/** The application already belongs to another website: only the database's own rule can see that row. */
final class ApplicationTaken extends RuntimeException {}
