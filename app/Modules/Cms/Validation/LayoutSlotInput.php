<?php

declare(strict_types=1);

namespace App\Modules\Cms\Validation;

use App\Modules\Cms\Casts\SanitizedPageBody;
use App\Modules\Cms\Exceptions\LayoutBlocksRejectedException;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Components\BlockLists;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\SlideButtons;
use App\Modules\Theme\Rendering\LayoutSlots;
use Closure;
use Illuminate\Support\Facades\Validator;

/**
 * The one check both block-slot stores run before they write (the site's default and a category's
 * own choice): every slot named is one of LayoutSlots, every language key is one of the site's
 * languages, and each language's `{"blocks": […]}` passes the same check as a page body, plus the
 * block types only a slot may hold (ValidPageJson::forSlots), in the current site's context, so a
 * button to another site's page or file is refused, within the slot's own block limit (a shared block is
 * not taken where LayoutSlots::NO_REFERENCES says). What passes comes back cleaned the way a page body is
 * stored (every formatted-text prop through the sanitizer, SanitizedPageBody; a slider's band buttons
 * on each slide, SlideButtons) and reduced to
 * `{locale: {"blocks": […]}}` — nothing else the caller sent is kept.
 *
 * A slot's value may be null (no value of its own: the site shows nothing there, a category follows
 * the site), and for a category LayoutSlots::NONE (hidden in every language). An empty language map
 * reads as null. A language turned off for the website is refused, except when the caller hands
 * back exactly what is stored for it now (`$current`): that is carried over untouched, unchecked,
 * so the language finds its blocks again once it is back on. A shared block the owner's slots place
 * now stays allowed once it is gone (ValidPageJson::keeping): only a new one must be this site's.
 * Runs inside the tenant context; holds no state.
 */
final readonly class LayoutSlotInput
{
    public function __construct(
        private ValidPageJson $pageJson,
        private SiteLocale $locales,
    ) {}

    /**
     * @param  array<array-key, mixed>  $slots  slot → value
     * @param  array<array-key, mixed>  $current  slot → the value stored now (read under the writer's lock)
     * @param  list<string>|Closure(): list<string>  $kept  the shared blocks the owner's slots place now
     *                                                      (ValidPageJson::keeping; default: those of $current)
     * @return array<string, array<string, array{blocks: list<mixed>}>|string|null> slot → checked value
     *
     * @throws LayoutBlocksRejectedException
     */
    public function check(array $slots, bool $allowNone, array $current = [], array|Closure|null $kept = null): array
    {
        $guard = $this->pageJson->forSlots()->keeping($kept ?? BlockReference::ulidsIn(LayoutSlots::blockLists($current)));
        $checked = [];
        foreach ($slots as $slot => $value) {
            $slot = (string) $slot;
            if (! LayoutSlots::has($slot)) {
                throw new LayoutBlocksRejectedException('slot_invalid', $slot, null, __('layout_slots.err_slot_invalid'));
            }
            $checked[$slot] = $this->one($guard, $slot, $value, $allowNone, $current[$slot] ?? null);
        }

        return $checked;
    }

    /**
     * @return array<string, array{blocks: list<mixed>}>|string|null
     *
     * @throws LayoutBlocksRejectedException
     */
    private function one(ValidPageJson $guard, string $slot, mixed $value, bool $allowNone, mixed $stored): array|string|null
    {
        if ($value === null) {
            return null;
        }
        if ($allowNone && $value === LayoutSlots::NONE) {
            return LayoutSlots::NONE;
        }
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new LayoutBlocksRejectedException('blocks_invalid', $slot, null, __('entries.err_blocks_invalid'));
        }

        $enabled = $this->locales->enabled();
        $checked = [];
        foreach ($value as $locale => $text) {
            $locale = (string) $locale;
            if (! in_array($locale, $enabled, true)) {
                if (is_array($stored) && array_key_exists($locale, $stored) && $stored[$locale] === $text && is_array($text)) {
                    /** @var array{blocks: list<mixed>} $text as stored, for a language that is off */
                    $checked[$locale] = $text;

                    continue;
                }

                throw new LayoutBlocksRejectedException('locale_invalid', $slot, $locale, __('layout_slots.err_locale_invalid'));
            }

            $blocks = is_array($text) ? ($text['blocks'] ?? null) : null;
            if (! is_array($blocks) || ! array_is_list($blocks)) {
                throw new LayoutBlocksRejectedException('blocks_invalid', $slot, $locale, __('entries.err_blocks_invalid'));
            }

            $max = LayoutSlots::maxBlocks($slot);
            if ($max !== null && count($blocks) > $max) {
                throw new LayoutBlocksRejectedException('blocks_too_many', $slot, $locale, __('layout_slots.err_too_many', ['max' => $max]));
            }

            // a slider still holding one pair of buttons for the whole band is checked and stored with each
            // slide holding its own: the schema knows no band button, so unmoved ones would go unchecked
            $blocks = BlockLists::blocks(SlideButtons::moveAll($blocks)['blocks']);

            $validator = Validator::make(['blocks' => $blocks], ['blocks' => [$guard]]);
            if ($validator->fails()) {
                throw new LayoutBlocksRejectedException('blocks_invalid', $slot, $locale, (string) $validator->errors()->first('blocks'));
            }

            foreach ($blocks as $block) {
                $type = is_array($block) ? ($block['type'] ?? null) : null;
                if (is_string($type) && ! LayoutSlots::accepts($slot, $type)) {
                    $message = $type === BlockReference::TYPE
                        ? __('layout_slots.err_ref_slot')
                        : __('layout_slots.err_type_slot', ['block' => __('storefront.'.$type)]);
                    throw new LayoutBlocksRejectedException('blocks_invalid', $slot, $locale, $message);
                }
            }

            $clean = SanitizedPageBody::cleanBody(['blocks' => $blocks])['blocks'];
            $checked[$locale] = ['blocks' => is_array($clean) ? array_values($clean) : []];
        }

        return $checked === [] ? null : $checked;
    }
}
