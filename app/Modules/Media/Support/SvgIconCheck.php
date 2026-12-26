<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use Dom\Attr;
use Dom\Comment;
use Dom\Element;
use Dom\Node;
use Dom\Text;
use Dom\XMLDocument;
use DOMException;
use ValueError;

/**
 * Whether an SVG may be kept as a contact channel's icon. It only answers, it never changes a file: a
 * picture whose every element, attribute and value is on the lists below is taken as it is, anything
 * else is refused, and its owner exports a plainer picture or uses a PNG.
 *
 * The bytes are looked at first (size, UTF-8, no DOCTYPE, CDATA, processing instruction or other
 * encoding), so the parser never meets an entity to expand; it runs without network access, and any
 * warning of its own refuses the file. No style sheet and no `style` attribute is taken, so the CSS that
 * is left is one value per presentation attribute, matched whole. `class`, `data-*`, `enable-background`
 * and the keywords stay: plain exports carry them, and without a style sheet or a script they do nothing.
 */
final class SvgIconCheck
{
    public const string MIME = 'image/svg+xml';

    /** 50 KB: a logo drawn at the size of a button; larger ones are not icons. */
    public const int MAX_BYTES = 51200;

    private const int MAX_ELEMENTS = 2_000;

    /** Levels, the root being the first. */
    private const int MAX_DEPTH = 32;

    /** The largest number a size or a view box may hold, either sign. */
    private const float MAX_NUMBER = 1_000_000.0;

    /** The largest width or height recorded for a picture. */
    private const int MAX_SIDE = 4096;

    private const string SVG_NS = 'http://www.w3.org/2000/svg';

    private const string XLINK_NS = 'http://www.w3.org/1999/xlink';

    private const string XMLNS_NS = 'http://www.w3.org/2000/xmlns/';

    private const string XML_NS = 'http://www.w3.org/XML/1998/namespace';

    private const array ELEMENTS = [
        'svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'defs',
        'linearGradient', 'radialGradient', 'stop', 'title', 'desc', 'clipPath',
    ];

    /** Attributes holding numbers, shapes or keywords. */
    private const array PLAIN = [
        'd', 'points', 'pathLength', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'fx', 'fy', 'fr', 'width', 'height',
        'viewBox', 'preserveAspectRatio', 'gradientUnits', 'clipPathUnits', 'offset', 'version', 'enable-background',
        'fill-rule', 'fill-opacity', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit',
        'stroke-dashoffset', 'stroke-opacity', 'stop-opacity', 'opacity', 'clip-rule',
    ];

    /** Attributes holding one plain word. */
    private const array KEYWORDS = [
        'zoomAndPan', 'baseProfile', 'spreadMethod', 'vector-effect', 'display', 'visibility', 'overflow', 'focusable', 'aria-hidden',
        'shape-rendering', 'color-rendering', 'image-rendering', 'text-rendering', 'color-interpolation',
    ];

    private const array TRANSFORMS = ['transform', 'gradientTransform'];

    private const array COLORS = ['fill', 'stroke', 'stop-color', 'color'];

    /** Attributes that may name a gradient or a clip path of the same file. */
    private const array REFERENCES = ['fill', 'stroke', 'clip-path'];

    /** Attributes that only name things. */
    private const array NAMES = ['id', 'class', 'role', 'aria-label', 'aria-labelledby', 'aria-describedby'];

    private const string NUMBER = '[+\-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+\-]?\d+)?';

