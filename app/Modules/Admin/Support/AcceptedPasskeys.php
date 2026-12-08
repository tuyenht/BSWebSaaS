<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/**
 * The member's passkeys this host still accepts, after one was removed: what the browser's
 * PublicKeyCredential.signalAllAcceptedCredentials() takes, so the member's provider can drop the
 * removed one. Ids are base64url (no padding), as the browser gives them.
 */
final readonly class AcceptedPasskeys
{
    /** @param  list<string>  $credentialIds */
    public function __construct(
        public string $rpId,
        public string $userId,
        public array $credentialIds,
    ) {}

    /** @return array{rpId: string, userId: string, allAcceptedCredentialIds: list<string>} */
    public function toArray(): array
    {
        return ['rpId' => $this->rpId, 'userId' => $this->userId, 'allAcceptedCredentialIds' => $this->credentialIds];
    }
}
