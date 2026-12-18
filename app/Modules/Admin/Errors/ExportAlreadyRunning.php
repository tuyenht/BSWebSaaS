<?php

declare(strict_types=1);

namespace App\Modules\Admin\Errors;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A download asked for while the same person's previous one is still being written (one at a time
 * per person). The admin's «wait» page (429) says so with $lineKey's sentence in the member's
 * language instead of its usual one; the exception's own text is never shown.
 */
final class ExportAlreadyRunning extends HttpException
{
    public const int RETRY_SECONDS = 30;

    public function __construct(public readonly string $lineKey)
    {
        parent::__construct(429, 'A download of this list is already running for this member.', null, ['Retry-After' => (string) self::RETRY_SECONDS]);
    }
}
