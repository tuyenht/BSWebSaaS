<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Editing;

/**
 * What may be done to the passages of a text: a closed list, each with the words the model is told it with
 * (guidance()) and the rules its answer is held to. An instruction either writes the passages it is given anew,
 * or adds texts beside them; no one does both.
 */
enum EditInstruction: string
{
    /** The main keyword into the passages given: the opening and one heading. */
    case Keyword = 'keyword';

    /** A thin part written out to the words asked. */
    case Longer = 'longer';

    /** A short answer right under each heading given. */
    case ShortAnswer = 'short_answer';

    /** The customer's own source named beside a figure. */
    case NameSource = 'name_source';

    /** Long sentences and paragraphs. */
    case ShortSentences = 'short_sentences';

    /** A phrase that comes back too often. */
    case LessRepetition = 'less_repetition';

    /** Sentences that all sound alike, stock phrases. */
    case Rhythm = 'rhythm';

    /** The reader's questions the text leaves open. */
    case AnswerReader = 'answer_reader';

    /** A call to action that names a real service. */
    case CallToAction = 'call_to_action';

    /** Headings put into a long text. */
    case Headings = 'headings';

    /** Parts the text lacks, added. */
    case Sections = 'sections';

    /** An ending, added. */
    case Outro = 'outro';

    /** The opening paragraphs written anew. */
    case Intro = 'intro';

    /** The whole text gone over, only what gains from it changed. */
    case Polish = 'polish';

    /** Every passage written anew, headings left as they are. */
    case Rewrite = 'rewrite';

    /** The words planned for one added heading. */
    public const int HEADING_WORDS = 8;

    /** Whether it adds texts beside the passages; else it writes the passages themselves. */
    public function adds(): bool
    {
        return match ($this) {
            self::ShortAnswer, self::Headings, self::Sections, self::Outro => true,
            default => false,
        };
    }

    public function place(): EditPlace
    {
        return match (true) {
            $this === self::Headings => EditPlace::Before,
            $this->adds() => EditPlace::After,
            default => EditPlace::Instead,
        };
    }

    /** Whether it takes a passage of this kind; one it does not take is only there to be read. */
    public function takes(PassageKind $kind): bool
    {
        return match ($this) {
            self::ShortAnswer => $kind === PassageKind::Heading,
            self::Headings => $kind === PassageKind::Text,
            self::Intro, self::Rewrite => $kind !== PassageKind::Heading,
            default => true,
        };
    }

    /**
     * Whether a figure of the passage may not be missing in its new text. The two that change what a passage says
     * may leave one out; the text then tells it (EditedPassage::$lost).
     */
    public function keepsFigures(): bool
    {
        return match ($this) {
            self::AnswerReader, self::CallToAction => false,
            default => ! $this->adds(),
        };
    }

    /** Whether every passage asked for is written anew, so an answer that passes one over is not done. */
    public function writesAll(): bool
    {
        return $this === self::Rewrite || $this === self::Intro;
    }

    /** Whether the request has to say how many words are wanted. */
    public function needsWords(): bool
    {
        return $this->adds() || $this === self::Longer;
    }

    /**
     * The kinds of text it adds; none when it adds nothing.
     *
     * @return list<PassageKind>
     */
    public function kinds(): array
    {
        return match ($this) {
            self::Headings => [PassageKind::Heading],
            self::ShortAnswer => [PassageKind::Text],
            self::Sections, self::Outro => [PassageKind::Heading, PassageKind::Text],
            default => [],
        };
    }

    /** The most texts it adds beside one passage. */
    public function mostTexts(): int
    {
        return match ($this) {
            self::Headings, self::ShortAnswer => 1,
            self::Outro => 4,
            self::Sections => 24,
            default => 0,
        };
    }

    /** What the model is told to do; $words are the words asked, 0 when the request names none. */
    public function guidance(int $words): string
    {
        return match ($this) {
            self::Keyword => 'Work the phrase in "keyword" into each passage once, whole and as it is written there, where it reads naturally. Change no more of the passage than that takes.',
            self::Longer => "Write the passages out to about {$words} words in all: explain, give the reason, say what it means for the reader. Say more, not the same again, and keep everything they say now.",
            self::ShortAnswer => 'Each passage in "change" is a heading. For each, add one text of 20 to 60 words (in Chinese, Japanese or Korean 50 to 160 characters) that answers it at once and makes sense on its own, from what the text below that heading says.',
            self::NameSource => 'Where a passage gives a figure that a source in "sources" is plainly about, name that source in words, by its title ("according to …"). Name no other source, write no web address, and leave a passage unchanged when no source fits.',
            self::ShortSentences => 'Split sentences of more than 30 words, and bring a paragraph of more than 60 words under that by saying the same more plainly. Leave out no fact.',
            self::LessRepetition => 'The phrase in "keyword" comes back too often. Keep it where it is needed and say it another way elsewhere: a pronoun, a shorter name, a sentence built differently.',
            self::Rhythm => 'The passages sound machine-made. Vary the length and the opening of the sentences, and replace stock phrases with plain, specific words. Leave out no fact.',
            self::AnswerReader => 'The text leaves the reader\'s questions in "questions" open. Change the passages so that they answer them, from what the text and "material" say. A question neither of them answers stays open.',
            self::CallToAction => 'Make the call to action say what the reader does next and name a real service or product of the business, taken from the text or "material".',
            self::Headings => 'Divide the text with at most '.$this->headings($words).' headings. Each goes before the passage whose number it carries, where a new subject begins; at most '.self::HEADING_WORDS.' words each, saying what the part below it says.',
            self::Sections => "Add what the text lacks, about {$words} words in all: the questions in \"questions\" when there are any, else what a reader would still ask and the text or \"material\" can answer. Each part is a heading, then one or more texts. Repeat nothing the text says.",
            self::Outro => "Add an ending of about {$words} words: what the reader should take away, and what to do next. Bring in nothing new.",
            self::Intro => 'Write the opening anew'.($words > 0 ? ", about {$words} words in all" : '').': say at once what the reader gets from the text and why it matters. Keep every fact it holds.',
            self::Polish => 'Go over the passages: clumsy sentences, wrong words, spelling, needless words. Change a passage only when it gains from it, and answer only with the ones you change.',
            self::Rewrite => 'Write every passage anew in fresh words: the same ideas, the same facts, the same order, about the same length.',
        };
    }

    /** How many headings $words words are planned for. */
    public function headings(int $words): int
    {
        return max(1, intdiv($words, self::HEADING_WORDS));
    }
}
