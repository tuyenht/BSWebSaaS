<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use Dom\Attr;
use Dom\Element;
use Dom\HTMLElement;
use Dom\XPath;

/**
 * The pictures of one text, for their addresses to be changed in its elements, never in its letters. A text without
 * pictures and comments comes back as it was given. A picture without an address shows nothing and is dropped, and
 * so are comments: the editor's cleaning would take a picture written in one for a picture of the text. What names a
 * picture beside its address is dropped too: its other sizes, and a number of our library, which no old text can know.
 *
 * The editor (EntryProseBody) finds pictures by a pattern over the letters, so it would also see what is written like
 * a picture where the parser reads only letters: such content is emptied, and an attribute that holds one is dropped.
 * Every picture the editor finds in with() is then one that written() names.
 */
final readonly class TextPictures
{
    /** The most pictures one text may hold: as many addresses as import_images looks at in one call. */
    public const int MAX = 500;

    /** Elements whose content is letters to the parser, or stands apart from the text (a template). An `iframe` itself stays: the editor judges it. */
    private const string LETTERS = 'noembed, noframes, xmp, plaintext, textarea, title, script, style, template';

    /** What a picture begins with in the editor's pattern, in small letters. */
    private const string TAG = '<img';

    /** @param list<Element> $images */
    private function __construct(private string $given, private HTMLElement $body, private array $images, private bool $changed) {}

    /** Null when it holds more than MAX pictures. */
    public static function of(string $html): self|OldHtmlLimit|null
    {
        // without control characters, as the editor will read it: one may stand inside the letters of a picture
        $html = PlainText::lines(mb_scrub($html, 'UTF-8'), trim: false);
        $body = OldHtml::body($html);
        if ($body instanceof OldHtmlLimit) {
            return $body;
        }
        $all = $body->querySelectorAll('img');
        if ($all->length > self::MAX) {
            return null;
        }
        // whatever the parser made of it, a text that holds the letters of a picture is written anew
        $changed = $all->length > 0 || stripos($html, self::TAG) !== false;
        if (self::hasLookalikes($html, $all->length)) {
            self::dropLookalikes($body);
            $changed = true;
        } elseif (str_contains($html, '<!')) {
            $changed = self::dropRemarks($body) || $changed;
        }
        $images = [];
        foreach (iterator_to_array($all, false) as $image) {
            if (! $body->contains($image)) {
                continue;
            }
            foreach (['srcset', 'sizes', 'data-media-id'] as $beside) {
                $image->removeAttribute($beside);
            }
            foreach (array_map(Cast::string(...), $image->getAttributeNames()) as $name) {
                // the pattern would read past the end of the tag
                if (strpbrk($name, '"\'') !== false) {
                    $image->removeAttribute($name);
                }
            }
            if (trim(Cast::string($image->getAttribute('src'))) === '') {
                $image->remove();
            } else {
                $images[] = $image;
            }
        }

        return new self($html, $body, $images, $changed);
    }

    /**
     * Whether the letters of the text can hold more pictures than the parser found, so that it has to be looked
     * through for them: that takes about as long as parsing it, and hardly any text needs it.
     */
    private static function hasLookalikes(string $html, int $images): bool
    {
        // <image> is another way to write the element; the value of an attribute may hold a coded «<», or a coded
        // control character within the letters, which is gone when the editor reads them
        return substr_count(strtolower($html), self::TAG) !== $images
            || preg_match('/<image|&(?:lt|#0*+(?:60|[1-9]|[12]\d|3[01]|12[7-9]|1[3-5]\d)(?!\d)|#x0*+(?:3c|1?[\da-f]|7f|[89][\da-f])(?![\da-f]))/i', $html) !== 0;
    }

    /** Drops the comments, and says whether there was one. */
    private static function dropRemarks(HTMLElement $body): bool
    {
        if ($body->ownerDocument === null) {
            return false;
        }
        $remarks = iterator_to_array(new XPath($body->ownerDocument)->query('.//comment() | .//processing-instruction()', $body), false);
        foreach ($remarks as $remark) {
            $remark->parentNode?->removeChild($remark);
        }

        return $remarks !== [];
    }

    /** Takes out what only looks like a picture, and the comments. */
    private static function dropLookalikes(HTMLElement $body): void
    {
        foreach (iterator_to_array($body->querySelectorAll(self::LETTERS), false) as $element) {
            $element->remove();
        }
        foreach (iterator_to_array($body->querySelectorAll('iframe'), false) as $frame) {
            $frame->textContent = '';
        }
        self::dropRemarks($body);
        if ($body->ownerDocument === null) {
            return;
        }
        $path = new XPath($body->ownerDocument);
        foreach (iterator_to_array($path->query(".//@*[contains(., '<') or contains(name(), '<')]", $body), false) as $attribute) {
            // read as the editor will: a control character written as a number may stand inside the letters
            if ($attribute instanceof Attr && stripos(PlainText::lines($attribute->name.' '.$attribute->value), self::TAG) !== false) {
                $attribute->ownerElement?->removeAttributeNode($attribute);
            }
        }
        // <img-slider>, <p<img>: elements of their own to the parser; what stands in them stays
        foreach (iterator_to_array($path->query(".//*[contains(name(), '<img') or (starts-with(local-name(), 'img') and local-name() != 'img')]", $body), false) as $element) {
            if ($element instanceof Element) {
                $element->replaceWith(...iterator_to_array($element->childNodes, false));
            }
        }
    }

    /** Whether with() gives the text back as it was given, so that nobody has to read it again for that. */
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

        return $this->changed ? trim($this->body->innerHTML) : $this->given;
    }
}
