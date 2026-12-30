<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Notifications\Registry\NotificationKinds;
use App\Modules\Notifications\Registry\PlatformNotificationKinds;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Support\Collection;

/**
 * Notifications as the bell's panel and the Notifications page draw them (design 01 .ntf-*,
 * c-thong-bao .tb-*): grouped by the site's day ("Hôm nay", "Hôm qua", then the date), newest first,
 * each with its sentence, round icon and colour, how long ago, and where it leads.
 */
final class NotificationRows
{
    /**
     * @param  Collection<int, SiteNotification>|Collection<int, PlatformNotification>  $rows
     * @return list<array{label: string, items: list<array{ulid: string, kind: string, group: string, text: string, note: string, icon: string, tone: string, ago: string, unread: bool, url: string|null, act: string|null}>}>
     */
    public static function days(Collection $rows): array
    {
        $time = app(SiteTime::class);
        $locale = app()->getLocale();
        $now = $time->now();
        $kinds = [...NotificationKinds::all(), ...PlatformNotificationKinds::all()];
        $days = [];

        foreach ($rows as $row) {
            $at = $time->forDisplay($row->created_at) ?? $now;
            $label = match (true) {
                $at->isSameDay($now) => __('admin.bell.today'),
                $at->isSameDay($now->subDay()) => __('admin.bell.yesterday'),
                default => $time->day($row->created_at, $locale),
            };
            $minutes = (int) floor($at->diffInMinutes($now, true));
            $link = NotificationLink::for($row);
            [$icon, $tone] = self::look($row);
            $note = $row->data['note'] ?? '';

            $item = [
                'ulid' => $row->ulid,
                'kind' => $row->kind,
                'group' => $kinds[$row->kind]['group'] ?? 'system',
                'text' => $row->summary(),
                // The reason when a post is sent back or a promotion rejected ("Lý do: …" under the sentence).
                'note' => in_array($row->kind, ['workflow.returned', 'promotion.rejected'], true) && is_string($note) ? trim($note) : '',
                'icon' => $icon,
                'tone' => $tone,
                'ago' => match (true) {
                    $minutes < 1 => __('admin.bell.just_now'),
                    $minutes < 60 => __('admin.bell.minutes', ['count' => $minutes]),
                    $at->isSameDay($now) => $at->format('H:i'),
                    default => $label.' · '.$at->format('H:i'),
                },
                'unread' => $row->read_at === null,
                'url' => $link['url'] ?? null,
                'act' => $link['act'] ?? null,
            ];

            $last = array_key_last($days);
            if ($last !== null && $days[$last]['label'] === $label) {
                $days[$last]['items'][] = $item;
            } else {
                $days[] = ['label' => $label, 'items' => [$item]];
            }
        }

        return $days;
    }

    /**
     * The round icon of a row and its colour, as the boards draw each kind.
     *
     * @return array{0: string, 1: string}
     */
    private static function look(SiteNotification|PlatformNotification $row): array
    {
        $sentence = $row->data['sentence'] ?? null;

        return match ($row->kind) {
            'workflow.pending_review' => ['ri-git-pull-request', 'brand'],
            'workflow.assigned' => ['ri-user-received-2', 'brand'],
            'workflow.returned' => ['ri-arrow-go-back', 'warn'],
            'workflow.published' => ['ri-global', 'ok'],
            'workflow.scheduled' => match ($sentence) {
                'published' => ['ri-global', 'ok'],
                'failed_right', 'failed_flow', 'failed_approver', 'failed_draft',
                'failed_address', 'failed_address_draft', 'failed_address_review',
                'failed_document', 'failed_document_draft', 'failed_document_review',
                'failed_file', 'failed_file_draft', 'failed_file_review',
                'failed_blocked', 'failed_blocked_draft', 'failed_blocked_review',
                'failed_plan', 'failed_plan_draft', 'failed_plan_review' => ['ri-time', 'warn'],
                default => ['ri-time', 'brand'],
            },
            'lead.new' => ['ri-mail', 'ok'],
            'security.new_device_login' => ['ri-device', 'danger'],
            'security.two_factor_disabled' => match ($sentence) {
                'enabled', 'passkey_added', 'passkey_alone', 'social_linked' => ['ri-shield-check', 'warn'], // a new way to sign in
                'moved', 'passkey_removed' => ['ri-shield-keyhole', 'info'], // still on, one way changed
                default => ['ri-shield-cross', 'danger'],
            },
            'security.support_sign_in' => ['ri-user-shared', 'danger'],
            'security.domain_taken_over' => ['ri-error-warning', 'danger'],
            'system.storage_near_limit' => ['ri-hard-drive-3', 'warn'],
            'system.domain_problem' => ['ri-global', in_array($sentence, ['recovered', 'secured', 'secured_primary'], true) ? 'ok' : 'danger'],
            'member.access_requested' => ['ri-user-add', 'info'],
            'member.upgrade_requested' => ['ri-vip-crown-2', 'info'],
            'member.role_changed' => ['ri-shield-user', 'info'],
            'system.ai_topup_done' => ['ri-customer-service-2', 'ok'],
            'system.ai_voice_learned' => $sentence === 'failed' ? ['ri-quill-pen', 'warn'] : ['ri-quill-pen', 'ok'],
            'ai.topup_requested' => ['ri-customer-service-2', 'warn'],
            'promotion.submitted' => ['ri-coupon-3', 'warn'],
            'promotion.approved' => ['ri-checkbox-circle-line', 'ok'],
            'promotion.rejected' => ['ri-close-circle', 'danger'],
            default => ['ri-information', 'info'],
        };
    }
}
