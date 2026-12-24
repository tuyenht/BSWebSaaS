<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

use App\Modules\Shared\Ai\Content\FigureKind;
use App\Modules\Shared\Ai\Content\PostFigure;
use App\Modules\Shared\Ai\Content\PostFigures;

/**
 * The figures an edit brought in or lost, as PostFigures reads them. A certificate or standard, which
 * PostFigures always lists, is told here by its name: one that stands in both texts is neither. Pure and
 * stateless.
 */
final class EditFigures
{
    /** The words that claim a certificate without naming one. */
    private const string CLAIM = '/chứng nhận|chứng chỉ|certif|認証|认证|認證/iu';

    /**
     * The figures of $text that $known does not hold, for a person to read again.
     *
     * @return list<PostFigure>
     */
    public static function added(string $known, string $text): array
    {
        $names = array_map(self::name(...), self::certificates($known));

        return array_values(array_filter(
            PostFigures::unsupported($known, [$text]),
            static fn (PostFigure $figure): bool => ! self::isCertificate($figure) || ! in_array(self::name($figure), $names, true),
        ));
    }

    /** Whether a figure, certificate or standard of $source is gone from $text. A claim said in other words is still there. */
    public static function lost(string $source, string $text): bool
    {
        $claims = self::certificates($text) !== [];

        return array_filter(
            self::added($text, $source),
            static fn (PostFigure $figure): bool => ! ($claims && $figure->kind === FigureKind::Certificate && preg_match(self::CLAIM, $figure->words) === 1),
        ) !== [];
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
