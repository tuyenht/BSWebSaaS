<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Support\BotCheck\BotCheckResult;
use App\Modules\Shared\Support\BotCheck\BotCheckScope;

/**
 * A check, invisible to the visitor, that a public form was sent from a real browser. The driver is chosen in
 * config (`botcheck.driver`). `$website` is the website's id, null on the platform's own host; `$form` is the
 * contact form's key, '' for the sign-in pages. A challenge answers only for the three it was made for.
 */
interface BotChallenge
{
    /**
     * A new challenge for the visitor's browser to solve; null when this driver sets none.
     *
     * @return array<string, mixed>|null
     */
    public function issue(BotCheckScope $scope, ?int $website, string $form = ''): ?array;

    /**
     * Checks what came back, and spends it: a second use is told apart. Never throws, whatever $payload holds.
     * Null when this driver checks nothing here.
     */
    public function verify(BotCheckScope $scope, ?int $website, string $form, mixed $payload): ?BotCheckResult;
}
