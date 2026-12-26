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
 * and the keywords stay: plain exports carry them, and without a style sheet or a script they load and run
 * nothing.
 *
 * The icon is drawn on every page of a website, so a small file must not cost a browser seconds: no dashes,
 * no curve or line width far larger than the picture (REACH), little drawing inside clip paths. That is
 * measured on what a browser reads, so a number, unit or transform it would drop or read in its own way
 * refuses the file instead of being counted.
 */
final class SvgIconCheck
{
    public const string MIME = 'image/svg+xml';

    /** 50 KB: a logo drawn at the size of a button; larger ones are not icons. */
    public const int MAX_BYTES = 51200;

    private const int MAX_ELEMENTS = 2_000;

    /** Levels, the root being the first. */
    private const int MAX_DEPTH = 32;

    /**
     * How far a shape may reach, in smaller sides of the picture; real exports stay within a few dozen. A view
     * box shaped unlike the size it is drawn at may be enlarged by the difference, which takes its part of this.
     */
    private const float REACH = 1_000.0;

    /** What the clip paths of a file may hold together, each at most one shape: a browser joins two with great effort. */
    private const int CLIP_SHAPES = 50;

    private const int CLIP_CHARACTERS = 4_000;

    /** How much cutting a file may ask for: its clip paths' characters (and CLIP_SHAPE for each shape), times the shapes cut. */
    private const int CLIP_WORK = 20_000;

    /** What a shape of a clip path counts for beside its characters. */
    private const int CLIP_SHAPE = 40;

    /** The steepest skew, in degrees: nearer to 90 the last digits decide how far it reaches. */
    private const float MAX_SKEW = 80.0;

    /** A scale counts for no less than this, so a tiny one never hides what stands inside it. */
    private const float MIN_SCALE = 1e-6;

    /** The largest number a size or a view box may hold, either sign. */
    private const float MAX_NUMBER = 1_000_000.0;

