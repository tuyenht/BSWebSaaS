<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\ClientAddress as SharedClientAddress;

/**
 * The old name of Shared\Support\ClientAddress, kept so code written against it still compiles while
 * open branches move over. It only hands on; new code uses the Shared class.
 *
 * @deprecated use App\Modules\Shared\Support\ClientAddress
 */
final class ClientAddress
{
    public static function bucket(string $ip): string
    {
        return SharedClientAddress::bucket($ip);
    }

    public static function current(): string
    {
        return SharedClientAddress::current();
    }
}
