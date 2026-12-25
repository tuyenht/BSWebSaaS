<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

/** Why an old HTML text was not read (see OldHtml): the limit it passes. */
enum OldHtmlLimit: string
{
    /** More bytes than MAX_BYTES. */
    case Bytes = 'bytes';

    /** More tags, comments and broken pieces of markup than MAX_PIECES, or more different tags than MAX_NAMES. */
    case Pieces = 'pieces';

    /** More elements open at once than MAX_OPEN. */
    case Open = 'open';

    /** A tag with more attributes than MAX_ATTRIBUTES, or more different names of attributes than MAX_NAMES. */
    case Attributes = 'attributes';

    /** Formatting left open, which the parser would open again in every later block, up to MAX_COPIED bytes, or a text that is longer than MAX_WRITTEN once it is written out again. */
    case Copied = 'copied';

    /** Markup inside a script, a title or the like that a parser may read in two ways. */
    case Unclear = 'unclear';
}
