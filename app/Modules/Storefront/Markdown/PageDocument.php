<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Markdown;

use Dom\Element;
use Dom\HTMLDocument;

/**
 * A finished storefront page read back from its HTML, so its Markdown can never say more, less or
 * something else than what the visitor gets: the head gives the canonical address, the robots line,
 * the description and the change date; `<main>` gives the title (its h1) and the content.
 */
final readonly class PageDocument
{
    /** Links one page's `llms` reading lists at most. */
    public const int MAX_LINKS = 200;

    /**
     * The most start tags a page may hold, and the deepest its content may nest; a page past either has no
     * reading. Measured in PHP 8.5: copying 50,000 nested elements ends the process, 20,000 are parsed in
     * under a second. The measurement website's pages hold 240 to 650 tags, 8 to 15 deep.
     */
    private const int MAX_TAGS = 20_000;

    private const int MAX_DEPTH = 256;

    /** What a page shows beside its content: links to other pages, which only the `llms` reading lists. */
    private const string BESIDE = '.post-aside, .post-nav';

    private function __construct(
        private HTMLDocument $document,
        private Element $main,
        public string $canonical,
        public string $language,
    ) {}

    /** The page, or null when it has no canonical address, is kept out of search, has no content part, or is too big or too deep to read. */
    public static function read(string $html): ?self
    {
        // counted before the parser runs: no element nests deeper than the tags there are
        if (trim($html) === '' || preg_match_all('/<[a-z]/i', $html) > self::MAX_TAGS) {
            return null;
        }
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $canonical = trim((string) $document->querySelector('head link[rel="canonical"]')?->getAttribute('href'));
        $main = $document->querySelector('main');
        if ($main === null || PageFormat::origin($canonical) === '' || self::tooDeep($main)) {
            return null;
        }
        foreach ($document->querySelectorAll('meta[name="robots"]') as $robots) {
            if (preg_match('/\b(?:noindex|none)\b/i', (string) $robots->getAttribute('content')) === 1) {
                return null;
            }
        }

        return new self($document, $main, $canonical, trim((string) $document->documentElement?->getAttribute('lang')));
    }

    /**
     * The page as Markdown: its title, its description, where it comes from and when it last changed,
     * then its content.
     */
    public function markdown(): string
    {
        $writer = new MarkdownWriter($this->canonical);
        $main = $this->content();
        MarkdownWriter::drop($main, self::BESIDE);
        $this->takeLead($main);
        $title = $this->takeTitle($main, $writer);
        $writer->prune($main);

        $source = $this->say('storefront.markdown.source', ['url' => '<'.($writer->address($this->canonical) ?? '').'>']);
        $changed = $this->changed();
        if ($changed !== null) {
            $source .= ' · '.$this->say('storefront.markdown.updated', ['date' => $changed]);
        }

        return self::join([...$this->opening($title), $source, ...$writer->blocks($main)]);
    }

    /** The page as an llms.txt list: its title, its description, then the website's pages its content links to. */
    public function links(): string
    {
        $writer = new MarkdownWriter($this->canonical);
        $main = $this->content();
        $title = $this->takeTitle($main, $writer);
        // the visually hidden words stay here: they tell apart links that read the same ("view details: …")
        $writer->prune($main, keepHelperText: true);

        $origin = strtolower(PageFormat::origin($this->canonical));
        $self = strtolower(PageFormat::url($this->canonical, ''));
        $lines = [];
        foreach ($main->querySelectorAll('a[href]') as $link) {
            $url = $writer->address((string) $link->getAttribute('href'));
            if ($url === null || strtolower(PageFormat::origin($url)) !== $origin) {
                continue;
            }
            $url = explode('#', $url, 2)[0];
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (isset($lines[$url]) || strtolower(PageFormat::url($url, '')) === $self || preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg)$/i', $path) === 1) {
                continue;
            }
            $name = $writer->linkName($link);
            if ($name === '') {
                continue;
            }
            $lines[$url] = '- ['.$name.']('.$url.')';
            if (count($lines) === self::MAX_LINKS) {
                break;
            }
        }

        return self::join([
            ...$this->opening($title),
            ...($lines === [] ? [] : ['## '.$this->say('storefront.markdown.links'), implode("\n", $lines)]),
        ]);
    }

    /** @param list<string> $blocks */
    public static function join(array $blocks): string
    {
        return implode("\n\n", $blocks)."\n";
    }

    /** A copy of the content, so reading the page twice reads the same page. */
    private function content(): Element
    {
        $copy = $this->main->cloneNode(true);
        assert($copy instanceof Element);

        return $copy;
    }

    /** The page's title in one line, taken out of the content: the document prints it once, at the top. */
    private function takeTitle(Element $main, MarkdownWriter $writer): string
    {
        $heading = $main->querySelector('h1');
        $title = '';
        if ($heading !== null) {
            $whole = MarkdownWriter::text(MarkdownWriter::words($heading));
            // icons and helper words inside it are no part of the title, unless they are all it has
            $writer->prune($heading);
            $title = $writer->line($heading) ?: $whole;
            $heading->remove();
        }

        return $title !== '' ? $title : MarkdownWriter::text((string) $this->document->querySelector('head title')?->textContent);
    }

    /**
     * Takes out the line under the title when it is the description word for word: the document prints that
     * once, in its `>` line. The same words further down belong to the content and stay.
     */
    private function takeLead(Element $main): void
    {
        $description = $this->description();
        foreach ($main->querySelector('h1')?->parentElement->children ?? [] as $part) {
            if ($description !== '' && $part->localName === 'p' && MarkdownWriter::text(MarkdownWriter::words($part)) === $description) {
                $part->remove();

                return;
            }
        }
    }

    /** Whether something in $root nests deeper than MAX_DEPTH: read step by step, never by a function calling itself. */
    private static function tooDeep(Element $root): bool
    {
        $depth = 0;
        $at = $root;
        while (true) {
            if ($at->firstElementChild !== null) {
                $at = $at->firstElementChild;
                if (++$depth > self::MAX_DEPTH) {
                    return true;
                }

                continue;
            }
            while ($at !== $root && $at->nextElementSibling === null) {
                $at = $at->parentElement ?? $root;
                $depth--;
            }
            if ($at === $root) {
                return false;
            }
            $at = $at->nextElementSibling ?? $root;
        }
    }

    private function description(): string
    {
        return MarkdownWriter::text((string) $this->document->querySelector('head meta[name="description"]')?->getAttribute('content'));
    }

    /** @return list<string> */
    private function opening(string $title): array
    {
        $description = $this->description();

        return ['# '.$title, ...($description === '' ? [] : ['> '.MarkdownWriter::lineStart($description)])];
    }

    /** The day the page says it last changed (Y-m-d in the website's own time), or null when it says none. */
    private function changed(): ?string
    {
        $changed = (string) $this->document->querySelector('head meta[property="article:modified_time"]')?->getAttribute('content');

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $changed, $match) === 1 ? $match[0] : null;
    }

    /** @param array<string, string> $with */
    private function say(string $key, array $with = []): string
    {
        return trans($key, $with, $this->language !== '' ? $this->language : null);
    }
}
