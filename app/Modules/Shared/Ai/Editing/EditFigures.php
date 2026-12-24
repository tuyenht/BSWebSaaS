<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostFigures;
use App\Modules\Shared\Ai\Content\PostText;

/**
 * The figures an edit brought in or lost, as PostFigures reads them, the small counts («3 bước»,
 * «ba cách») among them: here is a text to compare them with. A certificate or standard, which
 * PostFigures always lists, is told here by its name: one that stands in both texts is neither. Pure and
 * stateless.
 */
final class EditFigures
{
    /** The words that claim a certificate without naming one. */
    private const string CLAIM = '/chứng nhận|chứng chỉ|certif|認証|认证|認證/iu';

    /** A day, month or quarter named in words alone. */
    private const string NAME = '/\A(?:(?:thứ|tháng|quý|chủ|chúa)\s[^\p{N}]*|CN)\z/iu';

    /**
     * The figures of $text that $known does not hold, for a person to read again.
     *
     * @return list<PostFigure>
     */
    public static function added(string $known, string $text): array
    {
        $names = array_map(self::name(...), self::certificates($known));

        return array_values(array_filter(
            PostFigures::unsupported($known, [$text], counts: true),
            static fn (PostFigure $figure): bool => ! self::isCertificate($figure) || ! in_array(self::name($figure), $names, true),
        ));
    }

    /**
     * The figures, certificates, standards and blanks to fill in of $source that are gone from $text, as they are
     * written there. A claim said in other words is still there.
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
     * Whether what lost() told may be gone: only names of days, months and quarters in words, with no other named
     * in their place. A list, a third party and a phrase that only sounds like one are written another way.
     *
     * @param  list<string>  $lost
     */
    public static function mayLose(array $lost, string $source, string $text): bool
    {
        return $lost === [] || (preg_grep(self::NAME, $lost, PREG_GREP_INVERT) === [] && ! PostFigures::swapped($source, $text));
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
