<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Shared\Support\Cast;

/**
 * What a sign-in provider's answer says about an email address: the one place that reads it.
 */
final class ProviderMailbox
{
    /**
     * The email the provider asserts as verified, or null: a provider that says nothing about it
     * (Facebook) counts as "not verified".
     *
     * @param  array<array-key, mixed>  $info
     */
    public static function verified(array $info, string $provider): ?string
    {
        $email = $info[Cast::string(config("oauth.providers.$provider.email_field"), 'email')] ?? null;

        return ($info['email_verified'] ?? false) === true && is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * Whether the provider asserted, as verified, this very mailbox.
     *
     * @param  array<array-key, mixed>  $info
     */
    public static function vouchesFor(array $info, string $provider, string $mailbox): bool
    {
        $email = self::verified($info, $provider);

        return $email !== null && mb_strtolower($email) === mb_strtolower($mailbox);
    }

    /**
     * Whether the provider also runs that verified mailbox, so whoever holds the provider's account holds
     * the mailbox today: a Gmail address, or one of a Google Workspace (the `hd` claim). Any other address was
     * proved to Google once, when it was added to the account, and may have passed to someone else since.
     *
     * @param  array<array-key, mixed>  $info
     */
    public static function runs(array $info, string $provider): bool
    {
        $email = self::verified($info, $provider);
        if ($provider !== 'google' || $email === null) {
            return false;
        }
        $domain = mb_strtolower(substr((string) strrchr($email, '@'), 1));

        return in_array($domain, ['gmail.com', 'googlemail.com'], true) || Cast::string($info['hd'] ?? null) !== '';
    }
}
