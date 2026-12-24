<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Server;

use Laravel\Mcp\Server;

/**
 * The MCP server of one website, for the connection AuthenticateConnection put on the request. It offers no
 * tools: an application can connect to it and learns that there is nothing to call.
 */
final class WebsiteServer extends Server
{
    #[\Override]
    protected string $name = 'website';

    #[\Override]
    protected string $version = '1.0.0';

    #[\Override]
    protected string $instructions = 'This server works in one website only: the one this address was made for.';

    /** @var array<string, array<string, bool>> */
    #[\Override]
    protected array $capabilities = [self::CAPABILITY_TOOLS => ['listChanged' => false]];
}
