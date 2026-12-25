<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Providers;

use App\Modules\Identity\Events\PasswordChanged;
use App\Modules\Mcp\Actions\EndConnectionsOfPerson;
use App\Modules\Mcp\Actions\EndTokens;
use App\Modules\Mcp\Console\PruneApplications;
use App\Modules\Mcp\Console\RevokeConnection;
use App\Modules\Mcp\Listeners\StopConnectionsOfRemovedStaff;
use App\Modules\Mcp\Listeners\StopConnectionsOnPasswordChange;
use App\Modules\Mcp\OAuth\AccessTokenRepository;
use App\Modules\Mcp\OAuth\AuthCodeRepository;
use App\Modules\Mcp\OAuth\ClientRepository;
use App\Modules\Mcp\OAuth\RefreshTokenRepository;
use App\Modules\Mcp\OAuth\RotatingRefreshTokenGrant;
use App\Modules\Mcp\OAuth\S256AuthCodeGrant;
use App\Modules\Mcp\OAuth\ScopeRepository;
use App\Modules\Mcp\OAuth\TokenResponse;
use App\Modules\Mcp\Support\ConnectionsOfWebsite;
use App\Modules\Rbac\Events\PlatformStaffJoined;
use App\Modules\Rbac\Events\PlatformStaffRemoved;
use App\Modules\Shared\Contracts\OutsideConnections;
use App\Modules\Shared\Contracts\WebsiteConnections;
use App\Modules\Shared\Support\ClientAddress;
use DateInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Console\KeysCommand;
use Laravel\Passport\Console\PurgeCommand;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\ResourceServer;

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

    public const string TOKEN_LIMITER = 'mcp-token';

    public const string CALL_LIMITER = 'mcp-call';

    /** The longest body, in bytes, of a registration or a token request: a few addresses, or one code or token. */
    public const int OAUTH_BODY = 32 * 1024;

    /** The longest body, in bytes, of one call. */
    public const int CALL_BODY = 1024 * 1024;

    /** How long a one-time code, a token and its renewal last; the renewal's year counts from its last use. */
    private const string CODE_LIFE = 'PT5M';

    private const string TOKEN_LIFE = 'PT1H';

    private const string REFRESH_LIFE = 'P365D';

    /** The servers are made per request and only when used: their parts read the current website, and a key file. */
    public function register(): void
    {
        // the account screen counts and ends a person's connections through Shared
        $this->app->bind(OutsideConnections::class, EndConnectionsOfPerson::class);
        // and the platform's page of a website its connections
        $this->app->bind(WebsiteConnections::class, ConnectionsOfWebsite::class);

        $this->app->scoped(AuthorizationServer::class, static function (Application $app): AuthorizationServer {
            $server = new AuthorizationServer(
                $app->make(ClientRepository::class),
                $app->make(AccessTokenRepository::class),
                $app->make(ScopeRepository::class),
                new CryptKey('file://'.Passport::keyPath('oauth-private.key'), null, false),
                Passport::tokenEncryptionKey($app->make(Encrypter::class)),
                new TokenResponse,
            );

            $code = new S256AuthCodeGrant($app->make(AuthCodeRepository::class), $app->make(RefreshTokenRepository::class), new DateInterval(self::CODE_LIFE), $app->make(EndTokens::class));
            $code->setRefreshTokenTTL(new DateInterval(self::REFRESH_LIFE));
            $server->enableGrantType($code, new DateInterval(self::TOKEN_LIFE));

            $refresh = new RotatingRefreshTokenGrant($app->make(RefreshTokenRepository::class));
            $refresh->setRefreshTokenTTL(new DateInterval(self::REFRESH_LIFE));
            $server->enableGrantType($refresh, new DateInterval(self::TOKEN_LIFE));

            return $server;
        });
        $this->app->scoped(ResourceServer::class, static fn (Application $app): ResourceServer => new ResourceServer(
            $app->make(AccessTokenRepository::class),
            new CryptKey('file://'.Passport::keyPath('oauth-public.key'), null, false),
        ));
    }

    public function boot(): void
    {
        // There is no table of device codes; the purge would look for it.
        Passport::$deviceCodeGrantEnabled = false;

        $this->registerLimiters();
        $this->loadRoutesFrom(__DIR__.'/../routes.php');
        View::addNamespace('mcp', __DIR__.'/../resources/views');

        // Built by the request's own application when the event fires: named by class, the dispatcher would
        // build them from the application Octane booted, which knows no website.
        Event::listen(static fn (PlatformStaffRemoved $event) => app(StopConnectionsOfRemovedStaff::class)->handle($event));
        Event::listen(static fn (PlatformStaffJoined $event) => app(StopConnectionsOfRemovedStaff::class)->handle($event));
        Event::listen(static fn (PasswordChanged $event) => app(StopConnectionsOnPasswordChange::class)->handle($event));

        if ($this->app->runningInConsole()) {
            $this->commands([KeysCommand::class, PurgeCommand::class, RevokeConnection::class, PruneApplications::class]);
        }
    }

    private function registerLimiters(): void
    {
        RateLimiter::for(self::METADATA_LIMITER, static fn (): Limit => Limit::perMinute(120)->by('mcp-metadata:'.ClientAddress::current()));
        RateLimiter::for(self::REGISTER_LIMITER, static fn (): array => [
            Limit::perMinute(10)->by('mcp-register-minute:'.ClientAddress::current()),
            Limit::perHour(20)->by('mcp-register-hour:'.ClientAddress::current()),
            // far below what the platform takes in a day (RegisterApplication::PER_DAY), so one address cannot use that up
            Limit::perDay(40)->by('mcp-register-day:'.ClientAddress::current()),
        ]);
        RateLimiter::for(self::TOKEN_LIMITER, static fn (): Limit => Limit::perMinute(60)->by('mcp-token:'.ClientAddress::current()));
        RateLimiter::for(self::CALL_LIMITER, static fn (): Limit => Limit::perMinute(120)->by('mcp-call:'.ClientAddress::current()));
    }
}
