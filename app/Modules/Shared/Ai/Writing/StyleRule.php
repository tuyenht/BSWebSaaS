<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** The style rules a customer can tick: the writing panel's closed list. */
enum StyleRule: string
{
    case NoCliche = 'cliche';
    case NoHype = 'hype';
    case SourcedFigures = 'data';
    case VariedSentences = 'short';
    case ShortParagraphs = 'ans';
    case WeAndYou = 'we';

    /** The rule as the instructions give it. */
    public function guidance(): string
    {
        return match ($this) {
            self::NoCliche => 'No stock phrases such as "in today\'s modern world", "it cannot be denied that" or "a comprehensive solution" (in Vietnamese: "trong thời đại ngày nay", "không thể phủ nhận rằng", "giải pháp toàn diện").',
            self::NoHype => 'No exaggeration: no "best on the market", no absolute promise.',
            self::SourcedFigures => 'Name where a figure comes from when the material says so.',
            self::VariedSentences => 'Mix short and long sentences; never a run of sentences of the same length.',
            self::ShortParagraphs => 'Keep every paragraph under four lines on a page (about 60 words), one idea each.',
            self::WeAndYou => 'Write as "we" and address the reader as "you" (in Vietnamese: "chúng tôi" and "bạn").',
        };
    }
}
