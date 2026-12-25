<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Registry;

use App\Modules\Rbac\Support\PlatformAccess;

/**
 * Every kind of notice in the platform console's bell. The `platform_notifications.kind` CHECK lists the
 * same keys (a test keeps them in step). Adding a kind = a row here, its words in lang, its look and
 * address in Admin, and the CHECK in a migration.
 *
 *  - group: the word before the time on the Notifications page (`admin.ntf.group.<group>`).
 *  - right: what a member of staff must hold NOW to read it (PlatformAccess::holds()): a platform
 *    permission, or PlatformAccess::SUPER_ADMIN for what only a super admin does. A right that does not
 *    exist is held by nobody, so a kind with a mistyped one is shown to nobody.
 */
final class PlatformNotificationKinds
{
    /**
     * @return array<string, array{group: string, right: string}>
     */
    public static function all(): array
    {
        return [
            // only a super admin approves or rejects a promotion; whoever manages billing prepares it
            'promotion.submitted' => ['group' => 'promotion', 'right' => PlatformAccess::SUPER_ADMIN],
            'promotion.approved' => ['group' => 'promotion', 'right' => 'platform.billing.manage'],
            'promotion.rejected' => ['group' => 'promotion', 'right' => 'platform.billing.manage'],
            // a customer asked for more AI words or images
            'ai.topup_requested' => ['group' => 'ai', 'right' => 'platform.ai.requests'],
        ];
    }

    /** The right a reader of $kind must hold, or null for an unknown kind. */
    public static function rightOf(string $kind): ?string
    {
        return self::all()[$kind]['right'] ?? null;
    }
}
