<?php

namespace App\Modules\Shared\Support;

use HTMLPurifier;
use HTMLPurifier_AttrDef_Enum;
use HTMLPurifier_AttrDef_Integer;
use HTMLPurifier_AttrTransform_ImgRequired;
use HTMLPurifier_Config;
use HTMLPurifier_ElementDef;
use HTMLPurifier_HTMLDefinition;

/**
 * Server-side allowlist sanitizer for admin rich text (Shared: catalog and CMS bodies — the
 * admin-rich-editor island is one shared module). Runs ON WRITE so the DB only ever stores clean
 * HTML and the storefront can render the field raw (its CSP is the second net). Four profiles:
 * `basic` for short teaser fields, `full` for product bodies (headings, sub/sup for technical
 * units, blockquote, tables, LIBRARY images by URL with the image sheet's caption, size, alignment
 * and link, youtube/vimeo embeds via SafeIframe, plus a
 * small inline-style allowlist — HTMLPurifier filters style at the CSS-property level, which is
 * why it was chosen over symfony/html-sanitizer), and `cms` for page/post bodies: `full` with
 * images that name a library picture by id instead of an address (figure/figcaption +
 * `img[data-media-id|data-size|data-align|alt]`, never a `src`) — the address is built by the
 * server when the page is drawn; `simple` holds a text block that is no document. Registered as a singleton; it holds no request/tenant state, so
 * reuse across Octane workers is safe and skips rebuilding the purifier per save.
 */
final class RichTextSanitizer
{
    /** How wide a picture in a CMS body is drawn, as a share of the text column (the editor's choices). */
    public const array IMAGE_SIZES = ['full', 'lg', 'md', 'sm'];

    /** Where a picture narrower than the column sits. */
    public const array IMAGE_ALIGNS = ['left', 'center', 'right'];

    /** The video players a frame may load (RichHtml holds stored frames to the same rule). */
    public const string SAFE_IFRAME = '%^(?:https?:)?//(?:www\.youtube(?:-nocookie)?\.com/embed/|player\.vimeo\.com/video/)%';

    private const string SIMPLE_ALLOWED = 'p,br,strong,em,u,a[href],ul,ol,li,blockquote,h3,h4';

    private const string BASIC_ALLOWED = 'p,br,strong,em,b,i,u,ul,ol,li,a[href]';

    private const string TEXT_ALLOWED = 'p[style],br,hr,strong,em,b,i,u,s,sub,sup,ul,ol,li[style],a[href],'
        .'h2[style],h3[style],h4[style],h5[style],blockquote[style],table[style],thead,tbody,tr,td[style|colspan|rowspan],th[style|colspan|rowspan|scope],span[style],'
        .'div[class],iframe[src|width|height|allowfullscreen|allow|loading]';

    /**
     * A product body also keeps the picture the writing frame's image sheet sets (board 06 «Thuộc tính
     * ảnh»): its address, a caption (figure/figcaption), a link (a[href], held to URI.AllowedSchemes)
     * and the same enumerated size and alignment as a CMS picture — attributes checked against their
     * lists on the img alone, never a class, so nothing else can carry them.
     */
    private const string FULL_ALLOWED = self::TEXT_ALLOWED.',figure,figcaption,img[src|alt|width|height|data-size|data-align]';

    /** The CMS allow-list, `tag[attr|attr]` comma-separated (RichHtml reads it to recognise clean output). */
    public const string CMS_ALLOWED = self::TEXT_ALLOWED.',figure,figcaption,img[data-media-id|data-size|data-align|alt]';

    /**
     * The inline-style properties every profile keeps, comma-separated (RichHtml reads it to
     * recognise clean output). Layout props are what the editor's own tools write: indent →
     * margin-left (padding-left inside table cells), column/table drag-resize → width/height.
     * All inert — no script vector.
     */
    public const string ALLOWED_CSS = 'color,background-color,font-size,text-align,'
        .'margin-left,padding-left,width,height';

    /** @var array<string, HTMLPurifier> */
    private array $purifiers = [];

    public function basic(string $html): string
    {
        return $this->purifier('basic', self::BASIC_ALLOWED)->purify($html);
    }

