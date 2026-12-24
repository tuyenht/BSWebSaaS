<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Exceptions;

use DomainException;

/**
 * A change to the platform's staff refused for a reason the screen explains in plain words (as
 * opposed to AuthorizationException, "you are not allowed to"). The message IS the reason key:
 *  - inviting:  invalid_email · unknown_role · already_staff · already_invited · website_account (the
 *               account belongs to a website or a customer) · account_unconfirmed · resend_too_soon · address_daily_limit · daily_limit
 *  - a link or an invitation: invalid (unknown) · expired · revoked · used
 *  - accepting: wrong_account · account_exists · unconfirmed · already_staff · website_account · no_longer_valid (the
 *               inviter may no longer manage staff, or the role is above their own now)
 *  - a person:  unknown_role · self · not_staff · changed_meanwhile (someone else changed the role) · same_role · last_admin
 */
final class PlatformStaffRejectedException extends DomainException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
