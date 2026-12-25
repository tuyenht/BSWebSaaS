<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Actions;

use App\Modules\Audit\AuditService;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Mcp\Enums\StopScreen;
use App\Modules\Mcp\Exceptions\ApplicationTaken;
use App\Modules\Mcp\Models\McpGrant;
use App\Modules\Mcp\Support\ConsentRequest;
use App\Modules\Mcp\Support\ConsentRules;
use App\Modules\Tenancy\Context\Tenancy;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Bridge\User as UserEntity;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use RuntimeException;

/**
 * A person allowed an application to work in a website: the connection, its one-time code and the line in the
 * website's log are written together or not at all, in that website's own context.
 */
final readonly class AllowConnection
{
    /** The server is made only when used: building it reads the signing key. */
    public function __construct(private Tenancy $tenancy, private ConsentRules $rules, private Container $container) {}

    /** @return string|StopScreen where to send the browser, with the code; or why it is refused now */
    public function handle(ConsentRequest $asked, int $siteId, User $user, Request $request): string|StopScreen
    {
        try {
            return $this->tenancy->enter($siteId, function () use ($asked, $siteId, $user, $request): string|StopScreen {
                // The person's row first, then the application's: a password change, or their removal from the
                // platform's staff, waits for this consent and then finds its code, or this consent waits for it
                // and is refused, as the rules are asked only now and of the row as it is now.
                $user = $user->lockUnderSamePassword();
                $refusal = $this->rules->refusal($asked, $siteId, $user, $request, lock: true);
                if ($refusal !== null) {
                    return $refusal;
                }

                $this->connect($asked, $siteId, $user);

                return $this->code($asked, $user);
            });
        } catch (ApplicationTaken) {
            return StopScreen::OtherWebsite;
        } catch (PasswordReplaced) {
            return StopScreen::Expired;
        }
    }

    /** @throws ApplicationTaken */
    private function connect(ConsentRequest $asked, int $siteId, User $user): void
    {
        $grant = McpGrant::query()->where('oauth_client_id', $asked->clientId)->first();
        $action = $grant !== null && $grant->scopes !== $asked->scopes ? 'mcp.connection.scopes_changed' : 'mcp.connection.allowed';
        $grant ??= new McpGrant(['user_id' => $user->id, 'oauth_client_id' => $asked->clientId]);
        $grant->scopes = $asked->scopes;

        try {
            $grant->saveOrFail();
        } catch (UniqueConstraintViolationException $taken) {
            throw new ApplicationTaken('This application belongs to another website.', previous: $taken);
        }

        Audit::recordOrFail($action, [
            'site_id' => $siteId,
            AuditService::BY_PLATFORM => true,   // only the platform's staff connect an application
            'actor_id' => $user->id,
            'actor_label' => $user->email,
            'auditable_type' => McpGrant::class,
            'auditable_id' => $grant->id,
            'meta' => ['connection' => $grant->ulid, 'scopes' => $grant->scopes],
        ]);
    }

    private function code(ConsentRequest $asked, User $user): string
    {
        $request = new AuthorizationRequest;
        $request->setGrantTypeId('authorization_code');
        $request->setClient(new Client($asked->clientId, RegisterApplication::NAME, [$asked->redirectUri]));
        $request->setUser(new UserEntity((string) $user->id));
        $request->setRedirectUri($asked->redirectUri);
        $request->setState($asked->state);
        $request->setScopes(array_map(static fn (string $scope): Scope => new Scope($scope), $asked->scopes));
        $request->setCodeChallenge($asked->challenge);
        $request->setCodeChallengeMethod('S256');
        $request->setAuthorizationApproved(true);

        $address = $this->container->make(AuthorizationServer::class)
            ->completeAuthorizationRequest($request, new Response)->getHeaderLine('Location');

        return $address !== '' ? $address : throw new RuntimeException('The authorization server gave no address to answer at.');
    }
}
