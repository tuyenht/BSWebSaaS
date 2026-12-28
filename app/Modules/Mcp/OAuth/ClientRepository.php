<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Str;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;

/**
 * The applications that registered themselves (RegisterApplication): public ones, not stopped, by their uuid
 * alone. Passport's own repository also reads ids that carry their data in themselves, and keeps answers.
 */
final readonly class ClientRepository implements ClientRepositoryInterface
{
    /** Holds the application's row until the transaction ends, so an exchange and a stop follow each other. */
    #[\Override]
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $client = $clientIdentifier !== '' && Str::isUuid($clientIdentifier)
            ? Passport::client()->newQuery()->whereKey($clientIdentifier)->where('revoked', false)->whereNull('secret')->lockForUpdate()->first()
            : null;

        return $client === null ? null : new Client($clientIdentifier, Cast::string($client->getAttribute('name')), $client->redirect_uris, grantTypes: $client->grant_types);
    }

    /** Asked only for an application with a secret: there is none. */
    #[\Override]
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return false;
    }
}
