<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

/** One difference between two texts: what stood in the old one and what stands in the new one, each cut short. */
final readonly class TextDifference
{
    public const string ADDED = 'added';

    public const string REMOVED = 'removed';

    public const string CHANGED = 'changed';

    /** The same words with other capitals. */
    public const string LETTER_CASE = 'case';

    /** A whole block that stands elsewhere. */
    public const string MOVED = 'moved';

    /** A heading whose words are no longer a heading. */
    public const string HEADING = 'heading';

    public const int MAX_LENGTH = 160;

    public function __construct(
        public string $kind,
        public string $old,
        public string $new,
    ) {}
}
