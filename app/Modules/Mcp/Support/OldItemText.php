<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Import\Actions\ImportEntryDrafts;
use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\WordPress\SourceHost;
use App\Modules\Import\WordPress\WpHtml;
use App\Modules\Import\WordPress\WpItem;
use App\Modules\Shared\Support\Cast;
use Dom\XPath;

/**
 * The text of an old item as the tools take it, and the hash it is known by: import_drafts keeps that hash with the
 * draft and compare_texts holds it against the text of a later day, so both have to get it here. `notRead`: the
 * text passes a limit of OldHtml; `html` is empty then, and the hash is that of an empty text. `isEmpty`: the old
 * website gives no word and no picture of it, as for a page its theme's code makes: there is nothing to copy or compare.
 *
 * The hash is that of the words, the tags around them and where links, pictures and videos lead. Themes and page
 * builders number their blocks anew each time a page is read, and those numbers would tell a page nobody touched as
 * changed; so would a comment with the time in it, or a link that leads to such a block of the same page.
 */
final readonly class OldItemText
{
    /** The attributes a change of which is a change of the text. */
    private const array TOLD = ['href', 'src', 'data-src', 'data-lazy-src', 'poster', 'data', 'alt', 'title', 'colspan', 'rowspan', 'start'];

    private function __construct(public string $html, public string $hash, public ?OldHtmlLimit $notRead, public bool $isEmpty) {}

    public static function of(WpItem $old, SourceHost $host): self
    {
        $read = WpHtml::of($old->html, [$host->name]);

        return new self($read->html, ImportEntryDrafts::hashOf($old->title, self::told($read->html), $old->excerpt, $old->seoDescription), $read->notRead, $read->isEmpty);
    }

    private static function told(string $html): string
    {
        $body = OldHtml::body($html);
        $document = $body instanceof OldHtmlLimit ? null : $body->ownerDocument;
        if ($body instanceof OldHtmlLimit || $document === null) {
            return $html;
        }
        foreach ($body->querySelectorAll('*') as $element) {
            foreach ($element->getAttributeNames() as $name) {
                if (! in_array($name, self::TOLD, true)) {
                    $element->removeAttribute(Cast::string($name));
                }
            }
            if (str_starts_with((string) $element->getAttribute('href'), '#')) {
                $element->setAttribute('href', '#');
            }
        }
        foreach ((new XPath($document))->query('.//comment()', $body) as $comment) {
            $comment->parentNode?->removeChild($comment);
        }
        $told = OldHtml::written($body);

        return $told instanceof OldHtmlLimit ? $html : $told;
    }
}
