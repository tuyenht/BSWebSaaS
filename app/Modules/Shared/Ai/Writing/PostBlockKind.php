<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/** The kinds of block a written section is made of. Every text in a block is plain text. */
enum PostBlockKind: string
{
    case Heading = 'heading';
    case Paragraph = 'paragraph';
    case List = 'list';
    case Table = 'table';
    case Checklist = 'checklist';
    case Questions = 'questions';
    case Summary = 'summary';
    case KeyPoints = 'key_points';
    case Definition = 'definition';
    case Sources = 'sources';
    case CallToAction = 'call_to_action';

    /**
     * The one field that holds the block's content beside `kind`: `text`, `items`, `pairs` or `links`; a
     * table has two, `head` and `rows`.
     *
     * @return non-empty-list<string>
     */
    public function fields(): array
    {
        return match ($this) {
            self::Heading, self::Paragraph, self::Definition, self::CallToAction => ['text'],
            self::List, self::Checklist, self::Summary, self::KeyPoints => ['items'],
            self::Questions => ['pairs'],
            self::Sources => ['links'],
            self::Table => ['head', 'rows'],
        };
    }
}
