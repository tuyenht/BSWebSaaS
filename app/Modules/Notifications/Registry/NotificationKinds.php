<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Registry;

/**
 * Every kind of in-app notification, with its default channels (design.md §15, decision Q5). The
 * `site_notifications.kind` CHECK lists the same keys — a test keeps them in step. Adding a kind =
 * a row here + the CHECK in a migration.
 *
 *  - in_app / mail: what a person gets until they choose otherwise (users.preferences).
 *  - locked: security notices cannot be switched off — someone changing your account must not be
 *    able to silence the warning first.
 *  - mail is only honoured where the kind's sender can mail (security notices, domain problems, storage,
 *    a member asking for a larger plan and a closed request for more AI words or images, today).
 *  - one kind may read several sentences: `data.sentence` picks `notifications.<kind>.<sentence>`.
 */
final class NotificationKinds
{
    /**
     * @return array<string, array{group: string, in_app: bool, mail: bool, locked: bool}>
     */
    public static function all(): array
    {
        return [
            'workflow.assigned' => ['group' => 'workflow', 'in_app' => true, 'mail' => false, 'locked' => false],
            'workflow.returned' => ['group' => 'workflow', 'in_app' => true, 'mail' => false, 'locked' => false],
            'workflow.published' => ['group' => 'workflow', 'in_app' => true, 'mail' => false, 'locked' => false],
            'workflow.pending_review' => ['group' => 'workflow', 'in_app' => true, 'mail' => false, 'locked' => false],
            'workflow.scheduled' => ['group' => 'workflow', 'in_app' => true, 'mail' => false, 'locked' => false],
            'lead.new' => ['group' => 'lead', 'in_app' => true, 'mail' => false, 'locked' => false],
            'security.new_device_login' => ['group' => 'security', 'in_app' => true, 'mail' => true, 'locked' => true],
            'security.two_factor_disabled' => ['group' => 'security', 'in_app' => true, 'mail' => true, 'locked' => true],
            'security.support_sign_in' => ['group' => 'security', 'in_app' => true, 'mail' => true, 'locked' => true],
            'security.domain_taken_over' => ['group' => 'security', 'in_app' => true, 'mail' => true, 'locked' => true],
            'system.storage_near_limit' => ['group' => 'system', 'in_app' => true, 'mail' => true, 'locked' => false],
            'system.ai_topup_done' => ['group' => 'system', 'in_app' => true, 'mail' => true, 'locked' => false],
            'system.ai_voice_learned' => ['group' => 'system', 'in_app' => true, 'mail' => false, 'locked' => false],
            'system.domain_problem' => ['group' => 'system', 'in_app' => true, 'mail' => true, 'locked' => false],
            'member.access_requested' => ['group' => 'system', 'in_app' => true, 'mail' => false, 'locked' => false],
            'member.upgrade_requested' => ['group' => 'system', 'in_app' => true, 'mail' => false, 'locked' => false],
            'member.role_changed' => ['group' => 'system', 'in_app' => true, 'mail' => false, 'locked' => false],
        ];
    }

    /**
     * The kinds of one group (workflow, lead, security, system): what a group tab on the
     * Notifications page lists.
     *
     * @return list<string>
     */
    public static function ofGroup(string $group): array
    {
        return array_keys(array_filter(self::all(), fn (array $kind): bool => $kind['group'] === $group));
    }

    public static function has(string $kind): bool
    {
        return array_key_exists($kind, self::all());
    }
}
