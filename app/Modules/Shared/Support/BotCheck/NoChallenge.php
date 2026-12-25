<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck;

use App\Modules\Shared\Contracts\BotChallenge;

/** The driver `off`: nothing is asked of the browser, nothing is checked, nothing is counted. */
final readonly class NoChallenge implements BotChallenge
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
