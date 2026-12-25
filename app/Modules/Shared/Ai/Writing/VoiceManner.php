<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

use App\Modules\Shared\Ai\Content\TranslationRules;

/**
 * How a website's posts are written: the closed list the AI chooses from when it reads some of them. A value is
 * `axis.choice`, stored and answered as it stands; a manner holds at most one choice of each axis. The words for the
 * writer and the reader belong to one language each and are offered for that one alone. Only guidance() goes into a
 * later call, so nothing a post says, and no name in it, can travel on with its manner.
 */
enum VoiceManner: string
{
    case WriterChungToi = 'writer.chung_toi';
    case WriterMinh = 'writer.minh';
    case WriterTosha = 'writer.tosha';
    case WriterWatashitachi = 'writer.watashitachi';
    case WriterWomen = 'writer.women';
    case WriterBenGongsi = 'writer.ben_gongsi';
    case WriterWe = 'writer.we';
    case WriterI = 'writer.i';

    case ReaderQuyKhach = 'reader.quy_khach';
    case ReaderAnhChi = 'reader.anh_chi';
    case ReaderBan = 'reader.ban';
    case ReaderEm = 'reader.em';
    case ReaderOkyakusama = 'reader.okyakusama';
    case ReaderMinasama = 'reader.minasama';
    case ReaderAnata = 'reader.anata';
    case ReaderNin = 'reader.nin';
    case ReaderNi = 'reader.ni';
    case ReaderDajia = 'reader.dajia';
    case ReaderYou = 'reader.you';

    case SentencesShort = 'sentences.short';
    case SentencesMixed = 'sentences.mixed';
    case SentencesLong = 'sentences.long';

    case ParagraphsShort = 'paragraphs.short';
    case ParagraphsLong = 'paragraphs.long';

    case FormalityFormal = 'formality.formal';
    case FormalityCasual = 'formality.casual';

    case OpeningQuestion = 'opening.question';
    case OpeningSituation = 'opening.situation';
    case OpeningAnswer = 'opening.answer';
    case OpeningSubject = 'opening.subject';

    case ListsOften = 'lists.often';
    case ListsSeldom = 'lists.seldom';

    case QuestionsOften = 'questions.often';
    case QuestionsSeldom = 'questions.seldom';

    case TermsExplained = 'terms.explained';
    case TermsUnexplained = 'terms.unexplained';
    case TermsAvoided = 'terms.avoided';

    case ExamplesOften = 'examples.often';
    case ExamplesSeldom = 'examples.seldom';

    case ClosingInvitation = 'closing.invitation';
    case ClosingQuestion = 'closing.question';
    case ClosingSummary = 'closing.summary';
    case ClosingPlain = 'closing.plain';

    /**
     * The choices for a text in $language, by axis.
     *
     * @return array<string, non-empty-list<self>>
     */
    public static function offered(string $language): array
    {
        $offered = [];
        foreach (self::cases() as $manner) {
            if ($manner->isFor($language)) {
                $offered[$manner->axis()][] = $manner;
            }
        }

        return $offered;
    }

    /**
     * The choices in $value, an answer by axis or a stored list. Whatever is none for $language is left out, and so
     * is a second one of an axis; nothing here is ever a fault.
     *
     * @return list<self>
     */
    public static function read(mixed $value, string $language): array
    {
        $found = [];
        foreach (is_array($value) ? $value : [] as $code) {
            $manner = is_string($code) ? self::tryFrom($code) : null;
            if ($manner?->isFor($language) === true) {
                $found[$manner->axis()] ??= $manner;
            }
        }

        return array_values($found);
    }

    public function axis(): string
    {
        return explode('.', $this->value)[0];
    }

