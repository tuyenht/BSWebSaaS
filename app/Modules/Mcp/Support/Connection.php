<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Models\McpGrant;
use Illuminate\Http\Request;
use LogicException;

/**
 * Who a call comes from and what it may do: the connection it proved, the person it acts as, and the scopes it
 * holds. It travels on the request of that one call and is never kept anywhere a later call could find it. The
 * website's context is closed again by then: whoever works in the website enters it with siteId().
 */
final readonly class Connection
{
    private const string ATTRIBUTE = 'mcp.connection';

    /** @param  list<string>  $scopes */
    public function __construct(public McpGrant $grant, public User $person, public array $scopes) {}

    public static function of(Request $request): self
    {
        $connection = $request->attributes->get(self::ATTRIBUTE);

        return $connection instanceof self ? $connection : throw new LogicException('This request was not checked as the call of a connection.');
    }

    public function putOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /**
     * The same connection with no more than $scopes.
     *
     * @param  list<string>  $scopes
     */
    public function within(array $scopes): self
    {
        return new self($this->grant, $this->person, array_values(array_intersect($this->scopes, $scopes)));
    }

    public function siteId(): int
    {
        return $this->grant->site_id;
    }
}
