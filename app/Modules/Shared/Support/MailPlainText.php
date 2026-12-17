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
        // Escaped characters become opaque tokens, so no pattern below can see them.
        $text = (string) preg_replace_callback(
            '/\\\\([\\\\`*_\[\]{}()#+\-.!|~>=<])/',
            static fn (array $m): string => "\x01".ord($m[1])."\x02",
            $text,
        );

        // Images and links: `label: url`, or the url alone when both are the same.
        $text = (string) preg_replace_callback(
            '/!?\[([^\]\n]*)\]\(\s*<?([^)\s>]*)>?(?:\s+"[^"]*")?\s*\)/',
            static function (array $m): string {
                $label = trim($m[1]);

                return $label === '' || $label === $m[2] ? $m[2] : $label.': '.$m[2];
            },
            $text,
        );

        // Inline code and emphasis.
        $text = (string) preg_replace('/`+([^`\n]+)`+/', '$1', $text);
        $text = (string) preg_replace('/(\*\*|(?<!\w)__)(?=\S)(.+?)(?<=\S)\1/u', '$2', $text);
        $text = (string) preg_replace('/(?<![\w*])\*(?=[^\s*])([^*\n]+?)(?<=[^\s*])\*(?![\w*])/u', '$1', $text);
        $text = (string) preg_replace('/(?<![\w~])~~(?=\S)(.+?)(?<=\S)~~/u', '$1', $text);

        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = (string) preg_replace('/^(\s*)#{1,6}\s+(.*?)(\s+#+)?\s*$/u', '$1$2', $line);
            $line = (string) preg_replace('/^(\s*)>+\s?/', '$1', $line);

            // A horizontal rule is only marks.
            if (preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $line) === 1) {
                continue;
            }

            if (preg_match('/^\s*\|.*\|\s*$/', $line) === 1) {
                // The line under a table head is only marks too.
                if (preg_match('/^[\s|:-]+$/', $line) === 1) {
                    continue;
                }
                $cells = array_map(trim(...), explode('|', trim(trim($line), '|')));
                $line = implode(count($cells) === 2 ? ': ' : ', ', array_filter($cells, static fn (string $c): bool => $c !== ''));
            }

            $lines[] = $line;
        }

        // Hand the escaped characters back as they were typed.
        return (string) preg_replace_callback(
            '/\x01(\d+)\x02/',
            static fn (array $m): string => chr((int) $m[1]),
            (string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)),
        );
    }
}
