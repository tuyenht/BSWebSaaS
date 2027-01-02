<?php

namespace App\Modules\Theme\Rendering;

use App\Modules\Media\Services\MediaLibraryUrls;
use App\Modules\Shared\Contracts\PageLinks;
use App\Modules\Shared\Support\BuilderPreview;
use App\Modules\Theme\Components\ButtonLink;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\SchemaHtml;
use App\Modules\Theme\Components\SchemaImages;
use App\Modules\Theme\Components\SectionProps;
use App\Modules\Theme\Components\StyleProps;
use App\Modules\Theme\Theming\ThemeResolver;
use Illuminate\Contracts\View\Factory as ViewFactory;

/**
 * Renders a Page-JSON body ({"blocks":[{type, props}, …]}) to SSR HTML. Each block
 * is dispatched to its registered Component (static or data-bound); the component
 * resolves its view data, then the theme section partial renders it. Theme runs NO
 * customer code (ADR-04): only registered (allow-listed) types render; props are
 * Blade-escaped; unknown/malformed blocks are skipped (fail-safe).
 *
 * Image props hold a media_id (ADR-17: content never stores a URL). They are resolved to public
 * URLs in TWO passes — collect every id across the page, then one batched lookup — so a page with
 * N images costs one media query, not N (the anti-N+1 contract at tenant scale). The library
 * pictures inside formatted text (`html` props, `img[data-media-id]`) join the same lookup, and
 * each html prop is then prepared for printing by RichHtml (pictures, video façades). Video props
 * (the hero's background video) are media ids too and join the same lookup; each resolves to its
 * file's source, or to nothing when it is not a video of this site. Button links (ButtonLink) that
 * open a page or a library file are resolved the same way: every page ulid and file key on the page,
 * then one lookup each (none when the page has no such button), and each button gets its current
 * address or none.
 *
 * In the page builder's preview frame (BuilderPreview) the first element of each block of the page's
 * own body carries `data-pb-i`, the block's place in the editor's list (ReusableBlockExpander sets it;
 * the blocks a shared block brings carry the reference's place), and the empty mark of a shared block
 * that shows nothing is drawn as a zero-height `<div data-pb-i data-pb-empty>`. Nothing else changes:
 * no wrapper, no extra element in the page's flow. A visitor's page never carries either.
 *
 * A block hidden from visitors (HiddenBlocks) is never drawn, except in that frame, where a hidden block
 * of the page's own body is drawn in its place with `data-pb-hidden` too. It leads nothing there: the
 * page's first block and its high-priority image are chosen among the blocks visitors get.
 */
