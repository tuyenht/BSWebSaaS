<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\AiKeySecret;
use App\Modules\Shared\Support\Cast;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use JsonException;

/**
 * Encrypts AI provider keys per row (AES-256-GCM, authenticated) with the settings key
 * (SETTINGS_ENCRYPTION_KEY, separate from APP_KEY — the key SecretCipher uses). The plaintext binds
 * the secret to its key's and its provider's ulid, so a ciphertext copied to another row is refused,
 * and to the endpoint the key was stored for (the provider's `base_url`, null for the provider's own
 * default): once the provider's endpoint changes, the key is refused instead of being sent to the new
 * host, and must be entered again. A payload without its endpoint is refused too.
 * `cipher_version` names the keyring entry that encrypted a row: a rotation adds an entry, encrypts new
 * rows with it and re-encrypts old ones, without a moment where a stored key cannot be read.
 */
final class AiKeyCipher
{
    /** The keyring entry new rows are encrypted with. */
    public const int CURRENT_VERSION = 1;

    public function encrypt(string $keyUlid, string $providerUlid, ?string $baseUrl, #[\SensitiveParameter] string $secret): string
    {
        try {
            $plain = json_encode(['k' => $keyUlid, 'p' => $providerUlid, 'u' => $baseUrl, 's' => $secret], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw new AiKeyUnreadable('The AI key could not be encoded.');
        }

        return $this->encrypter(self::CURRENT_VERSION)->encryptString($plain);
    }

    public function decrypt(string $keyUlid, string $providerUlid, ?string $baseUrl, #[\SensitiveParameter] string $payload, int $version): AiKeySecret
    {
        try {
            $data = json_decode($this->encrypter($version)->decryptString($payload), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw new AiKeyUnreadable("AI key {$keyUlid} cannot be decrypted (keyring version {$version}).");
        }

        if (! is_array($data) || ($data['k'] ?? null) !== $keyUlid || ($data['p'] ?? null) !== $providerUlid || ! is_string($data['s'] ?? null)) {
            throw new AiKeyUnreadable("AI key {$keyUlid} is bound to another key or provider.");
        }
        if (! array_key_exists('u', $data) || $data['u'] !== $baseUrl) {
            throw new AiKeyUnreadable("AI key {$keyUlid} was stored for another endpoint of its provider: enter it again.");
        }

        return new AiKeySecret($data['s']);
    }

    private function encrypter(int $version): Encrypter
    {
        $configured = Cast::string($this->keyring()[$version] ?? null);
        $key = str_starts_with($configured, 'base64:') ? (base64_decode(substr($configured, 7), true) ?: '') : $configured;

        if (strlen($key) !== 32) {
            throw new AiKeyUnreadable("Keyring version {$version} has no 32-byte key (SETTINGS_ENCRYPTION_KEY).");
        }

        return new Encrypter($key, 'aes-256-gcm');
    }

    /** @return array<int, mixed> version => configured key */
    private function keyring(): array
    {
        return [1 => config('admin.encryption_key')];
    }
}
