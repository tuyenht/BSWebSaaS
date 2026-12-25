<?php

declare(strict_types=1);

use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Feature/Mcp/helpers.php';

/*
 * The tools of websites A and B called one after the other in one worker: one application instance, one
 * database connection, nothing thrown away between two calls (a worker resets more than this does). Each answer
 * must be the website's own, after a refused call too, and no website's context may stay open.
 */

beforeEach(function (): void {
    mcpWebsites();
    mcpOn();
});

afterEach(function (): void {
    mcpOff();
    mcpWebsites();
});

it('answers each website with its own rows only, refused calls between them too', function (): void {
    $ulids = ['A' => MCP_SITE_A, 'B' => MCP_SITE_B];
    $languages = ['A' => ['vi'], 'B' => ['vi', 'en']];
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 2, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $tokens = [];
    foreach (['A' => 1, 'B' => 2] as $name => $site) {
        $tokens[$name] = mcpToken(mcpStaff(), mcpRegistered(), $ulids[$name]);
        mcpImported($site, "https://old.example/of-{$name}", ['entry_id' => mcpPage($site, '/here-'.strtolower($name))]);
    }
    $clean = static fn (): array => [app(CurrentSite::class)->hasId(), DB::transactionLevel(), (string) DB::scalar("select current_setting('app.current_site_id', true)")];

    foreach (['A', 'B', 'B', 'A', 'x', 'B', 'A', 'x', 'A', 'B'] as $name) {
        if ($name === 'x') {
            mcpToolRefused(mcpTool($tokens['A'], 'list_imported', ['cursor' => 'no-cursor'], fresh: false), 'fields_invalid');
            mcpTool($tokens['A'], 'list_imported', ulid: MCP_SITE_B, fresh: false)->assertUnauthorized();
        } else {
            $list = mcpAnswer(mcpTool($tokens[$name], 'list_imported', ulid: $ulids[$name], fresh: false));
            $website = mcpAnswer(mcpTool($tokens[$name], 'get_website', ulid: $ulids[$name], fresh: false));
            expect(array_column($list['items'], 'path'))->toBe(['/here-'.strtolower($name)])
                ->and($list['items'][0]['old']['link'])->toBe("https://old.example/of-{$name}")
                ->and([$website['name'], $website['hosts']])->toBe([$name, [strtolower($name).'.test']])
                ->and(array_column($website['languages'], 'code'))->toBe($languages[$name]);
        }
        expect($clean())->toBe([false, 0, '']);
    }
});
