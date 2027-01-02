<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/** Why a part of the rows cannot be saved. */
enum RowsFault: string
{
    case Shape = 'shape';
    case Version = 'version';
    case UnknownField = 'unknown_field';
    case UnknownItem = 'unknown_item';
    case Misplaced = 'misplaced';
    case Repeated = 'repeated';
    case TooMany = 'too_many';
    case Option = 'option';
    case Id = 'id';
    case NoWords = 'no_words';
    case LongWords = 'long_words';
    case Target = 'target';
    case Pick = 'pick';
    case Shared = 'shared';
    case Day = 'day';
    case Year = 'year';
    case Gone = 'gone';

    public function plain(): string
    {
        return match ($this) {
            self::Shape => 'This part is missing or is not written the way rows are written.',
            self::Version => 'The rows were written for another version.',
            self::UnknownField => 'Nothing of this name is kept here.',
            self::UnknownItem => 'There is no item of this kind.',
            self::Misplaced => 'This item cannot sit in this place.',
            self::Repeated => 'This item can be here only once.',
            self::TooMany => 'There are more than this place may hold.',
            self::Option => 'This is not one of the choices.',
            self::Id => 'The id is missing, not well formed, or used twice.',
            self::NoWords => 'The words in the default language are missing.',
            self::LongWords => 'The words are too long.',
            self::Target => 'What it opens is missing or not valid.',
            self::Pick => 'What it points at is not well formed.',
            self::Shared => 'The item it shares its words with is not in the header.',
            self::Day => 'This is not a day of the calendar.',
            self::Year => 'The year is before 1900 or still to come.',
            self::Gone => 'What it points at is not on this website.',
        };
    }
}
