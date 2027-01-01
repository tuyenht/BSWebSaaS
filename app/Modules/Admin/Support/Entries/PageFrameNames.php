<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Entries;

use App\Modules\Shared\Support\Cast;
use App\Modules\Theme\Rendering\PageFrame;

/**
 * «Khung trang» as the admin names it (boards 07 and 27): each ready-made choice with its two captions,
 * each part and its values. One place for the builder's card, the select of «Thuộc tính trang», the
 * history, the pending change and the overwrite question, so they never name a frame two ways. The values
 * themselves are PageFrame's.
 *
 * @phpstan-import-type Frame from PageFrame
 */
final class PageFrameNames
{
    /** A ready-made choice's name; one that is none of them: «Tự chỉnh trong Trình dựng». */
    public static function preset(string $name): string
    {
        return Cast::string(__('entries.fr.p_'.$name));
    }

    /** What the choice draws, in the few words of the builder's picture choices. */
    public static function caption(string $name): string
    {
        return Cast::string(__('entries.fr.c_'.$name));
    }

    /** What the choice draws, as the select of «Thuộc tính trang» says it; one the website does not draw yet says so. */
    public static function text(string $name): string
    {
        return Cast::string(__('entries.fr.t_'.(isset(PageFrame::PRESETS[$name]) && ! self::drawn($name) ? 'later' : $name)));
    }

    private static function drawn(string $name): bool
    {
        $frame = PageFrame::read(PageFrame::PRESETS[$name]);

        return in_array($frame['head'], PageFrame::drawn('head'), true) && in_array($frame['foot'], PageFrame::drawn('foot'), true);
    }

    public static function part(string $part): string
    {
        return Cast::string(__('entries.fr.part_'.$part));
    }

    public static function value(string $part, string|bool $value): string
    {
        return Cast::string(__('entries.fr.'.$part.'_'.(is_bool($value) ? (int) $value : $value)));
    }

    /**
     * A whole frame in one line, so two different ones never read the same: the ready-made choice's name
     * (with the source of its side column when it is not the usual one), else each part that differs from
     * the website's.
     *
     * @param  Frame  $frame
     */
    public static function summary(array $frame): string
    {
        $own = PageFrame::stored($frame);
        $name = PageFrame::presetOf($frame);
        if ($name !== PageFrame::CUSTOM) {
            return self::preset($name).(isset($own['side_from']) ? ' ('.self::value('side_from', $own['side_from']).')' : '');
        }

        return implode(' · ', array_map(static fn (string $part, string|bool $value): string => self::part($part).': '.self::value($part, $value), array_keys($own), $own));
    }

    /** Whether a part is offered on a legal text. */
    public static function partOnLegal(string $part): bool
    {
        return in_array($part, ['head', 'foot'], true);
    }

    /**
     * The ready-made choices in the board's order; the ones the website's pages are not drawn with yet
     * (PageFrame::drawn) and the ones a legal text has no use for left out.
     *
     * @return list<string>
     */
    public static function choices(bool $legal): array
    {
        return array_values(array_filter(array_keys(PageFrame::PRESETS), static function (string $name) use ($legal): bool {
            $frame = PageFrame::read(PageFrame::PRESETS[$name]);

            return self::drawn($name) && (! $legal || PageFrame::withoutBeside($frame) === $frame);
        }));
    }
}
