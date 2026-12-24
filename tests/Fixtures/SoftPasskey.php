<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use RuntimeException;

/**
 * A software authenticator for tests: a real P-256 key that answers navigator.credentials.create()
 * and .get() the way a browser would (clientDataJSON, authenticator data, "none" attestation, an
 * ECDSA signature). Nothing is faked on the server side: the WebAuthn library checks what this
 * produces exactly as it checks a phone's answer. The origin, the relying party id and the sign
 * counter can be bent per call to play an attacker or a cloned key.
 */
final class SoftPasskey
{
    public readonly string $rawId;

    public int $counter = 0;

    private OpenSSLAsymmetricKey $key;

    private string $userHandle = '';

    /**
     * @param  string  $aaguid  the provider's AAGUID it reports (all zeros: provider unknown)
     * @param  bool  $backupEligible  whether it says the passkey may sync to the member's other devices
     */
    public function __construct(
        public readonly string $host,
        public readonly string $aaguid = '00000000-0000-0000-0000-000000000000',
        public readonly bool $backupEligible = false,
    ) {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new RuntimeException('openssl could not make a P-256 key');
        }
        $this->key = $key;
        $this->rawId = random_bytes(16);
    }

    /** The answer to registration options (JSON in, JSON out). */
    /** @param  array<string, mixed>  $clientExtra  more clientDataJSON fields (crossOrigin, topOrigin …) */
    public function create(string $optionsJson, ?string $origin = null, array $clientExtra = [], string $format = 'none', bool $userVerified = true): string
    {
        $options = json_decode($optionsJson, true, flags: JSON_THROW_ON_ERROR);
        $this->userHandle = Base64UrlSafe::decodeNoPadding(rtrim((string) $options['user']['id'], '='));
        $clientData = $this->clientData('webauthn.create', (string) $options['challenge'], $origin, $clientExtra);

        $ec = openssl_pkey_get_details($this->key)['ec'] ?? throw new RuntimeException('no EC details');
        $cose = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)));

        $authData = hash('sha256', (string) $options['rp']['id'], true)
            .chr(($userVerified ? 0x45 : 0x41) | $this->backupFlags()) // user present (+ user verified) + attested credential data
            .pack('N', $this->counter)
            .(string) hex2bin(str_replace('-', '', $this->aaguid))
            .pack('n', strlen($this->rawId)).$this->rawId
            .$cose;

        $attestation = MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create($format))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authData));

        return json_encode([
            'id' => $this->id(),
            'rawId' => $this->id(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $attestation),
                'transports' => ['internal'],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The answer to sign-in options: signs the challenge; the counter goes up by one unless given.
     *
     * @param  array<string, mixed>  $clientExtra  more clientDataJSON fields (crossOrigin, topOrigin …)
     * @param  bool  $userVerified  whether it says it checked who is using it (PIN, fingerprint, face)
     * @param  bool|null  $backupEligible  the «may sync» flag of this answer alone; null: the authenticator's own
     * @param  string|null  $userHandle  the user handle of this answer ('' for none); null: the one kept at create()
     */
    public function get(string $optionsJson, ?string $origin = null, ?int $counter = null, ?string $rpId = null, array $clientExtra = [], bool $userVerified = true, ?bool $backupEligible = null, ?string $userHandle = null): string
    {
        $options = json_decode($optionsJson, true, flags: JSON_THROW_ON_ERROR);
        $this->counter = $counter ?? $this->counter + 1;
        $clientData = $this->clientData('webauthn.get', (string) $options['challenge'], $origin, $clientExtra);
        $authData = hash('sha256', $rpId ?? (string) $options['rpId'], true).chr(($userVerified ? 0x05 : 0x01) | $this->backupFlags($backupEligible)).pack('N', $this->counter);

        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return json_encode([
            'id' => $this->id(),
            'rawId' => $this->id(),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientData),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authData),
                'signature' => Base64UrlSafe::encodeUnpadded((string) $signature),
                'userHandle' => Base64UrlSafe::encodeUnpadded($userHandle ?? $this->userHandle),
            ],
        ], JSON_THROW_ON_ERROR);
    }

    public function id(): string
    {
        return Base64UrlSafe::encodeUnpadded($this->rawId);
    }

    /** The user handle the site gave at create(), base64url as this authenticator sends it back. */
    public function userHandle(): string
    {
        return Base64UrlSafe::encodeUnpadded($this->userHandle);
    }

    /** Backup eligible (and backed up) flags of the authenticator data, when it syncs. */
    private function backupFlags(?bool $eligible = null): int
    {
        return $eligible ?? $this->backupEligible ? 0x18 : 0;
    }

    /** @param  array<string, mixed>  $extra */
    private function clientData(string $type, string $challenge, ?string $origin, array $extra = []): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => rtrim($challenge, '='),
            'origin' => $origin ?? 'https://'.$this->host,
            'crossOrigin' => false,
            ...$extra,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
