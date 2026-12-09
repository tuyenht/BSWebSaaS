<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

/**
 * The visitor's consent choice as their browser carries it, for the server's own sends (a form's lead).
 * The page is kept at the edge, one copy for every visitor, so only the request that posts a form can
 * tell the server what this visitor chose.
 *
 * The contract the website's consent script writes and this class reads:
 *  - name `bs_consent`, first-party, path `/`;
 *  - value `v1.<analytics><ads><functional>`, each digit `1` (granted) or `0` (not granted), in that
 *    order, the same three groups a consent record stores (ConsentRecord `choices`). Example: `v1.110`
 *    = analytics and ads granted, functional not.
 *
 * Read strictly: anything but exactly that shape (another version, a missing or extra digit, spaces,
 * upper case, an encoded value) grants nothing. A browser asking not to be tracked (Sec-GPC or DNT) is
 * stronger than the cookie: the caller checks it first and sends nothing whatever the cookie says.
 */
final readonly class ConsentCookie
{
    public const string NAME = 'bs_consent';

    private const string PATTERN = '/\Av1\.([01])([01])([01])\z/';

    private function __construct(public bool $analytics, public bool $ads, public bool $functional) {}

    /** The choice $value carries, or nothing granted when it is absent or not exactly the contract's shape. */
    public static function parse(?string $value): self
    {
        if ($value === null || preg_match(self::PATTERN, $value, $digits) !== 1) {
            return self::none();
        }

        return new self($digits[1] === '1', $digits[2] === '1', $digits[3] === '1');
    }

    public static function none(): self
    {
        return new self(false, false, false);
    }
}
