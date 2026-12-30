<?php

declare(strict_types=1);

namespace App\Modules\Identity\Passkeys;

use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticationExtensions\AuthenticationExtension;
use Webauthn\AuthenticationExtensions\AuthenticationExtensions;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * A member's passkeys: making one (registration) and proving one (assertion), on one host.
 *
 * A passkey is bound to the exact host it is made on: the relying party id is that host and the
 * browser's origin must be exactly `https://<host>` (no other port, no subdomain). Each ceremony
 * starts with options that carry a fresh 32-byte challenge, kept in the session with the member,
 * the host and an expiry; finishing pulls it from the session BEFORE checking the browser's answer,
 * so a challenge is used once whatever the outcome. The authenticator learns the member's ulid as
 * the user handle, never the bigint id.
 *
 * Every refusal (expired or missing challenge, another member or host, wrong origin, bad signature,
 * a sign counter that went backwards, malformed input) reads the same to the caller: false/null.
 * The reason stays in the library; nothing here tells an attacker which check failed.
 *
 * Nothing here is on record: the Audit module sits above Identity, so the admin side
 * (Admin\Support\AccountPasskeys, PasskeySignIn) writes the audit lines.
 *
 * User verification (the device's PIN, fingerprint or face) is PREFERRED when a passkey is made and
 * when it is the second step after a password (assertionOptions(), verify()): there it is a possession
 * factor like the app's code, and REQUIRED would shut out security keys without a PIN. Where a passkey
 * replaces the password too (primaryOptions(), verifyPrimary()) it is REQUIRED in the options, and an
 * answer whose UV flag is not set is refused. The two sign-in ceremonies keep their challenges apart:
 * neither accepts an answer to the other's.
 *
 * A passkey may replace the password only while two things hold, both read from what was stored before the
 * answer at hand:
 * - its device has checked who is using it at a moment when the member was also proved another way: when the
 *   passkey was made, or at step two since. That is `uvInitialized` in the stored record; missing counts as
 *   no. Nothing takes it back, so a passkey that signed in alone with such a check before both were asked for
 *   goes on doing so;
 * - it is known under the password the account has now (`is_first_factor`): it was made by a member who had just
 *   proved who they are, or passed step two with such a check since. Everything that gives an account another
 *   password calls requirePasswordFirst().
 * Step two (verify()) raises both together or neither. An answer given instead of the password raises neither,
 * whatever it says of the person: nothing else vouches for them there.
 */
final readonly class PasskeyService
{
    /** Passkeys one member may hold on one host. */
    public const int MAX_PER_HOST = 10;

    /** How long the browser may take, and how long a challenge stays usable (seconds). */
    public const int TTL = 300;

    public const string REGISTER = 'passkey.register';

    private const string ASSERT = 'passkey.assert';

    private const string PRIMARY = 'passkey.primary';

    /** COSE ids: ES256 (every platform authenticator), RS256 (Windows Hello on older builds). */
    private const array ALGORITHMS = [-7, -257];

    private SerializerInterface $serializer;

    public function __construct()
    {
        $this->serializer = (new WebauthnSerializerFactory(
            new AttestationStatementSupportManager([new NoneAttestationStatementSupport]),
        ))->create();
    }

    /**
     * The options for navigator.credentials.create() (JSON), and the challenge kept for register().
     * The member's passkeys on this host are excluded, so one authenticator is not added twice.
     * The browser is also asked whether the passkey made is discoverable (credProps; admin-passkey.js reads it).
     * $context is kept with the challenge for the caller's record (registrationContext()).
     */
    public function registrationOptions(User $user, string $host, ?string $context = null): string
    {
        $options = PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create($host, $host),
            user: PublicKeyCredentialUserEntity::create($user->email, $user->ulid, $user->name !== '' ? $user->name : $user->email),
            challenge: random_bytes(32),
            pubKeyCredParams: array_map(PublicKeyCredentialParameters::createPk(...), self::ALGORITHMS),
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $this->descriptors($user, $host),
            timeout: self::TTL * 1000,
            extensions: AuthenticationExtensions::create([AuthenticationExtension::create('credProps', true)]),
        );

        return $this->remember(self::REGISTER, $user, $host, $options, $context);
    }

    /** The context the pending registration challenge was made with; read it before register() takes it. */
    public function registrationContext(): ?string
    {
        return $this->contextOf(self::REGISTER);
    }

    private function contextOf(string $kind): ?string
    {
        $kept = session($kind);
        $context = is_array($kept) ? ($kept['context'] ?? null) : null;

        return is_string($context) ? $context : null;
    }

    /**
     * Checks the browser's answer to registrationOptions() and keeps the new passkey. Null when it
     * is refused, when the member already holds MAX_PER_HOST passkeys on this host, or when the
     * same authenticator credential is already on record (for anyone). With no name given, it is
     * called after its provider, else after the device $userAgent names (PasskeyProviders).
     *
     * The new passkey may replace the password at once if its device checked who was using it, so the caller
     * hands out registrationOptions() only to a member who just proved who they are (Admin\Support\AccountPasskeys:
     * the password typed again, or a code of step two passed minutes ago). Made without that check, it passes
     * step two with one first (verify()).
     *
     * $discoverable is what the browser said about the new passkey (null: it did not say), kept for the account
     * page's text (Passkey::canSignInAlone()). Nothing signed vouches for it, so nothing is allowed or refused by it.
     *
     * @throws PasswordReplaced the account no longer has the password $user was loaded with
     */
    public function register(User $user, string $host, string $response, ?string $name = null, string $userAgent = '', ?bool $discoverable = null): ?Passkey
    {
        $options = $this->recall(self::REGISTER, $user, $host, PublicKeyCredentialCreationOptions::class);
        $credential = $this->credential($response);
        if ($options === null || $credential === null || ! $credential->response instanceof AuthenticatorAttestationResponse) {
            return null;
        }

        try {
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies($host)->creationCeremony())
                ->check($credential->response, $options, $host);
        } catch (Throwable) {
            return null;
        }

        $credentialId = Base64UrlSafe::encodeUnpadded($record->publicKeyCredentialId);
        $label = $name === null ? null : (mb_substr(trim($name), 0, 80) ?: null);
        $label ??= mb_substr(PasskeyProviders::defaultName($record->aaguid->toRfc4122(), $userAgent), 0, 80);

        try {
            return $this->keep($user, $host, $credentialId, $record, $label, $discoverable);
        } catch (UniqueConstraintViolationException) {
            // the same credential sent for two members at the same moment: the second one is refused
            return null;
        }
    }

    private function keep(User $user, string $host, string $credentialId, CredentialRecord $record, string $label, ?bool $discoverable): ?Passkey
    {
        return DB::transaction(function () use ($user, $host, $credentialId, $record, $label, $discoverable): ?Passkey {
            // the member row is the lock that makes the cap hold for adds sent side by side
            $user->lockUnderSamePassword();
            if (Passkey::query()->where('user_id', $user->id)->where('rp_id', $host)->count() >= self::MAX_PER_HOST
                || Passkey::query()->where('credential_id', $credentialId)->exists()) {
                return null;
            }

            $passkey = new Passkey([
                'user_id' => $user->id,
                'rp_id' => $host,
                'credential_id' => $credentialId,
                'credential' => $this->store($record),
                'name' => $label,
            ]);
            $passkey->forceFill(['is_first_factor' => true, 'is_discoverable' => $discoverable])->save();

            return $passkey;
        });
    }

    /** Whether the member holds a passkey for this host (the sign-in step offers it only then). */
    public function has(User $user, string $host): bool
    {
        return self::heldAt($user, $host)->exists();
    }

    /**
     * The member's passkeys for this host, for has() and for a statement that asks more than that at once.
     *
     * @return Builder<Passkey>
     */
    public static function heldAt(User $user, string $host): Builder
    {
        return Passkey::query()->where('user_id', $user->id)->where('rp_id', $host);
    }

    /**
     * The options for navigator.credentials.get() (JSON), listing only the member's passkeys on
     * this host; null when there are none (no challenge is kept then).
     */
    public function assertionOptions(User $user, string $host): ?string
    {
        $allowed = $this->descriptors($user, $host);
        if ($allowed === []) {
            return null;
        }

        $options = PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: $host,
            allowCredentials: $allowed,
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            timeout: self::TTL * 1000,
        );

        return $this->remember(self::ASSERT, $user, $host, $options);
    }

    /**
     * Checks the browser's answer to assertionOptions(): one of THIS member's passkeys on THIS host
     * signed THIS challenge. The counter check and the saved counter run under a row lock, which
     * stops a copied key only on authenticators that count; synced passkeys (iCloud, Google) always
     * report 0, and the library then skips the counter. The session is not locked either, so two
     * requests sent side by side in one session can both read the challenge before one pull is
     * saved; each still needs a valid signature from the member's own passkey.
     *
     * Unknown only when a live challenge was answered with a credential no member holds on this
     * host (a passkey removed here but still in the member's provider), so the browser may be told
     * to forget it; another member's passkey on this host reads as Refused, never as Unknown.
     *
     * A passkey that passes with the device's check of the person may replace the password from now on. That
     * check is asked for, not required: without it the passkey passes this step all the same and gains nothing.
     * Nor does it when $mayGain is false. The answer names a passkey whose device had never been known to check
     * the person until now (PasskeyStepTwoProof::$raised), not one that only passed again after a new password.
     *
     * The member's row is locked first, as every change of a password does, and must still have the password
     * $user was loaded with: step two under a password replaced meanwhile is refused and leaves the passkey
     * as that change set it.
     */
    public function verify(User $user, string $host, string $response, bool $mayGain): PasskeyStepTwoProof
    {
        $options = $this->recall(self::ASSERT, $user, $host, PublicKeyCredentialRequestOptions::class);
        $credential = $this->credential($response);
        if ($options === null || $credential === null || ! $credential->response instanceof AuthenticatorAssertionResponse) {
            return new PasskeyStepTwoProof(PasskeyCheck::Refused);
        }
        $assertion = $credential->response;
        $gains = $mayGain && $assertion->authenticatorData->isUserVerified();
        $credentialId = Base64UrlSafe::encodeUnpadded($credential->rawId);

        try {
            return DB::transaction(function () use ($user, $host, $credentialId, $assertion, $gains, $options): PasskeyStepTwoProof {
                $user->lockUnderSamePassword();
                $passkey = Passkey::query()
                    ->where('user_id', $user->id)
                    ->where('rp_id', $host)
                    ->where('credential_id', $credentialId)
                    ->lockForUpdate()
                    ->first();
                if ($passkey === null) {
                    $held = Passkey::query()->where('credential_id', $credentialId)->where('rp_id', $host)->exists();

                    return new PasskeyStepTwoProof($held ? PasskeyCheck::Refused : PasskeyCheck::Unknown);
                }

                $asked = $passkey->askedThePerson();
                if (! $this->proved($passkey, $user, $host, $assertion, $options, $gains ? ['is_first_factor' => true] : [])) {
                    return new PasskeyStepTwoProof(PasskeyCheck::Refused);
                }

                return new PasskeyStepTwoProof(PasskeyCheck::Passed, ! $asked && $passkey->askedThePerson() ? $passkey : null);
            });
        } catch (PasswordReplaced) {
            return new PasskeyStepTwoProof(PasskeyCheck::Refused);
        }
    }

    /**
     * The options for navigator.credentials.get() (JSON) when the passkey replaces the password: no
     * member is known yet, so no passkey is listed and nothing is looked up, and the device must verify
     * who is using it. $email, when one was typed first, is kept with the challenge (primaryEmail()).
     */
    public function primaryOptions(string $host, ?string $email = null): string
    {
        $options = PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: $host,
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: self::TTL * 1000,
        );

        return $this->remember(self::PRIMARY, null, $host, $options, $email);
    }

    /** The email the pending primaryOptions() challenge was made with; read it before takePrimaryChallenge(). */
    public function primaryEmail(): ?string
    {
        return $this->contextOf(self::PRIMARY);
    }

    /**
     * Takes the pending primaryOptions() challenge for verifyPrimary(), which needs one. Null when this
     * session holds none for $host, it ran out, or another request has it: there is nothing to check an
     * answer against then.
     *
     * A challenge is taken once even by requests sent side by side in one session, which could both read
     * it before one saves the session: the first to mark it in the cache has it.
     */
    public function takePrimaryChallenge(string $host): ?PublicKeyCredentialRequestOptions
    {
        $options = $this->recall(self::PRIMARY, null, $host, PublicKeyCredentialRequestOptions::class);

        return $options !== null && Cache::add('passkey-primary-used:'.hash('sha256', $options->challenge), 1, self::TTL) ? $options : null;
    }

    /**
     * Checks the browser's answer to $options (takePrimaryChallenge()) and says whose passkey on THIS
     * host signed THIS challenge. The member comes from the passkey on record; the answer must also carry
     * their user handle. The caller decides whether that member may sign in here, and with this passkey
     * alone (PasskeyProof::$firstFactor).
     *
     * Alone is for a passkey that held both marks before this answer (the class text); this answer's own check
     * of the person adds none, however often it is tried.
     *
     * They are read under the passkey's row lock, and the member after it: a change of the password
     * sets `is_first_factor` back before it commits, so it either is seen here or waits, and the member returned
     * then still has the old password. A session signed in as that member ends at its next request,
     * because it keeps a hash of the password it began with (TrackSignedInDevice).
     *
     * A passkey that signed options which listed none was found by the device itself, so it is discoverable
     * whatever was said when it was made: kept with the counter, also when the caller then turns the member
     * away. primaryOptions() lists none, an email typed first or not.
     */
    public function verifyPrimary(string $host, PublicKeyCredentialRequestOptions $options, string $response): PasskeyProof
    {
        $credential = $this->credential($response);
        if ($credential === null || ! $credential->response instanceof AuthenticatorAssertionResponse) {
            return new PasskeyProof(PasskeyCheck::Refused);
        }
        $assertion = $credential->response;
        if (! $assertion->authenticatorData->isUserVerified()) {
            return new PasskeyProof(PasskeyCheck::NotUserVerified);
        }
        $credentialId = Base64UrlSafe::encodeUnpadded($credential->rawId);

        return DB::transaction(function () use ($host, $credentialId, $assertion, $options): PasskeyProof {
            $passkey = Passkey::query()->where('rp_id', $host)->where('credential_id', $credentialId)->lockForUpdate()->first();
            if ($passkey === null) {
                return new PasskeyProof(PasskeyCheck::Unknown);
            }
            $firstFactor = $passkey->is_first_factor && $passkey->askedThePerson();
            $user = User::query()->find($passkey->user_id);
            if (! $user instanceof User || ($assertion->userHandle ?? '') === ''
                || ! $this->proved($passkey, $user, $host, $assertion, $options, $options->allowCredentials === [] ? ['is_discoverable' => true] : [])) {
                return new PasskeyProof(PasskeyCheck::Refused);
            }

            return new PasskeyProof(
                PasskeyCheck::Passed,
                $user,
                // the flag is signed, and proved() refuses one that differs from the flag on record
                deviceBound: ! $assertion->authenticatorData->isBackupEligible(),
                firstFactor: $firstFactor,
            );
        });
    }

    /**
     * Whether $user's $passkey (its row locked by the caller) signed $options; the new sign counter, and
     * $marks with it, are kept then. `is_first_factor` is marked only for a step two passed with a check of the
     * person, and `uvInitialized` is raised with it and by no other answer: the library would raise it for any
     * with such a check, so what it leaves there is replaced.
     *
     * @param  array{is_first_factor?: true, is_discoverable?: true}  $marks
     */
    private function proved(Passkey $passkey, User $user, string $host, AuthenticatorAssertionResponse $assertion, PublicKeyCredentialRequestOptions $options, array $marks = []): bool
    {
        $record = $this->load($passkey->credential);
        if ($record === null) {
            return false;
        }
        $asked = $record->uvInitialized;

        try {
            $record = AuthenticatorAssertionResponseValidator::create($this->ceremonies($host)->requestCeremony())
                ->check($record, $assertion, $options, $host, $user->ulid);
        } catch (Throwable) {
            return false;
        }

        $record->uvInitialized = isset($marks['is_first_factor']) ? true : $asked;
        $passkey->forceFill(['credential' => $this->store($record), 'last_used_at' => now(), ...$marks])->save();

        return true;
    }

    /** The credential id (base64url, as stored) a browser's answer names, or null when it is not one. */
    public function credentialIdOf(string $response): ?string
    {
        $credential = $this->credential($response);

        return $credential === null ? null : Base64UrlSafe::encodeUnpadded($credential->rawId);
    }

    /**
     * The member's credential ids on this host (base64url, as the browser gives them), for the
     * browser's list of passkeys this site still accepts.
     *
     * @return list<string>
     */
    public function credentialIds(User $user, string $host): array
    {
        /** @var list<string> $ids */
        $ids = Passkey::query()->where('user_id', $user->id)->where('rp_id', $host)->orderBy('id')->pluck('credential_id')->all();

        return $ids;
    }

    /** The user handle the authenticator holds for the member (their ulid's bytes), base64url as the library sends it. */
    public static function userHandle(User $user): string
    {
        return Base64UrlSafe::encodeUnpadded($user->ulid);
    }

    /**
     * Renames one of the member's own passkeys on this host; the renamed one, or null when there is
     * no such passkey. $name is already checked by the caller.
     */
    public function rename(User $user, string $host, string $ulid, string $name): ?Passkey
    {
        $passkey = Passkey::query()->where('user_id', $user->id)->where('rp_id', $host)->where('ulid', $ulid)->first();
        $passkey?->forceFill(['name' => $name])->save();

        return $passkey;
    }

    /**
     * Removes one of the member's own passkeys for this host by its ulid; the removed one, or null
     * when there is no such passkey. A session on one host never touches a passkey of another.
     */
    public function remove(User $user, string $host, string $ulid): ?Passkey
    {
        $passkey = Passkey::query()->where('user_id', $user->id)->where('rp_id', $host)->where('ulid', $ulid)->first();
        $passkey?->delete();

        return $passkey;
    }

    /** Removes the member's passkeys added at $since or later, on every host. Returns how many. */
    public function removeAddedSince(User $user, CarbonInterface $since): int
    {
        return Cast::int(Passkey::query()->where('user_id', $user->id)->where('created_at', '>=', $since)->delete());
    }

    /**
     * The account gets another password: from here on none of the member's passkeys, on any host, replaces
     * the password until it has passed step two again, with the device's check of the person. They
     * keep working at step two. Called in the transaction that stores the new password, after the member's row
     * is locked.
     */
    public function requirePasswordFirst(User $user): void
    {
        Passkey::query()->where('user_id', $user->id)->where('is_first_factor', true)->update(['is_first_factor' => false]);
    }

    /** @return list<PublicKeyCredentialDescriptor> */
    private function descriptors(User $user, string $host): array
    {
        $descriptors = [];
        foreach (Passkey::query()->where('user_id', $user->id)->where('rp_id', $host)->pluck('credential') as $stored) {
            $record = is_array($stored) ? $this->load($stored) : null;
            if ($record !== null) {
                $descriptors[] = $record->getPublicKeyCredentialDescriptor();
            }
        }

        return $descriptors;
    }

    /** The checks for this host: the origin must be exactly https://<host>, no subdomain. */
    private function ceremonies(string $host): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins(['https://'.$host], false);

        return $factory;
    }

    private function remember(string $kind, ?User $user, string $host, PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options, ?string $context = null): string
    {
        $json = $this->serializer->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ]);
        session()->put($kind, [
            'user' => $user?->id,
            'account' => $user?->signInFingerprint(),
            'host' => $host,
            'until' => now()->getTimestamp() + self::TTL,
            'options' => $json,
            'context' => $context,
        ]);

        return $json;
    }

    /**
     * The options kept by remember(), taken out of the session first: null when there are none,
     * they ran out, or they were made for another member or host ($user null: for no member yet), or
     * before the member got another password or address (User::signInFingerprint()).
     *
     * @template T of PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    private function recall(string $kind, ?User $user, string $host, string $class): ?object
    {
        $kept = session()->pull($kind);
        if (! is_array($kept)
            || ($kept['user'] ?? null) !== $user?->id
            || ($user !== null && ! $user->signsInAs(Cast::string($kept['account'] ?? null)))
            || ($kept['host'] ?? null) !== $host
            || ! is_int($kept['until'] ?? null) || $kept['until'] < now()->getTimestamp()
            || ! is_string($kept['options'] ?? null)) {
            return null;
        }

        try {
            $options = $this->serializer->deserialize($kept['options'], $class, 'json');
        } catch (Throwable) {
            return null;
        }

        return $options instanceof $class ? $options : null;
    }

    private function credential(string $response): ?PublicKeyCredential
    {
        if ($response === '' || strlen($response) > 65_536) {
            return null;
        }

        try {
            return $this->serializer->deserialize($response, PublicKeyCredential::class, 'json');
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function store(CredentialRecord $record): array
    {
        $decoded = json_decode($this->serializer->serialize($record, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]), true, flags: JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> $decoded a JSON object: the record's fields by name */
        return $decoded;
    }

    /** @param  array<mixed>  $stored */
    private function load(array $stored): ?CredentialRecord
    {
        try {
            return $this->serializer->deserialize(json_encode($stored, JSON_THROW_ON_ERROR), CredentialRecord::class, 'json');
        } catch (Throwable) {
            return null;
        }
    }
}
