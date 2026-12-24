<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

/**
 * An access token. Its text is signed, not hidden, and the library writes the person's id into it: here the
 * subject is the application, and a call finds the person from the token's row.
 */
final class AccessToken implements AccessTokenEntityInterface
{
    use AccessTokenTrait;
    use EntityTrait;
    use TokenEntityTrait;

    /** @return non-empty-string */
    private function getSubjectIdentifier(): string
    {
        return $this->getClient()->getIdentifier();
    }
}
