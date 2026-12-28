<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Where a notification in the bell leads, and the words on its link ("Mở bài", "Xem liên hệ"…).
 * Built from the facts the notification stores — the subject's ulid, never a bigint id — and only
 * to screens that exist; a kind with nowhere to go (the support sign-in notice: no activity log
 * on the website's admin yet; a member's own roles changed: the notice is the message; an access
 * request while the website's plan has no members screen; an asking for a larger plan read by someone
 * whose roles do not open the plan page; a customer's request for more AI words or images read by someone
 * who has no such list on the AI screen) has no link and is only marked read.
 */
final class NotificationLink
{
    /**
     * @return array{url: string, act: string}|null
     */
    public static function for(SiteNotification|PlatformNotification $notification): ?array
    {
        $data = $notification->data;
        $entry = self::ulid($data['entry'] ?? null);

        return match ($notification->kind) {
            'workflow.pending_review' => ($data['change'] ?? false) === true
                ? self::to(route('admin.entries.review', absolute: false), 'review')
                : ($entry !== null ? self::to(route('admin.entries.edit', ['ulid' => $entry], false), 'open_entry') : null),
            'workflow.assigned', 'workflow.published', 'workflow.scheduled' => $entry !== null
                ? self::to(route('admin.entries.edit', ['ulid' => $entry], false), 'open_entry') : null,
            'workflow.returned' => $entry !== null
                ? self::to(route('admin.entries.edit', ['ulid' => $entry], false), 'edit_entry') : null,
            'lead.new' => ($lead = self::ulid($data['submission'] ?? null)) !== null
                ? self::to(route('admin.forms.show', ['ulid' => $lead], false), 'lead') : null,
            'system.domain_problem', 'security.domain_taken_over' => self::to(route('admin.settings.domains', absolute: false), 'domains'),
            // The one kind also tells of two-step sign-in turned ON ('enabled') and of the app moved to a
            // new phone ('moved', it stays on), and of a passkey added, removed or now signing in alone: nothing to turn back
            // on there, so they lead to the reader's own account security, on the plane they read it on.
            // A linked sign-in account ('social_linked') leads to the linked accounts, where it is unlinked.
            'security.two_factor_disabled' => match ($data['sentence'] ?? null) {
                'enabled', 'moved' => self::to(route(AdminPlane::prefix().'.account', ['tab' => 'security'], false).'#ac-h-tfa', 'security'),
                'passkey_added', 'passkey_removed', 'passkey_alone' => self::to(route(AdminPlane::prefix().'.account', ['tab' => 'security'], false).'#ac-h-pk', 'security'),
                'social_linked' => self::to(route(AdminPlane::prefix().'.account', ['tab' => 'linked'], false), 'linked'),
                default => self::to(route(AdminPlane::prefix().'.account', ['tab' => 'security'], false).'#ac-h-tfa', 'two_factor'),
            },
            'security.new_device_login' => self::to(route(AdminPlane::prefix().'.account', ['tab' => 'sessions'], false), 'devices'),
            'system.storage_near_limit' => self::to(route('admin.media.index', absolute: false), 'media'),
            // the member who asked, their roles panel open (Thành viên checks the reader may change them)
            'member.access_requested' => ($member = self::ulid($data['requester'] ?? null)) !== null
                && in_array('users', app(Entitlement::class)->entitledModuleKeys(), true)
                ? self::to(route('admin.users.index', ['mo' => $member], false), 'member') : null,
            // the page asks for settings.manage, which the right to handle the billing does not bring
            'member.upgrade_requested' => Gate::allows('settings.manage')
                ? self::to(route('admin.settings.plan-usage', absolute: false).'#pu-plans', 'plan') : null,
            // who sent the request opened that page to do so; the right may have been taken from them since
            'system.ai_topup_done' => Gate::allows('settings.manage')
                ? self::to(route('admin.settings.plan-usage', absolute: false).'#pu-words', 'plan') : null,
            // whoever started the learning may have lost the right to the page since
            'system.ai_voice_learned' => Gate::allows('settings.manage')
                ? self::to(route('admin.settings.ai-voice', absolute: false), 'voice') : null,
            // the request on the AI screen's list, once the screen has it and the reader may open it
            'ai.topup_requested' => ($request = self::ulid($data['request'] ?? null)) !== null && self::opensAiRequests()
                ? self::to(route('platform.ai.index', ['tab' => AiConsoleAccess::REQUESTS, 'yeu-cau' => $request], false), 'ai_topup') : null,
            // the console's notices about a promotion: its own page, once the console has one
            'promotion.submitted', 'promotion.approved', 'promotion.rejected' => ($promotion = self::ulid($data['promotion'] ?? null)) !== null && Route::has('platform.promotions.show')
                ? self::to(route('platform.promotions.show', ['promotion' => $promotion], false), 'promotion') : null,
            default => null,
        };
    }

    /** Whether the reader may open the list of requests on the console's AI screen. */
    private static function opensAiRequests(): bool
    {
        $reader = Auth::user();

        return $reader instanceof User && in_array(AiConsoleAccess::REQUESTS, app(AiConsoleAccess::class)->tabs($reader), true);
    }

    /** @return array{url: string, act: string} */
    private static function to(string $url, string $act): array
    {
        return ['url' => $url, 'act' => __('admin.bell.act.'.$act)];
    }

    private static function ulid(mixed $value): ?string
    {
        return is_string($value) && Str::isUlid($value) ? $value : null;
    }
}
