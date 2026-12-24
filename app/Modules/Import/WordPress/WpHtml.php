<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Import\Support\SourceAddress;
use App\Modules\Shared\Support\Cast;
use Dom\Element;
use Dom\HTMLDocument;

/**
 * The text of a WordPress item made ready for the editor's own cleaning, which stays the last word on what
 * is stored: scripts, styles, drawings and forms are dropped (`forms` says how many forms there were), a
 * picture that loads late gets its real address, and a link to the old website keeps only its path.
 * Picture addresses stay whole, to be fetched.
 */
final readonly class WpHtml
{
    /** An `src` that only holds the place until a script puts the real picture there. */
    private const string PLACEHOLDER = '~\A(?:\z|data:|about:blank)|/(?:blank|placeholder|lazy|lazyload|spacer|pixel|gr[ae]y|transparent|loading)(?:[_-]\w+)?\.(?:gif|png|svg|jpg)(?:\?|\z)~i';

    private function __construct(
        public string $html,
        public int $forms,
    ) {}

    /** @param list<string> $oldHosts the host names of the old website */
    public static function of(string $html, array $oldHosts): self
    {
        $html = mb_scrub($html, 'UTF-8');
        $body = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR, 'UTF-8')->body;
        if ($body === null) {
            return new self('', 0);
        }
        self::drop($body, 'script, style, noscript, svg, template');
        $forms = self::drop($body, 'form');

        foreach ($body->querySelectorAll('img') as $image) {
            $late = trim(Cast::string($image->getAttribute('data-src') ?? $image->getAttribute('data-lazy-src')));
            if ($late !== '' && preg_match(self::PLACEHOLDER, trim(Cast::string($image->getAttribute('src')))) === 1) {
                $image->setAttribute('src', $late);
                // the placeholder's own list of sizes would still be preferred by a browser
                $image->removeAttribute('srcset');
                $image->removeAttribute('data-src');
                $image->removeAttribute('data-lazy-src');
            }
        }
        foreach ($body->querySelectorAll('a[href], area[href]') as $link) {
            $path = SourceAddress::pathOn(trim(Cast::string($link->getAttribute('href'))), $oldHosts);
            if ($path !== null) {
                $link->setAttribute('href', $path);
            }
        }

        return new self(trim($body->innerHTML), $forms);
    }

    private static function drop(Element $body, string $selector): int
    {
        $found = iterator_to_array($body->querySelectorAll($selector), false);
        foreach ($found as $element) {
            $element->remove();
        }

        return count($found);
    }
}
