<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Staff;

use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\RoleLabel;

/** The words the staff screen and the accept page share: groups, locks and refusals, never a code. */
final class PlatformStaffWords
{
    /** Each platform role's icon, in the order the screen shows the groups. */
    public const array ICONS = ['super_admin' => 'ri-shield-star', 'support' => 'ri-customer-service-2', 'billing' => 'ri-bank-card'];

    public static function group(string $role): string
    {
        return RoleLabel::forName($role, true);
    }

    /** A refusal (PlatformStaffRejectedException::$reason) as a sentence. */
    public static function refused(string $reason): string
    {
        $key = 'staff.error_'.$reason;
        $text = __($key, ['example' => self::exampleEmail()]);

        return is_string($text) && $text !== $key ? $text : __('staff.error_other');
    }

    /** Why a row cannot be changed ('change') or taken off ('remove'); '' when it can. */
    public static function lock(string $kind, string $name, bool $isMe, bool $isSoleAdministrator, bool $isAbove): string
    {
        return match (true) {
            $isMe => __($kind === 'remove' ? 'staff.lock_self_remove' : 'staff.lock_self_change'),
            $isSoleAdministrator => __('staff.lock_last_admin', ['name' => $name]),
            $isAbove => __('staff.lock_above'),
            default => '',
        };
    }

    /**
     * The platform roles that stand above $own: nobody gives one, nor touches who has it.
     *
     * @return list<string>
     */
    public static function above(string $own): array
    {
        $roles = PermissionRegistry::platformRoles();
        $level = $roles[$own]['level'] ?? 0;

        return array_keys(array_filter($roles, static fn (array $role): bool => $role['level'] > $level));
    }

    public static function exampleEmail(): string
    {
        return 'nhung.vo@example.com';
    }
}
