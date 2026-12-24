<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Providers;

use App\Modules\Shared\Support\ClientAddress;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Console\KeysCommand;
use Laravel\Passport\Console\PurgeCommand;
use Laravel\Passport\Passport;

/**
 * Outside applications (Claude MCP clients) connected to one website. Laravel Passport stores their
 * tokens, but its own provider stays unloaded (composer.json, dont-discover): it would open /oauth/…, the
 * website's sign-in with Google and Facebook, and accept kinds of tokens nobody asked for. This provider
 * takes what is used from it. Nothing here reads the switch, a key or the database while booting.
 */
final class McpServiceProvider extends ServiceProvider
{
    public const string METADATA_LIMITER = 'mcp-metadata';

    public const string REGISTER_LIMITER = 'mcp-register';

    public function boot(): void
    {
        // There is no table of device codes; the purge would look for it.
        Passport::$deviceCodeGrantEnabled = false;

        $this->registerLimiters();
        $this->loadRoutesFrom(__DIR__.'/../routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([KeysCommand::class, PurgeCommand::class]);
        }
    }

    private function registerLimiters(): void
    {
        RateLimiter::for(self::METADATA_LIMITER, static fn (): Limit => Limit::perMinute(120)->by('mcp-metadata:'.ClientAddress::current()));
        RateLimiter::for(self::REGISTER_LIMITER, static fn (): array => [
            Limit::perMinute(10)->by('mcp-register-minute:'.ClientAddress::current()),
            Limit::perHour(50)->by('mcp-register-hour:'.ClientAddress::current()),
        ]);
    }
}
