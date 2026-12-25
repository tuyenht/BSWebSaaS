<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/** The criteria scored from what code finds; one read by the model or from search results is not here. */
enum CheckCriterion: string
{
    case Trust = 'trust';
    case Fact = 'fact';
    case Cite = 'cite';
    case Read = 'read';
    case AiVoice = 'aivoice';

    /** @return non-empty-list<CheckCode> */
    public function codes(): array
    {
        return match ($this) {
            self::Trust, self::Fact => [CheckCode::FigureWithoutSource],
            self::Cite => [CheckCode::SectionWithoutAnswer],
            self::Read => [CheckCode::LongSentence, CheckCode::LongParagraph],
            self::AiVoice => [CheckCode::StockPhrase, CheckCode::EvenRhythm],
        };
    }
}
