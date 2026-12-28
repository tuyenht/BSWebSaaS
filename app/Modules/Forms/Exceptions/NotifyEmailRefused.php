<?php

declare(strict_types=1);

namespace App\Modules\Forms\Exceptions;

use InvalidArgumentException;

/**
 * A form's lead-notice address the website may not use: on the free trial only a verified email of a
 * member of the website is taken (NotifyRecipients). Its own class so the «Biểu mẫu» editor can put
 * THIS on the email field; still an InvalidArgumentException, so a caller that catches that keeps working.
 */
final class NotifyEmailRefused extends InvalidArgumentException
{
    public function __construct(public readonly string $email)
    {
        parent::__construct('A notice address on the free trial must be a verified email of a member of the website.');
    }
}
