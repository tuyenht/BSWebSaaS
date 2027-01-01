<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;

/**
 * The notice above a header that has rows, from the stored `storefront.notice` value, whose `on` and
 * `texts` are those of a website without rows too. There StorefrontChrome::notice() goes on drawing it;
 * here a language without words gets those of the default one. Pure: the day is the caller's.
 */
final readonly class ChromeNotice
{
    /**
     * @param  array<string, mixed>|null  $do  what the words open, a ButtonLink value as in ChromeItem; null = only words
     * @param  string|null  $until  the last day it shows (2027-02-20), in the website's time zone: a page kept in a cache must not outlive it
     */
    private function __construct(public string $text, public ?array $do, public string $bg, public ?string $until) {}

    /**
     * @param  string  $today  the day it is where the website is, 2027-02-20
     * @return self|null null = nothing is drawn and no room is left for it
     */
    public static function of(mixed $raw, string $locale, string $default, string $today): ?self
    {
        $value = RowsParser::notice(is_array($raw) ? $raw : [], $default)['value'];
        $words = Cast::arr($value['texts'] ?? null);
        $text = Cast::stringOrNull($words[$locale] ?? $words[$default] ?? null);
        $until = Cast::stringOrNull($value['until'] ?? null);
        if (($value['on'] ?? null) !== true || $text === null || ($until !== null && $until < $today)) {
            return null;
        }

        return new self(
            $text,
            isset($value['do']) ? Cast::arr($value['do']) : null,
            RowOptions::drawn(Cast::string($value['bg'] ?? null, RowOptions::NOTICE_BACKGROUNDS[0])),
            $until,
        );
    }
}