    /** How many times longer one side of the picture may be than the other: a page that sets one side draws the other by it. */
    private const float MAX_RATIO = 100.0;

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
        'viewBox', 'preserveAspectRatio', 'gradientUnits', 'offset', 'version', 'enable-background',
        'fill-rule', 'fill-opacity', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit',
        'stroke-dashoffset', 'stroke-opacity', 'stop-opacity', 'opacity', 'clip-rule',
    ];

    /** Attributes holding one plain word. */
    private const array KEYWORDS = [
        'zoomAndPan', 'baseProfile', 'spreadMethod', 'display', 'visibility', 'overflow', 'focusable', 'aria-hidden',
        'shape-rendering', 'color-rendering', 'image-rendering', 'text-rendering', 'color-interpolation',
    ];

    /** Attributes that place a shape other than a path. */
    private const array PLACES = ['cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'width', 'height', 'points'];

    private const array SHAPES = ['path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon'];

    private const array TRANSFORMS = ['transform', 'gradientTransform'];

    private const array COLORS = ['fill', 'stroke', 'stop-color', 'color'];

    /** Attributes that may name a gradient or a clip path of the same file. */
    private const array REFERENCES = ['fill', 'stroke', 'clip-path'];

    /** Attributes that only name things. */
    private const array NAMES = ['id', 'class', 'role', 'aria-label', 'aria-labelledby', 'aria-describedby'];

    /** A number as browsers read it: a dot has a digit behind it. No part is ever given back, so no text is slow to match. */
    private const string NUMBER = '[+\-]?(?:\d++(?:\.\d++)?+|\.\d++)(?:[eE][+\-]?\d++)?+';

    /** What may stand between two numbers, or two transforms. */
    private const string BETWEEN = '\s*+,?\s*+';

    /** One transform with as many numbers as it takes: a browser drops the whole list for any other count. */
    private const string TRANSFORM = '(?:matrix\s*+\(\s*+'.self::NUMBER.'(?:'.self::BETWEEN.self::NUMBER.'){5}'
        .'|(?:translate|scale)\s*+\(\s*+'.self::NUMBER.'(?:'.self::BETWEEN.self::NUMBER.')?'
        .'|rotate\s*+\(\s*+'.self::NUMBER.'(?:(?:'.self::BETWEEN.self::NUMBER.'){2})?'
        .'|skew[XY]\s*+\(\s*+'.self::NUMBER.')\s*+\)';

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
        if (! $clean || $root === null || $root->localName !== 'svg') {
            return null;
        }
        $view = self::view($root);

        return $view === null || ! self::accepted($document, $root, $view[2] * self::REACH) ? null : [$view[0], $view[1]];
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
    private static function accepted(XMLDocument $document, Element $root, float $reach): bool
    {
        foreach ($document->childNodes as $node) {
            if ($node !== $root && ! self::quietComment($node)) {
                return false;
            }
        }

        $elements = $clipShapes = $clipCharacters = $clipUses = 0;
        // how far the shapes of a clip path reach, and the largest scale and shift of an element that uses one
        $clipReach = $useScale = $useShift = 0.0;
        // the widest line named anywhere, and the largest scale a shape is drawn at
        $line = 1.0;   // also where none is named
        $shapeScale = 0.0;
        /** @var list<array{0: Element, 1: int, 2: bool, 3: float, 4: float, 5: int}> $left each with its level, whether a clip path holds it, the scale and shift above it, and how many clip paths cut it */
        $left = [[$root, 1, false, 1.0, 0.0, 0]];
        while (($next = array_pop($left)) !== null) {
            [$element, $depth, $clipping, $scale, $shift, $cuts] = $next;
            $name = $element->localName;
            if (++$elements > self::MAX_ELEMENTS || $depth > self::MAX_DEPTH || $element->namespaceURI !== self::SVG_NS
                || ($element->prefix ?? '') !== '' || ! in_array($name, self::ELEMENTS, true) || ($name === 'svg' && $element !== $root)) {
                return false;
            }
            $clipping = $clipping || $name === 'clipPath';
            if ($clipping && $element->childElementCount > 1) {
                return false;
            }
            // a clip path that names another one would let a short file multiply its own drawing
            $clipped = $element->hasAttribute('clip-path');
            if ($clipped && $clipping) {
                return false;
            }
            $shape = in_array($name, self::SHAPES, true);
            foreach ($element->attributes as $attribute) {
                if (! self::attribute($attribute) || (($attribute->localName === 'stroke-width' || ($shape && in_array($attribute->localName, self::PLACES, true))) && ! self::pixels($attribute->value))) {
                    return false;
                }
            }
            if ($element === $root && $element->hasAttribute('transform')) {
                return false;   // old browsers leave it out, so what it shrinks would be drawn full size there
            }
            if ($name === 'clipPath') {
                [$scale, $shift] = [1.0, 0.0];   // measured where it is used, not where it stands
            }
            [$scale, $shift] = self::moved((string) $element->getAttribute('transform'), $scale, $shift);
            $line = max([$line, ...self::numbers((string) $element->getAttribute('stroke-width'))]);
            if ($clipped) {
                $cuts++;
                $clipUses += $shape ? 0 : 1;   // a shape counts below, once for each cut
                $useScale = max($useScale, $scale);
                $useShift = max($useShift, $shift);
            }
            if ($shape) {
                $shapeScale = max($shapeScale, $scale);
                $far = $shift + $scale * self::extent($element);
                $clipUses += $cuts;
                if ($clipping) {
                    $clipReach = max($clipReach, $far);
                    $clipShapes++;
                    $clipCharacters += strlen($element->getAttribute('d').$element->getAttribute('points'));
                }
                if (! ($far <= $reach) || $clipShapes > self::CLIP_SHAPES || $clipCharacters > self::CLIP_CHARACTERS) {
                    return false;
                }
            }
            foreach ($element->childNodes as $child) {
                if ($child instanceof Element) {
                    $left[] = [$child, $depth + 1, $clipping, $scale, $shift, $cuts];
                } elseif (self::quietComment($child)) {
                    continue;
                } elseif (! $child instanceof Text || (! in_array($name, ['title', 'desc'], true) && trim($child->data) !== '')) {
                    return false;
                }
            }
        }

        // a clip path is drawn where it is used, at the scale found there
        return $useShift + $useScale * $clipReach <= $reach && $line * $shapeScale <= $reach
            && $clipUses * ($clipCharacters + $clipShapes * self::CLIP_SHAPE) <= self::CLIP_WORK;
    }

    /**
     * The scale and shift inside an element, at least what its transform makes of them along one axis. A
     * turn changes no length, and a matrix stretches none more than the root of its squares.
     *
     * @return array{0: float, 1: float}
     */
    private static function moved(string $transform, float $scale, float $shift): array
    {
        preg_match_all('~([a-zA-Z]+)\s*\(([^)]*)\)~', $transform, $steps, PREG_SET_ORDER);
        foreach ($steps as [, $what, $inside]) {
            $n = [...self::numbers($inside), 0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
            if (str_starts_with($what, 'skew') && $n[0] > self::MAX_SKEW) {
                return [INF, INF];
            }
            [$grows, $moves] = match ($what) {
                'matrix' => [hypot(hypot($n[0], $n[1]), hypot($n[2], $n[3])), max($n[4], $n[5])],
                'scale' => [max($n[0], $n[1]), 0.0],
                'translate' => [1.0, max($n[0], $n[1])],
                'rotate' => [1.0, 2 * max($n[1], $n[2])],
                default => [1.0 + abs(tan(deg2rad($n[0]))), 0.0],
            };
            $shift += $scale * $moves;
            $scale = max($scale * $grows, self::MIN_SCALE);
        }

        return [$scale, $shift];
    }

    /**
     * How far from the origin the numbers of a shape can take it, before any transform. Two curves go
     * further than their numbers say: a chain of `T`, and an arc whose radii are too small and so are
     * enlarged. Neither is slow to draw, as the places they join are counted.
     */
    private static function extent(Element $shape): float
    {
        $far = 0.0;
        foreach (self::PLACES as $name) {
            $numbers = self::numbers((string) $shape->getAttribute($name));
            $far += $numbers === [] ? 0.0 : max($numbers);
        }

        // a capital command names places, a small one steps from the last place; a capital M starts afresh
        $place = $steps = $most = 0.0;
        preg_match_all('~([a-df-zA-DF-Z])([^a-df-zA-DF-Z]*)~', (string) $shape->getAttribute('d'), $commands, PREG_SET_ORDER);
        foreach ($commands as [, $command, $inside]) {
            if ($command === 'a' || $command === 'A') {
                // the two flags of an arc may be written against the number behind them: «0 012-2»
                $n = '('.self::NUMBER.')[\s,]*+';
                $inside = preg_replace("~{$n}{$n}{$n}[01][\s,]*+[01][\s,]*+{$n}{$n}~", '$1 $2 $4 $5 ', $inside);
                if ($inside === null) {
                    return INF;
                }
            }
            $steps = $command === 'M' ? 0.0 : $steps;
            $numbers = self::numbers($inside);
            if ($numbers !== [] && ctype_lower($command)) {
                $steps += array_sum($numbers);
                $most = max($most, $steps);
            } elseif ($numbers !== []) {
                $place = max($place, ...$numbers);
            }
        }

        return $far + $place + $most;
    }

    /** Lengths in the picture's own measure, or in points, a third more: an inch or an `em` is many times the number before it. */
    private static function pixels(string $value): bool
    {
        return preg_match('~\A[\d\s.,eE+\-]*+(?:p[xt]\s*+)?\z~', $value) === 1;
    }

    /**
     * A number over MAX_NUMBER, with a power of ten of three digits or with 30 digits in a row: near or past
     * what browsers keep, where some drop it and others do not.
     */
    private static function extreme(string $value): bool
    {
        return preg_match('~[eE][+\-]?0*+[1-9]\d{2}|\d{30}~', $value) !== 0 || max([0.0, ...self::numbers($value)]) > self::MAX_NUMBER;
    }

    /** @return list<float> every number in the text, without its sign */
    private static function numbers(string $text): array
    {
        preg_match_all('~'.self::NUMBER.'~', $text, $found);

        return array_map(static fn (string $number): float => abs((float) $number), $found[0]);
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
            // «objectBoundingBox» would scale a clip path by the shape that uses it
            $name === 'clipPathUnits' => $value === 'userSpaceOnUse',
            in_array($name, self::PLAIN, true) => ! self::extreme($value) && preg_match('~\A[\w\s.,%#+\-]*\z~', $value) === 1,
            in_array($name, self::COLORS, true) => preg_match('~\A\s*+(?:|#?[A-Za-z0-9\-]+|(?:rgb|hsl)a?\([\d\s.,%/+\-a-z]*\))\s*+\z~', $value) === 1,
            in_array($name, self::TRANSFORMS, true) => ! self::extreme($value) && preg_match('~\A\s*+(?:'.self::TRANSFORM.'(?:'.self::BETWEEN.self::TRANSFORM.')*+\s*+)?\z~', $value) === 1,
            in_array($name, self::KEYWORDS, true) => preg_match('~\A[A-Za-z\-]+\z~', $value) === 1,
            // no dashes: a very short one cuts a small file into millions of strokes
            in_array($name, ['clip-path', 'stroke-dasharray'], true) => $value === 'none',
            // a line that ignores its element's scale would be drawn far wider than it is counted
            $name === 'vector-effect' => $value === 'none',
            in_array($name, self::NAMES, true), preg_match('~\Adata-[a-z0-9_\-]+\z~', $name) === 1 => stripos($value, 'url(') === false,
            default => false,
        };
    }

    /**
     * The size the picture is drawn at (its own width and height in pixels, else its view box), and the
     * smaller side of what its drawing is measured in, less where the size and the view box differ in shape (see REACH).
     *
     * @return array{0: int, 1: int, 2: float}|null
     */
    private static function view(Element $root): ?array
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

        $sides = $said = $units = [];
        foreach (['width', 'height'] as $name) {
            if (! $root->hasAttribute($name)) {
                continue;
            }
            if (preg_match('~\A\s*('.self::NUMBER.')(px|pt|pc|mm|cm|in|em|ex|rem|%)?\s*\z~', (string) $root->getAttribute($name), $m) !== 1 || ! self::usable((float) $m[1])) {
                return null;
            }
            $said[] = (float) $m[1];
            $units[] = $unit = ($m[2] ?? '') === '' ? 'px' : $m[2];
            if ($unit === 'px') {
                $sides[] = (float) $m[1];
            }
        }
        if (count(array_unique($units)) > 1) {
            return null;   // the longer side cannot be told
        }
        $drawn = count($sides) === 2 ? $sides : $box;
        foreach ([$said, $box ?? []] as $pair) {
            if (count($pair) === 2 && max($pair) > min($pair) * self::MAX_RATIO) {
                return null;
            }
        }
        $unlike = count($said) === 2 && $box !== null ? ($said[0] / $said[1]) / ($box[0] / $box[1]) : 1.0;

        return $drawn === null ? null : [self::side($drawn[0]), self::side($drawn[1]), min($box ?? $drawn) / max($unlike, 1 / $unlike)];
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
