<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

use App\Modules\Shared\Support\Cast;

/**
 * What the rows of a header or footer point at that somebody could delete: shared blocks, forms and files
 * of the library (a picture, or the file a button opens), each an upper-case ulid named once. Read from
 * the stored value as RowsParser understands it, so what it leaves out is not named here, whatever the
 * language. Whether a thing still exists is not asked. Pure: no query, no request state.
 */
final readonly class RowSources
{
    /** The settings that hold rows, in the group `storefront`. */
    public const array SETTINGS = ['header', 'footer'];

    /**
     * @param  list<string>  $blocks
     * @param  list<string>  $forms
     * @param  list<string>  $files
     */
    private function __construct(public array $blocks, public array $forms, public array $files) {}

    /** @param  string  $setting  one of SETTINGS; of a value that holds no rows nothing is named */
    public static function of(string $setting, mixed $raw): self
    {
        if (! ChromeRows::saved($raw)) {
            return new self([], [], []);
        }
        // the default language only adds problems, which are not asked for here
        $value = ($setting === 'header' ? RowsParser::header($raw, '') : RowsParser::footer($raw, ''))['value'];

        $blocks = $forms = $files = [];
        // an item that shares another's words points at nothing of its own
        foreach (RowsParser::owners($value) as $item) {
            $pick = Cast::string($item['pick'] ?? null);
            match (ItemType::tryFrom(Cast::string($item['t'] ?? null))) {
                ItemType::Block => $blocks[] = $pick,
                ItemType::Form => $forms[] = $pick,
                ItemType::Image => array_push($files, ...Cast::strings($item['pics'] ?? null)),
                default => null,
            };
            $do = Cast::arr($item['do'] ?? null);
            if (($do['k'] ?? null) === 'file') {
                $files[] = Cast::string($do['media'] ?? null);
            }
        }

        return new self(self::ulids($blocks), self::ulids($forms), self::ulids($files));
    }

    /**
     * @param  list<string>  $named
     * @return list<string>
     */
    private static function ulids(array $named): array
    {
        return array_values(array_unique(array_filter(array_map(strtoupper(...), $named), static fn (string $ulid): bool => $ulid !== '')));
    }
}
