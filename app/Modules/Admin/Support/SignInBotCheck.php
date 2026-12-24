<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\BotCheck\BotCheckGauge;
use App\Modules\Shared\Support\BotCheck\BotCheckResult;
use App\Modules\Shared\Support\BotCheck\BotCheckScope;
use App\Modules\Tenancy\Context\CurrentSite;

/**
 * The background bot check of the sign-in page and the password-reset request, on this request's website (or the
 * platform console). Counted only: neither page reads the answer, and nothing about the account is counted.
 */
final class SignInBotCheck
{
    /** Where the page asks for its challenge, on its own host. */
    public const string ADDRESS = '/_check/login';

    public const string RESET = 'reset';

    /** @param  string|null  $page  RESET for the reset request; null for the sign-in */
    public static function observe(?string $payload, ?string $page = null): ?BotCheckResult
    {
        return app(BotCheckGauge::class)->observe(BotCheckScope::Login, self::website(), '', $payload, request()->userAgent(), $page);
    }

    /** The password of that try was right. */
    public static function passed(?BotCheckResult $result): void
    {
        if ($result !== null) {
            app(BotCheckGauge::class)->passed($result, self::website());
        }
    }

    private static function website(): ?int
    {
        $site = app(CurrentSite::class);

        return $site->hasId() ? $site->id() : null;
    }
}
