<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use SensitiveParameter;

/**
 * A new password typed on the server (a console command), held to the rule every form asks: the platform's
 * shortest length and the check against known leaked passwords (Password::defaults()).
 */
final class NewPassword
{
    /** Why it is refused, in a sentence for the person typing; null when it may be used. */
    public static function refusal(#[SensitiveParameter] string $password): ?string
    {
        $check = Validator::make(['password' => $password], ['password' => ['required', 'string', Password::defaults()]]);

        return $check->fails() ? $check->errors()->first('password') : null;
    }
}
