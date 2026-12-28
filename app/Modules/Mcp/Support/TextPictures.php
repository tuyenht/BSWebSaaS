<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use Dom\Comment;
use Dom\Element;
use Dom\HTMLElement;
use Dom\Node;
use Dom\ProcessingInstruction;

/**
 * The pictures of one text, for their addresses to be changed in its elements, never in its letters. A text without
 * pictures and comments comes back as it was given, but for the letters below. A picture without an address shows
 * nothing and is dropped, and so are comments: the editor's cleaning would take a picture written in one for a picture
 * of the text. What names a picture beside its address is dropped too: its other sizes, and a number of our library,
 * which no old text can know.
 *
 * The editor (EntryProseBody) finds pictures by a pattern over the letters of the text, after control characters and
 * the two signs that are no characters (U+FFFE, U+FFFF) are gone from it. So both are taken out first, and a text is
 * handed on only when the letters a picture begins with stand in it once for each picture found here and nowhere else.
 * Where they stand in it more often, what only looks like a picture goes: content the parser reads as letters is
 * emptied, an attribute that holds one is dropped, and an element named alike gives way to what stands in it. Every
 * picture the editor finds in with() is then one that written() names.
 */
final readonly class TextPictures
{
    /** The most pictures one text may hold: as many addresses as import_images looks at in one call. */
    public const int MAX = 500;

    /** Elements whose content is letters to the parser, or stands apart from the text (a template). An `iframe` itself stays: the editor judges it. */
    private const array LETTERS = ['noembed' => 1, 'noframes' => 1, 'xmp' => 1, 'plaintext' => 1, 'textarea' => 1, 'title' => 1, 'script' => 1, 'style' => 1, 'template' => 1];

    /** What a picture begins with in the editor's pattern, in small letters. */
    private const string TAG = '<img';

    /**
     * What makes the editor's cleaning (HTMLPurifier_Lexer::normalize) take letters out of a text before it looks for
     * tags, in the value of an attribute too: CDATA, the start and end of a page, and with settings that are off today a
     * script and `<?…?>`. The letters around what it took out may then join to a picture nobody saw here. `<?…>` and
     * `</3 …>` are comments to the parser, which writes them as such, so a text that holds one is cleared too: up to the next `>`, as a browser hides it.
     */
    private const string TAKEN_OUT = '~<(?=[!?]|/(?![a-z])|/?(?:script|body)(?![a-z]))~i';

    /** @param list<Element> $images */
    private function __construct(private string $given, private HTMLElement $body, private array $images, private bool $changed) {}

    /** Null when it holds more than MAX pictures. */
    public static function of(string $html): self|OldHtmlLimit|null
    {
        $html = self::kept(mb_scrub($html, 'UTF-8'));
        $body = OldHtml::body($html);
        if ($body instanceof OldHtmlLimit) {
            return $body;
        }
        $images = iterator_to_array($body->querySelectorAll('img'), false);
        if (count($images) > self::MAX) {
            return null;
        }
        foreach ($images as $image) {
            foreach (['srcset', 'sizes', 'data-media-id'] as $beside) {
                $image->removeAttribute($beside);
            }
            foreach (array_map(Cast::string(...), $image->getAttributeNames()) as $name) {
                // the pattern would read past the end of the tag
                if (strpbrk($name, '"\'') !== false) {
                    $image->removeAttribute($name);
                }
            }
        }
        // whatever the parser made of it, a text that holds the letters of a picture is written anew, and so is one the
        // editor's cleaning would take letters out of
        $isCut = preg_match(self::TAKEN_OUT, $html) === 1;
        $changed = $images !== [] || $isCut || stripos($html, self::TAG) !== false;
        if ($changed) {
            $begun = self::begun($body);
            if ($begun instanceof OldHtmlLimit) {
                return $begun;
            }
            // what was coded in the text may stand there in letters once it is written anew
            if ($isCut || $begun !== count($images)) {
                self::clear($body);
                $images = array_values(array_filter($images, $body->contains(...)));
                if (self::begun($body) !== count($images)) {
                    return OldHtmlLimit::Unclear;
                }
            }
        }
        $shown = [];
        foreach ($images as $image) {
            if (trim(Cast::string($image->getAttribute('src'))) === '') {
                $image->remove();
            } else {
                $shown[] = $image;
            }
        }

        return new self($html, $body, $shown, $changed);
    }

    /** The letters the editor's cleaning keeps: one it drops may stand inside those of a picture. */
    private static function kept(string $letters): string
    {
        return str_replace(["\u{FFFE}", "\u{FFFF}"], '', PlainText::lines($letters, trim: false));
    }

    /** How often a picture begins in the letters of the text as with() writes them, or the limit they pass. */
    private static function begun(HTMLElement $body): int|OldHtmlLimit
    {
        $written = OldHtml::written($body);

        return $written instanceof OldHtmlLimit ? $written : substr_count(strtolower(self::coded($written)), self::TAG);
    }

    /** The written text without the letters the cleaning drops. After clear() what TAKEN_OUT finds stands in values only, where `&lt;` means the same. */
    private static function coded(string $written): string
    {
        return (string) preg_replace(self::TAKEN_OUT, '&lt;', self::kept($written));
    }

    /**
     * Drops the comments and what only looks like a picture. One walk over the whole text, step by step: a query takes time that grows with the square of comments side by side.
     */
    private static function clear(HTMLElement $body): void
    {
        $node = $body->firstChild;
        while ($node !== null) {
            $name = $node instanceof Element ? strtolower($node->localName) : '';
            if ($node instanceof Comment || $node instanceof ProcessingInstruction || isset(self::LETTERS[$name])) {
                $next = self::after($node, $body);
                if ($node instanceof Element && ($name === 'textarea' || $name === 'xmp')) {
                    // a visitor reads what stands in these two; as text its signs are written coded
                    $node->before(Cast::string($node->textContent));
                }
                $node->parentNode?->removeChild($node);
            } elseif ($name !== 'img' && (str_starts_with($name, 'img') || str_contains($name, self::TAG))) {
                // <img-slider>, <p<img>: elements of their own to the parser; what stands in them stays
                $next = $node->firstChild ?? self::after($node, $body);
                while ($node->firstChild !== null) {
                    $node->parentNode?->insertBefore($node->firstChild, $node);
                }
                $node->parentNode?->removeChild($node);
            } else {
                if ($name === 'iframe') {
                    $node->textContent = '';
                }
                if ($name !== '') {
                    self::clearAttributes($node);
                }
                $next = $node->firstChild ?? self::after($node, $body);
            }
            $node = $next;
        }
    }

    /** What stands after $node and all that is in it; null at the end of the text. */
    private static function after(Node $node, HTMLElement $body): ?Node
    {
        while ($node !== null && $node !== $body) {
            if ($node->nextSibling !== null) {
                return $node->nextSibling;
            }
            $node = $node->parentNode;
        }

        return null;
    }

    private static function clearAttributes(Element $element): void
    {
        foreach (iterator_to_array($element->attributes, false) as $attribute) {
            $letters = $attribute->name.' '.$attribute->value;
            if (str_contains($letters, '<') && stripos(self::kept($letters), self::TAG) !== false) {
                $element->removeAttributeNode($attribute);
            }
        }
    }

    /** Whether with() gives the text back as it was given but for the letters the editor drops, so that nobody has to read it again for that. */
    public function isUntouched(): bool
    {
        return ! $this->changed;
    }

    /** @return list<string> the address of each picture as it is written, in the order of the text */
    public function written(): array
    {
        return array_map(static fn (Element $image): string => trim(Cast::string($image->getAttribute('src'))), $this->images);
    }

    /**
     * The text with these addresses, by the places of written(); null drops the picture.
     *
     * @param  array<int, string|null>  $addresses
     */
    public function with(array $addresses): string
    {
        foreach ($this->images as $place => $image) {
            $address = $addresses[$place] ?? null;
            $address === null ? $image->remove() : $image->setAttribute('src', $address);
        }

        return $this->changed ? trim(self::coded($this->body->innerHTML)) : $this->given;
    }
}
