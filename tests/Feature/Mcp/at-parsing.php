<?php

namespace App\Modules\Import\Support;

use Closure;

/*
 * Every old text passes OldHtml::body() on its way to the parser, and that calls mb_scrub() by this name: here a test
 * can look on each time. Test files require this before any text has been parsed.
 */

/** Has $look called before each text is parsed; null for nothing any more. */
function mcpAtParsing(?Closure $look): void
{
    mcpParsingLook()->exchangeArray($look === null ? [] : [$look]);
}

/** @return \ArrayObject<int, Closure> */
function mcpParsingLook(): \ArrayObject
{
    static $look = new \ArrayObject;

    return $look;
}

function mb_scrub(string $text, ?string $encoding = null): string
{
    foreach (mcpParsingLook() as $look) {
        $look();
    }

    return \mb_scrub($text, $encoding);
}
