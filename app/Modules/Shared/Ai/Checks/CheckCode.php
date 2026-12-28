<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Checks;

/**
 * Everything a check of a text can find. A closed list: the words for the screen are chosen by the code and the
 * numbers beside it, never written here. The last four come from the model's answer (TextVerdict), the rest from
 * TextChecks.
 */
enum CheckCode: string
{
    /** The main keyword does not stand in the opening. */
    case KeywordNotInOpening = 'keyword_not_in_opening';

    /** The main keyword stands in no heading. */
    case KeywordNotInHeading = 'keyword_not_in_heading';

    /** `times` in the text, `extra` of them to go from this passage, `share` in percent. */
    case KeywordRepeated = 'keyword_repeated';

    /** `words`, of `asked`. */
    case TooThin = 'too_thin';

    /** A heading not followed by a passage of `least` to `most`: `words` or `characters` found. */
    case SectionWithoutAnswer = 'section_without_answer';

    /** `characters`, at most `most`. */
    case SeoTitleTooLong = 'seo_title_too_long';

    case SeoTitleMissing = 'seo_title_missing';

    case SeoDescriptionTooLong = 'seo_description_too_long';

    case SeoDescriptionMissing = 'seo_description_missing';

    case AddressTooLong = 'address_too_long';

    /** `year`. */
    case AddressHoldsYear = 'address_holds_year';

    case NoInnerLink = 'no_inner_link';

    /** `figures` of this passage that the material does not hold, no source of the customer's named beside them. */
    case FigureWithoutSource = 'figure_without_source';

    /** `sentences` over `most`, the longest of `words` or `characters`. */
    case LongSentence = 'long_sentence';

    /** `paragraphs` over `most`, the longest of `words` or `characters`. */
    case LongParagraph = 'long_paragraph';

    /** `phrases` that say nothing. */
    case StockPhrase = 'stock_phrase';

    /** `sentences` in a row of nearly the same length. */
    case EvenRhythm = 'even_rhythm';

    /** `pictures`, about `wanted`. */
    case TooFewPictures = 'too_few_pictures';

    case CoverWithoutDescription = 'cover_without_description';

    /** A question of the reader the text leaves open; it is named by the passage that should answer it. */
    case QuestionUnanswered = 'question_unanswered';

    /** A passage that serves none of the reader's questions. */
    case PassageStrays = 'passage_strays';

    /** The call to action could stand on any website. */
    case CallGeneral = 'call_general';

    case CallMissing = 'call_missing';
}