    /** The choice as the instructions give it. */
    public function guidance(): string
    {
        return match ($this) {
            self::WriterChungToi => 'The writer is «chúng tôi».',
            self::WriterMinh => 'The writer is «mình».',
            self::WriterTosha => 'The writer is 「当社」.',
            self::WriterWatashitachi => 'The writer is 「私たち」.',
            self::WriterWomen => 'The writer is “我们” (“我們” in traditional script).',
            self::WriterBenGongsi => 'The writer is “本公司”.',
            self::WriterWe => 'The writer is "we".',
            self::WriterI => 'The writer is "I".',
            self::ReaderQuyKhach => 'Address the reader as «quý khách».',
            self::ReaderAnhChi => 'Address the reader as «anh/chị».',
            self::ReaderBan => 'Address the reader as «bạn».',
            self::ReaderEm => 'Address the reader as «em».',
            self::ReaderOkyakusama => 'Address the reader as 「お客様」.',
            self::ReaderMinasama => 'Address the reader as 「皆様」.',
            self::ReaderAnata => 'Address the reader as 「あなた」.',
            self::ReaderNin => 'Address the reader as “您”.',
            self::ReaderNi => 'Address the reader as “你”.',
            self::ReaderDajia => 'Address the readers as “大家”.',
            self::ReaderYou => 'Address the reader directly as "you".',
            self::SentencesShort => 'Keep sentences short, one idea each.',
            self::SentencesMixed => 'Mix short and long sentences.',
            self::SentencesLong => 'Write long, flowing sentences that join related ideas.',
            self::ParagraphsShort => 'Keep paragraphs to a few sentences.',
            self::ParagraphsLong => 'Write full paragraphs that develop an idea to its end.',
            self::FormalityFormal => 'Write in a formal, polite register.',
            self::FormalityCasual => 'Write in a relaxed register, close to everyday speech.',
            self::OpeningQuestion => 'Open the post, its first section only, with a question to the reader.',
            self::OpeningSituation => 'Open the post, its first section only, with a general situation the reader may know.',
            self::OpeningAnswer => 'Open the post, its first section only, with the main answer.',
            self::OpeningSubject => 'Open the post, its first section only, by saying what it is about.',
            self::ListsOften => 'Put steps and points that stand side by side in lists.',
            self::ListsSeldom => 'Prefer running text to lists.',
            self::QuestionsOften => 'Put a question to the reader now and then.',
            self::QuestionsSeldom => 'State things rather than asking the reader questions, apart from an opening or closing question named here.',
            self::TermsExplained => 'Explain a technical word in plain words where it first comes up.',
            self::TermsUnexplained => 'Use the trade\'s technical words without explaining them.',
            self::TermsAvoided => 'Use everyday words in place of technical ones.',
            self::ExamplesOften => 'Make a point clear with an example the material gives, or with a plain comparison.',
            self::ExamplesSeldom => 'State a point directly, without examples.',
            self::ClosingInvitation => 'Close the post, its last section only, with a short invitation to get in touch.',
            self::ClosingQuestion => 'Close the post, its last section only, with a question to the reader.',
            self::ClosingSummary => 'Close the post, its last section only, with its main point in a sentence.',
            self::ClosingPlain => 'Close the post, its last section only, with its last point: no invitation and no closing phrase.',
        };
    }

    /** Whether the choice may be made for a text in $language, a code with or without its region. */
    private function isFor(string $language): bool
    {
        $only = match ($this) {
            self::WriterChungToi, self::WriterMinh, self::ReaderQuyKhach, self::ReaderAnhChi, self::ReaderBan, self::ReaderEm => 'vi',
            self::WriterTosha, self::WriterWatashitachi, self::ReaderOkyakusama, self::ReaderMinasama, self::ReaderAnata => 'ja',
            self::WriterWomen, self::WriterBenGongsi, self::ReaderNin, self::ReaderNi, self::ReaderDajia => 'zh',
            self::WriterWe, self::WriterI, self::ReaderYou => 'en',
            default => null,
        };

        return $only === null || $only === TranslationRules::base($language);
    }
}