final readonly class BlockRenderer
{
    /**
     * Content images render at one whitelisted width — sized, not the raw master, so the storefront
     * stays within its LCP/CWV budget. A single width is a compromise across hero/about/logo; proper
     * per-context srcset is the follow-up. 1280 balances mobile DPR with desktop crispness (and caps,
     * never upscaling, a smaller master).
     */
    private const int CONTENT_IMAGE_WIDTH = 1280;

    /**
     * The widths a full-width block image (a slide) offers the browser through `srcset`; views that
     * print one read it from `$srcsets` by the image's URL. Older views ignore it.
     */
    public const array SRCSET_WIDTHS = [640, 768, 960, 1280, 1600, 2048];

    /** The widths a small picture (a partner logo, drawn at most about 210 px wide) offers through `$thumbs`. */
    public const array THUMB_WIDTHS = [320, 640];

    public function __construct(
        private ViewFactory $views,
        private ComponentRegistry $registry,
        private MediaLibraryUrls $mediaUrls,
        private RichHtml $richHtml,
        private ThemeResolver $theme,
        private PageLinks $pageLinks,
    ) {}

    public function allows(string $type): bool
    {
        return $this->registry->has($type);
    }

    /**
     * The type of the first block that will actually render (registered, well formed), or null —
     * the layout asks this to know whether a title band leads the page and carries its h1. Pure:
     * no query.
     *
     * @param  array<string, mixed>  $body
     */
    public function leadType(array $body): ?string
    {
        foreach (is_array($body['blocks'] ?? null) ? $body['blocks'] : [] as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if (is_string($type) && $this->registry->has($type)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The distinct types of the blocks that will render, in page order. Pure: no query. The layout
     * uses it to load a block's script only on the pages that have that block.
     *
     * @param  array<string, mixed>  $body
     * @return list<string>
     */
    public function types(array $body): array
    {
        $types = [];
        foreach (is_array($body['blocks'] ?? null) ? $body['blocks'] : [] as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if (is_string($type) && $this->registry->has($type) && ! in_array($type, $types, true)) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * Whether a block after the first asks for the scroll-in motion — the layout loads the small
     * sections script only then. $slots: the blocks of the slots around a page (none of them is first).
     * Pure: no query.
     *
     * @param  array<string, mixed>  $body
     */
    public function moves(array $body, bool $slots = false): bool
    {
        $first = ! $slots;
        foreach (is_array($body['blocks'] ?? null) ? $body['blocks'] : [] as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if (! is_string($type) || ! $this->registry->has($type)) {
                continue;
            }
            if (StyleProps::moves(is_array($block['props'] ?? null) ? $block['props'] : [], $type, $first, $slots)) {
                return true;
            }
            $first = false;
        }

        return false;
    }

    /**
     * Whether a formatted-text prop on the page holds a video the façade can play — the layout loads
     * the video script only then. Pure: no query.
     *
     * @param  array<string, mixed>  $body
     */
    public function playsRichVideo(array $body): bool
    {
        foreach (is_array($body['blocks'] ?? null) ? $body['blocks'] : [] as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if (! is_string($type) || ! $this->registry->has($type) || ! is_array($block['props'] ?? null)) {
                continue;
            }
            foreach (SchemaHtml::values($block['props'], $this->registry->schemaFor($type)) as $html) {
                if (VideoFacades::plays($html)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function render(array $body): string
    {
        return $this->renderSections($body)['html'];
    }

    /**
     * The page's sections, and whether one of them plays a background video — a hero whose video
     * resolved to a video file of this site (a missing, deleted or foreign id renders the plain hero
     * and does not count). The layout loads the background-video script only then.
     *
     * @param  array<string, mixed>  $body
     * @return array{html: string, bgVideo: bool}
     */
    public function renderSections(array $body): array
    {
        return $this->renderBodies([$body])[0];
    }

    /**
     * Several block lists drawn in ONE pass: the media ids, page links and library files of all of
     * them are collected first and looked up once per kind, so the blocks of a post's body and of
     * the slots around it cost no more lookups than the body alone. With $ownBody the first list is
     * the page's own body: its first block may lead the page and its blocks get no slot data
     * ($ownBody false: every list is a slot's, for a page that has no body of its own). $context is
     * the page's data a slot block draws (SlotContext), handed to the views of the slots' blocks as
     * `$sfSlot`; the result lists one `{html, bgVideo, lead}` per body (`lead`: where the first block ends), in order. With $leadAnyBlock (a page
     * whose layout draws no photo of its own above the body), blocks that draw no image at all (text,
     * numbers, a call to action, an empty list) leave the page's one high-priority image to the next
     * block; otherwise only the first block may take it.
     *
     * @param  list<array<string, mixed>>  $bodies
     * @param  array<array-key, mixed>  $context
     * @return list<array{html: string, bgVideo: bool, lead: int}>
     */
    public function renderBodies(array $bodies, array $context = [], bool $ownBody = true, bool $leadAnyBlock = false): array
    {
        foreach ($bodies as $position => $body) {
            $bodies[$position] = $ownBody && $position === 0 ? HiddenBlocks::drawn($body) : HiddenBlocks::body($body);
        }

        // Pass 1 — collect every media_id an image prop references across the whole page.
        $ids = [];
        $anchors = [];
        $pageRefs = [];
        $mediaRefs = [];
        foreach ($bodies as $body) {
            foreach (is_array($body['blocks'] ?? null) ? $body['blocks'] : [] as $block) {
                if (! is_array($block)) {
                    continue;
                }

                $type = $block['type'] ?? null;
                if (! is_string($type) || ! $this->registry->has($type)) {
                    continue;
                }

                /** @var array<string, mixed> $props */
                $props = is_array($block['props'] ?? null) ? $block['props'] : [];
                $schema = $this->registry->schemaFor($type);
                $ids = array_merge($ids, SchemaImages::ids($props, $schema));
                foreach (SchemaHtml::values($props, $schema) as $html) {
                    $ids = array_merge($ids, RichHtml::imageIds($html));
                }
                $anchor = $props['anchor_id'] ?? null;
                if (is_string($anchor) && preg_match(StyleProps::ANCHOR_PATTERN, $anchor) === 1) {
                    $anchors[$anchor] = true;
                }
                $refs = ButtonLink::refs($props, $schema);
                $pageRefs = array_merge($pageRefs, $refs['pages']);
                $mediaRefs = array_merge($mediaRefs, $refs['media']);
            }
        }
        // The anchors of this page's sections are taken ids: a row of a list block must not repeat one.
        request()->attributes->set('sf_zigzag_ids', $anchors + (array) request()->attributes->get('sf_zigzag_ids', []));
        $pages = $this->pageLinks->paths(array_values(array_unique($pageRefs)), app()->getLocale());
        $files = $this->mediaUrls->fileRefUrls(array_values(array_unique($mediaRefs)), ButtonLink::DOCUMENT_MIMES);

        // One batched lookup for the whole page (site-scoped; unknown ids simply resolve to nothing).
        // The same rows give each URL its srcset (server-built from storage keys, never from props) and
        // its alt text from the library.
        ['urls' => $urls, 'srcsets' => $srcsets, 'alts' => $alts, 'dims' => $dims, 'thumbs' => $thumbs, 'videos' => $videos] = $this->mediaUrls->resolve($ids, self::CONTENT_IMAGE_WIDTH, self::SRCSET_WIDTHS, self::THUMB_WIDTHS);

        // Pass 2 — render each block, swapping each image prop's media_id for its resolved URL, inside
        // the look wrapper when the block sets one (StyleProps).
        $out = [];
        $marks = BuilderPreview::on();
        foreach ($bodies as $position => $body) {
            $html = '';
            $isOwn = $ownBody && $position === 0;
            $first = $isOwn;
            // The page's one high-priority image is still unclaimed (only the page's own body may hold it).
            $high = $isOwn;
            $bgVideo = false;
            $lead = null;
            foreach (is_array($body['blocks'] ?? null) ? $body['blocks'] : [] as $block) {
                if (! is_array($block)) {
                    continue;
                }

                $place = $marks && $isOwn && is_int($block[BuilderPreview::INDEX] ?? null) ? $block[BuilderPreview::INDEX] : null;
                $hidden = HiddenBlocks::is($block);
                $type = $block['type'] ?? null;
                if ($place !== null && $type === BuilderPreview::EMPTY_TYPE) {
                    $state = match ($block['state'] ?? null) {
                        'draft' => 'draft',
                        'hidden' => 'hidden',
                        default => 'gone',
                    };
                    $html .= '<div data-pb-i="'.$place.'" data-pb-empty="'.$state.'"'.($hidden ? ' data-pb-hidden' : '').'></div>';

                    continue;
                }
                if (! is_string($type) || ! $this->registry->has($type)) {
                    continue; // allow-list gate
                }

                /** @var array<string, mixed> $props */
                $props = is_array($block['props'] ?? null) ? $block['props'] : [];
                if ($hidden) {
                    $props['motion'] = 'none';
                }
                $component = $this->registry->get($type);
                $schema = $this->registry->schemaFor($type);
                /** @var array<string, mixed> $resolved */
                $resolved = SchemaHtml::map(
                    ButtonLink::resolve(SchemaImages::replaceVideos(SchemaImages::replace($props, $schema, $urls), $schema, $videos), $schema, $pages, $files),
                    $schema,
                    fn (string $html, array $spec): string => $this->richHtml->render($html, $urls, $srcsets, $alts, $dims, $spec)['html'],
                );

                $band = $this->videoBand($resolved);
                $bgVideo = $bgVideo || ($band !== [] && ! $hidden);

                /** @var view-string $view a theme section view (ComponentRegistry) */
                $view = $component->view();
                $image = $resolved['bg_image'] ?? null;
                $wrapper = StyleProps::wrapper($props, $type, $first && ! $hidden, is_string($image) ? $image : null, ! $isOwn);
                // The page's one high-priority image: the block that leads the page claims it (a block with a
                // background photo through the sf-section wrapper, any other through its own view).
                $wrapperPhoto = $wrapper !== null && $wrapper['image'] !== null;
                $resolved['_high'] = $high && ! $hidden && ! $wrapperPhoto;
                $ownPart = $place !== null && ($block[BuilderPreview::OWN] ?? false) === true;
                $section = BuilderPreview::part($ownPart, fn (): string => $this->views->make($view, $component->data($resolved) + ['srcsets' => $srcsets, 'thumbs' => $thumbs, 'alts' => $alts, 'dims' => $dims, 'sfSlot' => $isOwn ? [] : $context, 'sfHold' => $ownPart && ! $hidden] + $band)->render());

                // A block that draws nothing gets no wrapper either (an empty band would still take a margin),
                // unless a link points at its anchor. A form that is not there (switched off, deleted, or the
                // website takes no lead) leaves no photo behind either.
                $drawn = $wrapper === null || (($wrapper['image'] === null || $type === 'form') && $wrapper['id'] === null && trim($section) === '') ? $section : $this->views->make('theme::partials.sf-section', [
                    'wrapper' => $wrapper,
                    'section' => $section,
                    'srcset' => $wrapper['image'] !== null ? ($srcsets[$wrapper['image']] ?? null) : null,
                    'eager' => $high && ! $hidden,
                ])->render();
                $html .= $place !== null ? self::marked($drawn, $place, $hidden) : $drawn;
                if ($hidden) {
                    continue;
                }
                // The claim is spent once a block drew any image; a block with none passes it on, but only
                // on a page whose layout has no photo of its own above the body.
                $high = $high && $leadAnyBlock && ! ($wrapperPhoto && $drawn !== $section) && ! str_contains($section, '<img');
                $first = false;
                $lead ??= strlen($html);
            }
            $out[] = ['html' => $html, 'bgVideo' => $bgVideo, 'lead' => $lead ?? 0];
        }

        return $out;
    }

    /**
     * $html with `data-pb-i="$place"` on its first element. What comes before it is passed over whole:
     * comments, <script>, <style>, <template> and <noscript> elements with what they hold (a JSON-LD
     * script ahead of a block holds markup-like text that is no element), and <link> / <meta> tags. A
     * block that draws nothing, or whose leading element is never closed, stays as it is. With $hidden
     * the element says that visitors do not get the block (`data-pb-hidden`).
     */
    public static function marked(string $html, int $place, bool $hidden = false): string
    {
        $skip = 'script|style|template|noscript';
        $at = 0;
        // a comment | a whole skipped element | a link or meta tag | a comment or skipped element never
        // closed (2: give up) | an element's name (3: mark it)
        $pattern = '~<(?:!--.*?-->|('.$skip.')\\b[^>]*>.*?</\\1\\s*>|(?:link|meta)\\b[^>]*>|(!--|(?:'.$skip.')\\b)|(?!(?:link|meta)\\b)([a-zA-Z][a-zA-Z0-9-]*)(?=[\\s/>]))~si';
        while (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $at) === 1) {
            if ($m[2][0] !== null) {
                break;
            }
            if ($m[3][0] !== null) {
                $end = $m[3][1] + strlen($m[3][0]);

                return substr($html, 0, $end).' data-pb-i="'.$place.'"'.($hidden ? ' data-pb-hidden' : '').substr($html, $end);
            }
            $at = $m[0][1] + strlen((string) $m[0][0]);
        }

        return $html;
    }

    /**
     * For a block whose background video resolved (the hero): `videoBand`, whether the band it plays
     * on reads dark or light, so its pause/play control takes the matching look. A colour set chosen
     * in the look panel is read through StyleProps::schemeOf, like every block: the light and soft
     * sets are light, the brand set follows its text (ThemeResolver), the dark set is dark. Any other
     * `bg` paints the hero's own dark band: a photo band, and also the older `surface` / `tint`
     * values, which StyleProps::wrapper gives no colour class and the hero section does not paint
     * (storefront.css `.hero` falls back to --color-dark). A block without a resolved video gets
     * nothing (no extra work).
     *
     * @param  array<array-key, mixed>  $resolved
     * @return array{videoBand?: 'dark'|'light'}
     */
    private function videoBand(array $resolved): array
    {
        if (! is_array($resolved['bg_video'] ?? null)) {
            return [];
        }

        $set = SectionProps::choice($resolved, 'bg', StyleProps::BG) === 'scheme'
            ? StyleProps::schemeOf($resolved, 'hero')
            : 'dark';
        $dark = match ($set) {
            'light', 'soft' => false,
            'brand' => $this->theme->brandSetIsDark(),
            default => true,
        };

        return ['videoBand' => $dark ? 'dark' : 'light'];
    }
}
