<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

/**
 * Encrypts a website's stored secrets (tracking tokens, signing keys) with the platform's settings
 * key. Lives in Shared\Contracts so a feature module (Storefront's tracking) can keep secrets
 * without depending on the Admin module that owns the key and its cipher (acyclic boundary).
 */
interface SecretBox
{
    public function encrypt(#[\SensitiveParameter] string $plain): string;

    /** The plain secret, or '' when the payload is empty or can no longer be decrypted. */
    public function decrypt(string $payload): string;
}
