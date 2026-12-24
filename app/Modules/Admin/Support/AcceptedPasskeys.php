<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/**
 * The member's passkeys this host still accepts, after one was removed: what the browser's
 * PublicKeyCredential.signalAllAcceptedCredentials() takes, so the member's provider can drop the
 * removed one. Ids are base64url (no padding), as the browser gives them. $connectionsEnded is for the screen
 * only: how many outside applications stopped with the removal.
 */
final readonly class AcceptedPasskeys
{
    /** @param  list<string>  $credentialIds */
    public function __construct(
        public string $rpId,
        public string $userId,
        public array $credentialIds,
        public int $connectionsEnded = 0,
    ) {}

    /** @return array{rpId: string, userId: string, allAcceptedCredentialIds: list<string>} */
    public function toArray(): array
    {
        return ['rpId' => $this->rpId, 'userId' => $this->userId, 'allAcceptedCredentialIds' => $this->credentialIds];
    }
}
