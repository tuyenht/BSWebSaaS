<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Components\SectionProps;

/**
 * How the form draws one «Số liệu» item (SectionProps::STAT_ITEM, the stats block's items and the CTA's
 * side_items), by its kind (board 27): a number shows «Con số» and «Đơn vị»; «Đếm số năm» asks for the
 * start year and says what the page prints («7+»); «Mốc năm» asks for the year. A year kind prints no
 * unit (the page locks it to "+" or prints none), so its unit field is hidden, its value kept. A year
 * outside 1900…this year is said in red: the page leaves that item out (SectionProps::statEntries).
 */
final class StatItemForm
{
    /**
     * @param  array<array-key, mixed>  $item
     * @return array{kind: string, value_label: string, hint: string, warn: bool, suffix: bool}
     */
    public static function describe(array $item): array
    {
        $kind = SectionProps::choice($item, 'kind', SectionProps::STAT_KINDS);
        $value = SectionProps::statNumber($item['value'] ?? null);

        if ($kind === 'number') {
            return [
                'kind' => $kind,
                'value_label' => PropLabel::for('value'),
                'hint' => $value === null ? Cast::string(__('entries.stat_hint_empty')) : '',
                'warn' => false,
                'suffix' => true,
            ];
        }

        $year = SectionProps::currentYear();
        $valid = $value !== null && $value >= SectionProps::STAT_YEAR_MIN && $value <= $year;
        if ($value !== null && ! $valid) {
            $hint = Cast::string(__('entries.stat_hint_bad_year', ['min' => SectionProps::STAT_YEAR_MIN, 'max' => $year]));
        } elseif ($kind === 'years') {
            $hint = $value === null
                ? Cast::string(__('entries.stat_hint_years_empty'))
                : Cast::string(__('entries.stat_hint_years', ['n' => $year - $value]));
        } else {
            $hint = Cast::string(__('entries.stat_hint_year'));
        }

        return [
            'kind' => $kind,
            'value_label' => Cast::string(__($kind === 'years' ? 'entries.stat_value_years' : 'entries.stat_value_year')),
            'hint' => $hint,
            'warn' => $value !== null && ! $valid,
            'suffix' => false,
        ];
    }
}
