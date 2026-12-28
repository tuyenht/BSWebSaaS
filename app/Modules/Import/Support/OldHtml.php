<?php

declare(strict_types=1);

namespace App\Modules\Import\Support;

use App\Modules\Shared\Support\Cast;
use Dom\HTMLDocument;
use Dom\HTMLElement;
use Normalizer;

/**
 * The only door between the HTML of an old website and the HTML parser. A few kilobytes written for it can
 * take the parser all the memory of the process, which ends the process and cannot be caught: so OldHtmlScan
 * looks through the text first, and a text that passes a limit is not parsed.
 */
final readonly class OldHtml
{
    /** The text as a parsed `<body>`, or the limit it passes. */
    public static function body(string $html): HTMLElement|OldHtmlLimit
    {
        if (strlen($html) > OldHtmlScan::MAX_BYTES) {
            return OldHtmlLimit::Bytes;
        }
        // control characters mean nothing in a text, and the parser notes a mistake for each
        $html = (string) preg_replace('/[\x00-\x08\x0B\x0E-\x1F\x7F]++/', '', mb_scrub($html, 'UTF-8'));

        // no end tags of our own: in a `<textarea>` left open they would be words of the text
        return OldHtmlScan::limit($html)
            ?? HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html, LIBXML_NOERROR, 'UTF-8')->body
            ?? OldHtmlLimit::Unclear;
    }

    /**
     * What stands in $body, written out, or the limit it passes: formatting opened again in many blocks and signs
     * written longer than they were read make it many times as long as the text it was read from.
     */
    public static function written(HTMLElement $body): string|OldHtmlLimit
    {
        $html = $body->innerHTML;

        return strlen($html) > OldHtmlScan::MAX_BYTES ? OldHtmlLimit::Bytes : $html;
    }

    /**
     * Without the end of a very long run of accents on one letter, which no language has: putting such a run
     * in order takes time that grows with its square. `\p{Cn}`: characters newer than this PCRE, for some of
     * them are accents too. So of such new characters (an emoji, a rare sign) more than 8 in a row are cut.
     */
    public static function withoutPiledMarks(string $text): string
    {
        return preg_replace('/([\p{M}\p{Cn}]{8})[\p{M}\p{Cn}]++/u', '$1', $text) ?? '';
    }

    /** The text with each letter and its accents in one form, however long the runs of accents in it are. */
    public static function composed(string $text): string
    {
        return Cast::string(Normalizer::normalize(self::withoutPiledMarks($text), Normalizer::FORM_C));
    }
}
