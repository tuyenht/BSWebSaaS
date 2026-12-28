<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\ListsNotices;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\NotificationRows;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Registry\NotificationKinds;
use App\Modules\Notifications\Support\NotificationFeed;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Workflow\Services\ReviewQueue;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Thông báo" — the reader's notifications on this website, every one of the 90 days they are kept
 * (design c-thong-bao, the bell's "Xem tất cả thông báo"): grouped by the site's day, newest first,
 * one tab per group (Tất cả, Chưa đọc, Duyệt bài, Khách liên hệ, Bảo mật, Hệ thống — ?tab=chua-doc…).
 *
 *  - Only the reader's own rows on this site: user_id here, site_id through the global scope + RLS.
 *  - Pages of eight by keyset ("Tải thêm"): the oldest notice on screen is the cursor (a ulid); the
 *    page draws again everything from the newest down to it. Each tab's count stops at 100 ("99+").
 *  - The search box (q): the reader's notices whose facts hold every typed word, accents ignored
 *    (NotificationSearchText), within the tab, newest first, eight per page like the rest; the tab
 *    counts ignore it (as the board draws them). It is not put in the address: it may hold a
 *    customer's name or phone.
 *  - Opening one marks it read and goes where it points (NotificationLink: ulid addresses only);
 *    marking read, one or all, offers "Hoàn tác" in the shared toast.
 *  - A support person signed in as the member reads the list but never marks anything read for them.
 */
#[Layout('admin::layouts.app')]
final class Notifications extends Component
{
    use ListsNotices;

    /** The tab's address word => [the group it lists, or null for every group; unread only]. */
    private const array TABS = [
        'tat-ca' => [null, false],
        'chua-doc' => [null, true],
        'duyet-bai' => ['workflow', false],
        'khach-lien-he' => ['lead', false],
        'bao-mat' => ['security', false],
        'he-thong' => ['system', false],
    ];

    /** What the member needs (any one) to still do what a notice of the kind asks. */
    private const array NEEDS = [
        'lead.new' => ['forms.view'],
        'workflow.pending_review' => ['entries.review', 'entries.approve'],
        'workflow.assigned' => ['entries.review', 'entries.approve'],
        'workflow.returned' => ['entries.edit.own', 'entries.edit.any'],
        'workflow.published' => ['entries.view'],
        'workflow.scheduled' => ['entries.view'],
        'system.domain_problem' => ['domains.manage'],
        'security.domain_taken_over' => ['domains.manage'],
        'system.storage_near_limit' => ['media.view'],
    ];

    public function render(): View
    {
        $user = $this->reader();
        [$rows, $more, $found] = $this->listed($user);
        $specs = [];
        foreach (self::TABS as $key => [$group, $onlyUnread]) {
            $specs[$key] = ['kinds' => $group !== null ? NotificationKinds::ofGroup($group) : null, 'unread' => $onlyUnread];
        }
        $counts = $this->feed()->countsUpTo($user, self::CAP, $specs);

        $days = NotificationRows::days($rows);
        $can = [];
        foreach ($days as $d => $day) {
            foreach ($day['items'] as $i => $item) {
                $needs = self::NEEDS[$item['kind']] ?? [];
                $denied = $item['url'] !== null && $needs !== []
                    && ! ($can[$item['kind']] ??= collect($needs)->contains(fn (string $p): bool => $user->can($p)));
                $days[$d]['items'][$i] += ['denied' => $denied, 'meta' => __('admin.ntf.group.'.$item['group']).' · '.$item['ago']];
            }
        }

        $supporting = $this->supporting();
        $view = view('admin::livewire.notifications', [
            'desc' => __('admin.ntf.desc'),
            'tab' => $this->tab,
            'tabs' => $this->tabs($counts),
            'days' => $days,
            'shown' => $rows->count(),
            'total' => $found ?? $counts[$this->tab],
            'q' => $this->q,
            'more' => $more,
            'cap' => self::CAP,
            'supporting' => $supporting,
            'unread' => $counts['chua-doc'],
            'empty' => $rows->isEmpty() ? ($found !== null ? $this->noMatch() : $this->emptyState($user)) : null,
        ]);
        $view->title(__('admin.notifications'));

        return $view;
    }

    /**
     * What an empty tab says, and the button that leads on (as the board draws each tab and role).
     *
     * @return array{icon: string, title: string, desc: string, btn: string|null, url: string|null, all: bool, clear: bool}
     */
    private function emptyState(User $user): array
    {
        $state = fn (string $icon, string $key, ?string $btn = null, ?string $url = null, bool $all = false): array => [
            'icon' => $icon, 'title' => __('admin.ntf.empty.'.$key.'.t'), 'desc' => __('admin.ntf.empty.'.$key.'.d'),
            'btn' => $btn, 'url' => $url, 'all' => $all, 'clear' => false,
        ];
        $toAll = __('admin.ntf.see_all');

        return match ($this->tab) {
            'tat-ca' => $state('ri-notification-off', 'all', __('admin.ntf.prefs'), AdminPlane::route('account', ['tab' => 'prefs'])),
            'chua-doc' => $state('ri-check-double', 'unread', $toAll, all: true),
            'duyet-bai' => match (true) {
                app(ReviewQueue::class)->activeWorkflows()->isEmpty() => $state('ri-send-plane', 'wf_off', $toAll, all: true),
                Gate::allows('review', Entry::class) => $state('ri-git-pull-request', 'wf_review', __('admin.ntf.empty.wf_review.b'), route('admin.entries.review')),
                default => $state('ri-git-pull-request', 'wf_mine', $toAll, all: true),
            },
            'khach-lien-he' => $user->can('forms.view') && in_array('contacts', app(Entitlement::class)->entitledModuleKeys(), true)
                ? $state('ri-mail', 'lead', __('admin.ntf.empty.lead.b'), route('admin.forms.index'))
                : $state('ri-lock', 'lead_no', $toAll, all: true),
            'bao-mat' => $state('ri-shield-check', 'security', __('admin.ntf.empty.security.b'), route('admin.settings.security')),
            default => $user->can('domains.manage')
                ? $state('ri-checkbox-circle', 'system', __('admin.ntf.empty.system.b'), route('admin.settings.domains'))
                : $state('ri-checkbox-circle', 'system_no', $toAll, all: true),
        };
    }

    /** @return array{0: list<string>|null, 1: bool} */
    private function filter(): array
    {
        [$group, $unread] = self::TABS[$this->tab] ?? self::TABS['tat-ca'];

        return [$group !== null ? NotificationKinds::ofGroup($group) : null, $unread];
    }

    private function feed(): NotificationFeed
    {
        return app(NotificationFeed::class);
    }

    /** @return list<string> */
    private function tabKeys(): array
    {
        return array_keys(self::TABS);
    }

    /**
     * The signed-in member of this site — the Livewire endpoint skips the admin's member check, so
     * every request re-checks it here (as the bell does).
     */
    private function reader(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && ($user->roles->isNotEmpty() || app(PlatformAccess::class)->isSuperAdmin($user)), 403);

        return $user;
    }

    private function supporting(): bool
    {
        return app(SupportSession::class)->current() !== null;
    }
}
