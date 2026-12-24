<?php

declare(strict_types=1);

namespace App\Modules\Import\Text;

use App\Modules\Shared\Support\Cast;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Normalizer;

/**
 * An HTML text read as what a visitor reads: its blocks of text (heading, paragraph, list item, table
 * cell, caption), the addresses its links lead to and the number of its pictures. Scripts, styles, drawings
 * and forms are left out. Text is put in one spelling: composed letters, one kind of space, no invisible
 * characters, plain quotes, dashes and dots. Nothing is fetched.
 */
final readonly class PlainBlocks
{
    public const string HEADING = 'heading';

    public const string PARAGRAPH = 'paragraph';

    public const string ITEM = 'item';

    public const string CELL = 'cell';

    public const string CAPTION = 'caption';

    /** A Chinese or Japanese sign is a word of its own: those scripts put no space between words. */
    private const string SIGNS = '\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}\x{FF70}';

    private const array LEFT_OUT = ['script', 'style', 'noscript', 'svg', 'form', 'template', 'iframe'];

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
    ];

    private const array ONE_FORM = [
        '‘' => "'", '’' => "'", '‚' => "'", '‛' => "'", '′' => "'",
        '“' => '"', '”' => '"', '„' => '"', '‟' => '"', '″' => '"', '«' => '"', '»' => '"',
        '‐' => '-', '‑' => '-', '‒' => '-', '–' => '-', '—' => '-', '―' => '-', '−' => '-',
        '…' => '...',
    ];

    /**
     * @param  list<array{kind: string, text: string, words: list<string>}>  $blocks
     * @param  list<string>  $links  the `href` of each link, as written
     */
    private function __construct(
        public array $blocks,
        public array $links,
        public int $pictures,
    ) {}

    public static function of(string $html): self
    {
        $html = mb_scrub($html, 'UTF-8');
        $body = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR, 'UTF-8')->body;
        $blocks = [];
        $links = [];
        $pictures = 0;
        $buffer = '';
        $kinds = [self::PARAGRAPH];
        $end = static function () use (&$blocks, &$buffer, &$kinds): void {
            $text = self::tidy($buffer);
            $buffer = '';
            if ($text !== '') {
                $blocks[] = ['kind' => $kinds[count($kinds) - 1], 'text' => $text, 'words' => self::words($text)];
            }
        };

        // walked without recursion: a text may be nested deeper than the stack is
        $node = $body?->firstChild;
        while ($node !== null) {
            if ($node instanceof Text) {
                $buffer .= $node->data;
            } elseif ($node instanceof Element) {
                $tag = strtolower($node->localName);
                if (! in_array($tag, self::LEFT_OUT, true)) {
                    if ($tag === 'a' && $node->hasAttribute('href')) {
                        $links[] = Cast::string($node->getAttribute('href'));
                    } elseif ($tag === 'img') {
                        $pictures++;
                    } elseif ($tag === 'br') {
                        $buffer .= ' ';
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
            }
            while ($node->nextSibling === null) {
                $node = $node->parentNode;
                if ($node === null || $node === $body) {
                    break 2;
                }
                if (self::isBlock($node)) {
                    $end();
                    array_pop($kinds);
                }
            }
            $node = $node->nextSibling;
        }
        $end();

        return new self($blocks, $links, $pictures);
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

    private static function tidy(string $text): string
    {
        $text = Cast::string(Normalizer::normalize($text, Normalizer::FORM_C));
        $text = (string) preg_replace('/[\x{00AD}\x{200B}-\x{200F}\x{2060}\x{FEFF}]++/u', '', $text);
        $text = strtr($text, self::ONE_FORM);
        // WordPress draws «10x20» as «10×20»
        $text = (string) preg_replace('/(?<=\d)×(?=\d)/u', 'x', $text);

        return trim((string) preg_replace('/[\s\p{Z}\p{Cc}]++/u', ' ', $text));
    }
}
