<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Exceptions\LayoutBlocksRejectedException;
use App\Modules\Cms\Support\BlockMediaUsage;
use App\Modules\Cms\Support\BlockUsageIndex;
use App\Modules\Cms\Validation\LayoutSlotInput;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Rendering\LayoutSlots;
use Illuminate\Support\Facades\Gate;

/**
 * Sets the site's default blocks for the slots around posts, lists and products (LayoutSlots):
 * per slot, one block list per language, `{locale: {"blocks": […]}}`; null removes the slot's
 * default. Slots the call does not name keep what they have. Stored in one setting row
 * (`storefront.layout_blocks`, slot → value), the group the storefront already reads in one query.
 *
 * Every value is checked as a page body is (LayoutSlotInput: a known slot, the site's languages,
 * ValidPageJson in the site's context, the slot's block limit) before anything is written, under the
 * lock against the row as stored, so a language turned off for the website is kept only when handed
 * back unchanged; a refusal is a SettingsChangeRejected with the slot (and language) as its field and
 * the plain-language text in its previous exception. A category may replace a slot
 * (SetCategoryLayoutBlocks); "none" is a category's choice only, never the site's.
 *
 * Behind the settings permission, the one the Giao diện screen is gated by. One transaction
 * (SettingsWrite: the site's settings lock first, waited for a few seconds at most, else a busy
 * refusal); the row is locked, read and written back whole, RecordsWhoSaved stamps who saved, and the
 * change is audited. A save that changes nothing leaves the row, its stamp and the audit log as they are.
 * The library's "in use" rows of the setting (BlockMediaUsage, owner `site_setting`) are written in
 * the same transaction, so a picture or file a slot shows is never reported unused, and so are the
 * places of the shared blocks the slots show (BlockUsageIndex).
 */
final readonly class SetLayoutBlocks
{
    public function __construct(
        private LayoutSlotInput $input,
        private BlockMediaUsage $usage,
        private BlockUsageIndex $blocks,
    ) {}

    /**
     * @param  array<array-key, mixed>  $slots  slot → {locale: {"blocks": […]}} (null removes it)
     *
     * @throws SettingsChangeRejected
     */
    public function handle(array $slots): void
    {
        Gate::authorize('settings.manage');
        if ($slots === []) {
            return;
        }

        SettingsWrite::run(LayoutSlots::SETTING_KEY, function () use ($slots): void {
            $row = SiteSetting::query()
                ->where('group_name', LayoutSlots::SETTING_GROUP)
                ->where('key', LayoutSlots::SETTING_KEY)
                ->lockForUpdate()
                ->first()
                ?? new SiteSetting(['group_name' => LayoutSlots::SETTING_GROUP, 'key' => LayoutSlots::SETTING_KEY, 'value' => []]);
            $current = Cast::arr($row->value);

            try {
                // a shared block the slots place now stays allowed once it is gone
                $checked = $this->input->check($slots, allowNone: false, current: $current, kept: static fn (): array => BlockReference::ulidsIn(LayoutSlots::blockLists($current)));
            } catch (LayoutBlocksRejectedException $e) {
                throw new SettingsChangeRejected($e->reason, $e->field(), $e);
            }

            $value = $current;
            $changed = [];
            foreach ($checked as $slot => $slotValue) {
                if ($slotValue === null) {
                    unset($value[$slot]);
                } else {
                    $value[$slot] = $slotValue;
                }
                if (self::sorted([$value[$slot] ?? null]) !== self::sorted([$current[$slot] ?? null])) {
                    $changed[] = $slot;
                }
            }

            if ($changed !== []) {
                $row->value = $value;
                $row->save();
                Audit::record('settings.layout_blocks.changed', ['meta' => ['slots' => $changed]]);
            }
            if (! $row->exists) {
                return;
            }

            $this->usage->sync('site_setting', Cast::int($row->getKey()), LayoutSlots::blockLists($row->value));
            $this->blocks->syncSiteSetting($row, $row->value);
        });
    }

    /**
     * The value with its keys in one order at every level: the database gives them back in its own.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn (mixed $v): mixed => is_array($v) ? self::sorted($v) : $v, $value);
    }
}
