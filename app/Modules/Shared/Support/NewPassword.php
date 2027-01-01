<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use SensitiveParameter;

/**
 * The rule of a new password where no admin form asks it: on the server (a console command, the first
 * account's), held to Password::defaults() like those forms, and on the public sign-up form, which asks the
 * two halves apart, the length first and the list of leaked passwords only once the bot check passed.
 */
final class NewPassword
{
    /** Why it is refused, in a sentence for the person typing; null when it may be used. */
    public static function refusal(#[SensitiveParameter] string $password): ?string
    {
        return self::why($password, Password::defaults());
    }

    /** The list of leaked passwords alone, asked of an outside service: one that does not answer refuses nobody. */
    public static function leaked(#[SensitiveParameter] string $password): ?string
    {
        return self::why($password, Password::min(1)->uncompromised());
    }

    private static function why(#[SensitiveParameter] string $password, Password $rule): ?string
    {
        $check = Validator::make(['password' => $password], ['password' => ['required', 'string', $rule]]);

        return $check->fails() ? $check->errors()->first('password') : null;
    }
}
