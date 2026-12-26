<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * The criteria of a text, in the order they are shown. One that needs search results is not here.
 */
enum CheckCriterion: string
{
    /** Read by the model: it has a score only once the model has answered. */
    case Intent = 'intent';
    case Trust = 'trust';
    case Cite = 'cite';
    case Read = 'read';

    /** What the website itself tells machines of the page: nothing in the text takes a point away. */
    case Struct = 'struct';
    case Fact = 'fact';
    case AiVoice = 'aivoice';

    /** @return list<CheckCode> */
    public function codes(): array
    {
        return match ($this) {
            self::Intent => [CheckCode::QuestionUnanswered, CheckCode::PassageStrays],
            self::Struct => [],
            self::Trust, self::Fact => [CheckCode::FigureWithoutSource],
            self::Cite => [CheckCode::SectionWithoutAnswer],
            self::Read => [CheckCode::LongSentence, CheckCode::LongParagraph],
            self::AiVoice => [CheckCode::StockPhrase, CheckCode::EvenRhythm],
        };
    }

    /** Whether TextChecks alone finds what it is scored from. */
    public function isReadByCode(): bool
    {
        return $this !== self::Intent && $this !== self::Struct;
    }
}