    /**
     * The picture's width and height when the file is taken; null when it is refused.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function size(string $bytes): ?array
    {
        if (! self::plainBytes($bytes)) {
            return null;
        }

        // a worker lives long: whether the parser keeps its errors is put back as it was, whatever happens,
        // and none is left waiting (one that waited before this call is dropped too)
        $before = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $document = XMLDocument::createFromString($bytes, LIBXML_NONET);
            $clean = libxml_get_errors() === [];
        } catch (DOMException|ValueError) {
            return null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }

        $root = $document->documentElement;
        if (! $clean || $root === null || $root->localName !== 'svg' || ! self::accepted($document, $root)) {
            return null;
        }

        return self::sizeOf($root);
    }

    /** The rules on the bytes themselves, held before any parser reads them. */
    private static function plainBytes(string $bytes): bool
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES || str_contains($bytes, "\0") || str_starts_with($bytes, "\xEF\xBB\xBF") || ! mb_check_encoding($bytes, 'UTF-8')) {
            return false;
        }
        // one leading declaration (UTF-8, said or not); no other <? and, comments aside, no <! at all
        $body = preg_replace('~\A<\?xml\s+version\s*=\s*(["\'])1\.0\1(?:\s+encoding\s*=\s*(["\'])(?i:utf-8)\2)?(?:\s+standalone\s*=\s*(["\'])(?:yes|no)\3)?\s*\?>~', '', $bytes);

        return is_string($body) && ! str_contains($body, '<?') && preg_match('~<!(?!--)~', $body) === 0;
    }

    /** Every node of the file is on the lists, within the limits. */
    private static function accepted(XMLDocument $document, Element $root): bool
    {
        foreach ($document->childNodes as $node) {
            if ($node !== $root && ! self::quietComment($node)) {
                return false;
            }
        }

        $elements = 0;
        /** @var list<array{0: Element, 1: int, 2: bool}> $left each with its level and whether a clip path holds it */
        $left = [[$root, 1, false]];
        while (($next = array_pop($left)) !== null) {
            [$element, $depth, $clipping] = $next;
            $name = $element->localName;
            if (++$elements > self::MAX_ELEMENTS || $depth > self::MAX_DEPTH || $element->namespaceURI !== self::SVG_NS
                || ($element->prefix ?? '') !== '' || ! in_array($name, self::ELEMENTS, true)) {
                return false;
            }
            $clipping = $clipping || $name === 'clipPath';
            // a clip path that names another one would let a short file multiply its own drawing
            if ($clipping && $element->hasAttribute('clip-path')) {
                return false;
            }
            foreach ($element->attributes as $attribute) {
                if (! self::attribute($attribute)) {
                    return false;
                }
            }
            foreach ($element->childNodes as $child) {
                if ($child instanceof Element) {
                    $left[] = [$child, $depth + 1, $clipping];
                } elseif (self::quietComment($child)) {
                    continue;
                } elseif (! $child instanceof Text || (! in_array($name, ['title', 'desc'], true) && trim($child->data) !== '')) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A comment with no tag inside. HTML ends `<!-->` where XML goes on, so a tag kept in a comment could
     * come alive if the same bytes were ever read as a page.
     */
    private static function quietComment(Node $node): bool
    {
        return $node instanceof Comment && ! str_contains($node->data, '<');
    }

    private static function attribute(Attr $attribute): bool
    {
        $value = $attribute->value;
        if ($attribute->namespaceURI === self::XMLNS_NS) {
            return $value === self::SVG_NS || ($attribute->name === 'xmlns:xlink' && $value === self::XLINK_NS);
        }
        if ($attribute->namespaceURI === self::XML_NS) {
            return $attribute->localName === 'space' && in_array($value, ['default', 'preserve'], true);
        }
        if ($attribute->namespaceURI !== null || preg_match('~\\\\|/\*|http|javascript:|data:~i', $value) !== 0) {
            return false;
        }

        $name = $attribute->localName;
        if (in_array($name, self::REFERENCES, true) && preg_match('~\Aurl\(#[\p{L}_][\p{L}\p{M}\p{N}_.\-]*\)\z~u', $value) === 1) {
            return true;
        }

        return match (true) {
            in_array($name, self::PLAIN, true) => preg_match('~\A[\w\s.,%#+\-]*\z~', $value) === 1,
            in_array($name, self::COLORS, true) => preg_match('~\A\s*(?:|#?[A-Za-z0-9\-]+|(?:rgb|hsl)a?\([\d\s.,%/+\-a-z]*\))\s*\z~', $value) === 1,
            in_array($name, self::TRANSFORMS, true) => preg_match('~\A[\s,]*(?:(?:matrix|translate|scale|rotate|skewX|skewY)\s*\([\d\s.,eE+\-]*\)[\s,]*)*\z~', $value) === 1,
            in_array($name, self::KEYWORDS, true) => preg_match('~\A[A-Za-z\-]+\z~', $value) === 1,
            // no dashes: a very short one cuts a small file into millions of strokes
            in_array($name, ['clip-path', 'stroke-dasharray'], true) => $value === 'none',
            in_array($name, self::NAMES, true), preg_match('~\Adata-[a-z0-9_\-]+\z~', $name) === 1 => stripos($value, 'url(') === false,
            default => false,
        };
    }

    /**
     * The size the picture is drawn at: its own width and height in pixels, else its view box.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function sizeOf(Element $root): ?array
    {
        $box = null;
        if ($root->hasAttribute('viewBox')) {
            $separator = '(?:\s+(?:,\s*)?|,\s*)';
            if (preg_match('~\A\s*('.self::NUMBER.')'.$separator.'('.self::NUMBER.')'.$separator.'('.self::NUMBER.')'.$separator.'('.self::NUMBER.')\s*\z~', (string) $root->getAttribute('viewBox'), $m) !== 1) {
                return null;
            }
            $box = [(float) $m[3], (float) $m[4]];
            if (abs((float) $m[1]) > self::MAX_NUMBER || abs((float) $m[2]) > self::MAX_NUMBER || ! self::usable($box[0]) || ! self::usable($box[1])) {
                return null;
            }
        }

        $sides = [];
        foreach (['width', 'height'] as $name) {
            if (! $root->hasAttribute($name)) {
                continue;
            }
            if (preg_match('~\A\s*('.self::NUMBER.')(px|pt|pc|mm|cm|in|em|ex|rem|%)?\s*\z~', (string) $root->getAttribute($name), $m) !== 1 || ! self::usable((float) $m[1])) {
                return null;
            }
            if (in_array($m[2] ?? '', ['', 'px'], true)) {
                $sides[] = (float) $m[1];
            }
        }
        $drawn = count($sides) === 2 ? $sides : $box;

        return $drawn === null ? null : [self::side($drawn[0]), self::side($drawn[1])];
    }

    private static function usable(float $number): bool
    {
        return $number > 0 && $number <= self::MAX_NUMBER;
    }

    private static function side(float $number): int
    {
        return max(1, min(self::MAX_SIDE, (int) round($number)));
    }
}