    public function full(string $html): string
    {
        return $this->purifier('full', self::FULL_ALLOWED, sheetImages: true)->purify($html);
    }

    /** A page or post body's formatted text (the `html` prop of a page-builder block). */
    public function cms(string $html): string
    {
        return $this->purifier('cms', self::CMS_ALLOWED, libraryImages: true)->purify($html);
    }

    /**
     * Simple text (a text block that is no document): paragraphs, line breaks, bold, italic, underline,
     * links, lists, quotes and small headings, with no style. Whatever else it holds is reduced to its
     * words: a large heading and each row of a table become a paragraph, a picture or a video is left
     * out, words outside any element get a paragraph. Cleaning a cleaned text changes nothing.
     */
    public function simple(string $html): string
    {
        $html = $this->cms((string) preg_replace('~<(/?)h[16]\b~i', '<$1h2', $html));
        $html = (string) preg_replace(
            ['~<(/?)(?:h2|h5|tr|figure|figcaption|div)\b[^>]*>~', '~<(?:/?t[dh])\b[^>]*>~', '~<(/?)b>~', '~<(/?)i>~', '~<hr />~', '~\n\s*\n~'],
            ['<$1p>', ' ', '<$1strong>', '<$1em>', '', "\n"],
            $html,
        );

        // space between two blocks says nothing; the purifier writes some of its own there
        return trim((string) preg_replace(
            '~(</(?:p|ul|ol|li|blockquote|h3|h4)>)\s+(?=<)~',
            '$1',
            $this->purifier('simple', self::SIMPLE_ALLOWED, simple: true)->purify($html),
        ));
    }

    /** Whether a text the CMS profile printed holds nothing the simple kind may not. */
    public static function looksSimple(string $html): bool
    {
        return preg_match('~<(?!/?(?:p|br|strong|em|u|a|ul|ol|li|blockquote|h3|h4)[ />])|<[^>]* (?:style|class)="~', $html) === 0;
    }

    private function purifier(string $profile, string $allowed, bool $libraryImages = false, bool $sheetImages = false, bool $simple = false): HTMLPurifier
    {
        return $this->purifiers[$profile] ??= new HTMLPurifier($this->config($allowed, $libraryImages, $sheetImages, $simple));
    }

    private function config(string $allowed, bool $libraryImages, bool $sheetImages, bool $simple): HTMLPurifier_Config
    {
        $config = HTMLPurifier_Config::createDefault();
        if ($simple) {
            $config->set('AutoFormat.AutoParagraph', true);
            $config->set('AutoFormat.RemoveEmpty', true);
        }
        $config->set('HTML.Allowed', $allowed);
        $config->set('CSS.AllowedProperties', self::ALLOWED_CSS);
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
        // Embeds: ONLY youtube (incl. nocookie) and vimeo players survive; every other iframe
        // src is stripped. Images come from the library picker, so src stays plain http(s).
        $config->set('HTML.SafeIframe', true);
        $config->set('URI.SafeIframeRegexp', self::SAFE_IFRAME);
        // No filesystem definition cache: saves are low-frequency and this keeps workers free
        // of writable-path coupling under Octane. MUST precede maybeGetRawHTMLDefinition() —
        // that call finalizes the config and any set() after it throws.
        $config->set('Cache.DefinitionImpl', null);
        // The ONLY classes that survive are the video-embed wrapper's and its frame-shape modifiers
        // (VideoEmbed::html) — every other class is stripped, so styles can't be smuggled via class names.
        $config->set('Attr.AllowedClasses', VideoEmbed::CLASSES);
        // HTML5 attributes missing from purifier's stock schema — declared so the youtube
        // player's fullscreen/lazy/permission hints survive sanitizing. Bump the revision when a
        // custom definition below changes.
        $config->set('HTML.DefinitionID', 'bsweb-richtext-'.md5($allowed));
        $config->set('HTML.DefinitionRev', 3);
        $definition = $config->maybeGetRawHTMLDefinition();
        if ($definition !== null) {
            $definition->addAttribute('iframe', 'allowfullscreen', 'Bool');
            $definition->addAttribute('iframe', 'allow', 'Text');
            $definition->addAttribute('iframe', 'loading', 'Enum#lazy,eager');
            if ($libraryImages) {
                self::libraryImages($definition);
            }
            if ($sheetImages) {
                self::sheetImages($definition);
            }
        }
        if ($libraryImages) {
            self::noInventedAlt($config);
        }

        return $config;
    }

