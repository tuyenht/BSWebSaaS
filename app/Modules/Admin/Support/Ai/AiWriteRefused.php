<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use RuntimeException;

/**
 * A version that could not take the AI's answer for a reason the member can act on, in plain words
 * (its message): the item's write (AiTranslatable::write) would be refused the same way the member's
 * own save of it is. Thrown inside the part's savepoint, so the charge settled there goes back with
 * it; AiTranslationRun answers the message and charges nothing.
 */
final class AiWriteRefused extends RuntimeException {}
