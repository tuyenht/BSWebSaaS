<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Server\Tools;

use App\Modules\Mcp\Exceptions\ToolRefused;
use App\Modules\Mcp\Support\CallNotes;
use App\Modules\Mcp\Support\Connection;
use App\Modules\Mcp\Support\OpenWebsite;

/** A tool whose whole answer comes from the website itself, in one step inside its context. */
abstract class OwnWebsiteTool extends WebsiteTool
{
    /**
     * Runs inside the website's context, which is closed again before the answer leaves.
     *
     * @param  array<string, mixed>  $input  only fields of rules(), valid
     * @return non-empty-array<string, mixed>
     *
     * @throws ToolRefused
     */
    abstract protected function answer(Connection $connection, array $input): array;

    #[\Override]
    final protected function run(Connection $connection, array $input, OpenWebsite $website, CallNotes $notes): array
    {
        return $website->enter($connection, fn (): array => $this->answer($connection, $input));
    }
}
