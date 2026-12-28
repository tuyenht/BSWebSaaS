<?php

$platformHost = env('PLATFORM_HOST', 'platform.bswebsaas.test');

return [

    /*
    |--------------------------------------------------------------------------
    | Connections of outside applications to a website
    |--------------------------------------------------------------------------
    |
    | enabled: the one switch. Off by default: every address of the MCP module answers "not found". On,
    | they answer only while Passport's two key files are readable too (McpConnections::available).
    |
    */

    'connections' => [
        'enabled' => (bool) env('MCP_CONNECTIONS_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Settings laravel/mcp reads
    |--------------------------------------------------------------------------
    |
    | allowed_origins: the browser origins a call may come from; an application on the person's own
    | computer sends none. redirect_domains and custom_schemes belong to the library's own registration
    | address, which this application does not open: kept to this computer all the same. No outside MCP
    | servers are used, so the library's example clients are left out.
    |
    */

    'allowed_origins' => ['https://'.$platformHost],
    'redirect_domains' => ['http://localhost', 'http://127.0.0.1', 'http://[::1]'],
    'custom_schemes' => [],
    'authorization_server' => 'https://'.$platformHost,
    'clients' => [],

];
