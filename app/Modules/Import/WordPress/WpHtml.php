<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Import\Support\OldHtml;
use App\Modules\Import\Support\OldHtmlLimit;
use App\Modules\Import\Support\SourceAddress;
use App\Modules\Import\Support\TextKeys;
use App\Modules\Shared\Support\Cast;
use Dom\Element;

/**
 * The text of a WordPress item made ready for the editor's own cleaning, which stays the last word on what
 * is stored: scripts, styles, drawings and forms are dropped (`forms` says how many forms there were), a
 * picture that loads late gets its real address, and a link to a page of the old website keeps only its path.
 * A link to a file there (a brochure, a full-size picture) stays whole, for no page here answers it, and is
 * listed in `files`. Picture addresses stay whole, to be fetched. `notRead`: the text passes a limit of
 * OldHtml, and `html` is empty. `isEmpty`: it was read, and holds no word and no picture a visitor would see.
 */
final readonly class WpHtml
{
    /** An `src` that only holds the place until a script puts the real picture there. */
    private const string PLACEHOLDER = '~\A(?:\z|data:|about:blank)|/(?:blank|placeholder|lazy|lazyload|spacer|pixel|gr[ae]y|transparent|loading|loader|1x1)(?:[_-]\w+)?\.(?:gif|png|svg|jpg)(?:\?|\z)~i';

    /**
     * A path that leads to a file: in the folder of uploads, from the root or from the page it stands on, or
     * with an ending that is not one of a page.
     */
    private const string FILE = '~\A(?:/|\.\.?/)*+wp-content/uploads/|\.(?!(?:[sx]?html?|php\d?|aspx?|jspx?|cgi)\z)[a-z][a-z0-9]{1,4}\z~i';

    /** @param list<string> $files the address of each file linked to, once, as it stands in `html` */
    private function __construct(
        public string $html,
        public int $forms,
        public array $files,
        public ?OldHtmlLimit $notRead = null,
        public bool $isEmpty = false,
    ) {}

    /** @param list<string> $oldHosts the host names of the old website */
    public static function of(string $html, array $oldHosts): self
    {
        $body = OldHtml::body($html);
        if ($body instanceof OldHtmlLimit) {
            return new self('', 0, [], $body);
        }
        self::drop($body, 'script, style, noscript, svg, template');
        $forms = self::drop($body, 'form');

        foreach ($body->querySelectorAll('img') as $image) {
            $late = trim(Cast::string($image->getAttribute('data-src')));
            $late = $late !== '' ? $late : trim(Cast::string($image->getAttribute('data-lazy-src')));
            if ($late !== '' && preg_match(self::PLACEHOLDER, trim(Cast::string($image->getAttribute('src')))) === 1) {
                $image->setAttribute('src', $late);
                // the placeholder's own list of sizes would still be preferred by a browser
                $image->removeAttribute('srcset');
                $image->removeAttribute('data-src');
                $image->removeAttribute('data-lazy-src');
            }
        }
        $keys = new TextKeys;
        $files = [];
        // a link left open stands in every later block: each address is looked up once
        $paths = [];
        foreach ($body->querySelectorAll('a[href], area[href]') as $link) {
            $href = trim(Cast::string($link->getAttribute('href')));
            $key = $keys->of($href);
            if (! array_key_exists($key, $paths)) {
                $paths[$key] = SourceAddress::pathOn($href, $oldHosts);
            }
            $path = $paths[$key];
            // one written without its host is on the old website too
            $local = $path ?? (preg_match('~\A(?:/(?!/)|(?:\.\.?/)*+wp-content/uploads/)~i', $href) === 1 ? $href : null);
            if ($local !== null && preg_match(self::FILE, substr($local, 0, strcspn($local, '?#'))) === 1) {
                $files[$key] = $href;
            } elseif ($path !== null) {
                $link->setAttribute('href', $path);
            }
        }

        $written = OldHtml::written($body);
        if ($written instanceof OldHtmlLimit) {
            return new self('', 0, [], $written);
        }
        $html = OldHtml::withoutPiledMarks(trim($written));

        return new self($html, $forms, array_values($files), isEmpty: self::showsNothing($body));
    }

    /** Takes out what a visitor does not see, so the body is of no use afterwards. */
    private static function showsNothing(Element $body): bool
    {
        if (array_any(iterator_to_array($body->querySelectorAll('img'), false), static fn (Element $image): bool => trim(Cast::string($image->getAttribute('src'))) !== '')) {
            return false;
        }
        // what stands between their tags is for a browser that does not know them
        self::drop($body, 'iframe, noembed, noframes, object, audio, video');

        return preg_match('/[^\s\p{Z}\p{Cc}\p{Cf}]/u', Cast::string($body->textContent)) !== 1;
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
