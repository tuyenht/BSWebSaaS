<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use RuntimeException;

/**
 * A stored AI key could not be used: undecryptable (the settings key changed), bound to another key
 * or provider (a ciphertext copied between rows), revoked, or refused when stored. The message never
 * carries the key, its ciphertext or a query.
 */
final class AiKeyUnreadable extends RuntimeException {}
