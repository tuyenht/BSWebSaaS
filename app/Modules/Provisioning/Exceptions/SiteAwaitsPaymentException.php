<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Exceptions;

use DomainException;

/** The customer already has a website waiting for its first payment: it may have one at a time. */
final class SiteAwaitsPaymentException extends DomainException
{
    public function __construct()
    {
        parent::__construct(__('provisioning.paid_website.waiting'));
    }
}