    /**
     * The CMS picture: a figure (with an optional caption first or last) around an img that names a
     * library picture by a positive whole-number id, with an enumerated size and alignment. The
     * stock img requires `src` and `alt`; here `src` is removed outright (so no address, of any
     * scheme, can be stored), `data-media-id` is required (an img without a valid id is dropped)
     * and `alt` is optional (the library's alt text fills in at print).
     * Core.RemoveInvalidImg (on by default) keeps purifier from inventing a src; noInventedAlt()
     * keeps it from inventing an alt.
     */
    private static function libraryImages(HTMLPurifier_HTMLDefinition $definition): void
    {
        // A caption lives only inside a figure: it joins no content set, so anywhere else it is unwrapped.
        self::figure($definition);
        $definition->addElement('img', 'Inline', 'Empty', 'Common', [
            // Purifier expands each module's attributes before merging the next, so the stock
            // img's `src*`/`alt*` are already plain `src`/`alt` here: false removes, a type replaces.
            'src' => false,
            'alt' => 'Text',
            // required: an img that names no library picture (or a malformed id) is dropped whole
            'data-media-id*' => new HTMLPurifier_AttrDef_Integer(false, false, true),
            'data-size' => new HTMLPurifier_AttrDef_Enum(self::IMAGE_SIZES),
            'data-align' => new HTMLPurifier_AttrDef_Enum(self::IMAGE_ALIGNS),
        ]);
    }

    /**
     * The product picture as the image sheet leaves it: the stock img (its address required, held to
     * http/https like every link) with the CMS picture's size and alignment lists, inside an optional
     * figure whose caption, as in the CMS profile, lives only there.
     */
    private static function sheetImages(HTMLPurifier_HTMLDefinition $definition): void
    {
        self::figure($definition);
        $definition->addAttribute('img', 'data-size', new HTMLPurifier_AttrDef_Enum(self::IMAGE_SIZES));
        $definition->addAttribute('img', 'data-align', new HTMLPurifier_AttrDef_Enum(self::IMAGE_ALIGNS));
    }

    /** A figure (a caption first or last, any flow content) and its caption, which joins no content set. */
    private static function figure(HTMLPurifier_HTMLDefinition $definition): void
    {
        $definition->addElement('figure', 'Block', 'Optional: figcaption | Flow', 'Common');
        $definition->addElement('figcaption', false, 'Flow', 'Common');
    }

    /**
     * The stock img carries a transform that, before the attributes are checked, fills a missing
     * alt from the file name of the src — so `<img data-media-id="5" src="https://evil/x.png">`
     * would be stored with `alt="x.png"` (the src itself then dropped), and that alt would beat the
     * library's at print. A library picture has no src to name, so the CMS img goes without it: a
     * missing alt stays missing. Transforms merge by appending, so they are filtered out of the
     * finished definition (this config's own; the other profiles keep the stock img).
     */
    private static function noInventedAlt(HTMLPurifier_Config $config): void
    {
        $definition = $config->getHTMLDefinition();
        $elements = $definition instanceof HTMLPurifier_HTMLDefinition && is_array($definition->info) ? $definition->info : [];
        $img = $elements['img'] ?? null;
        if (! $img instanceof HTMLPurifier_ElementDef || ! is_array($img->attr_transform_pre) || ! is_array($img->attr_transform_post)) {
            return;
        }
        $keep = static fn (mixed $transform): bool => ! $transform instanceof HTMLPurifier_AttrTransform_ImgRequired;
        $img->attr_transform_pre = array_values(array_filter($img->attr_transform_pre, $keep));
        $img->attr_transform_post = array_values(array_filter($img->attr_transform_post, $keep));
    }
}
