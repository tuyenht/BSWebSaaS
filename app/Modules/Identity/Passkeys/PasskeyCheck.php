<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passkeys;

/** What PasskeyService::verify() made of a browser's sign-in answer. */
enum PasskeyCheck
{
    /** One of the member's passkeys on this host signed this challenge. */
    case Passed;

    /** Not proved, for any reason; the reason is never told. */
    case Refused;

    /** A live challenge answered with a credential no member holds on this host. */
    case Unknown;
}
