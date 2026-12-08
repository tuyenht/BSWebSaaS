<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Contracts\SecretBox;

/** SecretBox backed by SecretCipher: the dedicated settings key, AES-256-GCM. */
final class SecretCipherBox implements SecretBox
{
    #[\Override]
    public function encrypt(#[\SensitiveParameter] string $plain): string
    {
        return SecretCipher::encrypt($plain);
    }

    #[\Override]
    public function decrypt(string $payload): string
    {
        return SecretCipher::decrypt($payload);
    }
}
