<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\ScriptSigns;
use Dom\Element;
use Dom\Node;
use Dom\Text;

/**
 * An HTML text read as what a visitor reads: its blocks of text (heading, paragraph, list item, table
 * cell, caption), the addresses its links lead to and the number of its pictures and of its players
 * (video, sound, or another page shown inside this one, such as a map; those inside another player are the
 * same one written for other browsers). Scripts, styles, drawings and forms are left out. Text is put in one spelling: composed letters, one kind of space, no invisible characters,
 * plain quotes, dashes and dots. Nothing is fetched.
 */
final readonly class PlainBlocks
{
    public const string HEADING = 'heading';

    public const string PARAGRAPH = 'paragraph';

    public const string ITEM = 'item';

    public const string CELL = 'cell';

    public const string CAPTION = 'caption';

    /** A Chinese or Japanese sign is a word of its own: those scripts put no space between words. */
    private const string SIGNS = ScriptSigns::HAN.'\p{sc:Hiragana}'.ScriptSigns::KATAKANA.'\x{30FC}\x{FF70}';

    private const array LEFT_OUT = ['script', 'style', 'noscript', 'svg', 'form', 'template', 'iframe'];

    private const array PLAYERS = ['iframe', 'video', 'audio', 'object', 'embed'];

    /** Stands for a line break while a block is read: a control character, which no text keeps. */
    private const string LINE_BREAK = "\x1E";

    /** Elements that end the block before them; the value is the kind of block inside (null: the outer one's). */
    private const array BLOCKS = [
        'h1' => self::HEADING, 'h2' => self::HEADING, 'h3' => self::HEADING,
        'h4' => self::HEADING, 'h5' => self::HEADING, 'h6' => self::HEADING,
        'li' => self::ITEM, 'dt' => self::ITEM, 'dd' => self::ITEM,
        'td' => self::CELL, 'th' => self::CELL,
        'caption' => self::CAPTION, 'figcaption' => self::CAPTION,
        'p' => null, 'div' => null, 'section' => null, 'article' => null, 'header' => null, 'footer' => null,
        'nav' => null, 'aside' => null, 'main' => null, 'ul' => null, 'ol' => null, 'dl' => null,
        'table' => null, 'thead' => null, 'tbody' => null, 'tfoot' => null, 'tr' => null,
        'figure' => null, 'blockquote' => null, 'pre' => null, 'hr' => null,
        'address' => null, 'center' => null, 'details' => null, 'dialog' => null, 'dir' => null, 'fieldset' => null,
        'hgroup' => null, 'legend' => null, 'listing' => null, 'menu' => null, 'optgroup' => null, 'option' => null,
        'search' => null, 'select' => null, 'summary' => null,
    ];

    private const array ONE_FORM = [
        '‘' => "'", '’' => "'", '‚' => "'", '‛' => "'", '′' => "'",
        '“' => '"', '”' => '"', '„' => '"', '‟' => '"', '″' => '"', '«' => '"', '»' => '"',
        '‐' => '-', '‑' => '-', '‒' => '-', '–' => '-', '—' => '-', '―' => '-', '−' => '-',
        '…' => '...',
    ];

    /**
     * @param  list<array{kind: string, text: string, words: list<string>}>  $blocks
     * @param  string  $lines  the whole text, a new line for each block and each line break
     * @param  list<string>  $links  the `href` of each link, as written
     */
    private function __construct(
        public array $blocks,
        public string $lines,
        public array $links,
        public int $pictures,
        public int $players,
    ) {}

    /** The limit it passes when the text cannot be read safely. */
    public static function of(string $html): self|OldHtmlLimit
    {
        $body = OldHtml::body($html);
        if ($body instanceof OldHtmlLimit) {
            return $body;
        }
        $blocks = [];
        $lines = '';
        $links = [];
        $pictures = 0;
        $players = 0;
        $player = null;
        $buffer = '';
        $kinds = [self::PARAGRAPH];
        $end = static function () use (&$blocks, &$lines, &$buffer, &$kinds): void {
            $text = self::tidy($buffer);
            $buffer = '';
            if ($text !== '') {
                $lines .= $text."\n";
                $text = strtr($text, "\n", ' ');
                $blocks[] = ['kind' => $kinds[count($kinds) - 1], 'text' => $text, 'words' => self::words($text)];
            }
        };

        // walked without recursion: a text may be nested deeper than the stack is
        $node = $body->firstChild;
        while ($node !== null) {
            if ($node instanceof Text) {
                $buffer .= $node->data;
            } elseif ($node instanceof Element) {
                $tag = strtolower($node->localName);
                if ($player === null && in_array($tag, self::PLAYERS, true)) {
                    $players++;
                    $player = $node;
                }
                if ($tag === 'form') {
                    $end();
                }
                if (! in_array($tag, self::LEFT_OUT, true)) {
                    if ($tag === 'a' && $node->hasAttribute('href')) {
                        $links[] = Cast::string($node->getAttribute('href'));
                    } elseif ($tag === 'img') {
                        $pictures++;
                    } elseif ($tag === 'br') {
                        $buffer .= self::LINE_BREAK;
                    }
                    if (array_key_exists($tag, self::BLOCKS)) {
                        $end();
                        $kinds[] = self::BLOCKS[$tag] ?? $kinds[count($kinds) - 1];
                    }
                    if ($node->firstChild !== null) {
                        $node = $node->firstChild;

                        continue;
                    }
                    if (self::isBlock($node)) {
                        array_pop($kinds);
                    }
                }
                if ($node === $player) {
                    $player = null;
                }
            }
            while ($node->nextSibling === null) {
                $node = $node->parentNode;
                if ($node === null || $node === $body) {
                    break 2;
                }
                if ($node === $player) {
                    $player = null;
                }
                if (self::isBlock($node)) {
                    $end();
                    array_pop($kinds);
                }
            }
            $node = $node->nextSibling;
        }
        $end();

        return new self($blocks, $lines, $links, $pictures, $players);
    }

    /** @return list<string> the words of a text already put in one spelling */
    private static function words(string $text): array
    {
        preg_match_all('/['.self::SIGNS.']|[^ '.self::SIGNS.']++/u', $text, $found);

        return $found[0];
    }

    private static function isBlock(Node $node): bool
    {
        return $node instanceof Element && array_key_exists(strtolower($node->localName), self::BLOCKS);
    }

    /** One spelling, with "\n" for a line break. */
    private static function tidy(string $text): string
    {
        $text = OldHtml::composed($text);
        // soft hyphens, joiners, marks of writing direction and of how a sign is drawn
        $text = (string) preg_replace('/[\x{00AD}\x{061C}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FE00}-\x{FE0F}\x{FEFF}]++/u', '', $text);
        $text = strtr($text, self::ONE_FORM);
        // WordPress draws «10x20» as «10×20»
        $text = (string) preg_replace('/(?<=\d)×(?=\d)/u', 'x', $text);

        return trim((string) preg_replace_callback(
            '/[\s\p{Z}\p{Cc}]++/u',
            static fn (array $space): string => str_contains($space[0], self::LINE_BREAK) ? "\n" : ' ',
            $text,
        ));
    }
}
