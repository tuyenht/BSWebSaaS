<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Shared\Support\Cast;
use Dom\Element;
use Dom\HTMLElement;
use Dom\XPath;

/**
 * The pictures of one text, for their addresses to be changed in its elements, never in its letters. A text without
 * pictures and comments comes back as it was given. A picture without an address shows nothing and is dropped, and
 * so are comments: the editor's cleaning would take a picture written in one for a picture of the text. What names a
 * picture beside its address is dropped too: its other sizes, and a number of our library, which no old text can know.
 */
final readonly class TextPictures
{
    /** The most pictures one text may hold: as many addresses as import_images looks at in one call. */
    public const int MAX = 500;

    /** @param list<Element> $images */
    private function __construct(private string $given, private HTMLElement $body, private array $images, private bool $changed) {}

    /** Null when it holds more than MAX pictures. */
    public static function of(string $html): self|OldHtmlLimit|null
    {
        $body = OldHtml::body($html);
        if ($body instanceof OldHtmlLimit) {
            return $body;
        }
        $all = $body->querySelectorAll('img');
        if ($all->length > self::MAX) {
            return null;
        }
        $changed = $all->length > 0;
        if (str_contains($html, '<!') && $body->ownerDocument !== null) {
            foreach (iterator_to_array(new XPath($body->ownerDocument)->query('.//comment()', $body), false) as $comment) {
                $comment->parentNode?->removeChild($comment);
                $changed = true;
            }
        }
        $images = [];
        foreach (iterator_to_array($all, false) as $image) {
            foreach (['srcset', 'sizes', 'data-media-id'] as $beside) {
                $image->removeAttribute($beside);
            }
            if (trim(Cast::string($image->getAttribute('src'))) === '') {
                $image->remove();
            } else {
                $images[] = $image;
            }
        }

        return new self($html, $body, $images, $changed);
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
