<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * The parts a customer can tick for a post (the writing panel's closed list, its own values). Each but the
 * short answers has one row of the outline: the summary, the checklist, the questions, the key points, the
 * sources and the call to action are a row of their own, the table is the row that carries it. The short
 * answers open every row of content instead (PostExtra::ShortAnswer).
 */
enum PostExtra: string
{
    case Summary = 'tldr';
    case ShortAnswer = 'def';
    case Table = 'tbl';
    case Checklist = 'chk';
    case Questions = 'faq';
    case KeyPoints = 'take';
    case Sources = 'src';
    case CallToAction = 'cta';

    /** Whether the outline has a row for it. */
    public function ownsRow(): bool
    {
        return $this !== self::ShortAnswer;
    }

    /** Whether its row sums up the others: it is written after them, from a digest of what they say. */
    public function sumsUp(): bool
    {
        return $this === self::Summary || $this === self::KeyPoints;
    }

    /** The kind of block it is written as. */
    public function block(): PostBlockKind
    {
        return match ($this) {
            self::Summary => PostBlockKind::Summary,
            self::ShortAnswer => PostBlockKind::Definition,
            self::Table => PostBlockKind::Table,
            self::Checklist => PostBlockKind::Checklist,
            self::Questions => PostBlockKind::Questions,
            self::KeyPoints => PostBlockKind::KeyPoints,
            self::Sources => PostBlockKind::Sources,
            self::CallToAction => PostBlockKind::CallToAction,
        };
    }

    /** What its row holds and where it stands, as the instructions give it. */
    public function guidance(): string
    {
        return match ($this) {
            self::Summary => 'a short summary of about three sentences, the first row',
            self::ShortAnswer => 'every row of content opens with a short answer to its question',
            self::Table => 'a row of content that compares things in one table',
            self::Checklist => 'a checklist of what to do or check',
            self::Questions => 'questions readers ask, each with its answer',
            self::KeyPoints => 'the key points to remember, near the end',
            self::Sources => 'the list of sources, the last row',
            self::CallToAction => 'one invitation to act, near the end, promising nothing the material does not',
        };
    }
}
