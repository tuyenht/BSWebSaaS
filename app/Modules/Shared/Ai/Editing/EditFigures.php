<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostFigures;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Ai\Content\SpokenNumbers;

/**
 * The figures an edit brought in or lost, as PostFigures reads them, the small counts («3 bước»,
 * «ba cách») among them: here is a text to compare them with. A certificate or standard, which
 * PostFigures always lists, is told here by its name: one that stands in both texts is neither. Pure and
 * stateless.
 *
 * @phpstan-import-type Known from PostFigures
 *
 * @phpstan-type KnownFigures array{figures: Known, certificates: list<string>}
 */
final class EditFigures
{
    /** The words that claim a certificate without naming one. */
    private const string CLAIM = '/chứng nhận|chứng chỉ|certif|認証|认证|認證/iu';

    /** A day, month or quarter in words alone, by itself or in a date. */
    private const string NAME = '/\A(?:(?:ngày|mùng|mồng|thứ|tháng|quý|chủ|chúa)\s\P{N}*|CN|rằm|'.SpokenNumbers::EN_NAME.'|'.SpokenNumbers::EN_SHORT.')\z/iu';

    /**
     * The figures of $text that $known does not hold, for a person to read again, and every day, month and
     * quarter in words that $source, the text it was made from, has less often. A figure that $known holds only by a
     * date («bảo hành 12 tháng» by «12 tháng 9») is among them. $read is what read() gave for $known, for many texts
     * compared with the same one.
     *
     * @param  KnownFigures|null  $read
     * @return list<PostFigure>
     */
    public static function added(string $known, string $text, ?string $source = null, ?array $read = null): array
    {
        $read ??= self::read($known);
        $figures = array_values(array_filter(
            PostFigures::unsupported($read['figures'], [$text], counts: true, sure: true),
            static fn (PostFigure $figure): bool => ! self::isCertificate($figure) || ! in_array(self::name($figure), $read['certificates'], true),
        ));
        $told = array_map(mb_strtolower(...), array_column(SpokenNumbers::names(implode("\n", array_column($figures, 'words'))), 'words'));
        foreach (PostFigures::names($text, $source ?? $known) as $words) {
            if (! in_array(mb_strtolower($words), $told, true)) {
                $figures[] = new PostFigure(FigureKind::Year, $words, 0);
            }
        }

        return $figures;
    }

    /**
     * What a text holds that others are compared with: its figures and the names of its certificates.
     *
     * @return KnownFigures
     */
    public static function read(string $known): array
    {
        return ['figures' => PostFigures::known($known, true), 'certificates' => array_map(self::name(...), self::certificates($known))];
    }

    /**
     * What added() tells of $source against $text, and the blanks to fill in that are gone, as they are written
     * there. A claim of a certificate said in other words is still there.
     *
     * @return list<string>
     */
    public static function lost(string $source, string $text): array
    {
        $claims = self::certificates($text) !== [];

        $figures = array_filter(
            self::added($text, $source),
            static fn (PostFigure $figure): bool => ! ($claims && $figure->kind === FigureKind::Certificate && preg_match(self::CLAIM, $figure->words) === 1),
        );

        return [...array_values(array_map(static fn (PostFigure $figure): string => $figure->words, $figures)), ...array_values(array_diff(PostText::blanks($source), PostText::blanks($text)))];
    }

    /**
     * Whether what lost() told may be gone: only days, months and quarters in words, and no date among them for
     * which $text has a new one, or what $text may still hold by a date. What other words mean is for the person who
     * reads what was told.
     *
     * @param  list<string>  $lost
     */
    public static function mayLose(array $lost, string $source, string $text): bool
    {
        $gone = static fn (bool $sure): array => array_column(PostFigures::unsupported($text, [$source], counts: true, sure: $sure), 'words');
        $lost = array_diff($lost, array_diff($gone(true), $gone(false)));

        return $lost === [] || (preg_grep(self::NAME, $lost, PREG_GREP_INVERT) === [] && ! (self::dated($text, $source) && self::dated($source, $text)));
    }

    /** Whether $text has a date, or a day of the week in digits, that $known does not hold. */
    private static function dated(string $known, string $text): bool
    {
        return array_filter(PostFigures::unsupported($known, [$text], counts: true), static fn (PostFigure $figure): bool => $figure->kind === FigureKind::Year || preg_match('/\Athứ\s/iu', $figure->words) === 1) !== [];
    }

    /** @return list<PostFigure> */
    private static function certificates(string $text): array
    {
        return array_values(array_filter(PostFigures::unsupported('', [$text]), self::isCertificate(...)));
    }

    private static function isCertificate(PostFigure $figure): bool
    {
        return $figure->kind === FigureKind::Certificate || $figure->kind === FigureKind::Standard;
    }

    /** «ISO 9001:2015» and «ISO9001:2015» are one. */
    private static function name(PostFigure $figure): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $figure->words) ?? $figure->words);
    }
}
