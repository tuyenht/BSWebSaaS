<?php

declare(strict_types=1);

use App\Modules\Mcp\Support\Connection;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\TenantProbe;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../Feature/Mcp/helpers.php';

/*
 * Calls of websites A and B one after the other through one worker: one application instance, one database
 * connection, nothing thrown away between two calls (a worker resets more than this does). Each call must find
 * its own website, person and scopes, and leave nothing for the next one. The real worker pool is
 * octane-hammer.sh.
 */

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
    DB::connection('pgsql_admin')->table('tenant_probes')->insert([
        ['site_id' => 1, 'value' => 'A', 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'value' => 'B', 'created_at' => now(), 'updated_at' => now()],
    ]);
});

afterEach(function (): void {
    mcpOff();
    mcpWebsites();
});

it('keeps the calls of two websites apart in one worker, refused ones between them too', function (): void {
    $people = ['A' => mcpStaff(1), 'B' => mcpStaff(2)];
    $ulids = ['A' => MCP_SITE_A, 'B' => MCP_SITE_B];
    $tokens = [
        'A' => mcpToken($people['A'], mcpRegistered(), MCP_SITE_A, ['scope' => 'mcp:read']),
        'B' => mcpToken($people['B'], mcpRegistered(), MCP_SITE_B, ['scope' => 'mcp:read mcp:import']),
    ];
    $seen = [];
    Event::listen(RequestHandled::class, function (RequestHandled $handled) use (&$seen): void {
        $connection = $handled->response->getStatusCode() === 200 ? Connection::of($handled->request) : null;
        $seen[] = $connection === null ? $handled->response->getStatusCode() : [
            $connection->person->id,
            $connection->scopes,
            app(Tenancy::class)->enter($connection->siteId(), fn (): array => TenantProbe::query()->pluck('value')->all()),
        ];
        // nothing of the website is left behind for whoever uses the connection next
        $seen[] = [app(CurrentSite::class)->hasId(), DB::transactionLevel(), (string) DB::scalar("select current_setting('app.current_site_id', true)")];
    });
    $own = ['A' => [$people['A']->id, ['mcp:read'], ['A']], 'B' => [$people['B']->id, ['mcp:read', 'mcp:import'], ['B']]];
    $clean = [false, 0, ''];

    $expected = [];
    // each step: whose token, at whose address
    foreach (['AA', 'BB', 'AB', 'AA', 'BA', 'BB', 'BB', 'AA', 'AB', 'BB', 'BA', 'AA'] as $step) {
        [$token, $address] = str_split($step);
        mcpCall($tokens[$token], $ulids[$address]);
        array_push($expected, $token === $address ? $own[$address] : 401, $clean);
    }

    expect($seen)->toBe($expected);
});
