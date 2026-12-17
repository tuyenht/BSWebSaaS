<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

/**
 * Turns the plain-text part of a mail, which is written as Markdown, into text a phone mail app or a
 * screen reader can show as it is: a heading is a plain line, bold and italic lose their marks, a link
 * is `label: url` (just the url when the label is the url), a table row is one line, a rule or a quote
 * mark disappears. A backslash escape (MailText::plain) is first set aside and handed back as the bare
 * character, so what a person typed is never read as Markdown and shows as typed.
 */
final class MailPlainText
{
    public static function fromMarkdown(string $text): string
    {
        // The token marks below never come from a mail; one in the input would be read as a token.
        $text = str_replace(["\x01", "\x02", "\x03", "\x04"], '', $text);

        // Escaped characters become opaque tokens, so no pattern below can see them.
        $text = (string) preg_replace_callback(
            '/\\\\([\\\\`*_\[\]{}()#+\-.!|~>=<])/',
            static fn (array $m): string => "\x01".ord($m[1])."\x02",
            $text,
        );

        // Spans kept exactly as written: the body of a fenced code block, then every bare address and
        // url (a masked address `l***@host`, a url holding `*` or `_`), so no mark pattern can eat them.
        $kept = [];
        $keep = static function (string $span) use (&$kept): string {
            $kept[] = $span;

            return "\x03".(count($kept) - 1)."\x04";
        };

        $text = (string) preg_replace_callback(
            '/^[ \t]*(```|~~~)[^\n]*\n(.*?)^[ \t]*\1[ \t]*$/ms',
            static fn (array $m): string => $keep(rtrim($m[2], "\n")),
            $text,
        );

        // Images and links: `label: url`, or the url alone when both are the same.
        $text = (string) preg_replace_callback(
            '/!?\[([^\]\n]*)\]\(\s*<?([^)\s>]*)>?(?:\s+"[^"]*")?\s*\)/',
            static function (array $m) use ($keep): string {
                $label = trim($m[1]);

                return $label === '' || $label === $m[2] ? $keep($m[2]) : $label.': '.$keep($m[2]);
            },
            $text,
        );

        $text = (string) preg_replace_callback(
            '~\bhttps?://[^\s<>"`]*[^\s<>"`*_.,;:!?)\]]|[\w.+-][\w.+*-]*@[\w-]+(?:\.[\w-]+)*~u',
            static fn (array $m): string => $keep($m[0]),
            $text,
        );

        $lines = [];
        foreach (explode("\n", $text) as $line) {
            // A horizontal rule is only marks.
            if (preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $line) === 1) {
                continue;
            }

            $line = (string) preg_replace('/^(\s*)#{1,6}\s+(.*?)(\s+#+)?\s*$/u', '$1$2', $line);
            $line = (string) preg_replace('/^(\s*)>+\s?/', '$1', $line);

            if (preg_match('/^\s*\|.*\|\s*$/', $line) === 1) {
                // The line under a table head is only marks too.
                if (preg_match('/^[\s|:-]+$/', $line) === 1) {
                    continue;
                }
                $cells = array_map(trim(...), explode('|', trim(trim($line), '|')));
                $line = implode(count($cells) === 2 ? ': ' : ', ', $cells);
            }

            $lines[] = $line;
        }
        $text = (string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines));

        // Inline code and emphasis.
        $text = (string) preg_replace('/`+([^`\n]+)`+/', '$1', $text);
        $text = (string) preg_replace('/(\*\*|(?<!\w)__)(?=\S)(.+?)(?<=\S)\1/u', '$2', $text);
        $text = (string) preg_replace('/(?<![\w*])\*(?=[^\s*])([^*\n]+?)(?<=[^\s*])\*(?![\w*])/u', '$1', $text);
        $text = (string) preg_replace('/(?<![\w~])~~(?=\S)(.+?)(?<=\S)~~/u', '$1', $text);

        // Hand the kept spans, then the escaped characters, back as they were written.
        $text = (string) preg_replace_callback(
            '/\x03(\d+)\x04/',
            static fn (array $m): string => $kept[(int) $m[1]],
            $text,
        );

        return (string) preg_replace_callback(
            '/\x01(\d+)\x02/',
            static fn (array $m): string => chr(min(255, max(0, (int) $m[1]))),
            $text,
        );
    }
}
