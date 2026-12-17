<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Cloudflare Turnstile server-side verification (§23/R20). When no secret is configured
 * (e.g. local/dev) verification is SKIPPED (returns true) so the form still works behind the
 * honeypot + rate-limit; it never fails open silently when a secret IS set — a missing/invalid
 * token then returns false and the submission is flagged for review. Callers that cannot tolerate a
 * lockout (login) may fail-open on a Cloudflare OUTAGE only, via $failOpenOnTransportError: no
 * connection, or a 5xx. Any other answer (a 4xx, a 429) is Cloudflare refusing, never an outage.
 *
 * Each token is taken once here before it is sent: Cloudflare's own «already redeemed» state
 * spreads over its network with a delay, so two posts of one token side by side could both pass.
 * The first one adds a replay key (sha256 of the token, in the limiter's cache store, for a
 * token's whole life); a second one is refused, and so is any token when that store fails.
 */
final class TurnstileVerifier
{
    /** Cloudflare's tokens are far shorter; a longer one is refused before any call. */
    public const int MAX_TOKEN_LENGTH = 2048;

    /** A token lives 300 s (Cloudflare); its replay key lives as long. */
    private const int TOKEN_LIFE_SECONDS = 300;

    /**
     * Both keys present — the single signal to RENDER and ENFORCE the challenge together. Gating the
     * widget and the server check on one thing stops a half-set config from either showing a widget
     * that is never verified (ornamental) or enforcing a check with no widget (self-lockout).
     */
    public function isConfigured(): bool
    {
        return Cast::string(config('services.turnstile.site_key')) !== ''
            && Cast::string(config('services.turnstile.secret_key')) !== '';
    }

    /**
     * @param  bool  $failOpenOnTransportError  When Cloudflare ITSELF is unreachable (network error or
     *                                          5xx), the token could not be verified either way. The storefront keeps failing CLOSED (a lead is
     *                                          captured as spam, recoverable). Login passes true so a Cloudflare outage doesn't lock EVERY admin
     *                                          out — the token was present, only verification was impossible, and password + 2FA + rate-limit
     *                                          still gate. A missing/invalid token always fails, regardless of this flag.
     * @param  string|null  $hostname  When given, the token must have been solved on that host (the
     *                                 `hostname` Cloudflare reports): one site key serves several hosts,
     *                                 and a token solved on another of them is refused here.
     * @param  string  $scope  what the token was solved for (e.g. `login:{host}`, `lead:{site id}`): the
     *                         replay key is kept per scope
     */
    public function verify(?string $token, ?string $ip = null, bool $failOpenOnTransportError = false, ?string $hostname = null, string $scope = 'any'): bool
    {
        $secret = Cast::string(config('services.turnstile.secret_key'));

        if ($secret === '') {
            return true; // Not configured — rely on honeypot + rate-limit.
        }

        if (! is_string($token) || $token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return false; // A missing/blank/oversized token is a hard fail — never fail-open on this.
        }

        if (! $this->firstUse($token, $scope)) {
            return false;
        }

        try {
            $response = Http::asForm()
                ->connectTimeout(2)
                ->timeout(3)
                ->post(Cast::string(config('services.turnstile.verify_url')), [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ]);
        } catch (ConnectionException $e) {
            report($e); // Cloudflare unreachable / timed out.

            return $failOpenOnTransportError;
        } catch (Throwable $e) {
            report($e); // anything else is not an outage: refuse

            return false;
        }

        if ($response->serverError()) {
            // Cloudflare 5xx — verification impossible, not a rejected token. Report so a fail-open is
            // observable (mirrors the transport-exception branch), then apply the caller's policy.
            report(new RuntimeException('Turnstile siteverify returned HTTP '.$response->status()));

            return $failOpenOnTransportError;
        }

        if (! $response->successful()) {
            return false; // a 4xx or a 429: Cloudflare answered, and did not accept the token
        }

        if ($response->json('success') !== true) {
            return false;
        }
        $solvedOn = $response->json('hostname');

        return $hostname === null || (is_string($solvedOn) && strcasecmp($solvedOn, $hostname) === 0);
    }

    /** Takes the token's replay key; false when it was taken before or the store cannot say. */
    private function firstUse(string $token, string $scope): bool
    {
        $store = config('cache.limiter');

        try {
            return Cache::store(is_string($store) && $store !== '' ? $store : null)
                ->add('turnstile-used:'.$scope.':'.hash('sha256', $token), 1, self::TOKEN_LIFE_SECONDS);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
