<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;

/**
 * The last line of a footer that has rows: always drawn, whatever its stored values are. The company's
 * legal name and number, and the seal of the Ministry of Industry and Trade, stand in it when no row above
 * shows them; they come from the company information and are not part of this.
 */
final readonly class ChromeCopyright
{
    /**
     * @param  string|null  $holder  null = the website's name
     * @param  int|null  $startYear  shown before the present year when it is an earlier one
     * @param  string|null  $creditLabel  who made the website; null = not said
     * @param  string|null  $creditUrl  an absolute web address, never without a label
     * @param  string  $align  l or c
     * @param  string  $links  the code of the group of policy links, '' = none
     */
    private function __construct(
        public ?string $holder,
        public ?int $startYear,
        public ?string $creditLabel,
        public ?string $creditUrl,
        public string $align,
        public string $bg,
        public string $links,
    ) {}

    /** @param  array<array-key, mixed>  $footer  the stored `storefront.footer` value */
    public static function of(array $footer, string $locale, string $default): self
    {
        $value = RowsParser::copyright($footer, $default, 9999)['value'];
        $line = Cast::arr($value['copyright'] ?? null);
        $credit = Cast::arr($value['credit'] ?? null);
        $text = static function (mixed $text) use ($locale, $default): ?string {
            $words = Cast::arr($text);

            return Cast::stringOrNull(is_array($text) ? ($words[$locale] ?? $words[$default] ?? null) : $text);
        };
        $label = $text($credit['label'] ?? null);

        return new self(
            holder: $text($line['holder'] ?? null),
            startYear: isset($line['start_year']) ? Cast::int($line['start_year']) : null,
            creditLabel: $label,
            creditUrl: $label === null ? null : Cast::stringOrNull($credit['url'] ?? null),
            align: Cast::string($line['align'] ?? null, RowOptions::COPYRIGHT_ALIGN[0]),
            bg: RowOptions::drawn(Cast::string($line['bg'] ?? null, RowOptions::COPYRIGHT_BACKGROUNDS[0])),
            links: Cast::string($line['links'] ?? null),
        );
    }
}
