<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * The score of a text, out of 10: every finding takes its fixed points away, down to 0. It is counted from the
 * findings alone, so one text always has one score, and only a changed text can change it.
 */
final class CheckScore
{
    public const int FULL = 10;

    /** What one finding costs: the only place these numbers stand. */
    private const array POINTS = [
        CheckCode::KeywordNotInOpening->value => 2,
        CheckCode::KeywordNotInHeading->value => 1,
        CheckCode::KeywordRepeated->value => 1,
        CheckCode::TooThin->value => 3,
        CheckCode::SectionWithoutAnswer->value => 1,
        CheckCode::SeoTitleTooLong->value => 1,
        CheckCode::SeoTitleMissing->value => 2,
        CheckCode::SeoDescriptionTooLong->value => 1,
        CheckCode::SeoDescriptionMissing->value => 2,
        CheckCode::AddressTooLong->value => 1,
        CheckCode::AddressHoldsYear->value => 1,
        CheckCode::NoInnerLink->value => 1,
        CheckCode::FigureWithoutSource->value => 2,
        CheckCode::LongSentence->value => 1,
        CheckCode::LongParagraph->value => 1,
        CheckCode::StockPhrase->value => 1,
        CheckCode::EvenRhythm->value => 1,
        CheckCode::TooFewPictures->value => 1,
        CheckCode::CoverWithoutDescription->value => 1,
        CheckCode::QuestionUnanswered->value => 2,
        CheckCode::PassageStrays->value => 1,
        CheckCode::CallGeneral->value => 1,
        CheckCode::CallMissing->value => 1,
    ];

    public static function points(CheckCode $code): int
    {
        return self::POINTS[$code->value];
    }

    /** @param  list<CheckFinding>  $findings */
    public static function of(array $findings): int
    {
        return max(0, self::FULL - array_sum(array_map(static fn (CheckFinding $finding): int => self::points($finding->code), $findings)));
    }

    /**
     * The score of each criterion read by code, from the findings that belong to it.
     *
     * @param  list<CheckFinding>  $findings
     * @return array<string, int> CheckCriterion value => 0 to 10
     */
    public static function byCriterion(array $findings): array
    {
        $scores = [];
        foreach (CheckCriterion::cases() as $criterion) {
            if ($criterion->isReadByCode()) {
                $scores[$criterion->value] = self::of(self::ofCriterion($criterion, $findings));
            }
        }

        return $scores;
    }

    /**
     * @param  list<CheckFinding>  $findings
     * @return list<CheckFinding>
     */
    public static function ofCriterion(CheckCriterion $criterion, array $findings): array
    {
        return array_values(array_filter($findings, static fn (CheckFinding $finding): bool => in_array($finding->code, $criterion->codes(), true)));
    }
}
