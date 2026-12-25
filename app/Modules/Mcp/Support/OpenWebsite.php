<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Mcp\Enums\ToolProblem;
use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Closure;

/**
 * Work inside the website of a connection, only while that website is open. Its status is read again each
 * time, so work that comes in two steps stops at the second when the website was paused between them.
 */
final readonly class OpenWebsite
{
    /** What a website may be for a tool to run in it. Its admin takes no platform staff while it is paused either. */
    private const array OPEN = ['provisioning', 'active'];

    public function __construct(private Tenancy $tenancy, private Entitlement $entitlement) {}

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work  runs inside the website's context, which is closed again before this returns
     * @return TReturn
     *
     * @throws ToolRefused
     */
    public function enter(Connection $connection, Closure $work): mixed
    {
        return $this->tenancy->enter($connection->siteId(), function () use ($work): mixed {
            if (! in_array($this->entitlement->siteStatus(), self::OPEN, true)) {
                throw new ToolRefused(ToolProblem::WebsiteClosed);
            }

            return $work();
        });
    }
}
