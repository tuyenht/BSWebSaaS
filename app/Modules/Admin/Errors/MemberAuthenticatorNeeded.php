<?php

declare(strict_types=1);

namespace App\Modules\Admin\Errors;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The website asks its members for the authenticator app and this request came from one without it
 * (RequireWebsiteAuthenticator). A plain 403 for every caller that only reads the status; the admin
 * error page says it in the member's language and leads to where the app is turned on.
 */
final class MemberAuthenticatorNeeded extends HttpException
{
    public function __construct()
    {
        parent::__construct(403);
    }
}
