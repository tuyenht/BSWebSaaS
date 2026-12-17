<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Shared\Support\TurnstileVerifier;
use App\Modules\Tenancy\Support\SignupHost;

/**
 * The Cloudflare Turnstile check on sign-up, failing closed. Unlike sign-in (LoginTurnstile, which an
 * operator may switch off and which lets a Cloudflare outage through so nobody is locked out), sign-up
 * creates accounts and sends mail for whoever asks, so:
 *  - without both keys it refuses every sign-up, except on a developer's machine or in tests
 *    (APP_ENV local or testing), where the form must work without Cloudflare;
 *  - a missing or rejected token, or Cloudflare unreachable, is a refusal;
 *  - the token must have been solved on the sign-up host: the site key is shared with the websites'
 *    forms, and a token solved on one of them is refused;
 *  - there is no switch to turn it off.
 */
final readonly class SignupTurnstile
{
    public function __construct(private TurnstileVerifier $verifier) {}

    /** Whether the page shows the challenge widget (the keys are set). */
    public function active(): bool
    {
        return $this->verifier->isConfigured();
    }

    public function passes(?string $token, ?string $ip = null): bool
    {
        if (! $this->verifier->isConfigured()) {
            return app()->environment('local', 'testing');
        }

        return $this->verifier->verify($token, $ip, failOpenOnTransportError: false, hostname: SignupHost::host() ?? '', scope: 'signup');
    }
}
