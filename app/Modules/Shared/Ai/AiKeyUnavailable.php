<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai;

use RuntimeException;

/** No call may be made to an AI provider: it is paused, or none of its stored keys can be used. The message never carries a key. */
final class AiKeyUnavailable extends RuntimeException {}
