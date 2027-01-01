<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

use App\Modules\Cms\Support\ReusableBlockExpander;
use App\Modules\Forms\Components\FormComponent;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\SectionProps;
use App\Modules\Theme\Components\StyleProps;
use App\Modules\Theme\Rendering\BlockRenderer;
use App\Modules\Theme\Rendering\PageRenderer;
use Illuminate\Support\HtmlString;

/**
 * The shared blocks and the form of a footer's rows, drawn: one read for all the blocks and one drawing for
 * everything (one lookup per kind of picture, page and file), as the large panels of a menu are. They are
 * drawn before the page's body, so what they print is told apart by PLACE (`$sfSlot['place']` in the views):
 * the body may hold the same block or form, and no id is printed twice. None of their pictures is the page's
 * high-priority one, none of them moves into view, and a block or form that is not published, gone or of
 * another website has nothing here.
 */
final readonly class RowsBlocks
{
    /** What the ids of a footer's blocks start with; it is followed by `_`, which no anchor of a page may hold. */
    private const string PLACE = 'ft';

    /** The kinds that write a name, an address or a caption in the page's dark text on whatever lies under them. */
    private const array LIGHT_ONLY = ['video', 'gallery', 'team', 'branches'];

    /**
     * @param  array<string, HtmlString>  $html  what each item draws, by the item's id
     * @param  array<string, bool>  $follows  whether an item takes the colours of its row; one that does not keeps the page's light ground
     * @param  array<string, true>  $scripts  the page scripts they need, as the flags the head reads
     */
    public function __construct(public array $html = [], public array $follows = [], public array $scripts = []) {}

    /**
     * @param  array<string, string>  $blocks  item id → the ulid of the shared block
     * @param  array<string, string>  $forms  item id → the ulid of the form
     */
    public static function draw(array $blocks, array $forms, string $locale): self
    {
        $lists = [];
        $found = $blocks === [] ? [] : app(ReusableBlockExpander::class)->panels(array_map(strtoupper(...), array_values($blocks)), $locale);
        foreach ($blocks as $item => $ulid) {
            if (isset($found[strtoupper($ulid)])) {
                $lists[$item] = array_map(self::tame(...), $found[strtoupper($ulid)]);
            }
        }
        foreach ($forms as $item => $ulid) {
            $lists[$item] = [['type' => 'form', 'props' => [FormComponent::BY_ULID => $ulid]]];
        }
        if ($lists === []) {
            return new self;
        }

        $drawn = app(BlockRenderer::class)->renderBodies(
            array_map(static fn (array $list): array => ['blocks' => $list], array_values($lists)), ['place' => self::PLACE], false,
        );
        $html = $follows = $scripts = [];
        foreach (array_keys($lists) as $i => $item) {
            $one = trim($drawn[$i]['html'] ?? '');
            if ($one !== '') {
                $html[$item] = new HtmlString($one);
                $follows[$item] = self::follows($lists[$item]);
                $scripts += app(PageRenderer::class)->scriptFlags(['blocks' => $lists[$item]], $one) + (($drawn[$i]['bgVideo'] ?? false) ? ['bgVideoScript' => true] : []);
            }
        }

        return new self($html, $follows, $scripts);
    }

    /**
     * A block of a footer never leads the page (its heading is not the page's h1), and it gives up the anchor
     * it may carry: the same block in the body is the one a link jumps to, and an id stands once on a page.
     *
     * @param  array<array-key, mixed>  $block
     * @return array<array-key, mixed>
     */
    private static function tame(array $block): array
    {
        if (is_array($block['props'] ?? null)) {
            unset($block['props']['_lead'], $block['props']['anchor_id']);
        }

        return $block;
    }

    /**
     * Whether every block of a list can be written in the colours of a row. Some kinds cannot; one that paints its own band is
     * written for that band (the older `surface`, `tint` and `dark` ones), and one set to the light colours has
     * no band at all and counts on the page's.
     *
     * @param  list<array<array-key, mixed>>  $list
     */
    private static function follows(array $list): bool
    {
        foreach (HiddenBlocks::visible($list) as $block) {
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            $bg = SectionProps::choice($props, 'bg', StyleProps::BG);
            if (in_array($block['type'] ?? null, self::LIGHT_ONLY, true) || in_array($bg, ['surface', 'tint', 'dark'], true)
                || ($bg === 'scheme' && SectionProps::choice($props, 'scheme', StyleProps::SCHEMES) === 'light')) {
                return false;
            }
        }

        return true;
    }
}
