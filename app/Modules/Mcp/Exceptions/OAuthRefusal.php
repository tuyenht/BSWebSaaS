<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A request of an application refused with one of the OAuth error words (RFC 6749, 7591, 8707). The text is
 * fixed, in English and for the application's log: it never repeats what was sent.
 */
final class OAuthRefusal extends RuntimeException
{
    public function __construct(public readonly string $error, string $description, public readonly int $status = 400)
    {
        parent::__construct($description);
    }

    public function response(): JsonResponse
    {
        return new JsonResponse(['error' => $this->error, 'error_description' => $this->getMessage()], $this->status);
    }
}
