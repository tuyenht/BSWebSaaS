<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Markdown;

use App\Modules\Shared\Support\VideoEmbed;
use Dom\Element;
use Dom\Node;
use Dom\Text;

/**
 * Turns a part of a storefront page into Markdown (CommonMark with tables), printing what a visitor
 * reads and nothing else: scripts, forms, icons, hidden and decorative parts, the breadcrumb, the share
 * buttons and the tables of contents are taken out first (prune()), and what the page draws twice is
 * printed once.
 *
 * Text is escaped, so words a customer typed never become Markdown (or raw HTML); a link or picture
 * keeps only an absolute http(s), mailto or tel address. Holds nothing but the page's address.
 */
final readonly class MarkdownWriter
{
    /** Parts no reader of the text needs, or that only work in a browser. */
    private const string DROPPED = 'script, style, template, noscript, svg, canvas, object, embed, form, input, button, select, textarea, dialog, '
        .'[hidden]:not(.sf-slide__media), [style*="display:none" i], [style*="display: none" i], [style*="visibility:hidden" i], [style*="visibility: hidden" i], '
        .'.sf-crumbs, .post-share, .post-toc, .post-toc-phone, .product-toc, .sf-doc__toc, .sf-map__col, .product__count, '
        // the wide screen's words of a link that also holds the phone's, which name the file
        .'.sf-legal__wide';

    /** Words for screen readers only. */
    private const string HELPER_TEXT = '.sr-only, .visually-hidden';

    private const string HEADINGS = 'h1, h2, h3, h4, h5, h6';

    /** Elements that stand on their own lines. */
    private const array BLOCKS = [
        'address', 'article', 'aside', 'blockquote', 'details', 'dd', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'summary', 'table', 'ul',
    ];

    /** Emphasis is marked with these private characters until a line is finished (mark()). */
    private const string STRONG_OPEN = "\u{E000}";

    private const string STRONG_CLOSE = "\u{E001}";

    private const string EM_OPEN = "\u{E002}";

    private const string EM_CLOSE = "\u{E003}";

    /** A `!` that ends a piece of text: before a link it is escaped, as `![` would make the link a picture (finish()). */
    private const string BANG = "\u{E004}";

    /** The number of posts the theme prints after a category's name. */
    private const string COUNT = '.slot-categories__count';

    /** The widest table row kept: a cell may claim any colspan. */
    private const int MAX_COLUMNS = 100;

    /** @param string $page the page's own absolute address, which relative links start from */
    public function __construct(private string $page) {}

    /** Takes out of $root what is not part of the page's text. */
    public function prune(Element $root, bool $keepHelperText = false): void
    {
        // a value drawn for the eye beside a hidden copy for screen readers (a counted number): the drawn one stays
        foreach (iterator_to_array($root->querySelectorAll('[aria-hidden="true"]')) as $drawn) {
            $spoken = $drawn->nextElementSibling;
            if ($spoken !== null && $spoken->classList->contains('sr-only') && self::squash($spoken->textContent) === self::squash($drawn->textContent)) {
                self::take($spoken);
            } else {
                self::take($drawn);
            }
        }
        self::drop($root, self::DROPPED);
        foreach (iterator_to_array($root->querySelectorAll(self::COUNT)) as $count) {
            // set apart from the name as the page's own drawing does: "News (2)", never "News 2"
            self::drop($count, self::HELPER_TEXT);
            $count->textContent = ' ('.self::squash($count->textContent).')';
        }
        foreach (iterator_to_array($root->querySelectorAll(self::HELPER_TEXT)) as $helper) {
            // a note in brackets ("(opens in a new tab)") is about the browser, never part of a link's name
            if (! $keepHelperText || str_starts_with(self::squash($helper->textContent), '(')) {
                self::take($helper);
            }
        }
    }

    /** Takes every part $selector names out of $root. */
    public static function drop(Element $root, string $selector): void
    {
        foreach (iterator_to_array($root->querySelectorAll($selector)) as $part) {
            self::take($part);
        }
    }

    /** Takes a part out of the page, unless a part around it already went. */
    private static function take(Element $part): void
    {
        if ($part->parentNode !== null) {
            $part->remove();
        }
    }

    /** @return list<string> the content of $parent, one Markdown block per entry */
    public function blocks(Node $parent): array
    {
        $blocks = [];
        $run = '';
        $previous = null;
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Element && $this->standsAlone($node)) {
                array_push($blocks, ...$this->paragraph($run), ...$this->block($node));
                $run = '';
                $previous = null;

                continue;
            }
            $run .= self::gap($previous, $node).$this->inline($node);
            $previous = $node;
        }

        return [...$blocks, ...$this->paragraph($run)];
    }

    /** The content of $element on one line. */
    public function line(Element $element): string
    {
        return $this->oneLine($this->children($element));
    }

    private function oneLine(string $run): string
    {
        return str_replace("\n", ' ', $this->finish($run));
    }

    /** What a link is called: its words, else its label. */
    public function linkName(Element $link): string
    {
        $name = self::text(self::words($link, apart: true));

        return $name !== '' ? $name : self::text((string) ($link->getAttribute('aria-label') ?? $link->querySelector('img[alt]')?->getAttribute('alt')));
    }

    /**
     * The words of $node as they stand in the page, a line break kept as one (textContent would join the two
     * lines). $apart also sets apart what the page draws apart with nothing between: blocks, the theme's named parts.
     */
    public static function words(?Node $node, bool $apart = false): string
    {
        $words = '';
        $previous = null;
        foreach ($node->childNodes ?? [] as $child) {
            $around = $apart && $child instanceof Element && in_array($child->localName, self::BLOCKS, true) ? ' ' : '';
            $words .= ($apart ? self::gap($previous, $child) : '').$around.match (true) {
                $child instanceof Text => $child->data,
                $child instanceof Element => $child->localName === 'br' ? "\n" : self::words($child, $apart),
                default => '',
            }.$around;
            $previous = $child;
        }

        return $words;
    }

    /** Plain words as one line of Markdown text. */
    public static function text(string $words): string
    {
        return self::escape(self::squash($words));
    }

    /**
     * $address as an absolute one that can stand in a Markdown link, or null when it leads nowhere a
     * reader can go: an anchor on the page itself, or any scheme but http, https (and, for a link, mailto
     * and tel). The scheme is read as a browser reads it, with the control characters it ignores taken out.
     */
    public function address(string $address, bool $picture = false): ?string
    {
        $address = (string) preg_replace('/[\x00-\x1F\x7F]+/', '', trim($address, "\x00..\x20"));
        if ($address === '' || $address[0] === '#') {
            return null;
        }
        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $address, $scheme) === 1) {
            $allowed = match (strtolower($scheme[1])) {
                'http', 'https' => preg_match('~^https?://[^/?#\\\\]~i', $address) === 1,
                'mailto', 'tel' => ! $picture,
                default => false,
            };
            if (! $allowed) {
                return null;
            }
        } else {
            $origin = PageFormat::origin($this->page);
            $here = explode('?', $this->page, 2)[0];
            $folder = strlen($here) > strlen($origin) ? substr($here, 0, (int) strrpos($here, '/')) : $origin;
            $address = match (true) {
                str_starts_with($address, '//') => explode(':', $this->page, 2)[0].':'.$address,
                $address[0] === '/' => $origin.$address,
                $address[0] === '?' => $here.$address,
                default => $folder.'/'.$address,
            };
        }
        $address = (string) preg_replace_callback('/[\s<>()\[\]{}|\\\\^`"]/', static fn (array $match): string => rawurlencode($match[0]), $address);

        // `&lt;` in an address would be read as a character
        return preg_replace('/&(#?\w+);/', '&$1%3B', $address);
    }

    private function standsAlone(Element $element): bool
    {
        return in_array($element->localName, self::BLOCKS, true) || $element->querySelector(implode(',', self::BLOCKS)) !== null;
    }

    /** @return list<string> */
    private function block(Element $element): array
    {
        return match ($element->localName) {
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => $this->heading($element),
            'ul', 'ol' => $this->list($element),
            'dl' => $this->definitions($element),
            'table' => $this->table($element),
            'blockquote' => $this->quote($element),
            'pre' => $this->code($element),
            'hr' => ['---'],
            'summary' => $this->summary($element),
            'a' => $this->linkedBlocks($element),
            default => $element->classList->contains('sf-video') ? $this->paragraph($this->video($element)) : $this->blocks($element),
        };
    }

    /** @return list<string> */
    private function heading(Element $element): array
    {
        $words = $this->line($element);
        // the page's one h1 is its title, printed above the content
        $level = max(2, (int) substr($element->localName, 1));

        // a closing run of # would be read as decoration
        return $words === '' ? [] : [str_repeat('#', $level).' '.preg_replace('/(^|\s)(#+)$/', '$1\\\\$2', $words)];
    }

    /** @return list<string> a question of a fold-out part, in bold above its answer */
    private function summary(Element $element): array
    {
        return $element->querySelector(self::HEADINGS) !== null
            ? $this->blocks($element)
            : $this->paragraph($this->emphasis($element, self::STRONG_OPEN, self::STRONG_CLOSE));
    }

    /**
     * A list; one that only lays out cards (its items hold headings or figures) is printed as the
     * cards' own content.
     *
     * @return list<string>
     */
    private function list(Element $list): array
    {
        if ($list->classList->contains('product__thumbs')) {
            return $this->otherPhotos($list);
        }
        if ($list->querySelector(self::HEADINGS.', article, figure, table') !== null) {
            return $this->blocks($list);
        }

        $number = $list->localName === 'ol' ? max(0, (int) ($list->getAttribute('start') ?? 1)) : null;
        $items = [];
        foreach ($list->children as $item) {
            $blocks = $item->localName === 'li' ? $this->blocks($item) : $this->block($item);
            if ($blocks === []) {
                continue;
            }
            $marker = $number === null ? '- ' : ($number++).'. ';
            $text = array_shift($blocks);
            foreach ($blocks as $block) {
                // a nested list follows its line; anything else is a paragraph of its own
                $text .= (preg_match('/^(?:- |\d+\. )/', $block) === 1 ? "\n" : "\n\n").$block;
            }
            $items[] = $marker.self::indent($text, strlen($marker));
        }

        return $items === [] ? [] : [implode("\n", $items)];
    }

    /** @return list<string> a product's photos after the first (already printed large above), each once */
    private function otherPhotos(Element $thumbs): array
    {
        $photos = [];
        $main = $thumbs->parentElement?->querySelector('.product__main')?->getAttribute('href');
        foreach ($thumbs->querySelectorAll('a[href]') as $thumb) {
            $url = $this->address((string) $thumb->getAttribute('href'), picture: true);
            if ($url !== null && $thumb->getAttribute('href') !== $main) {
                $photos[$url] = '!['.self::text((string) $thumb->getAttribute('aria-label')).']('.$url.')';
            }
        }

        return $photos === [] ? [] : [implode("\n", $photos)];
    }

    /** @return list<string> */
    private function definitions(Element $list): array
    {
        $lines = [];
        foreach ($list->querySelectorAll('dt, dd') as $part) {
            if ($part->parentElement?->closest('dl')?->isSameNode($list) !== true) {
                // of a list inside this one, which stands in the line of the part around it
                continue;
            }
            $term = $part->localName === 'dt';
            $words = $term ? $this->oneLine($this->emphasis($part, self::STRONG_OPEN, self::STRONG_CLOSE)) : $this->line($part);
            if ($words === '') {
                continue;
            }
            if ($term) {
                $lines[] = '- '.$words.':';
            } elseif ($lines === []) {
                $lines[] = '- '.$words;
            } else {
                $lines[count($lines) - 1] .= (str_ends_with($lines[count($lines) - 1], ':') ? ' ' : '; ').$words;
            }
        }

        return $lines === [] ? [] : [implode("\n", $lines)];
    }

    /** @return list<string> */
    private function quote(Element $element): array
    {
        $blocks = $this->blocks($element);

        return $blocks === [] ? [] : [(string) preg_replace('/^> $/m', '>', (string) preg_replace('/^/m', '> ', implode("\n\n", $blocks)))];
    }

    /** @return list<string> code kept as it is, in a fence longer than any it holds */
    private function code(Element $element): array
    {
        $code = trim(str_replace(["\r\n", "\r"], "\n", self::words($element)), "\n");
        if (trim($code) === '') {
            return [];
        }
        $language = preg_match('/\blanguage-([a-z0-9+#-]+)/i', $element->className.' '.$element->querySelector('code')?->className, $match) === 1 ? $match[1] : '';
        $fence = str_repeat('`', max(3, self::longestTicks($code) + 1));

        return [$fence.$language."\n".$code."\n".$fence];
    }

    /**
     * A table with one header row: the page's own, or an empty one when the page draws none (Markdown
     * has no table without it). A cell spanning columns or rows keeps its text once, the places it covers are empty.
     *
     * @return list<string>
     */
    private function table(Element $table): array
    {
        $head = $body = $foot = $caption = [];
        foreach ($table->children as $part) {
            if ($part->localName === 'caption') {
                $caption = $this->blocks($part);
            }
            $rows = $part->localName === 'tr' ? [$part] : iterator_to_array($part->children);
            foreach (in_array($part->localName, ['tr', 'thead', 'tbody', 'tfoot'], true) ? $rows : [] as $row) {
                if ($row->localName !== 'tr') {
                    continue;
                }
                match ($part->localName) {
                    'thead' => $head[] = $row,
                    'tfoot' => $foot[] = $row,
                    default => $body[] = $row,
                };
            }
        }

        $grid = [];
        $covered = [];
        foreach ([...$head, ...$body, ...$foot] as $row) {
            $line = [];
            $place = 0;
            $open = static function () use (&$line, &$place, &$covered): void {
                while (($covered[$place] ?? 0) > 0) {
                    $covered[$place]--;
                    $line[$place++] = '';
                }
            };
            foreach ($row->children as $cell) {
                if (! in_array($cell->localName, ['td', 'th'], true) || $place >= self::MAX_COLUMNS) {
                    continue;
                }
                $open();
                $across = min(max(1, (int) $cell->getAttribute('colspan')), self::MAX_COLUMNS);
                $down = max(1, (int) $cell->getAttribute('rowspan'));
                $text = str_replace('|', '\\|', $this->line($cell));
                for ($i = 0; $i < $across; $i++) {
                    $covered[$place] = $down - 1;
                    $line[$place++] = $i === 0 ? $text : '';
                }
            }
            $open();
            if (array_filter($line, static fn (string $cell): bool => $cell !== '') !== []) {
                $grid[] = array_values($line);
            }
        }
        if ($grid === []) {
            return $caption;
        }

        $first = $head[0] ?? $body[0] ?? null;
        $headed = $head !== [] || ($first !== null && $first->querySelector('td') === null);
        $columns = max(array_map(count(...), $grid));
        $header = $headed ? array_shift($grid) : [];

        return [...$caption, implode("\n", [
            self::row($header, $columns), '|'.str_repeat(' --- |', $columns),
            ...array_map(static fn (array $cells): string => self::row($cells, $columns), $grid),
        ])];
    }

    /** @param list<string> $cells */
    private static function row(array $cells, int $columns): string
    {
        return '| '.implode(' | ', array_pad($cells, $columns, '')).' |';
    }

    /**
     * A link around a whole card: its heading, else its first line of words, carries the address.
     *
     * @return list<string>
     */
    private function linkedBlocks(Element $link): array
    {
        $blocks = $this->blocks($link);
        $url = $this->address((string) $link->getAttribute('href'));
        if ($url === null || $blocks === []) {
            return $blocks;
        }
        $headings = preg_grep('/^#{2,6} /', $blocks) ?: [];
        $words = preg_grep('/^(?!!\[|- |\d+\. |[|>`])/', $blocks) ?: [];
        $at = array_key_first($headings) ?? array_key_first($words) ?? 0;
        $block = $blocks[$at] ?? '';
        preg_match('/^(#{2,6} )?(.*)$/s', $block, $parts);
        // a link never holds another one; typed brackets (escaped) and pictures are none
        if (preg_match('/(?:\\\\.|!\[)(*SKIP)(*FAIL)|\[(?:\\\\.|[^\]\\\\])*\]\(/s', $block) !== 1) {
            $blocks[$at] = ($parts[1] ?? '').'['.preg_replace('/ *\n */', ' ', $parts[2] ?? '').']('.$url.')';
        }

        return array_values($blocks);
    }

    /** @return list<string> */
    private function paragraph(string $run): array
    {
        $text = $this->finish($run);
        if ($text === '') {
            return [];
        }

        return [implode("  \n", array_map(self::lineStart(...), explode("\n", $text)))];
    }

    /** A line of finished text whose first characters would open a heading, a quote, a list, a rule or a table. */
    public static function lineStart(string $line): string
    {
        return preg_match('/^(?:#{1,6}(?=\s|$)|>|[-+](?=\s|$)|[-=|:][-=|:\s]*$)/', $line) === 1
            ? '\\'.$line
            : (string) preg_replace('/^(\d{1,9})([.)])(?=\s|$)/', '$1\\\\$2', $line);
    }

    private function children(Element $element): string
    {
        $text = '';
        $previous = null;
        foreach ($element->childNodes as $node) {
            $text .= self::gap($previous, $node).$this->inline($node);
            $previous = $node;
        }

        return $text;
    }

    /**
     * The space the page's layout draws between two parts written with nothing between them (a label and
     * its value). Only between the theme's own named parts: words an editor styled in pieces stay whole.
     */
    private static function gap(?Node $before, Node $node): string
    {
        $part = static fn (?Node $node): bool => $node instanceof Element && str_contains($node->className, '__');

        return $part($before) && $part($node) ? ' ' : '';
    }

    private function inline(Node $node): string
    {
        if ($node instanceof Text) {
            $text = self::escape(self::plain($node->data));

            return str_ends_with($text, '!') ? substr($text, 0, -1).self::BANG : $text;
        }
        if (! $node instanceof Element) {
            return '';
        }

        return match ($node->localName) {
            'br' => "\n",
            'strong', 'b' => $this->emphasis($node, self::STRONG_OPEN, self::STRONG_CLOSE),
            'em', 'i' => $this->emphasis($node, self::EM_OPEN, self::EM_CLOSE),
            's', 'del' => $this->emphasis($node, '~~', '~~'),
            'code', 'kbd', 'samp' => $this->inlineCode($node),
            'a' => $this->link($node),
            'img' => $this->picture($node),
            'iframe', 'video' => $this->video($node),
            // a block inside a line (a table cell, a heading): its words, set apart
            default => in_array($node->localName, self::BLOCKS, true) ? ' '.$this->children($node).' ' : $this->children($node),
        };
    }

    private function emphasis(Element $element, string $open, string $close): string
    {
        // the same emphasis inside itself adds nothing
        $words = str_replace([$open, $close], '', $this->children($element));
        if (trim($words) === '' || str_contains($words, "\n")) {
            return $words;
        }
        preg_match('/^(\s*)(.*?)(\s*)$/su', $words, $parts);

        return ($parts[1] ?? '').$open.($parts[2] ?? $words).$close.($parts[3] ?? '');
    }

    private function inlineCode(Element $element): string
    {
        $code = self::squash(self::words($element));
        if ($code === '') {
            return '';
        }
        $ticks = str_repeat('`', self::longestTicks($code) + 1);
        $pad = str_starts_with($code, '`') || str_ends_with($code, '`') ? ' ' : '';

        return $ticks.$pad.$code.$pad.$ticks;
    }

    private function link(Element $link): string
    {
        $raw = $this->children($link);
        $words = $this->oneLine($raw);
        $url = $this->address((string) $link->getAttribute('href'));
        if ($words === '') {
            $words = self::text((string) $link->getAttribute('aria-label'));
        }
        if ($url === null || $words === '') {
            return $url === null ? $raw : '';
        }
        // a picture that only opens itself larger is the picture
        if (preg_match('/^!\[[^\]]*\]\([^)]*\)$/', $words) === 1 && preg_match('/\.(?:jpe?g|png|gif|webp|avif)(?:[?#]|$)/i', $url) === 1) {
            return $words;
        }

        return (preg_match('/^\s/', $raw) === 1 ? ' ' : '').'['.$words.']('.$url.')'.(preg_match('/\s$/', $raw) === 1 ? ' ' : '');
    }

    private function picture(Element $picture): string
    {
        foreach (['src', 'data-src'] as $name) {
            $url = $this->address((string) $picture->getAttribute($name), picture: true);
            if ($url !== null) {
                $words = self::text((string) $picture->getAttribute('alt'));
                if ($words === '') {
                    // a card leaves its photo unnamed because its heading says what it is
                    $words = self::text(self::words($picture->closest('.sf-card, .sf-catlist__item')?->querySelector(self::HEADINGS)));
                }

                return '!['.$words.']('.$url.')';
            }
        }

        return '';
    }

    /** A film as a link to its own page: a player of a known video host, the click-to-load box or a file. */
    private function video(Element $element): string
    {
        $address = match (true) {
            $element->localName === 'iframe' => VideoEmbed::player((string) $element->getAttribute('src'))['watch'] ?? '',
            $element->localName === 'video' => (string) ($element->getAttribute('src') ?? $element->querySelector('source[src]')?->getAttribute('src')),
            default => (string) $element->querySelector('a.sf-video__play')?->getAttribute('href'),
        };
        $url = $this->address($address);
        $name = self::text((string) ($element->getAttribute('data-title') ?? $element->getAttribute('title')));

        return $url === null ? '' : ' ['.($name !== '' ? $name : 'Video').']('.$url.') ';
    }

    /** One finished run of text: spaces joined, emphasis marked, line breaks kept, no `!` turning a link into a picture. */
    private function finish(string $run): string
    {
        $run = (string) preg_replace('/ *\n[ \n]*/', "\n", (string) preg_replace('/ {2,}/', ' ', $run));

        return str_replace([self::BANG.'[', self::BANG], ['\\![', '!'], $this->mark(trim($run)));
    }

    /**
     * The private marks turned into ** and *. A pair a Markdown reader would not take as emphasis (it
     * touches a letter with punctuation inside, as in `**Giá:**100`) is left out rather than printed as asterisks.
     */
    private function mark(string $text): string
    {
        // two bold pieces side by side are one
        $text = (string) preg_replace(['/'.self::STRONG_CLOSE.'( *)'.self::STRONG_OPEN.'/u', '/'.self::EM_CLOSE.'( *)'.self::EM_OPEN.'/u'], '$1', $text);
        foreach ([[self::STRONG_OPEN, self::STRONG_CLOSE, '**'], [self::EM_OPEN, self::EM_CLOSE, '*']] as [$open, $close, $sign]) {
            $any = '[\x{E000}-\x{E003}*]*';
            $text = (string) preg_replace_callback(
                '/(?<before>[^\x{E000}-\x{E003}*]?)(?<lead>'.$any.')'.$open.'(?<words>[^'.$open.$close.']+)'.$close.'(?='.$any.'(?<after>[^\x{E000}-\x{E003}*]?))/u',
                static function (array $match) use ($sign): string {
                    $words = (string) preg_replace('/^[*\x{E000}-\x{E003}]+|[*\x{E000}-\x{E003}]+$/u', '', $match['words']);
                    $free = static fn (string $near, string $edge): bool => $near === '' || preg_match('/^[\s\p{P}\p{S}\x{E004}]/u', $near) === 1 || preg_match('/^[\p{P}\p{S}\x{E004}]/u', $edge) !== 1;
                    $kept = $words !== '' && $free($match['before'], mb_substr($words, 0, 1)) && $free($match['after'], mb_substr($words, -1));

                    return $match['before'].$match['lead'].($kept ? $sign.$match['words'].$sign : $match['words']);
                },
                $text,
            );
        }

        return str_replace([self::STRONG_OPEN, self::STRONG_CLOSE, self::EM_OPEN, self::EM_CLOSE], '', $text);
    }

    /**
     * Text with the characters Markdown reads as marks escaped (a line's start is paragraph()'s). A `<` or `&`
     * that ends a piece of text is escaped too: the next piece could complete a tag or a character name.
     */
    private static function escape(string $text): string
    {
        return (string) preg_replace(
            ['/[\\\\`*\[\]~]/', '/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '/<(?=[a-z\/!?]|\z)/i', '/&(?=#?\w+;|\z)/'],
            ['\\\\$0', '\\\\_', '\\<', '\\&'],
            $text,
        );
    }

    /** Text as the page shows it: runs of white space are one space, invisible and private characters go. */
    private static function plain(string $text): string
    {
        return (string) preg_replace(['/[\x{AD}\x{200B}\x{2060}\x{FEFF}\x{E000}-\x{E004}]|(?![\t\n\f\r])\p{Cc}/u', '/[\s\x{A0}]+/u'], ['', ' '], $text);
    }

    private static function squash(?string $text): string
    {
        return trim(self::plain((string) $text));
    }

    private static function longestTicks(string $code): int
    {
        preg_match_all('/`+/', $code, $runs);

        return max([0, ...array_map(strlen(...), $runs[0])]);
    }

    /** Every line after the first moved in by $by spaces (blank ones stay empty). */
    private static function indent(string $text, int $by): string
    {
        return (string) preg_replace('/\n(?=[^\n])/', "\n".str_repeat(' ', $by), $text);
    }
}
