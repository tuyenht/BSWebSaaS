<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Modules\Mcp\Http\Controllers\MetadataController;
use App\Modules\Mcp\Http\Controllers\RegisterController;
use App\Modules\Mcp\Http\Controllers\TokenController;
use App\Modules\Mcp\Http\Middleware\AuthenticateConnection;
use App\Modules\Mcp\Http\Middleware\LimitBody;
use App\Modules\Mcp\Http\Middleware\NeverStored;
use App\Modules\Mcp\Http\Middleware\RequireConnectionsOn;
use App\Modules\Mcp\Providers\McpServiceProvider;
use App\Modules\Mcp\Server\WebsiteServer;
use App\Modules\Mcp\Support\ResourceAddress;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;

/*
 * What an outside application calls by itself, on the platform host only: no session, no cookie, no CSRF
 * token, so none of these runs the `web` group. The consent screen, which a signed-in person opens in a
 * browser, stands beside the console's own routes in routes/web.php.
 */
Route::domain(Cast::string(config('tenancy.platform_host')))
    ->middleware([AddSecurityHeaders::class, RequireConnectionsOn::class, 'throttle:'.McpServiceProvider::METADATA_LIMITER])
    ->group(function (): void {
        Route::get('/.well-known/oauth-protected-resource/mcp/sites/{ulid}', [MetadataController::class, 'resource'])->name('mcp.metadata.resource');
        Route::get('/.well-known/oauth-authorization-server', [MetadataController::class, 'server'])->name('mcp.metadata.server');
    });

Route::domain(Cast::string(config('tenancy.platform_host')))
    ->middleware([AddSecurityHeaders::class, NeverStored::class, RequireConnectionsOn::class])
    ->group(function (): void {
        Route::post('/mcp/oauth/register', RegisterController::class)->middleware(['throttle:'.McpServiceProvider::REGISTER_LIMITER, LimitBody::class.':'.McpServiceProvider::OAUTH_BODY])->name('mcp.oauth.register');
        Route::post('/mcp/oauth/token', TokenController::class)->middleware(['throttle:'.McpServiceProvider::TOKEN_LIMITER, LimitBody::class.':'.McpServiceProvider::OAUTH_BODY])->name('mcp.oauth.token');
    });

// The MCP server of one website. The library answers GET and DELETE with "method not allowed" and serves POST.
// Its own 401 header names no error and an address we do not have: AuthenticateConnection writes ours.
Route::domain(Cast::string(config('tenancy.platform_host')))
    ->where(['ulid' => ResourceAddress::ULID])
    ->middleware([AddSecurityHeaders::class, NeverStored::class, RequireConnectionsOn::class, ValidateOrigin::class, 'throttle:'.McpServiceProvider::CALL_LIMITER, LimitBody::class.':'.McpServiceProvider::CALL_BODY])
    ->group(function (): void {
        Mcp::web('/mcp/sites/{ulid}', WebsiteServer::class)
            ->middleware(AuthenticateConnection::class)
            ->withoutMiddleware(AddWwwAuthenticateHeader::class)
            ->name('mcp.site');
    });
