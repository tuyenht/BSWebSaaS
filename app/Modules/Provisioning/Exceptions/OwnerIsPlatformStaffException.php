<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Exceptions;

use DomainException;

/**
 * The email given for a website's owner is an account of the platform's staff. Staff sign in on the
 * console only, so the website would have an owner who cannot open it: the owner needs another email.
 * Nothing of theirs is written; the caller explains it in plain words.
 */
final class OwnerIsPlatformStaffException extends DomainException
{
    public function __construct()
    {
        parent::__construct("The website's owner cannot be one of the platform's staff.");
    }
}
