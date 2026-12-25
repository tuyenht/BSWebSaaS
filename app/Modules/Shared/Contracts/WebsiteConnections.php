<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * The outside applications connected to one website, for the platform's page of that website: how many are in
 * use, the list, and stopping one. OutsideConnections is about one person's on every website; this is about one
 * website's, whoever allowed them. In Shared\Contracts for the same reason: the module that holds the
 * connections (Mcp) sits on top of all others and none of them may use it; it implements this.
 *
 * Called with no website's context open: each method opens the website's own and closes it again. Who may ask
 * is the caller's to check.
 *
 * @phpstan-type ListedConnection array{
 *     ulid: string,
 *     app: string|null,
 *     by: string|null,
 *     scopes: list<string>,
 *     created_at: CarbonImmutable|null,
 *     used_at: CarbonImmutable|null,
 *     open: bool,
 *     works: bool,
 *     stopped_at: CarbonImmutable|null,
 *     stopped_by: string|null,
 * }
 */
interface WebsiteConnections
{
    /** How many connections listOf() gives at most. */
    public const int LISTED = 50;

    /**
     * How many connections of the website can work now: not stopped, and with a token that has not ended. Null
     * while connections are switched off and the website never had one, as the feature does not exist for it then.
     *
     * @throws Throwable when they cannot be counted
     */
    public function openCount(int $siteId): ?int;

    /**
     * The website's connections: the open ones (not stopped), the newest first, then the stopped ones, the latest stop first.
     * Times are in the website's time zone. `app` is a name the application gave itself: plain text, cut, null
     * when it gave none. `by` is who allowed it, null when that account is gone. `scopes` are the words of the
     * language keys `mcp.scope.<word>.name`. `stopped_by` is null when no person stopped it.
     * `works` says whether openCount() counts it: one that is open and does not work holds no token that is still good.
     *
     * @return array{rows: list<ListedConnection>, total: int} total: how many there are, listed or not
     *
     * @throws Throwable when they cannot be read
     */
    public function listOf(int $siteId): array;

    /**
     * Stops one of the website's connections for good, in one transaction with the line in the log.
     *
     * @param  int  $byUserId  the person who stops it
     * @return bool false, and nothing is written, when the website has no such connection or it was stopped before
     *
     * @throws Throwable when it could not be stopped
     */
    public function stop(int $siteId, string $ulid, int $byUserId): bool;

    /**
     * Whether the website has this connection and it is not stopped.
     *
     * @throws Throwable when that cannot be read
     */
    public function isOpen(int $siteId, string $ulid): bool;
}
