<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Consent;

/**
 * The visitor's consent choice as their browser carries it, for the server's own sends (a form's lead).
 * The page is kept at the edge, one copy for every visitor, so only the request that posts a form can
 * tell the server what this visitor chose.
 *
 * The contract the website's consent script writes and this class reads:
 *  - name `__Host-bs_consent`: the browser keeps it to the website's host over HTTPS (Secure, path `/`,
 *    no Domain), so another website under a shared parent domain (a platform base domain, a
 *    province's `hanoi.edu.vn` above its schools) can neither plant nor shadow it, and the caller reads
 *    it only when the browser sent exactly one of the name (only a planted one can be a second);
 *  - name PLAIN on a page over plain HTTP on a customer's own domain only (before its HTTPS is on,
 *    where the browser drops a `__Host-` cookie): the script writes it for the host alone (no Domain),
 *    and the caller reads it only for a request not over HTTPS when it is the one consent cookie that
 *    came, NAME included (a browser sends no `__Host-` cookie over HTTP, so one there is planted).
 *    Never on a platform subdomain, whatever the scheme: its base domain is shared, so one website
 *    could write PLAIN for every other; there both the script (the page's `s` flag, ConsentBanner)
 *    and the caller (ResolvedHost::$isPlatformSubdomain) keep to NAME. This fallback is unreachable
 *    on prod today (the origin answers every HTTP request with a 308 to HTTPS); it is defence in depth
 *    for a customer's domain served over HTTP;
 *  - value `v2.<analytics><ads><functional>.<answers>`: each digit `1` (granted) or `0` (not granted),
 *    in that order, the same three groups a consent record stores (ConsentRecord `choices`); then the
 *    notices the choice answers, `<locale>:<version>` (ConsentNotices::LOCALE, ::VERSION), one per
 *    language, joined by `~`, at most ANSWERS. Example: `v2.110.vi:2026-12~en:default-0123456789ab` =
 *    analytics and ads granted, functional not, as an answer to those two notices.
 *
 * Read strictly: anything but exactly that shape (`v1` without the notices, a missing or extra digit,
 * spaces, upper case, an encoded value) grants nothing. A choice counts only for the notice it answers
 * (answering()): the caller compares that with the notice the website shows now, so a choice made
 * for other words, or in another language only, grants nothing. A browser asking not to be tracked
 * (Sec-GPC or DNT) is stronger than the cookie: the caller checks it first and sends nothing whatever
 * the cookie says.
 */
final readonly class ConsentCookie
{
    public const string NAME = '__Host-bs_consent';

    /** The name over plain HTTP, where the browser drops a `__Host-` cookie. */
    public const string PLAIN = 'bs_consent';

    /** How many notices one cookie names at most (the script keeps the newest). */
    public const int ANSWERS = 8;

    private const string ANSWER = '[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?:[A-Za-z0-9._-]{1,64}';

    /** @param  array<string, string>  $answers  version by locale */
    private function __construct(public bool $analytics, public bool $ads, public bool $functional, private array $answers = []) {}

    /** The choice $value carries, or nothing granted when it is absent or not exactly the contract's shape. */
    public static function parse(?string $value): self
    {
        $pattern = '/\Av2\.([01])([01])([01])\.('.self::ANSWER.'(?:~'.self::ANSWER.'){0,'.(self::ANSWERS - 1).'})\z/';
        if ($value === null || preg_match($pattern, $value, $parts) !== 1) {
            return self::none();
        }
        $answers = [];
        foreach (explode('~', $parts[4]) as $answer) {
            [$locale, $version] = explode(':', $answer, 2);
            $answers[$locale] ??= $version;
        }

        return new self($parts[1] === '1', $parts[2] === '1', $parts[3] === '1', $answers);
    }

    public static function none(): self
    {
        return new self(false, false, false);
    }

    /** Whether the choice grants Analytics or Ads, the groups a lead's sends need. */
    public function grantsTracking(): bool
    {
        return $this->analytics || $this->ads;
    }

    /** The version of the notice of $locale this choice answers, or null when it answers none in $locale. */
    public function answering(string $locale): ?string
    {
        return $this->answers[$locale] ?? null;
    }
}
