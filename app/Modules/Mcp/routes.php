<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Modules\Mcp\Http\Controllers\MetadataController;
use App\Modules\Mcp\Http\Controllers\RegisterController;
use App\Modules\Mcp\Http\Controllers\TokenController;
use App\Modules\Mcp\Http\Middleware\NeverStored;
use App\Modules\Mcp\Http\Middleware\RequireConnectionsOn;
use App\Modules\Mcp\Providers\McpServiceProvider;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\Route;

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
        Route::post('/mcp/oauth/register', RegisterController::class)->middleware('throttle:'.McpServiceProvider::REGISTER_LIMITER)->name('mcp.oauth.register');
        Route::post('/mcp/oauth/token', TokenController::class)->middleware('throttle:'.McpServiceProvider::TOKEN_LIMITER)->name('mcp.oauth.token');
    });
