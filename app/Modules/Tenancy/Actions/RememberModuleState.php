<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Context\SiteSettings;
use App\Modules\Tenancy\Models\SiteSetting;
use LogicException;

/**
 * Keeps what a feature module must remember about the current website itself — not a choice a member
 * made — as one `site_settings` row, for modules that must not reach into Tenancy\Models
 * (app/Modules/README.md). Read back through SiteSettings::value(). No settings screen shows such a
 * row, and neither «Khôi phục mặc định» nor a content pack touches it.
 *
 * Only the groups in GROUPS can be written, so this never becomes a way around the settings screens;
 * any other group is a programming error and throws. Runs inside the website's context.
 */
final readonly class RememberModuleState
{
    /** @var list<string> */
    public const array GROUPS = [SiteSettings::INDEXNOW];

    /** @param  array<string, mixed>|null  $value  null forgets the row */
    public function handle(string $group, string $key, ?array $value): void
    {
        if (! in_array($group, self::GROUPS, true)) {
            throw new LogicException("Site setting group '{$group}' does not hold a module's own state.");
        }

        if ($value === null) {
            SiteSetting::query()->where('group_name', $group)->where('key', $key)->delete();

            return;
        }
        SiteSetting::query()->updateOrCreate(['group_name' => $group, 'key' => $key], ['value' => $value]);
    }
}
