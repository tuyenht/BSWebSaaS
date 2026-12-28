<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck;

use App\Modules\Shared\Contracts\BotChallenge;

/**
 * The driver `turnstile`: the Turnstile box alone. Cloudflare sets the challenge itself, so none is issued
 * here, and the token is checked where the box is drawn (TurnstileVerifier, by the sign-in and the contact
 * form). It works once only: looking at it here as well would spend it and refuse a real visitor there.
 */
final readonly class TurnstileChallenge implements BotChallenge
{
    #[\Override]
    public function issue(BotCheckScope $scope, ?int $website, string $form = ''): ?array
    {
        return null;
    }

    #[\Override]
    public function verify(BotCheckScope $scope, ?int $website, string $form, mixed $payload): ?BotCheckResult
    {
        return null;
    }
}
