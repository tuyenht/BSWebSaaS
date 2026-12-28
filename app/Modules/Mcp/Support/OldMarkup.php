<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Shared\Support\Cast;
use Dom\Element;
use Dom\Text;

/**
 * The text of an old page as simple HTML, for an application to read: headings, paragraphs, lists, tables, line
 * breaks and links, no attribute but href, every other text escaped. Written anew from what was read, so that
 * nothing of the old page's own markup is passed on; hidden e-mail addresses and the name of the tag around the
 * text are taken out before (OldText::lines), of a link's address too. A link that writes an e-mail goes, and
 * leaves the sign of a hidden address after its text, or in its place when it has none (a picture). Given as pieces, a tag or a block each, that put together
 * are the whole text. Nothing is fetched.
 */
final readonly class OldMarkup
{
    private const array LEFT_OUT = ['script', 'style', 'noscript', 'svg', 'form', 'template', 'iframe', 'object', 'video', 'audio', 'select', 'textarea', 'button'];

    /** Written as they are; their texts stand inside. */
    private const array KEPT = ['ul', 'ol', 'li', 'table', 'tr', 'td', 'th'];

    private const array HEADINGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    /** Elements that end the text before them and leave no tag of their own. */
    private const array BLOCKS = [
        'p', 'div', 'section', 'article', 'header', 'footer', 'nav', 'aside', 'main', 'dl', 'dt', 'dd', 'thead', 'tbody', 'tfoot', 'caption', 'figure',
        'figcaption', 'blockquote', 'pre', 'hr', 'address', 'center', 'details', 'dialog', 'fieldset', 'hgroup', 'legend', 'menu', 'search', 'summary',
    ];

    /** The addresses a link may lead to: a web page, a place on this one or a path, a phone number. */
    private const string LINK = '~\A(?:https?://|tel:|(?![^/?#:]*+:))~i';

    /** A link that writes an e-mail to someone, its address cleaned and without spaces. One that only passes a page on names nobody. */
    private const string MAIL = '~\Amailto:(?:[^?]|.*\[…\])~iu';

    /** The addresses a picture may have: a file on the web, or a path. */
    private const string PICTURE = '~\A(?:https?://|(?![^/?#:]*+:))~i';

    /** @return list<string>|OldHtmlLimit the pieces in their order, or the limit the text passes */
    public static function pieces(string $html): array|OldHtmlLimit
    {
        $body = OldHtml::body($html);
        if ($body instanceof OldHtmlLimit) {
            return $body;
        }
        /** @var list<string> $pieces */
        $pieces = [];
        /** @var list<array{string, string|null}> $run the texts since the last block ended, each with the link it is in */
        $run = [];
        /** @var list<string> $open */
        $open = [];
        /** @var string|null $heading */
        $heading = null;
        /** @var Element|null $link */
        $link = null;
        // whether the link has words in it
        $said = false;
        $end = static function () use (&$pieces, &$run, &$open, &$heading): void {
            $text = self::inline($run);
            $run = [];
            if ($text === '') {
                return;
            }
            $place = $open === [] ? null : $open[count($open) - 1];
            $pieces[] = match (true) {
                $heading !== null => "<{$heading}>{$text}</{$heading}>",
                in_array($place, ['li', 'td', 'th'], true) => ($pieces !== [] && preg_match('~\A<(?:li|td|th)>\z~', $pieces[count($pieces) - 1]) === 1 ? '' : '<br>').$text,
                in_array($place, ['ul', 'ol'], true) => "<li>{$text}</li>",
                in_array($place, ['table', 'tr'], true) => "<caption>{$text}</caption>",
                default => "<p>{$text}</p>",
            };
        };

        // walked without recursion: a text may be nested deeper than the stack is
        $node = $body->firstChild;
        while ($node !== null) {
            if ($node instanceof Text) {
                $run[] = [$node->data, $link === null ? null : Cast::string($link->getAttribute('href'))];
                $said = $said || preg_match('/[^\p{C}\p{Z}\s]/u', $node->data) === 1;
            } elseif ($node instanceof Element) {
                $tag = strtolower($node->localName);
                if ($tag === 'br') {
                    $run[] = ["\n", null];
                } elseif (in_array($tag, self::LEFT_OUT, true)) {
                    $run[] = [' ', null];
                } else {
                    if (self::endsText($tag)) {
                        $end();
                    }
                    if (in_array($tag, self::KEPT, true)) {
                        $pieces[] = "<{$tag}>";
                        $open[] = $tag;
                    } elseif (in_array($tag, self::HEADINGS, true)) {
                        $heading = $tag;
                    } elseif ($tag === 'a' && $node->hasAttribute('href')) {
                        $link = $node;
                        $said = false;
                    }
                    if ($node->firstChild !== null) {
                        $node = $node->firstChild;

                        continue;
                    }
                    self::close($node, $tag, $end, $pieces, $open, $heading, $link, $run, $said);
                }
            }
            while ($node->nextSibling === null) {
                $node = $node->parentNode;
                if ($node === null || $node === $body) {
                    break 2;
                }
                if ($node instanceof Element) {
                    self::close($node, strtolower($node->localName), $end, $pieces, $open, $heading, $link, $run, $said);
                }
            }
            $node = $node->nextSibling;
        }
        $end();

        return $pieces;
    }

    /**
     * The pictures of the text in their order, without those written into the page itself (data:).
     *
     * @return list<array{address: string, alt: string}>|OldHtmlLimit
     */
    public static function pictures(string $html): array|OldHtmlLimit
    {
        $body = OldHtml::body($html);
        if ($body instanceof OldHtmlLimit) {
            return $body;
        }
        $pictures = [];
        foreach ($body->querySelectorAll('img[src]') as $image) {
            $address = (string) OldText::clean($image->getAttribute('src'), OldText::ADDRESS);
            if ($address !== '' && preg_match(self::PICTURE, $address) === 1) {
                $pictures[] = ['address' => $address, 'alt' => (string) OldText::clean($image->getAttribute('alt'), OldText::TITLE)];
            }
        }

        return $pictures;
    }

    /**
     * What ends with an element.
     *
     * @param  callable(): void  $end
     * @param  list<string>  $pieces
     * @param  list<string>  $open
     * @param  list<array{string, string|null}>  $run
     * @param  bool  $said  whether $link has words in it
     */
    private static function close(Element $element, string $tag, callable $end, array &$pieces, array &$open, ?string &$heading, ?Element &$link, array &$run, bool $said): void
    {
        if (self::endsText($tag)) {
            $end();
        }
        if (in_array($tag, self::KEPT, true)) {
            $pieces[] = "</{$tag}>";
            array_pop($open);
        } elseif (in_array($tag, self::HEADINGS, true)) {
            $heading = null;
        } elseif ($element === $link) {
            if (! $said && self::writesTo((string) OldText::clean($link->getAttribute('href'), OldText::ADDRESS))) {
                $run[] = [' '.OldText::HIDDEN, null];
            }
            $link = null;
        }
    }

    private static function endsText(string $tag): bool
    {
        return in_array($tag, self::KEPT, true) || in_array($tag, self::HEADINGS, true) || in_array($tag, self::BLOCKS, true);
    }

    /**
     * One block's texts with their links. An e-mail address that only stands there once the texts are read
     * together («thu» as a link, «@mail.example» after it) costs the block its links, for it has to go.
     *
     * @param  list<array{string, string|null}>  $run
     */
    private static function inline(array $run): string
    {
        $joined = [];
        foreach ($run as [$text, $href]) {
            $last = count($joined) - 1;
            if ($last >= 0 && $joined[$last][1] === $href) {
                $joined[$last][0] .= $text;
            } else {
                $joined[] = [$text, $href];
            }
        }
        $whole = OldText::lines(implode('', array_column($joined, 0)));
        if (trim($whole) === '') {
            return '';
        }
        if (count($joined) > 1) {
            $safe = array_map(static fn (array $one): array => [OldText::lines($one[0]), $one[1]], $joined);
            $joined = self::squeezed(implode('', array_column($safe, 0))) === self::squeezed($whole) ? $safe : [[$whole, null]];
        } else {
            $joined = [[$whole, $joined[0][1]]];
        }

        $html = '';
        foreach ($joined as $place => [$text, $href]) {
            $address = $href === null ? '' : (string) OldText::clean($href, OldText::ADDRESS);
            if (trim($text) !== '' && ! str_contains($text, OldText::HIDDEN) && self::writesTo($address) && ! self::goesOn($joined, $place)) {
                $said = rtrim($text);
                $text = $said.' '.OldText::HIDDEN.substr($text, strlen($said));
            }
            $text = str_replace("\n", '<br>', htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8'));
            $html .= $address === '' || trim($text) === '' || preg_match(self::LINK, $address) !== 1 ? $text
                : '<a href="'.htmlspecialchars($address, ENT_COMPAT, 'UTF-8').'">'.$text.'</a>';
        }

        return trim($html);
    }

    /** Whether a link's cleaned address writes an e-mail to someone. */
    private static function writesTo(string $address): bool
    {
        return preg_match(self::MAIL, str_replace(' ', '', $address)) === 1;
    }

    /**
     * Whether the link at $place goes on after a line break in it.
     *
     * @param  list<array{string, string|null}>  $joined
     */
    private static function goesOn(array $joined, int $place): bool
    {
        $next = $place + 1;
        while (isset($joined[$next]) && trim($joined[$next][0]) === '') {
            $next++;
        }

        return isset($joined[$next]) && $joined[$next][1] === $joined[$place][1];
    }

    /** Without the spaces, of which two texts cleaned apart may keep one more where they meet. */
    private static function squeezed(string $text): string
    {
        return str_replace([' ', "\n"], '', $text);
    }
}
